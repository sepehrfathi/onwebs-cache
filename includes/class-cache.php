<?php
/**
 * Decides which responses are stored and captures them.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * Page capture.
 */
final class OnWebs_Cache_Cache {

	/**
	 * Why the current request is not stored ('' = it will be).
	 *
	 * @var string
	 */
	private static $skip = '';

	/**
	 * Target folder of the current request.
	 *
	 * @var string|false
	 */
	private static $dir = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'start' ), PHP_INT_MAX );
	}

	/**
	 * Cookie regex built from the settings.
	 *
	 * @return string
	 */
	public static function cookie_regex() {
		$names = array_map(
			function ( $c ) {
				return preg_quote( $c, '/' );
			},
			OnWebs_Cache_Config::lines( 'bypass_cookies' )
		);
		return $names ? '/(' . implode( '|', $names ) . ')/i' : '';
	}

	/**
	 * Whether the query string only carries ignored parameters.
	 *
	 * @return bool
	 */
	private static function query_is_ignorable() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification
		$qs = isset( $_SERVER['QUERY_STRING'] ) ? (string) $_SERVER['QUERY_STRING'] : '';
		if ( '' === $qs ) {
			return true;
		}
		$ignored = array_map( 'strtolower', OnWebs_Cache_Config::lines( 'ignored_params' ) );
		foreach ( explode( '&', $qs ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$name = strtolower( rawurldecode( strtok( $pair, '=' ) ) );
			if ( ! in_array( $name, $ignored, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Reason the current request must not be stored, '' when it can be.
	 *
	 * @return string
	 */
	public static function skip_reason() {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput
		if ( ! OnWebs_Cache_Config::get( 'enabled' ) ) {
			return 'disabled';
		}
		if ( 'GET' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) {
			return 'method';
		}
		if ( ! self::query_is_ignorable() ) {
			return 'query string';
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/';
		$cookies = isset( $_SERVER['HTTP_COOKIE'] ) ? (string) $_SERVER['HTTP_COOKIE'] : '';
		// phpcs:enable
		$regex = self::cookie_regex();
		if ( $cookies && $regex && preg_match( $regex, $cookies ) ) {
			return 'cookie';
		}
		$path = strtok( $uri, '?' );
		if ( '/' !== substr( $path, -1 ) ) {
			return 'no trailing slash';
		}
		$decoded = rawurldecode( $path );
		foreach ( OnWebs_Cache_Config::lines( 'exclude_paths' ) as $prefix ) {
			if ( 0 === strpos( $decoded, '/' . ltrim( $prefix, '/' ) ) ) {
				return 'excluded path';
			}
		}
		if ( is_user_logged_in() ) {
			return 'logged in';
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return 'not a page';
		}
		if ( is_feed() || is_search() || is_404() || is_preview() || is_trackback() || is_robots() || is_embed() || is_customize_preview() || post_password_required() ) {
			return 'page type';
		}
		if ( function_exists( 'is_woocommerce' ) && ( is_cart() || is_checkout() || is_account_page() ) ) {
			return 'woocommerce dynamic page';
		}
		if ( function_exists( 'wc_notice_count' ) && function_exists( 'WC' ) && WC()->session && wc_notice_count() > 0 ) {
			return 'woocommerce notices';
		}
		if ( is_front_page() || is_home() ) {
			if ( ! OnWebs_Cache_Config::get( 'cache_home' ) ) {
				return 'home disabled';
			}
		} elseif ( is_singular() ) {
			if ( ! OnWebs_Cache_Config::get( 'cache_singular' ) ) {
				return 'singular disabled';
			}
			if ( '1' === (string) get_post_meta( get_queried_object_id(), '_yoast_wpseo_meta-robots-noindex', true ) ) {
				return 'noindex page';
			}
		} elseif ( is_archive() ) {
			if ( ! OnWebs_Cache_Config::get( 'cache_archives' ) ) {
				return 'archive disabled';
			}
		} else {
			return 'unknown page type';
		}
		/**
		 * Last chance to keep a page out of the cache.
		 *
		 * @param string $reason '' to allow; any other string skips.
		 */
		return (string) apply_filters( 'onwebs_cache_skip_reason', '' );
	}

	/**
	 * Start buffering the page.
	 */
	public static function start() {
		if ( is_admin() || wp_doing_ajax() || is_feed() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		self::$skip = self::skip_reason();
		if ( '' === self::$skip ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$host      = isset( $_SERVER['HTTP_HOST'] ) ? (string) $_SERVER['HTTP_HOST'] : (string) wp_parse_url( home_url(), PHP_URL_HOST );
			$uri       = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			self::$dir = OnWebs_Cache_Storage::dir_for( $host, strtok( $uri, '?' ) );
			if ( ! self::$dir ) {
				self::$skip = 'unsafe path';
			}
		}
		if ( ! headers_sent() ) {
			header( 'X-OnWebs-Cache: ' . ( '' === self::$skip ? 'MISS' : 'BYPASS (' . self::$skip . ')' ) );
		}
		ob_start( array( __CLASS__, 'finish' ) );
	}

	/**
	 * Output buffer callback: optimise, then store.
	 *
	 * @param string $html Page.
	 * @return string
	 */
	public static function finish( $html ) {
		if ( ! is_string( $html ) || strlen( $html ) < 255 || false === stripos( $html, '</html>' ) ) {
			return $html;
		}
		$is_html = true;
		$store   = '' === self::$skip;
		foreach ( headers_list() as $h ) {
			$l = strtolower( $h );
			if ( 0 === strpos( $l, 'content-type:' ) && false === strpos( $l, 'text/html' ) ) {
				$is_html = false;
			}
			if ( 0 === strpos( $l, 'set-cookie:' ) && 0 !== strpos( $l, 'set-cookie: woocommerce_recently_viewed=' ) ) {
				$store = false;
			}
			if ( 0 === strpos( $l, 'cache-control:' ) && preg_match( '/no-store|private/', $l ) ) {
				$store = false;
			}
		}
		if ( ! $is_html ) {
			return $html;
		}

		/**
		 * Filter the final HTML (front-end optimisations hook here).
		 *
		 * @param string $html  Page.
		 * @param bool   $store Whether this page is about to be cached.
		 */
		$html = (string) apply_filters( 'onwebs_cache_html', $html, $store );

		if ( ! $store || ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) || 200 !== http_response_code() || strlen( $html ) < 2000 ) {
			return $html;
		}
		OnWebs_Cache_Storage::write( self::$dir, $html . "\n<!-- Cached by OnWebs Cache on " . gmdate( 'Y-m-d H:i:s' ) . ' UTC -->' );
		return $html;
	}
}
