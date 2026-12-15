<?php
/**
 * WP-CLI commands.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manage the OnWebs page cache.
 */
class OnWebs_Cache_CLI {

	/**
	 * Delete (or retire to stale) cached pages.
	 *
	 * ## OPTIONS
	 *
	 * [--url=<url>]
	 * : Only this URL.
	 *
	 * [--post=<id>]
	 * : A post/product and every listing that shows it.
	 *
	 * [--all-stale]
	 * : Purge everything but keep every page as a stale copy while it is rebuilt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp onwebs-cache purge
	 *     wp onwebs-cache purge --url=https://example.com/shop/
	 *     wp onwebs-cache purge --post=42
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Options.
	 */
	public function purge( $args, $assoc_args ) {
		self::warn_foreign_user();
		if ( ! empty( $assoc_args['url'] ) ) {
			OnWebs_Cache_Purge::url( (string) $assoc_args['url'] );
			WP_CLI::success( 'Purged ' . $assoc_args['url'] );
		} elseif ( ! empty( $assoc_args['post'] ) ) {
			OnWebs_Cache_Purge::post( (int) $assoc_args['post'] );
			WP_CLI::success( 'Purged post ' . (int) $assoc_args['post'] . ' and its listings.' );
		} elseif ( ! empty( $assoc_args['all-stale'] ) ) {
			OnWebs_Cache_Storage::purge_all( true );
			OnWebs_Cache_Preload::queue_all( false, OnWebs_Cache_Queue::P_SECONDARY );
			WP_CLI::success( 'Every page is now stale and queued for rebuilding.' );
		} else {
			OnWebs_Cache_Purge::all( true );
			WP_CLI::success( 'Purged all pages.' );
		}
	}

	/**
	 * Warm the cache.
	 *
	 * Without --run: queue every page, then warm until --budget seconds.
	 * With --run: process the queue once (for a system timer), purged pages first.
	 *
	 * ## OPTIONS
	 *
	 * [--run]
	 * : Process the existing queue once and exit (use from a system cron every minute).
	 *
	 * [--max=<n>]
	 * : With --run: build at most this many pages. Default: unlimited.
	 *
	 * [--time=<seconds>]
	 * : With --run: stop after this many seconds. Default 55.
	 *
	 * [--ignore-visitors]
	 * : Do not pause while visitors are active.
	 *
	 * [--budget=<seconds>]
	 * : Without --run: stop after this many seconds. Default 300.
	 *
	 * ## EXAMPLES
	 *
	 *     # System timer (run as the web/PHP-FPM user, never root):
	 *     * * * * * cd /path/to/wp && wp onwebs-cache preload --run --time=55 --quiet
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Options.
	 */
	public function preload( $args, $assoc_args ) {
		$ignore = ! empty( $assoc_args['ignore-visitors'] );
		self::warn_foreign_user();
		if ( ! empty( $assoc_args['run'] ) ) {
			update_option( OnWebs_Cache_Preload::CLI_SEEN, time(), false );
			$time   = isset( $assoc_args['time'] ) ? max( 1, (int) $assoc_args['time'] ) : 55;
			$max    = isset( $assoc_args['max'] ) ? max( 0, (int) $assoc_args['max'] ) : 0;
			$warmed = OnWebs_Cache_Preload::run( $time, $max, 'cli', $ignore );
			$last   = OnWebs_Cache_Preload::$last;
			$b      = isset( $last['buckets'] ) ? $last['buckets'] : OnWebs_Cache_Queue::pending();
			WP_CLI::log(
				sprintf(
					'Warmed %d, skipped %d, failed %d%s. Left: urgent %d, secondary %d, missing %d, refresh %d.',
					$warmed,
					isset( $last['skipped'] ) ? $last['skipped'] : 0,
					isset( $last['failed'] ) ? $last['failed'] : 0,
					! empty( $last['stopped'] ) ? ' (stopped: ' . $last['stopped'] . ')' : '',
					isset( $b[0] ) ? $b[0] : 0,
					isset( $b[1] ) ? $b[1] : 0,
					isset( $b[2] ) ? $b[2] : 0,
					isset( $b[3] ) ? $b[3] : 0
				)
			);
			return;
		}
		$queued = OnWebs_Cache_Preload::queue_all( true );
		WP_CLI::log( sprintf( 'Queued %d URLs.', $queued ) );
		$budget = isset( $assoc_args['budget'] ) ? (int) $assoc_args['budget'] : 300;
		$start  = time();
		$total  = 0;
		while ( OnWebs_Cache_Preload::pending() && time() - $start < $budget ) {
			update_option( OnWebs_Cache_Preload::CLI_SEEN, time(), false );
			$left = max( 1, $budget - ( time() - $start ) );
			$got  = OnWebs_Cache_Preload::run( min( 60, $left ), 0, 'cli', $ignore );
			$total += $got;
			WP_CLI::log( sprintf( 'Warmed %d, %d left', $total, OnWebs_Cache_Preload::pending() ) );
			if ( 0 === $got && OnWebs_Cache_Preload::pending() ) {
				sleep( 5 ); // Visitors active, server busy or another runner: wait instead of spinning.
			}
		}
		WP_CLI::success( sprintf( 'Warmed %d pages.', $total ) );
	}

	/**
	 * Warn when WP-CLI runs as another user than the owner of the cache folder (e.g. root).
	 */
	private static function warn_foreign_user() {
		if ( OnWebs_Cache_Storage::foreign_user() ) {
			WP_CLI::warning( 'WP-CLI runs as another user than the owner of ' . ONWEBS_CACHE_DIR . '. New cache files are handed over to that owner when running as root; otherwise run as the web server user: sudo -u www-data wp ...' );
		}
	}

	/**
	 * Show cache status.
	 */
	public function status() {
		$s    = OnWebs_Cache_Storage::stats();
		$q    = OnWebs_Cache_Queue::pending();
		$last = get_option( OnWebs_Cache_Preload::LAST );
		$seen = (int) get_option( OnWebs_Cache_Preload::CLI_SEEN, 0 );
		$test = OnWebs_Cache_Nginx::last_test();
		WP_CLI::log( 'Version:        ' . ONWEBS_CACHE_VERSION );
		WP_CLI::log( 'Enabled:        ' . ( OnWebs_Cache_Config::get( 'enabled' ) ? 'yes' : 'no' ) );
		WP_CLI::log( 'Server:         ' . ( OnWebs_Cache_Htaccess::is_nginx() ? 'nginx' : 'apache/litespeed' ) );
		if ( OnWebs_Cache_Htaccess::is_nginx() ) {
			WP_CLI::log( 'nginx test:     ' . ( $test ? $test['status'] . ' (' . human_time_diff( (int) $test['time'] ) . ' ago)' : 'not run (wp onwebs-cache nginx --test)' ) );
		} else {
			WP_CLI::log( '.htaccess:      ' . ( OnWebs_Cache_Htaccess::is_current() ? 'ok' : 'missing/outdated' ) );
		}
		$problem = OnWebs_Cache_Storage::writable_problem();
		WP_CLI::log( 'Cache folder:   ' . ( '' === $problem ? 'writable' : 'PROBLEM: ' . $problem ) );
		$err = OnWebs_Cache_Storage::last_error();
		if ( $err ) {
			WP_CLI::log( 'Write error:    ' . $err['what'] . ' (' . human_time_diff( (int) $err['time'] ) . ' ago)' );
		}
		WP_CLI::log( 'Cached pages:   ' . $s['pages'] . ' (' . size_format( $s['bytes'] ) . ')' );
		WP_CLI::log( 'Stale pages:    ' . $s['stale'] );
		WP_CLI::log( sprintf( 'Queue:          urgent %d, secondary %d, missing %d, refresh %d', $q[0], $q[1], $q[2], $q[3] ) );
		WP_CLI::log( 'Last CLI run:   ' . ( $seen ? human_time_diff( $seen ) . ' ago' : 'never' ) );
		if ( is_array( $last ) && ! empty( $last['time'] ) ) {
			WP_CLI::log( sprintf( 'Last run:       %s ago (%s), warmed %d, built but not stored %d%s', human_time_diff( (int) $last['time'] ), isset( $last['context'] ) ? $last['context'] : 'cron', (int) $last['warmed'], isset( $last['not_stored'] ) ? (int) $last['not_stored'] : 0, ! empty( $last['stopped'] ) ? ' (stopped: ' . $last['stopped'] . ')' : '' ) );
		}
	}

	/**
	 * Rewrite the .htaccess rules.
	 */
	public function rules() {
		if ( OnWebs_Cache_Htaccess::write() ) {
			WP_CLI::success( '.htaccess updated.' );
		} elseif ( OnWebs_Cache_Htaccess::is_nginx() ) {
			WP_CLI::warning( 'This site runs on nginx: use `wp onwebs-cache nginx`.' );
		} else {
			WP_CLI::error( '.htaccess is not writable.' );
		}
	}

	/**
	 * Print the nginx configuration that mirrors the plugin's rules.
	 *
	 * ## OPTIONS
	 *
	 * [--part=<part>]
	 * : http, server or all.
	 * ---
	 * default: all
	 * options:
	 *   - all
	 *   - http
	 *   - server
	 * ---
	 *
	 * [--strict-args]
	 * : Serve cached pages only when the URL has no query string at all.
	 *
	 * [--test]
	 * : Request the home page and report the X-OnWebs-Cache header instead.
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Options.
	 */
	public function nginx( $args, $assoc_args ) {
		if ( ! empty( $assoc_args['test'] ) ) {
			$r = OnWebs_Cache_Nginx::test();
			if ( $r['ok'] ) {
				WP_CLI::success( 'X-OnWebs-Cache: ' . $r['status'] . ' - cached pages are served by the web server.' );
			} else {
				WP_CLI::warning( 'X-OnWebs-Cache: ' . $r['status'] . ' - cached pages are NOT served by the web server.' );
			}
			return;
		}
		$part = isset( $assoc_args['part'] ) ? (string) $assoc_args['part'] : 'all';
		WP_CLI::line( OnWebs_Cache_Nginx::snippet( $part, ! empty( $assoc_args['strict-args'] ) ) );
	}

	/**
	 * Copy WP Rocket settings (excluded URLs, cookies, parameters, mobile, lifespan). WP Rocket is not changed.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Only show what would be mapped.
	 *
	 * [--with-lifespan]
	 * : Also copy WP Rocket's cache lifespan as "ttl_hours" (every page is then rebuilt that often).
	 *
	 * [--query-strings-as-ignored]
	 * : Treat WP Rocket's cached query strings (cache_query_strings) as ignored parameters. Only
	 * when the parameter does not change the page.
	 *
	 * @subcommand import-wp-rocket
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Options.
	 */
	public function import_wp_rocket( $args, $assoc_args ) {
		$dry  = ! empty( $assoc_args['dry-run'] );
		$rows = OnWebs_Cache_Migrate::import_wp_rocket(
			$dry,
			array(
				'lifespan'      => ! empty( $assoc_args['with-lifespan'] ),
				'query_strings' => ! empty( $assoc_args['query-strings-as-ignored'] ),
			)
		);
		if ( is_wp_error( $rows ) ) {
			WP_CLI::error( $rows->get_error_message() );
		}
		$items = array();
		foreach ( $rows as $r ) {
			$items[] = array(
				'setting'         => $r[0],
				'WP Rocket value' => $r[1],
				'OnWebs value'    => $r[2],
				'action'          => $r[3],
			);
		}
		if ( $items ) {
			WP_CLI\Utils\format_items( 'table', $items, array( 'setting', 'WP Rocket value', 'OnWebs value', 'action' ) );
		} else {
			WP_CLI::log( 'Nothing to map.' );
		}
		if ( $dry ) {
			WP_CLI::log( 'Dry run: nothing was saved.' );
		} else {
			WP_CLI::success( 'Settings saved.' );
		}
		WP_CLI::warning( 'WP Rocket was NOT deactivated - deactivate it yourself, then remove its advanced-cache.php, wp-content/cache/wp-rocket and any rocket-nginx include.' );
	}

	/**
	 * Delete stale copies older than the configured maximum.
	 *
	 * @subcommand stale-cleanup
	 */
	public function stale_cleanup() {
		$n = OnWebs_Cache_Stale::cleanup( true );
		WP_CLI::success( sprintf( 'Removed %d stale copies.', $n ) );
	}
}
