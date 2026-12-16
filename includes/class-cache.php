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

	const SHOPPER_REASON  = 'shopper session (served from cache, not stored)';
	const TRACKING_REASON = 'tracking parameters (served from cache, not stored)';
	const PERSONAL_REASON = 'personal cookie (served from cache, not stored)';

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
	 * Mobile copy.
	 *
	 * @var bool
	 */
	private static $mobile = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		/*
		 * Start early so this buffer is the OUTERMOST one: PHP runs nested buffer callbacks inner-first, so a theme or
		 * plugin that post-processes the page with its own ob_start() (image srcset, CSS/JS bundles, defer…) has
		 * already done its work when finish() stores the copy. Started last, the cache stored the raw page and every
		 * visitor got the unprocessed HTML. Redirects and DONOTCACHEPAGE set later are still honoured in finish().
		 */
		add_action( 'template_redirect', array( __CLASS__, 'start' ), (int) apply_filters( 'onwebs_cache_buffer_priority', -9999 ) );
	}

	/**
	 * Cookie regex built from the rules (1.0.0 API).
	 *
	 * @return string
	 */
	public static function cookie_regex() {
		$p = OnWebs_Cache_Rules::cookie_pattern();
		return '' === $p ? '' : OnWebs_Cache_Rules::delimit( $p );
	}

	/**
	 * The request-level part of the decision (no WordPress query needed).
	 *
	 * @param array $server  $_SERVER-like array.
	 * @param array $cookies Cookie names.
	 * @return string '' when the request may be stored.
	 */
	public static function request_skip_reason( array $server, array $cookies ) {
		$method = isset( $server['REQUEST_METHOD'] ) ? (string) $server['REQUEST_METHOD'] : '';
		if ( 'GET' !== $method ) {
			return 'method';
		}
		if ( ! OnWebs_Cache_Rules::query_is_ignorable( isset( $server['QUERY_STRING'] ) ? (string) $server['QUERY_STRING'] : '' ) ) {
			return 'query string';
		}
		if ( OnWebs_Cache_Rules::bypass_cookie_present( $cookies ) ) {
			return 'cookie';
		}
		$uri  = isset( $server['REQUEST_URI'] ) ? (string) $server['REQUEST_URI'] : '/';
		$path = (string) strtok( $uri, '?' );
		if ( '' === $path || '/' !== substr( $path, -1 ) ) {
			return 'no trailing slash';
		}
		if ( OnWebs_Cache_Rules::uri_excluded( rawurldecode( $path ) ) ) {
			return 'excluded path';
		}
		$host = isset( $server['HTTP_HOST'] ) ? (string) $server['HTTP_HOST'] : '';
		if ( ! OnWebs_Cache_Rules::request_host_allowed( $host ) ) {
			return 'unknown host';
		}
		if ( OnWebs_Cache_Rules::shopper_cookie_present( $cookies ) ) {
			// Cart cookies bypass only when "cache_cart_visitors" is off (then 'cookie' above).
			// Otherwise the server serves them cached copies; a page built for them is never stored
			// so the cache only ever holds pages built without any visitor cookie.
			return self::SHOPPER_REASON;
		}
		if ( OnWebs_Cache_Rules::no_store_cookie_present( $cookies ) ) {
			// E.g. woocommerce_recently_viewed: the Recently Viewed widget prints this visitor's history.
			return self::PERSONAL_REASON;
		}
		if ( '' !== ( isset( $server['QUERY_STRING'] ) ? (string) $server['QUERY_STRING'] : '' ) ) {
			// Only ignorable parameters, but WordPress copies the query string into pagination
			// links and the catalog ordering form: such a page would spread one visitor's click IDs.
			return self::TRACKING_REASON;
		}
		return '';
	}

	/**
	 * Reason the current request must not be stored, '' when it can be.
	 *
	 * @return string
	 */
	public static function skip_reason() {
		if ( ! OnWebs_Cache_Config::get( 'enabled' ) ) {
			return 'disabled';
		}
		$reason = self::request_skip_reason( $_SERVER, array_keys( $_COOKIE ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( '' !== $reason ) {
			return $reason;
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
		$rebuild = OnWebs_Cache_Rebuild::is_rebuild_request();
		if ( $rebuild ) {
			ignore_user_abort( true ); // A fire-and-forget rebuild must finish after the caller hangs up.
		}
		self::$skip = self::skip_reason();
		if ( '' === self::$skip ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$host         = isset( $_SERVER['HTTP_HOST'] ) ? (string) $_SERVER['HTTP_HOST'] : (string) wp_parse_url( home_url(), PHP_URL_HOST );
			$uri          = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			self::$dir    = OnWebs_Cache_Storage::dir_for( preg_replace( '/:(80|443)$/', '', $host ), strtok( $uri, '?' ) );
			self::$mobile = OnWebs_Cache_Rules::is_mobile_request();
			if ( ! self::$dir ) {
				self::$skip = 'unsafe path';
			}
		}
		if ( ! headers_sent() ) {
			header( 'X-OnWebs-Cache: ' . ( '' === self::$skip ? ( $rebuild ? 'REBUILD' : 'MISS' ) : 'BYPASS (' . self::$skip . ')' ) );
		}
		ob_start( array( __CLASS__, 'finish' ) );
	}

	/**
	 * Set-Cookie names that do not stop a page from being stored.
	 *
	 * @return string[]
	 */
	public static function allowed_set_cookies() {
		/**
		 * Cookies a page may set and still be cached (they carry nothing visitor-specific in the HTML).
		 *
		 * @param string[] $names Cookie names.
		 */
		return array_map( 'strtolower', (array) apply_filters( 'onwebs_cache_allowed_set_cookies', array( 'woocommerce_recently_viewed' ) ) );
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
		$allowed = self::allowed_set_cookies();
		foreach ( headers_list() as $h ) {
			$l = strtolower( $h );
			if ( 0 === strpos( $l, 'content-type:' ) && false === strpos( $l, 'text/html' ) ) {
				$is_html = false;
			}
			if ( 0 === strpos( $l, 'set-cookie:' ) ) {
				$name = trim( (string) strtok( substr( $l, 11 ), '=' ) );
				if ( ! in_array( $name, $allowed, true ) ) {
					$store = false;
				}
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
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
		OnWebs_Cache_Storage::write( self::$dir, $html . "\n<!-- Cached by OnWebs Cache on " . gmdate( 'Y-m-d H:i:s' ) . ' UTC -->', $start, self::$mobile );
		return $html;
	}
}
