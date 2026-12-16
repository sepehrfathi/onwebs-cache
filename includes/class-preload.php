<?php
/**
 * Preloading: visit pages in the background so real visitors always get a cached copy.
 *
 * Driven by WP-Cron (every minute) or, better on busy shops, by a system timer running
 * `wp onwebs-cache preload --run`. Purged pages come first, then pages never cached, then
 * the oldest ones. Lower-priority work yields to real visitors and to a busy CPU.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * Background crawler.
 */
final class OnWebs_Cache_Preload {

	const QUEUE      = 'onwebs_cache_preload_queue'; // 1.0.0 flat queue (migrated).
	const LOCK       = 'onwebs_cache_preload_lock';
	const RUN_HOOK   = 'onwebs_cache_preload_run';
	const EXPIRE     = 'onwebs_cache_expire';
	const DAILY      = 'onwebs_cache_preload_daily';
	const CLI_SEEN   = 'onwebs_cache_cli_seen';
	const LAST       = 'onwebs_cache_preload_last';
	const USER_AGENT = OnWebs_Cache_Rebuild::USER_AGENT;

	/**
	 * Result of the last run() in this process.
	 *
	 * @var array
	 */
	public static $last = array();

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::RUN_HOOK, array( __CLASS__, 'cron_run' ) );
		add_action( self::EXPIRE, array( __CLASS__, 'expire' ) );
		add_action( self::DAILY, array( __CLASS__, 'daily' ) );
		add_action( 'init', array( __CLASS__, 'schedule_events' ) );
		add_action( 'template_redirect', array( __CLASS__, 'mark_activity' ), 5 );
	}

	/**
	 * Every-minute schedule.
	 *
	 * @param array $s Schedules.
	 * @return array
	 */
	public static function schedules( $s ) {
		$s['onwebs_cache_minute'] = array(
			'interval' => 60,
			'display'  => 'Every minute (OnWebs Cache)',
		);
		return $s;
	}

	/**
	 * Make sure the cron events exist.
	 */
	public static function schedule_events() {
		if ( ! wp_next_scheduled( self::EXPIRE ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::EXPIRE );
		}
		if ( OnWebs_Cache_Config::get( 'preload' ) ) {
			if ( ! wp_next_scheduled( self::RUN_HOOK ) ) {
				wp_schedule_event( time() + 30, 'onwebs_cache_minute', self::RUN_HOOK );
			}
			if ( ! wp_next_scheduled( self::DAILY ) ) {
				wp_schedule_event( strtotime( 'tomorrow 04:00' ) - (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ), 'daily', self::DAILY );
			}
		} else {
			wp_clear_scheduled_hook( self::RUN_HOOK );
			wp_clear_scheduled_hook( self::DAILY );
		}
	}

	/**
	 * Remove the cron events and the queue.
	 */
	public static function unschedule_events() {
		wp_clear_scheduled_hook( self::RUN_HOOK );
		wp_clear_scheduled_hook( self::EXPIRE );
		wp_clear_scheduled_hook( self::DAILY );
		OnWebs_Cache_Queue::clear();
		delete_transient( self::LOCK );
	}

	/**
	 * Products per archive page in WooCommerce.
	 *
	 * @return int
	 */
	private static function shop_per_page() {
		$n = 16;
		if ( function_exists( 'wc_get_default_products_per_row' ) && function_exists( 'wc_get_default_product_rows_per_page' ) ) {
			$n = (int) wc_get_default_products_per_row() * (int) wc_get_default_product_rows_per_page();
		}
		return max( 1, (int) apply_filters( 'loop_shop_per_page', $n ) );
	}

	/**
	 * Pagination URLs 2..N of a listing.
	 *
	 * @param string $base  Listing URL.
	 * @param int    $count Items.
	 * @param int    $per   Items per page.
	 * @return string[]
	 */
	public static function pagination_urls( $base, $count, $per ) {
		$max   = (int) OnWebs_Cache_Config::get( 'preload_term_pages' );
		$pages = (int) ceil( max( 0, (int) $count ) / max( 1, (int) $per ) );
		$pb    = 'page';
		if ( isset( $GLOBALS['wp_rewrite'] ) && is_object( $GLOBALS['wp_rewrite'] ) && ! empty( $GLOBALS['wp_rewrite']->pagination_base ) ) {
			$pb = $GLOBALS['wp_rewrite']->pagination_base;
		}
		$out = array();
		for ( $n = 2; $n <= min( $pages, $max ); $n++ ) {
			$out[] = trailingslashit( $base ) . $pb . '/' . $n . '/';
		}
		return $out;
	}

	/**
	 * Every public URL worth caching, most important first.
	 *
	 * Order: home, shop, product categories, products, pages, posts (and other types),
	 * blog categories, then listing pages 2..N, then extra URLs from the sitemaps.
	 *
	 * @param bool $with_sitemaps Also read the XML sitemaps (cron/CLI only).
	 * @return string[]
	 */
	public static function all_urls( $with_sitemaps = false ) {
		$urls  = array( home_url( '/' ) );
		$later = array();
		$limit = (int) apply_filters( 'onwebs_cache_preload_limit', 3000 );
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment', 'elementor_library', 'e-floating-buttons' ) ) );
		$wc    = function_exists( 'wc_get_page_id' );
		$shop  = $wc ? (int) wc_get_page_id( 'shop' ) : 0;
		$skip  = array_filter(
			array(
				$wc ? (int) wc_get_page_id( 'cart' ) : 0,
				$wc ? (int) wc_get_page_id( 'checkout' ) : 0,
				$wc ? (int) wc_get_page_id( 'myaccount' ) : 0,
			)
		);
		if ( $shop > 0 ) {
			$shop_url = get_permalink( $shop );
			$urls[]   = $shop_url;
			$counts   = wp_count_posts( 'product' );
			if ( $shop_url && $counts && isset( $counts->publish ) ) {
				$later = array_merge( $later, self::pagination_urls( $shop_url, (int) $counts->publish, self::shop_per_page() ) );
			}
		}
		$page_for_posts = (int) get_option( 'page_for_posts' );
		if ( $page_for_posts ) {
			$urls[] = get_permalink( $page_for_posts );
		}
		$term_urls = array();
		foreach ( array( 'product_cat', 'category' ) as $tax ) {
			if ( ! taxonomy_exists( $tax ) ) {
				continue;
			}
			$terms = get_terms(
				array(
					'taxonomy'   => $tax,
					'hide_empty' => true,
					'number'     => 500,
				)
			);
			if ( ! is_array( $terms ) ) {
				continue;
			}
			$per = 'product_cat' === $tax ? self::shop_per_page() : max( 1, (int) get_option( 'posts_per_page' ) );
			foreach ( $terms as $t ) {
				$link = get_term_link( $t );
				if ( is_wp_error( $link ) ) {
					continue;
				}
				$count = (int) $t->count;
				if ( 'product_cat' === $tax ) {
					$meta  = get_term_meta( $t->term_id, 'product_count_product_cat', true );
					$count = '' !== $meta && null !== $meta ? (int) $meta : $count;
				}
				$term_urls[ $tax ][] = $link;
				$later               = array_merge( $later, self::pagination_urls( $link, $count, $per ) );
			}
		}
		if ( ! empty( $term_urls['product_cat'] ) ) {
			$urls = array_merge( $urls, $term_urls['product_cat'] );
		}
		// Most important first: products, pages, then posts.
		usort(
			$types,
			function ( $a, $b ) {
				$rank = array(
					'product' => 0,
					'page'    => 1,
					'post'    => 2,
				);
				return ( isset( $rank[ $a ] ) ? $rank[ $a ] : 3 ) - ( isset( $rank[ $b ] ) ? $rank[ $b ] : 3 );
			}
		);
		foreach ( $types as $type ) {
			$ids = get_posts(
				array(
					'post_type'              => $type,
					'post_status'            => 'publish',
					'posts_per_page'         => $limit,
					'fields'                 => 'ids',
					'orderby'                => 'modified',
					'order'                  => 'DESC',
					'has_password'           => false,
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			foreach ( $ids as $id ) {
				if ( in_array( (int) $id, $skip, true ) || '1' === (string) get_post_meta( $id, '_yoast_wpseo_meta-robots-noindex', true ) ) {
					continue;
				}
				$urls[] = get_permalink( $id );
			}
		}
		if ( ! empty( $term_urls['category'] ) ) {
			$urls = array_merge( $urls, $term_urls['category'] );
		}
		$urls = array_merge( $urls, $later );
		if ( $with_sitemaps && OnWebs_Cache_Config::get( 'sitemap_preload' ) ) {
			$urls = array_merge( $urls, OnWebs_Cache_Sitemap::urls( $limit ) );
		}
		$out = array();
		foreach ( $urls as $u ) {
			if ( ! is_string( $u ) || '' === $u || isset( $out[ $u ] ) ) {
				continue;
			}
			$path = (string) wp_parse_url( $u, PHP_URL_PATH );
			if ( OnWebs_Cache_Rules::uri_excluded( rawurldecode( '' === $path ? '/' : $path ) ) ) {
				continue;
			}
			$out[ $u ] = true;
		}
		return array_slice( array_keys( $out ), 0, max( 1, $limit + count( $later ) ) );
	}

	/**
	 * Queue every URL that needs work: missing pages (P2) and, when refreshing is on, old ones (P3).
	 *
	 * @param bool     $with_sitemaps Read sitemaps too.
	 * @param int|null $prio          Force a priority for every URL (e.g. P1 after a stale purge-all).
	 * @return int URLs queued.
	 */
	public static function queue_all( $with_sitemaps = false, $prio = null ) {
		if ( ! OnWebs_Cache_Config::get( 'preload' ) ) {
			return 0;
		}
		$with_sitemaps = true === $with_sitemaps;
		$buckets       = array();
		$now           = microtime( true );
		$refresh       = self::refresh_age();
		$i             = 0;
		foreach ( self::all_urls( $with_sitemaps ) as $url ) {
			$order = $now + ( $i++ ) / 100000;
			if ( null !== $prio ) {
				$buckets[ (int) $prio ][ $url ] = $order;
				continue;
			}
			$mtime = OnWebs_Cache_Storage::mtime( $url );
			if ( ! $mtime ) {
				$buckets[ OnWebs_Cache_Queue::P_MISSING ][ $url ] = $order;
			} elseif ( $refresh && $mtime < time() - $refresh ) {
				$buckets[ OnWebs_Cache_Queue::P_REFRESH ][ $url ] = (float) $mtime;
			}
		}
		$n = 0;
		foreach ( $buckets as $p => $rows ) {
			$n += max( 0, OnWebs_Cache_Queue::add( $rows, $p ) );
		}
		return $n;
	}

	/**
	 * Add URLs to the queue (1.0.0 API).
	 *
	 * @param string[] $urls  URLs.
	 * @param bool     $front Urgent (purged) instead of missing.
	 */
	public static function queue( array $urls, $front = false ) {
		if ( ! OnWebs_Cache_Config::get( 'preload' ) || ! $urls ) {
			return;
		}
		OnWebs_Cache_Queue::add( $urls, $front ? OnWebs_Cache_Queue::P_URGENT : OnWebs_Cache_Queue::P_MISSING );
	}

	/**
	 * Remaining queue length.
	 *
	 * @return int
	 */
	public static function pending() {
		return OnWebs_Cache_Queue::total();
	}

	/**
	 * Seconds after which a cached page is refreshed in place (0 = never).
	 *
	 * @return int
	 */
	public static function refresh_age() {
		$ages = array_filter( array( (int) OnWebs_Cache_Config::get( 'refresh_hours' ), (int) OnWebs_Cache_Config::get( 'ttl_hours' ) ) );
		return $ages ? min( $ages ) * HOUR_IN_SECONDS : 0;
	}

	/**
	 * Remember that a real visitor is using the site right now.
	 *
	 * A cheap file touch (at most every few seconds) on front-end page requests only.
	 * On CPU-limited hosting the preloader shares the CPU with shoppers, so it waits until
	 * they are idle. Admin, AJAX (heartbeat, cart fragments), cron, CLI, REST and our own
	 * preload/rebuild requests do not count.
	 */
	public static function mark_activity() {
		if ( ( defined( 'DOING_CRON' ) && DOING_CRON ) || ( defined( 'WP_CLI' ) && WP_CLI ) || is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification
		if ( isset( $_GET['wc-ajax'] ) || OnWebs_Cache_Rebuild::is_rebuild_request() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
		if ( 0 === strpos( $agent, 'OnWebsCache-Preload' ) ) {
			return;
		}
		$file = self::activity_file();
		$last = @filemtime( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $last || time() - $last >= 3 ) {
			@touch( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
	}

	/**
	 * Path of the activity marker.
	 *
	 * @return string
	 */
	public static function activity_file() {
		return ONWEBS_CACHE_DIR . '/.activity';
	}

	/**
	 * Whether a real visitor made a dynamic request in the last few seconds.
	 *
	 * @return bool
	 */
	public static function visitors_active() {
		clearstatcache( true, self::activity_file() );
		$last = @filemtime( self::activity_file() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return $last && ( time() - $last ) < (int) apply_filters( 'onwebs_cache_preload_idle_seconds', 20 );
	}

	/**
	 * Number of CPUs (1 when unknown).
	 *
	 * @return int
	 */
	public static function cpus() {
		static $cpus = null;
		if ( null === $cpus ) {
			$cpus = 1;
			$info = @file_get_contents( '/proc/cpuinfo' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			if ( $info ) {
				$cpus = max( 1, preg_match_all( '/^processor\s*:/m', $info ) );
			}
		}
		return $cpus;
	}

	/**
	 * 1-minute load average (null when unknown).
	 *
	 * @return float|null
	 */
	private static function load() {
		if ( ! function_exists( 'sys_getloadavg' ) ) {
			return null;
		}
		$load = sys_getloadavg();
		return is_array( $load ) && isset( $load[0] ) ? (float) $load[0] : null;
	}

	/**
	 * Whether the server is too busy for background warming.
	 * Filter: onwebs_cache_preload_max_load (default 75% of the CPUs).
	 *
	 * @return bool
	 */
	public static function server_busy() {
		$load = self::load();
		return null !== $load && $load > (float) apply_filters( 'onwebs_cache_preload_max_load', self::cpus() * 0.75 );
	}

	/**
	 * Whether the server is overloaded: even purged pages wait.
	 * Filter: onwebs_cache_preload_hard_load (default 150% of the CPUs).
	 *
	 * @return bool
	 */
	public static function server_overloaded() {
		$load = self::load();
		return null !== $load && $load > (float) apply_filters( 'onwebs_cache_preload_hard_load', self::cpus() * 1.5 );
	}

	/**
	 * Whether an entry is already done (no CPU spent on it).
	 *
	 * @param array $item Queue item.
	 * @return bool
	 */
	public static function is_done( array $item ) {
		$mtime = OnWebs_Cache_Storage::mtime( $item['url'] );
		if ( ! $mtime ) {
			return false;
		}
		switch ( (int) $item['p'] ) {
			case OnWebs_Cache_Queue::P_MISSING:
				return true;
			case OnWebs_Cache_Queue::P_REFRESH:
				return $mtime > (int) $item['ts'];
			default:
				// Pages built before the purge are never stored, so any copy this new is fresh.
				return $mtime >= (int) floor( (float) $item['ts'] );
		}
	}

	/**
	 * WP-Cron entry point.
	 */
	public static function cron_run() {
		self::run( 25, 0, 'cron' );
	}

	/**
	 * Take the runner lock.
	 *
	 * @return string|false Lock kind ('db' / 'transient'), false when another runner holds it.
	 */
	private static function lock() {
		$got = OnWebs_Cache_Queue::db_lock( 'onwebs_cache_preload', 0 );
		if ( true === $got ) {
			return 'db';
		}
		if ( false === $got ) {
			return false;
		}
		if ( get_transient( self::LOCK ) ) {
			return false;
		}
		set_transient( self::LOCK, 1, 120 );
		return 'transient';
	}

	/**
	 * Release the runner lock.
	 *
	 * @param string $kind Lock kind.
	 */
	private static function unlock( $kind ) {
		if ( 'db' === $kind ) {
			OnWebs_Cache_Queue::db_unlock( 'onwebs_cache_preload' );
		} elseif ( 'transient' === $kind ) {
			delete_transient( self::LOCK );
		}
	}

	/**
	 * Item claimed but not finished yet (put back by the shutdown handler after a fatal error,
	 * e.g. max_execution_time, so a purged URL is never lost).
	 *
	 * @var array|null
	 */
	private static $inflight = null;

	/**
	 * Whether the shutdown handler is registered.
	 *
	 * @var bool
	 */
	private static $guarded = false;

	/**
	 * Shutdown handler: return an unfinished item to the queue.
	 */
	public static function put_back_inflight() {
		if ( self::$inflight ) {
			$item           = self::$inflight;
			self::$inflight = null;
			OnWebs_Cache_Queue::put_back( array( $item ) );
		}
	}

	/**
	 * Visit queued URLs.
	 *
	 * One entry is claimed at a time (a newly purged URL is always next, and a killed run loses at
	 * most that entry). Pacing per priority:
	 * - P0 purged pages: only stopped by an overloaded server. The first "rebuild_now_max" of a run
	 *   are built back to back; after that (bulk price syncs, imports) they are paced like the rest
	 *   and stop when the server is busy or a build is slow.
	 * - P1 purged pagination / stale purge-all: not held back by visitors (their stale copies expire),
	 *   but paced and limited on a busy server.
	 * - P2 missing, P3 refresh: wait while visitors are active, except one page per run so they
	 *   never starve on a shop that is always busy.
	 *
	 * @param int    $budget          Seconds to spend.
	 * @param int    $max             Pages to build (0 = per-run setting in cron, unlimited in CLI).
	 * @param string $context         'cron' or 'cli'.
	 * @param bool   $ignore_visitors Do not yield to visitors (CLI option).
	 * @return int Pages warmed.
	 */
	public static function run( $budget = 25, $max = 0, $context = 'cron', $ignore_visitors = false ) {
		$budget      = (int) $budget > 0 ? (int) $budget : 25;
		$max         = (int) $max;
		self::$last  = array(
			'warmed'     => 0,
			'skipped'    => 0,
			'failed'     => 0,
			'gone'       => 0,
			'not_stored' => 0,
			'stopped'    => '',
		);
		if ( ! OnWebs_Cache_Config::get( 'preload' ) || ! OnWebs_Cache_Config::get( 'enabled' ) ) {
			OnWebs_Cache_Stale::cleanup( false );
			return 0;
		}
		if ( 'cron' === $context ) {
			$seen = (int) get_option( self::CLI_SEEN, 0 );
			if ( $seen && time() - $seen < 180 ) {
				// A system timer drives the preloader: only housekeeping here.
				OnWebs_Cache_Stale::cleanup( false );
				self::$last['stopped'] = 'cli timer active';
				return 0;
			}
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( $budget + 90 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- one build may take 30 s.
		}
		$lock = self::lock();
		if ( ! $lock ) {
			self::$last['stopped'] = 'another runner';
			return 0;
		}
		if ( ! self::$guarded ) {
			self::$guarded = true;
			register_shutdown_function( array( __CLASS__, 'put_back_inflight' ) );
		}
		if ( $max <= 0 ) {
			$max = 'cli' === $context ? PHP_INT_MAX : (int) OnWebs_Cache_Config::get( 'preload_per_run' );
		}
		$busy      = self::server_busy();
		$busy_max  = $busy ? 1 : $max; // Busy server: keep the cache filling, but gently.
		$start     = microtime( true );
		$busy_s    = (float) apply_filters( 'onwebs_cache_preload_busy_seconds', 8 );
		$pause     = max( 0, (int) apply_filters( 'onwebs_cache_preload_pause_ms', 800 ) );
		/**
		 * Purged pages built back to back per run before they are paced like the rest.
		 *
		 * @param int $n Pages.
		 */
		$burst     = max( 1, (int) apply_filters( 'onwebs_cache_preload_urgent_burst', max( 1, (int) OnWebs_Cache_Config::get( 'rebuild_now_max' ) ) ) );
		$urgent_n  = 0;
		$low_run   = 0;
		$idle_runs = 0;
		try {
			while ( self::$last['warmed'] < $max && ( microtime( true ) - $start ) < $budget ) {
				$claimed = OnWebs_Cache_Queue::claim( 1 );
				if ( ! $claimed ) {
					self::$last['stopped'] = 'queue empty';
					break;
				}
				$item           = $claimed[0];
				self::$inflight = $item;
				if ( self::is_done( $item ) ) {
					self::$inflight = null;
					++self::$last['skipped'];
					continue;
				}
				$p      = (int) $item['p'];
				$urgent = OnWebs_Cache_Queue::P_URGENT === $p;
				$paced  = ! $urgent || $urgent_n >= $burst;
				$stop   = '';
				if ( self::server_overloaded() ) {
					$stop = 'server overloaded';
				} elseif ( $paced && $low_run >= $busy_max ) {
					$stop = 'server busy';
				} elseif ( $p >= OnWebs_Cache_Queue::P_MISSING && ! $ignore_visitors && self::visitors_active() ) {
					if ( $idle_runs >= 1 || $busy ) {
						$stop = 'visitors active'; // Shoppers first: continue once the site is idle.
					} else {
						++$idle_runs; // One background page per run even on a busy shop.
					}
				}
				if ( '' !== $stop ) {
					self::$inflight = null;
					OnWebs_Cache_Queue::put_back( array( $item ) );
					self::$last['stopped'] = $stop;
					break;
				}
				$lock_name = 'owc_rb_' . md5( $item['url'] );
				$got       = OnWebs_Cache_Queue::db_lock( $lock_name, 0 );
				if ( false === $got ) {
					self::$inflight = null;
					continue; // Being rebuilt right now by a purge request.
				}
				$res = OnWebs_Cache_Rebuild::warm( $item['url'], 30 );
				if ( true === $got ) {
					OnWebs_Cache_Queue::db_unlock( $lock_name );
				}
				self::$inflight = null;
				if ( ! empty( $res['gone'] ) ) {
					++self::$last['gone']; // Page removed or redirected: its cached copies were deleted.
				} elseif ( $res['ok'] && ! empty( $res['stored'] ) ) {
					++self::$last['warmed'];
				} elseif ( $res['ok'] ) {
					// Built (HTTP 200) but nothing was stored: excluded page, or the cache folder is not
					// writable. Not retried (it would only burn CPU); a newer purge re-queues it itself.
					++self::$last['not_stored'];
				} else {
					++self::$last['failed'];
					OnWebs_Cache_Queue::requeue_failed( $item['url'], $p );
				}
				if ( $urgent ) {
					++$urgent_n;
				}
				if ( $paced ) {
					++$low_run;
					// On CPU-limited hosting a slow page means the account is busy: stop and retry later.
					if ( $res['seconds'] > $busy_s && ! $ignore_visitors ) {
						self::$last['stopped'] = 'slow build';
						break;
					}
					if ( $pause ) {
						usleep( $pause * 1000 );
					}
				}
			}
		} finally {
			if ( self::$inflight ) {
				OnWebs_Cache_Queue::put_back( array( self::$inflight ) );
				self::$inflight = null;
			}
			self::unlock( $lock );
		}
		OnWebs_Cache_Stale::cleanup( true );
		$pending = OnWebs_Cache_Queue::pending();
		update_option(
			self::LAST,
			array(
				'time'       => time(),
				'context'    => $context,
				'warmed'     => self::$last['warmed'],
				'skipped'    => self::$last['skipped'],
				'failed'     => self::$last['failed'],
				'gone'       => self::$last['gone'],
				'not_stored' => self::$last['not_stored'],
				'stopped'    => self::$last['stopped'],
				'left'       => array_sum( $pending ),
				'buckets'    => $pending,
			),
			false
		);
		self::$last['buckets'] = $pending;
		return self::$last['warmed'];
	}

	/**
	 * Hourly: refresh old pages in place (no miss), clean stale and temp files.
	 */
	public static function expire() {
		$ttl     = (int) OnWebs_Cache_Config::get( 'ttl_hours' ) * HOUR_IN_SECONDS;
		$refresh = self::refresh_age();
		$preload = (bool) OnWebs_Cache_Config::get( 'preload' );
		if ( $ttl || $refresh ) {
			$rows = array();
			$now  = time();
			foreach ( OnWebs_Cache_Storage::pages() as $page ) {
				$age = $now - $page['mtime'];
				if ( ! $preload ) {
					if ( $ttl && $age > $ttl ) {
						OnWebs_Cache_Storage::delete_page( $page['dir'] );
					}
					continue;
				}
				if ( $refresh && $age > $refresh ) {
					$rows[ $page['url'] ] = (float) $page['mtime'];
				}
			}
			if ( $rows ) {
				OnWebs_Cache_Queue::add( $rows, OnWebs_Cache_Queue::P_REFRESH );
			}
		}
		OnWebs_Cache_Stale::cleanup( true );
		OnWebs_Cache_Storage::sweep_tmp();
	}

	/**
	 * Daily: rediscover every URL (including sitemaps).
	 */
	public static function daily() {
		self::queue_all( true );
		OnWebs_Cache_Stale::cleanup( true );
	}
}
