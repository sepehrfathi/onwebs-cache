<?php
/**
 * Settings with defaults.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the plugin options.
 */
final class OnWebs_Cache_Config {

	const OPTION = 'onwebs_cache_settings';

	/**
	 * Cached merged settings.
	 *
	 * @var array|null
	 */
	private static $settings = null;

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'enabled'           => 1,
			// Pages older than this are deleted and re-warmed. Kept below the WordPress nonce lifetime (12-24h).
			'ttl_hours'         => 10,
			'cache_home'        => 1,
			'cache_archives'    => 1,
			'cache_singular'    => 1,
			// Query-string parameters that never change the page (ads/analytics). Requests carrying only these are served from cache.
			'ignored_params'    => "utm_source\nutm_medium\nutm_campaign\nutm_term\nutm_content\nutm_id\nfbclid\ngclid\ngad_source\ngbraid\nwbraid\nmsclkid\nyclid\n_ga\n_gl\nsrsltid\nref",
			// Requests with one of these cookies always reach WordPress (logged in, cart, personalised).
			'bypass_cookies'    => "wordpress_logged_in\nwp-postpass\ncomment_author\nwoocommerce_items_in_cart\nwoocommerce_cart_hash\nwp_woocommerce_session\notino_session\ndigits",
			// URL paths (prefixes, decoded) that are never cached.
			'exclude_paths'     => '',
			'preload'           => 1,
			'preload_per_run'   => 15,
			'preload_on_purge'  => 1,
			// Front-end.
			'defer_js'          => 1,
			'defer_exclude'     => "jquery\njquery-core\njquery-migrate",
			'lazy_images'       => 1,
			'lazy_skip'         => 3,
			'cart_fragments'    => 1,
			'disable_emojis'    => 1,
			'heartbeat'         => 1,
			'remove_migrate'    => 0,
			'minify_html'       => 0,
			'browser_cache'     => 1,
		);
	}

	/**
	 * All settings, merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$settings ) {
			$saved          = get_option( self::OPTION, array() );
			self::$settings = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		}
		return self::$settings;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * One textarea setting as a clean list.
	 *
	 * @param string $key Key.
	 * @return string[]
	 */
	public static function lines( $key ) {
		$value = (string) self::get( $key );
		$lines = array_map( 'trim', preg_split( '/[\r\n,]+/', $value ) );
		return array_values( array_filter( $lines, 'strlen' ) );
	}

	/**
	 * Save settings (sanitized against the defaults).
	 *
	 * @param array $input Raw input.
	 * @return array Saved settings.
	 */
	public static function save( array $input ) {
		$clean = array();
		foreach ( self::defaults() as $key => $default ) {
			if ( is_int( $default ) ) {
				$clean[ $key ] = isset( $input[ $key ] ) ? max( 0, (int) $input[ $key ] ) : 0;
			} else {
				$clean[ $key ] = isset( $input[ $key ] ) ? sanitize_textarea_field( wp_unslash( $input[ $key ] ) ) : '';
			}
		}
		$clean['ttl_hours']       = max( 1, min( 720, $clean['ttl_hours'] ) );
		$clean['preload_per_run'] = max( 1, min( 100, $clean['preload_per_run'] ) );
		update_option( self::OPTION, $clean, true );
		self::$settings = null;
		return $clean;
	}

	/**
	 * Forget the in-memory copy (after external updates).
	 */
	public static function reset() {
		self::$settings = null;
	}
}
