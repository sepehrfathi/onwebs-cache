<?php
/**
 * Upgrade routine and WP Rocket settings import.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * Migrations.
 */
final class OnWebs_Cache_Migrate {

	const VERSION_OPTION = 'onwebs_cache_version';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ), 1 );
	}

	/**
	 * Run once after the plugin files change (update by upload, git pull, auto-update).
	 */
	public static function maybe_upgrade() {
		$stored = (string) get_option( self::VERSION_OPTION, '' );
		if ( ONWEBS_CACHE_VERSION === $stored ) {
			return;
		}
		update_option( self::VERSION_OPTION, ONWEBS_CACHE_VERSION, true ); // First: never run twice in parallel requests.

		$saved = get_option( OnWebs_Cache_Config::OPTION, null );
		if ( is_array( $saved ) ) {
			$changed = false;
			// (a) The 1.0.0 default bypassed every visitor with a cart; the new default lets them be served.
			if ( isset( $saved['bypass_cookies'] ) && self::norm( $saved['bypass_cookies'] ) === self::norm( OnWebs_Cache_Config::LEGACY_BYPASS_COOKIES ) ) {
				$defaults                = OnWebs_Cache_Config::defaults();
				$saved['bypass_cookies'] = $defaults['bypass_cookies'];
				$changed                 = true;
			}
			if ( $changed ) {
				update_option( OnWebs_Cache_Config::OPTION, $saved, true );
				OnWebs_Cache_Config::reset();
			}
		}
		// (b) Old flat queue.
		OnWebs_Cache_Queue::legacy_import();
		// (c) Secret for rebuild requests.
		OnWebs_Cache_Rebuild::secret();
		// (d) Rules and folders.
		OnWebs_Cache_Storage::ensure_dir();
		OnWebs_Cache_Htaccess::write();
		OnWebs_Cache_Preload::schedule_events();
	}

	/**
	 * Normalise a list setting for comparison.
	 *
	 * @param string $v Value.
	 * @return string
	 */
	private static function norm( $v ) {
		$l = array_filter( array_map( 'trim', (array) preg_split( '/[\r\n,]+/', (string) $v ) ), 'strlen' );
		return implode( "\n", $l );
	}

	/**
	 * Map WP Rocket settings onto OnWebs Cache settings (pure: no side effects).
	 *
	 * @param array $wpr     wp_rocket_settings.
	 * @param array $current Current OnWebs Cache settings.
	 * @return array{settings:array,rows:array} rows: array( setting, wp rocket value, onwebs value, action ).
	 */
	public static function map_wp_rocket( array $wpr, array $current ) {
		$new  = $current;
		$rows = array();
		$list = function ( $key ) use ( $wpr ) {
			if ( empty( $wpr[ $key ] ) ) {
				return array();
			}
			$v = is_array( $wpr[ $key ] ) ? $wpr[ $key ] : preg_split( '/[\r\n]+/', (string) $wpr[ $key ] );
			return array_values( array_filter( array_map( 'trim', array_map( 'strval', (array) $v ) ), 'strlen' ) );
		};
		$union = function ( $existing, array $add ) {
			$have = array_filter( array_map( 'trim', (array) preg_split( '/[\r\n]+/', (string) $existing ) ), 'strlen' );
			$out  = array_values( array_unique( array_merge( $have, $add ) ) );
			return implode( "\n", $out );
		};

		// Excluded URIs.
		$paths = array();
		$regex = array();
		foreach ( $list( 'cache_reject_uri' ) as $p ) {
			$clean = preg_replace( '/(\(\.\*\)|\.\*)$/', '', $p );
			if ( '' === $clean ) {
				continue;
			}
			if ( ! preg_match( '/[\\\\\[\](){}*+?|^$]/', $clean ) && false === strpos( $clean, '.*' ) ) {
				$paths[] = '/' . ltrim( $clean, '/' );
				$rows[]  = array( 'cache_reject_uri', $p, '/' . ltrim( $clean, '/' ), 'exclude_paths' );
			} elseif ( OnWebs_Cache_Config::regex_lines( $clean ) ) {
				$regex[] = $clean;
				$rows[]  = array( 'cache_reject_uri', $p, $clean, 'exclude_regex' );
			} else {
				$rows[] = array( 'cache_reject_uri', $p, '', 'skipped: invalid regex' );
			}
		}
		if ( $paths ) {
			$new['exclude_paths'] = $union( isset( $current['exclude_paths'] ) ? $current['exclude_paths'] : '', $paths );
		}
		if ( $regex ) {
			$new['exclude_regex'] = $union( isset( $current['exclude_regex'] ) ? $current['exclude_regex'] : '', $regex );
		}

		// Cookies.
		$cookies = array();
		$cart    = ! empty( $current['cache_cart_visitors'] );
		foreach ( $list( 'cache_reject_cookies' ) as $c ) {
			if ( $cart && in_array( $c, OnWebs_Cache_Rules::WC_CART_COOKIES, true ) ) {
				$rows[] = array( 'cache_reject_cookies', $c, '', 'skipped: cart cookies are cached by design' );
				continue;
			}
			$cookies[] = $c;
			$rows[]    = array( 'cache_reject_cookies', $c, $c, 'bypass_cookies' );
		}
		if ( $cookies ) {
			$new['bypass_cookies'] = $union( isset( $current['bypass_cookies'] ) ? $current['bypass_cookies'] : '', $cookies );
		}

		// Ignored parameters.
		$params = array();
		foreach ( $list( 'cache_ignored_parameters' ) as $p ) {
			$params[] = $p;
			$rows[]   = array( 'cache_ignored_parameters', $p, $p, 'ignored_params' );
		}
		if ( $params ) {
			$new['ignored_params'] = $union( isset( $current['ignored_params'] ) ? $current['ignored_params'] : '', $params );
		}

		foreach ( $list( 'cache_query_strings' ) as $q ) {
			$rows[] = array( 'cache_query_strings', $q, '', 'WARN: WP Rocket cached these query strings separately; OnWebs Cache does not, so such requests stay uncached' );
		}

		// Mobile.
		if ( isset( $wpr['cache_mobile'] ) && ! (int) $wpr['cache_mobile'] ) {
			$rows[] = array( 'cache_mobile', '0', '', 'WARN: WP Rocket did not cache mobile visitors; OnWebs Cache does' );
		}
		if ( isset( $wpr['do_caching_mobile_files'] ) ) {
			$new['mobile_separate'] = (int) (bool) $wpr['do_caching_mobile_files'];
			$rows[]                 = array( 'do_caching_mobile_files', (string) (int) $wpr['do_caching_mobile_files'], (string) $new['mobile_separate'], 'mobile_separate' );
		}
		if ( ! empty( $wpr['cache_logged_user'] ) ) {
			$rows[] = array( 'cache_logged_user', '1', '', 'WARN: caching for logged-in users is not supported' );
		}

		// Lifespan.
		if ( isset( $wpr['purge_cron_interval'] ) ) {
			$interval = (int) $wpr['purge_cron_interval'];
			$unit     = isset( $wpr['purge_cron_unit'] ) ? (string) $wpr['purge_cron_unit'] : 'HOUR_IN_SECONDS';
			$factor   = array(
				'MINUTE_IN_SECONDS' => 60,
				'HOUR_IN_SECONDS'   => 3600,
				'DAY_IN_SECONDS'    => 86400,
			);
			$seconds          = $interval * ( isset( $factor[ $unit ] ) ? $factor[ $unit ] : 3600 );
			$hours            = $seconds > 0 ? (int) max( 1, min( 720, ceil( $seconds / 3600 ) ) ) : 0;
			$new['ttl_hours'] = $hours;
			$rows[]           = array( 'purge_cron_interval', $interval . ' ' . $unit, (string) $hours, 'ttl_hours (refresh in place)' );
		}

		foreach ( array( 'minify_css', 'minify_js', 'delay_js', 'remove_unused_css', 'minify_concatenate_css', 'minify_concatenate_js', 'defer_all_js' ) as $k ) {
			if ( ! empty( $wpr[ $k ] ) ) {
				$rows[] = array( $k, '1', '', 'NOTE: not done by OnWebs Cache - use Perfmatters (or Autoptimize / Asset CleanUp), only one minifier' );
			}
		}
		if ( ! empty( $wpr['lazyload'] ) ) {
			$rows[] = array( 'lazyload', '1', '', 'NOTE: enable "Lazy-load images" in OnWebs Cache or keep your optimisation plugin\'s lazy-load' );
		}
		return array(
			'settings' => $new,
			'rows'     => $rows,
		);
	}

	/**
	 * Import WP Rocket settings. WP Rocket itself is never touched.
	 *
	 * @param bool $dry Only report.
	 * @return array|WP_Error Rows.
	 */
	public static function import_wp_rocket( $dry = false ) {
		$wpr = get_option( 'wp_rocket_settings' );
		if ( ! is_array( $wpr ) ) {
			return new WP_Error( 'onwebs_cache_no_wp_rocket', __( 'No WP Rocket settings found (option wp_rocket_settings).', 'onwebs-cache' ) );
		}
		$map = self::map_wp_rocket( $wpr, OnWebs_Cache_Config::all() );
		if ( ! $dry ) {
			OnWebs_Cache_Config::save( wp_slash( $map['settings'] ) );
			OnWebs_Cache_Htaccess::write();
		}
		return $map['rows'];
	}
}
