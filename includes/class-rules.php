<?php
/**
 * The single source of truth for "may this request be served from / stored in the cache".
 *
 * PHP checks (OnWebs_Cache_Cache), the .htaccess generator and the nginx snippet all read
 * their cookie, URI, query-string and mobile lists from here, so they can never drift apart.
 *
 * One deliberate difference: PHP matches the cookie pattern against cookie *names* only,
 * the web servers match it against the whole Cookie header (names and values), because
 * neither Apache nor nginx can split the header cheaply. The server side is therefore
 * slightly stricter (a value containing a listed word also bypasses), never looser.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cache rules.
 */
final class OnWebs_Cache_Rules {

	/**
	 * WooCommerce cart/session cookies.
	 */
	const WC_CART_COOKIES = array( 'woocommerce_items_in_cart', 'woocommerce_cart_hash', 'wp_woocommerce_session' );

	/**
	 * Cookies that always bypass the cache, whatever the settings say.
	 */
	const ALWAYS_BYPASS = array( 'wordpress_logged_in', 'wp-postpass', 'comment_author' );

	/**
	 * Mobile user agents (the wp_is_mobile() list).
	 */
	const MOBILE_UA = 'Mobile|Android|Silk/|Kindle|BlackBerry|Opera Mini|Opera Mobi';

	/**
	 * Every file name a cached page can have.
	 */
	const PAGE_FILE_REGEX = '/^index(-mobile)?(-stale)?\.html(\.gz)?$/';

	/**
	 * Header carried by rebuild requests (web servers skip static serving for them).
	 */
	const REBUILD_HEADER = 'X-OnWebs-Cache-Rebuild';

	/**
	 * Quote a literal for a regex shared by PHP ("#" delimiter), Apache and nginx.
	 * Spaces and double quotes become \x20 / \x22 so the pattern never needs quoting.
	 *
	 * @param string $s Literal.
	 * @return string
	 */
	public static function quote( $s ) {
		return str_replace( array( ' ', '"' ), array( '\x20', '\x22' ), preg_quote( (string) $s, '#' ) );
	}

	/**
	 * Wrap a pattern in "#" delimiters, escaping any unescaped "#".
	 *
	 * @param string $pattern Regex without delimiters.
	 * @return string
	 */
	public static function delimit( $pattern ) {
		return '#' . preg_replace( '/(?<!\\\\)#/', '\\#', (string) $pattern ) . '#i';
	}

	/**
	 * Cookie names (or name fragments) that bypass the cache.
	 *
	 * @return string[]
	 */
	public static function bypass_cookies() {
		$list = array_merge( self::ALWAYS_BYPASS, OnWebs_Cache_Config::lines( 'bypass_cookies' ) );
		if ( OnWebs_Cache_Config::get( 'cache_cart_visitors' ) ) {
			$list = array_diff( $list, self::WC_CART_COOKIES );
		} elseif ( function_exists( 'WC' ) || class_exists( 'WooCommerce' ) ) {
			$list = array_merge( $list, self::WC_CART_COOKIES );
		}
		$list = array_values( array_unique( array_filter( array_map( 'trim', $list ), 'strlen' ) ) );
		/**
		 * Cookie names (substring match) that make a request bypass the cache.
		 *
		 * @param string[] $list Names.
		 */
		return array_values( array_filter( (array) apply_filters( 'onwebs_cache_bypass_cookies', $list ), 'strlen' ) );
	}

	/**
	 * Alternation group of the bypass cookies: "(a|b|c)".
	 *
	 * @return string '' when the list is empty.
	 */
	public static function cookie_pattern() {
		$names = array_map( array( __CLASS__, 'quote' ), self::bypass_cookies() );
		return $names ? '(' . implode( '|', $names ) . ')' : '';
	}

	/**
	 * Whether one of the given cookie names bypasses the cache (names only, case-insensitive).
	 *
	 * @param string[]|null $names Cookie names; null = the current request.
	 * @return bool
	 */
	public static function bypass_cookie_present( $names = null ) {
		if ( null === $names ) {
			$names = array_keys( $_COOKIE ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}
		$pattern = self::cookie_pattern();
		if ( '' === $pattern ) {
			return false;
		}
		foreach ( $names as $name ) {
			if ( preg_match( self::delimit( $pattern ), (string) $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the visitor carries a WooCommerce cart/session cookie.
	 *
	 * @param string[]|null $names Cookie names; null = the current request.
	 * @return bool
	 */
	public static function shopper_cookie_present( $names = null ) {
		if ( null === $names ) {
			$names = array_keys( $_COOKIE ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}
		foreach ( $names as $name ) {
			foreach ( self::WC_CART_COOKIES as $c ) {
				if ( 0 === stripos( (string) $name, $c ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Cookies whose page is served from the cache but never stored (the HTML would show
	 * something personal to this visitor).
	 *
	 * @return string[] Name prefixes.
	 */
	public static function no_store_cookies() {
		/**
		 * Cookie name prefixes: requests carrying them are served cached pages but never create one.
		 *
		 * @param string[] $names Names.
		 */
		return array_values( array_filter( (array) apply_filters( 'onwebs_cache_no_store_cookies', array( 'woocommerce_recently_viewed' ) ), 'strlen' ) );
	}

	/**
	 * Whether one of the given cookie names must keep the page out of the cache.
	 *
	 * @param string[]|null $names Cookie names; null = the current request.
	 * @return bool
	 */
	public static function no_store_cookie_present( $names = null ) {
		if ( null === $names ) {
			$names = array_keys( $_COOKIE ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}
		$list = self::no_store_cookies();
		foreach ( $names as $name ) {
			foreach ( $list as $c ) {
				if ( 0 === stripos( (string) $name, $c ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * URIs that are never cached, whatever the settings say.
	 *
	 * @return string[] Regexes (no delimiters).
	 */
	public static function builtin_uri_regex() {
		$list = array(
			'^/(wp-admin|wp-json|wp-content|wp-includes|wc-api)/',
			'\.php',
			'boompay',
			'wc-api',
			'/(feed|embed|trackback)/$',
			'^/wp-json/boompay-client',
		);
		/**
		 * Built-in "never cache" URI regexes (decoded path, case-insensitive, no delimiters).
		 *
		 * @param string[] $list Regexes.
		 */
		return array_values( array_filter( (array) apply_filters( 'onwebs_cache_excluded_uri_regex', $list ), 'strlen' ) );
	}

	/**
	 * Decoded paths of the WooCommerce cart, checkout and account pages.
	 *
	 * @return string[]
	 */
	public static function wc_page_prefixes() {
		$out = array();
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			return $out;
		}
		foreach ( array( 'cart', 'checkout', 'myaccount' ) as $page ) {
			$id = (int) wc_get_page_id( $page );
			if ( $id <= 0 ) {
				continue;
			}
			$path = wp_parse_url( (string) get_permalink( $id ), PHP_URL_PATH );
			$path = rawurldecode( (string) $path );
			$path = '/' . trim( $path, '/' ) . '/';
			if ( '/' !== $path && '//' !== $path ) {
				$out[] = $path;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Every "never cache" URI regex: built-in, WooCommerce pages, excluded paths and regexes.
	 *
	 * @return string[]
	 */
	public static function excluded_uri_regexes() {
		$list = self::builtin_uri_regex();
		foreach ( self::wc_page_prefixes() as $prefix ) {
			$list[] = '^' . self::quote( $prefix );
		}
		foreach ( OnWebs_Cache_Config::lines( 'exclude_paths' ) as $prefix ) {
			$list[] = '^' . self::quote( '/' . ltrim( $prefix, '/' ) );
		}
		foreach ( OnWebs_Cache_Config::regex_lines( (string) OnWebs_Cache_Config::get( 'exclude_regex' ) ) as $re ) {
			$list[] = $re;
		}
		return array_values( array_unique( $list ) );
	}

	/**
	 * All excluded URI regexes joined into one: "(?:a)|(?:b)".
	 *
	 * @return string
	 */
	public static function uri_pattern() {
		return implode(
			'|',
			array_map(
				function ( $re ) {
					return '(?:' . $re . ')';
				},
				self::excluded_uri_regexes()
			)
		);
	}

	/**
	 * Whether a decoded path is excluded.
	 *
	 * @param string $path Decoded path.
	 * @return bool
	 */
	public static function uri_excluded( $path ) {
		$pattern = self::uri_pattern();
		return '' !== $pattern && (bool) preg_match( self::delimit( $pattern ), (string) $path );
	}

	/**
	 * Ignored query parameters.
	 *
	 * @return string[]
	 */
	public static function ignored_params() {
		return OnWebs_Cache_Config::lines( 'ignored_params' );
	}

	/**
	 * Regex matching a query string made only of ignored parameters ('' when there are none).
	 *
	 * @return string
	 */
	public static function args_pattern() {
		$params = array_map( array( __CLASS__, 'quote' ), self::ignored_params() );
		return $params ? '^((' . implode( '|', $params ) . ')=[^&]*(&|$))+$' : '';
	}

	/**
	 * Whether a query string only carries ignored parameters.
	 *
	 * @param string $qs Query string.
	 * @return bool
	 */
	public static function query_is_ignorable( $qs ) {
		$qs = (string) $qs;
		if ( '' === $qs ) {
			return true;
		}
		$ignored = array_map( 'strtolower', self::ignored_params() );
		foreach ( explode( '&', $qs ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			if ( false === strpos( $pair, '=' ) ) {
				return false; // The server rules need "name=value".
			}
			$name = strtolower( rawurldecode( substr( $pair, 0, strpos( $pair, '=' ) ) ) );
			if ( ! in_array( $name, $ignored, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Mobile user-agent regex.
	 *
	 * @return string
	 */
	public static function mobile_regex() {
		return (string) apply_filters( 'onwebs_cache_mobile_regex', self::MOBILE_UA );
	}

	/**
	 * Whether a user agent gets the mobile copy (only when "separate mobile cache" is on).
	 *
	 * @param string|null $ua User agent; null = the current request.
	 * @return bool
	 */
	public static function is_mobile_request( $ua = null ) {
		if ( ! OnWebs_Cache_Config::get( 'mobile_separate' ) ) {
			return false;
		}
		if ( null === $ua ) {
			$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}
		return (bool) preg_match( self::delimit( self::mobile_regex() ), (string) $ua );
	}

	/**
	 * Name of a cached page file.
	 *
	 * @param bool $stale  Stale copy.
	 * @param bool $mobile Mobile copy.
	 * @return string
	 */
	public static function file_name( $stale = false, $mobile = false ) {
		return 'index' . ( $mobile ? '-mobile' : '' ) . ( $stale ? '-stale' : '' ) . '.html';
	}

	/**
	 * Hosts the cache accepts: the home_url host and its www / non-www twin.
	 *
	 * @return string[]
	 */
	public static function allowed_hosts() {
		$parts = wp_parse_url( home_url( '/' ) );
		$host  = strtolower( isset( $parts['host'] ) ? $parts['host'] : '' );
		if ( '' === $host ) {
			return array();
		}
		$port  = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$twin  = 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : 'www.' . $host;
		$hosts = array( $host . $port, $twin . $port );
		/**
		 * Host names that may create cache entries.
		 *
		 * @param string[] $hosts Hosts (lowercase, with ":port" when not default).
		 */
		return array_values( array_map( 'strtolower', (array) apply_filters( 'onwebs_cache_allowed_hosts', $hosts ) ) );
	}

	/**
	 * Whether a Host header may create cache entries (stops junk trees from arbitrary Host values).
	 *
	 * @param string $host Host header.
	 * @return bool
	 */
	public static function request_host_allowed( $host ) {
		$host = strtolower( (string) $host );
		if ( '' === $host ) {
			return false;
		}
		$allowed = self::allowed_hosts();
		if ( in_array( $host, $allowed, true ) ) {
			return true;
		}
		// "example.com:443" / ":80" equal the bare host.
		$bare = preg_replace( '/:(80|443)$/', '', $host );
		return in_array( $bare, $allowed, true );
	}
}
