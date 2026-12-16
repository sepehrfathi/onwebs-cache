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
	 * The bypass cookie list shipped with 1.0.0 (used by the upgrade routine).
	 */
	const LEGACY_BYPASS_COOKIES = "wordpress_logged_in\nwp-postpass\ncomment_author\nwoocommerce_items_in_cart\nwoocommerce_cart_hash\nwp_woocommerce_session\notino_session\ndigits";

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
			'enabled'               => 1,
			// Hours before a cached page is re-rendered in place (0 = never; purges keep pages fresh).
			'ttl_hours'             => 0,
			// Re-render pages older than this when the preloader is idle (keeps guest nonces valid). 0 = off.
			'refresh_hours'         => 20,
			'cache_home'            => 1,
			'cache_archives'        => 1,
			'cache_singular'        => 1,
			// Visitors with a WooCommerce cart get cached pages too (the mini-cart is filled by cart fragments).
			'cache_cart_visitors'   => 1,
			// Query-string parameters that never change the page (ads/analytics). Requests carrying only these are served from cache.
			'ignored_params'        => "utm_source\nutm_medium\nutm_campaign\nutm_term\nutm_content\nutm_id\nfbclid\ngclid\ngad_source\ngbraid\nwbraid\nmsclkid\nyclid\n_ga\n_gl\nsrsltid\nref",
			// Requests with one of these cookies always reach WordPress. Logged-in, password and comment-author cookies are always added.
			'bypass_cookies'        => "wordpress_logged_in\nwp-postpass\ncomment_author\notino_session\ndigits",
			// URL paths (prefixes, decoded) that are never cached.
			'exclude_paths'         => '',
			// Regular expressions (one per line) matched against the decoded path.
			'exclude_regex'         => '',
			// Stale-while-rebuild.
			'stale_serve'           => 1,
			'stale_max_minutes'     => 10,
			'stale_on_purge_all'    => 0,
			'rebuild_now'           => 1,
			'rebuild_now_max'       => 4,
			'purge_listings_on_qty' => 0,
			// Server.
			'gzip_files'            => 1,
			'mobile_separate'       => 0,
			'loopback_ip'           => '',
			// Preload.
			'preload'               => 1,
			'preload_per_run'       => 6,
			'preload_on_purge'      => 1,
			'sitemap_preload'       => 1,
			'preload_term_pages'    => 5,
			// Front-end (risky ones are off by default).
			'defer_js'              => 0,
			'defer_exclude'         => "jquery\njquery-core\njquery-migrate",
			'lazy_images'           => 0,
			'lazy_skip'             => 3,
			'cart_fragments'        => 0,
			'disable_emojis'        => 1,
			'heartbeat'             => 1,
			'remove_migrate'        => 0,
			'minify_html'           => 0,
			'browser_cache'         => 1,
		);
	}

	/**
	 * Settings that change the stored HTML: saving a new value purges every page.
	 *
	 * @return string[]
	 */
	public static function html_keys() {
		return array( 'enabled', 'cache_home', 'cache_archives', 'cache_singular', 'cache_cart_visitors', 'mobile_separate', 'defer_js', 'defer_exclude', 'lazy_images', 'lazy_skip', 'minify_html', 'remove_migrate', 'disable_emojis', 'cart_fragments' );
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
		$lines = array_map( 'trim', (array) preg_split( '/[\r\n,]+/', $value ) );
		return array_values( array_filter( $lines, 'strlen' ) );
	}

	/**
	 * Valid regular-expression lines (newline separated: a comma is a valid regex character).
	 * Lines with whitespace or double quotes are dropped (they would break the server rules).
	 *
	 * @param string $value Raw value.
	 * @return string[]
	 */
	public static function regex_lines( $value ) {
		$out = array();
		foreach ( (array) preg_split( '/\R/', (string) $value ) as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line || preg_match( '/[\s"]/', $line ) ) {
				continue;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === @preg_match( '#' . preg_replace( '/(?<!\\\\)#/', '\\#', $line ) . '#i', '' ) ) {
				continue;
			}
			$out[] = $line;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Percent-decode every line that contains %XX sequences.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function decode_lines( $value ) {
		$out = array();
		foreach ( (array) preg_split( '/\R/', (string) $value ) as $line ) {
			$line  = (string) $line;
			$out[] = preg_match( '/%[0-9A-Fa-f]{2}/', $line ) ? rawurldecode( $line ) : $line;
		}
		return implode( "\n", $out );
	}

	/**
	 * Save settings (sanitized against the defaults).
	 *
	 * @param array $input Raw (slashed) input.
	 * @return array Saved settings.
	 */
	public static function save( array $input ) {
		$clean = array();
		foreach ( self::defaults() as $key => $default ) {
			if ( is_int( $default ) ) {
				$clean[ $key ] = isset( $input[ $key ] ) ? max( 0, (int) $input[ $key ] ) : 0;
			} elseif ( 'exclude_regex' === $key ) {
				$raw           = isset( $input[ $key ] ) ? (string) wp_unslash( $input[ $key ] ) : '';
				$clean[ $key ] = implode( "\n", self::regex_lines( self::decode_lines( $raw ) ) );
			} elseif ( 'exclude_paths' === $key ) {
				// Paths are matched decoded: a path pasted from the browser (%D8%...) is decoded.
				$raw           = isset( $input[ $key ] ) ? (string) wp_unslash( $input[ $key ] ) : '';
				$clean[ $key ] = sanitize_textarea_field( self::decode_lines( $raw ) );
			} else {
				$clean[ $key ] = isset( $input[ $key ] ) ? sanitize_textarea_field( wp_unslash( $input[ $key ] ) ) : '';
			}
		}
		$clean['ttl_hours']          = min( 720, $clean['ttl_hours'] );
		$clean['refresh_hours']      = min( 720, $clean['refresh_hours'] );
		$clean['preload_per_run']    = max( 1, min( 100, $clean['preload_per_run'] ) );
		$clean['stale_max_minutes']  = max( 1, min( 120, $clean['stale_max_minutes'] ) );
		$clean['rebuild_now_max']    = max( 1, min( 10, $clean['rebuild_now_max'] ) );
		$clean['preload_term_pages'] = min( 50, $clean['preload_term_pages'] );
		$clean['lazy_skip']          = min( 50, $clean['lazy_skip'] );
		$ip                          = trim( (string) $clean['loopback_ip'] );
		$clean['loopback_ip']        = ( '' !== $ip && filter_var( $ip, FILTER_VALIDATE_IP ) ) ? $ip : '';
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
