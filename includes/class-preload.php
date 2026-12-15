<?php
/**
 * Preloading: visit pages in the background so real visitors always get a cached copy.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * Background crawler driven by WP-Cron.
 */
final class OnWebs_Cache_Preload {

	const QUEUE      = 'onwebs_cache_preload_queue';
	const LOCK       = 'onwebs_cache_preload_lock';
	const RUN_HOOK   = 'onwebs_cache_preload_run';
	const EXPIRE     = 'onwebs_cache_expire';
	const DAILY      = 'onwebs_cache_preload_daily';
	const USER_AGENT = 'OnWebsCache-Preload/1.0 (+https://github.com/sepehrfathi/onwebs-cache)';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::RUN_HOOK, array( __CLASS__, 'run' ) );
		add_action( self::EXPIRE, array( __CLASS__, 'expire' ) );
		add_action( self::DAILY, array( __CLASS__, 'queue_all' ) );
		add_action( 'init', array( __CLASS__, 'schedule_events' ) );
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
	 * Remove the cron events.
	 */
	public static function unschedule_events() {
		wp_clear_scheduled_hook( self::RUN_HOOK );
		wp_clear_scheduled_hook( self::EXPIRE );
		wp_clear_scheduled_hook( self::DAILY );
		delete_option( self::QUEUE );
		delete_transient( self::LOCK );
	}

	/**
	 * Every public URL worth caching.
	 *
	 * @return string[]
	 */
	public static function all_urls() {
		$urls   = array( home_url( '/' ) );
		$limit  = (int) apply_filters( 'onwebs_cache_preload_limit', 3000 );
		$types  = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment', 'elementor_library', 'e-floating-buttons' ) ) );
		$shop   = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'shop' ) : 0;
		$skip   = array_filter(
			array(
				function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'cart' ) : 0,
				function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'checkout' ) : 0,
				function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'myaccount' ) : 0,
			)
		);
		if ( $shop > 0 ) {
			$urls[] = get_permalink( $shop );
		}
		$page_for_posts = (int) get_option( 'page_for_posts' );
		if ( $page_for_posts ) {
			$urls[] = get_permalink( $page_for_posts );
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
			if ( is_array( $terms ) ) {
				foreach ( $terms as $t ) {
					$urls[] = get_term_link( $t );
				}
			}
		}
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
		$urls = array_filter(
			$urls,
			function ( $u ) {
				return is_string( $u ) && '' !== $u;
			}
		);
		return array_slice( array_values( array_unique( $urls ) ), 0, $limit );
	}

	/**
	 * Queue every URL.
	 */
	public static function queue_all() {
		if ( OnWebs_Cache_Config::get( 'preload' ) ) {
			self::queue( self::all_urls(), false );
		}
	}

	/**
	 * Add URLs to the queue.
	 *
	 * @param string[] $urls  URLs.
	 * @param bool     $front Put them first and run soon.
	 */
	public static function queue( array $urls, $front = false ) {
		if ( ! OnWebs_Cache_Config::get( 'preload' ) || ! $urls ) {
			return;
		}
		$queue = get_option( self::QUEUE, array() );
		$queue = is_array( $queue ) ? $queue : array();
		$queue = $front ? array_merge( $urls, $queue ) : array_merge( $queue, $urls );
		$queue = array_slice( array_values( array_unique( $queue ) ), 0, 5000 );
		update_option( self::QUEUE, $queue, false );
		// The every-minute event picks them up; no extra event needed.
	}

	/**
	 * Remaining queue length.
	 *
	 * @return int
	 */
	public static function pending() {
		$queue = get_option( self::QUEUE, array() );
		return is_array( $queue ) ? count( $queue ) : 0;
	}

	/**
	 * Visit the next batch of URLs.
	 *
	 * @param int $budget Seconds to spend.
	 * @return int Pages warmed.
	 */
	/**
	 * Remember that a real visitor is using the site right now.
	 *
	 * A cheap file touch (at most every few seconds). On CPU-limited hosting the
	 * preloader shares one CPU quota with shoppers, so it waits until they are idle.
	 */
	public static function mark_activity() {
		if ( ( defined( 'DOING_CRON' ) && DOING_CRON ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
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

	public static function run( $budget = 25 ) {
		if ( ! OnWebs_Cache_Config::get( 'preload' ) || ! OnWebs_Cache_Config::get( 'enabled' ) || get_transient( self::LOCK ) ) {
			return 0;
		}

		set_transient( self::LOCK, 1, 120 );
		$start  = microtime( true );
		$max    = (int) OnWebs_Cache_Config::get( 'preload_per_run' );
		if ( self::server_busy() ) {
			$max = 1; // Busy server: keep the cache filling, but gently.
		}
		$warmed = 0;
		$done   = 0;
		while ( $done < $max && ( microtime( true ) - $start ) < $budget ) {
			if ( self::visitors_active() ) {
				break; // Shoppers first: continue once the site is idle.
			}
			$queue = get_option( self::QUEUE, array() );
			if ( ! is_array( $queue ) || ! $queue ) {
				break;
			}
			$url = array_shift( $queue );
			update_option( self::QUEUE, $queue, false );
			++$done;
			if ( ! is_string( $url ) || OnWebs_Cache_Storage::has( $url ) ) {
				continue;
			}
			$t0  = microtime( true );
			$res = wp_remote_get(
				$url,
				array(
					'timeout'     => 30,
					'redirection' => 0,
					'sslverify'   => false,
					'user-agent'  => self::USER_AGENT,
					'headers'     => array( 'Accept' => 'text/html' ),
					'cookies'     => array(),
				)
			);
			if ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) ) {
				++$warmed;
			}
			// Real visitors come first. On CPU-limited hosting (CloudLinux LVE and
			// similar) a slow page means the account is busy: stop and retry next minute.
			if ( microtime( true ) - $t0 > (float) apply_filters( 'onwebs_cache_preload_busy_seconds', 4 ) ) {
				break;
			}
			usleep( 800000 );
		}
		delete_transient( self::LOCK );
		update_option(
			'onwebs_cache_preload_last',
			array(
				'time'   => time(),
				'warmed' => $warmed,
				'left'   => self::pending(),
			),
			false
		);
		return $warmed;
	}

	/**
	 * Whether the server is too busy to warm pages right now.
	 *
	 * Uses the 1-minute load average against the CPU count (shared hosting
	 * reports the whole machine). Filter: onwebs_cache_preload_max_load.
	 *
	 * @return bool
	 */
	public static function server_busy() {
		if ( ! function_exists( 'sys_getloadavg' ) ) {
			return false;
		}
		$load = sys_getloadavg();
		if ( ! is_array( $load ) || ! isset( $load[0] ) ) {
			return false;
		}
		static $cpus = null;
		if ( null === $cpus ) {
			$cpus = 1;
			$info = @file_get_contents( '/proc/cpuinfo' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			if ( $info ) {
				$cpus = max( 1, substr_count( $info, 'processor' ) );
			}
		}
		$max = (float) apply_filters( 'onwebs_cache_preload_max_load', $cpus * 0.75 );
		return (float) $load[0] > $max;
	}

	/**
	 * Hourly: delete old pages and queue them again.
	 */
	public static function expire() {
		$urls = OnWebs_Cache_Storage::expire( (int) OnWebs_Cache_Config::get( 'ttl_hours' ) * HOUR_IN_SECONDS );
		if ( $urls ) {
			self::queue( $urls, false );
		}
	}
}
