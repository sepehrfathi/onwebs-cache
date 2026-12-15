<?php
/**
 * nginx configuration snippet that mirrors the plugin's own rules.
 *
 * The plugin never writes nginx files: the snippet is shown in the settings page and printed by
 * `wp onwebs-cache nginx`; the server owner pastes it and reloads nginx.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * nginx snippet generator.
 */
final class OnWebs_Cache_Nginx {

	const TEST_TRANSIENT = 'onwebs_cache_nginx_test';

	/**
	 * Quote a value for an nginx config string: backslashes that nginx would unescape are doubled.
	 *
	 * @param string $s Value.
	 * @return string Quoted, with the surrounding double quotes.
	 */
	public static function str( $s ) {
		$s = preg_replace( '/\\\\(?=["\'\\\\trn])/', '\\\\\\\\', (string) $s );
		return '"' . str_replace( '"', '\"', $s ) . '"';
	}

	/**
	 * Per-site suffix of the nginx variables, so several sites with the plugin can share one nginx.
	 *
	 * @return string e.g. "_3f9a1c".
	 */
	public static function suffix() {
		$host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		return '_' . substr( md5( $host ), 0, 6 );
	}

	/**
	 * Name of one nginx variable of this site.
	 *
	 * @param string $name Short name (m, a, c, u, r, ok, key, cc, dev, status).
	 * @return string With the "$".
	 */
	public static function v( $name ) {
		return '$owc_' . $name . self::suffix();
	}

	/**
	 * The http {} part.
	 *
	 * @param bool $strict_args Serve from cache only when there is no query string at all.
	 * @return string
	 */
	public static function http_part( $strict_args = false ) {
		$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$l    = array();
		$l[]  = '# ===== OnWebs Cache ' . ONWEBS_CACHE_VERSION . ' - put in http {} (once per site; ' . $host . ') =====';
		$l[]  = 'map $request_method ' . self::v( 'm' ) . ' { default 0; GET 1; HEAD 1; }';
		$l[]  = 'map $args ' . self::v( 'a' ) . ' {';
		$l[]  = '    default 0;';
		$l[]  = '    "" 1;';
		$args = OnWebs_Cache_Rules::args_pattern();
		if ( ! $strict_args && '' !== $args ) {
			$l[] = '    ' . self::str( '~*' . $args ) . ' 1;';
		}
		$l[]     = '}';
		$cookies = OnWebs_Cache_Rules::cookie_pattern();
		$l[]     = 'map $http_cookie ' . self::v( 'c' ) . ' {';
		$l[]     = '    default 1;';
		if ( '' !== $cookies ) {
			$l[] = '    ' . self::str( '~*' . $cookies ) . ' 0;';
		}
		$l[] = '}';
		$l[] = 'map $uri ' . self::v( 'u' ) . ' {';
		$l[] = '    default 0;';
		foreach ( OnWebs_Cache_Rules::excluded_uri_regexes() as $re ) {
			$l[] = '    ' . self::str( '~*' . $re ) . ' 0;';
		}
		$l[] = '    "~/$" 1;';
		$l[] = '}';
		$l[] = 'map $http_x_onwebs_cache_rebuild ' . self::v( 'r' ) . ' { default 0; "" 1; }';
		$l[] = 'map "' . self::v( 'm' ) . self::v( 'a' ) . self::v( 'c' ) . self::v( 'u' ) . self::v( 'r' ) . '" ' . self::v( 'ok' ) . ' { default 0; "11111" 1; }';
		if ( OnWebs_Cache_Config::get( 'mobile_separate' ) ) {
			$l[] = 'map $http_user_agent ' . self::v( 'dev' ) . ' { default ""; ' . self::str( '~*(' . OnWebs_Cache_Rules::mobile_regex() . ')' ) . ' "-mobile"; }';
			$l[] = 'map ' . self::v( 'ok' ) . ' ' . self::v( 'key' ) . ' { default ""; 1 "$host${uri}index${owc_dev' . self::suffix() . '}"; }';
		} else {
			$l[] = 'map ' . self::v( 'ok' ) . ' ' . self::v( 'key' ) . ' { default ""; 1 "$host${uri}index"; }';
		}
		$l[] = 'map ' . self::v( 'status' ) . ' ' . self::v( 'cc' ) . ' { default ""; HIT "no-cache, must-revalidate, max-age=0"; STALE "no-cache, must-revalidate, max-age=0"; }';
		return implode( "\n", $l ) . "\n";
	}

	/**
	 * The server {} part.
	 *
	 * @return string
	 */
	public static function server_part() {
		list( $fs, $url ) = OnWebs_Cache_Htaccess::paths();
		$stale            = (bool) OnWebs_Cache_Config::get( 'stale_serve' );
		$host             = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$l                = array();
		$l[]              = '# ===== OnWebs Cache - put in server {} of ' . $host . ' (before other locations) =====';
		$l[]              = '# Replaces your existing "location / { try_files ... }" block. add_header inside a location';
		$l[]              = '# stops server-level add_header lines (HSTS, security headers) being inherited there:';
		$l[]              = '# copy them into this location too. Remove any WP Rocket (rocket-nginx) include.';
		$key              = '${owc_key' . self::suffix() . '}';
		$st               = self::v( 'status' );
		$l[]              = 'set ' . $st . ' "";';
		if ( $stale ) {
			$l[] = 'if (-f ' . self::str( $fs . '/' . $key . '-stale.html' ) . ') { set ' . $st . ' STALE; }';
		}
		$l[] = 'if (-f ' . self::str( $fs . '/' . $key . '.html' ) . ') { set ' . $st . ' HIT; }';
		$l[] = 'location / {';
		$l[] = '    gzip_static on;';
		$l[] = '    gzip_vary on;';
		$l[] = '    charset utf-8;';
		$l[] = '    add_header X-OnWebs-Cache ' . $st . ' always;';
		$l[] = '    add_header Cache-Control ' . self::v( 'cc' ) . ' always;';
		$try = 'try_files ' . $url . '/' . $key . '.html';
		if ( $stale ) {
			$try .= ' ' . $url . '/' . $key . '-stale.html';
		}
		$l[] = '    ' . $try . ' $uri $uri/ /index.php?$args;';
		$l[] = '}';
		$l[] = 'location ~ ^' . preg_quote( $url, '#' ) . '/.*\.(tmp|php)$ { deny all; }';
		$l[] = 'location ~ ^' . preg_quote( $url, '#' ) . '/(.*/)?\. { deny all; }';
		$l[] = '# Then: nginx -t && systemctl reload nginx';
		return implode( "\n", $l ) . "\n";
	}

	/**
	 * The snippet.
	 *
	 * @param string $part        'http', 'server' or 'all'.
	 * @param bool   $strict_args Serve from cache only without any query string.
	 * @return string
	 */
	public static function snippet( $part = 'all', $strict_args = false ) {
		$out = '';
		if ( 'server' !== $part ) {
			$out .= self::http_part( $strict_args );
		}
		if ( 'http' !== $part ) {
			$out .= ( '' === $out ? '' : "\n" ) . self::server_part();
		}
		return $out;
	}

	/**
	 * Ask the home page as an anonymous visitor and read X-OnWebs-Cache.
	 *
	 * @return array{status:string,ok:bool,time:int}
	 */
	public static function test() {
		$url    = home_url( '/' );
		$status = self::probe( $url );
		if ( 0 === stripos( $status, 'MISS' ) || 0 === stripos( $status, 'missing' ) ) {
			// The page may simply not be cached yet: build it, then ask again.
			OnWebs_Cache_Rebuild::warm( $url, 30 );
			$status = self::probe( $url );
		}
		$value  = strtoupper( trim( $status ) );
		$result = array(
			'status' => $status,
			'ok'     => in_array( $value, array( 'HIT', 'STALE' ), true ),
			'time'   => time(),
		);
		set_transient( self::TEST_TRANSIENT, $result, HOUR_IN_SECONDS );
		return $result;
	}

	/**
	 * One anonymous HEAD request; returns the X-OnWebs-Cache value.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function probe( $url ) {
		$res = wp_remote_head(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'sslverify'   => false,
				'user-agent'  => 'Mozilla/5.0 (OnWebs Cache test)',
				'cookies'     => array(),
			)
		);
		if ( is_wp_error( $res ) ) {
			return 'ERROR: ' . $res->get_error_message();
		}
		$v = (string) wp_remote_retrieve_header( $res, 'x-onwebs-cache' );
		return '' === $v ? 'missing' : $v;
	}

	/**
	 * Last test result (null when never tested in the last hour).
	 *
	 * @return array|null
	 */
	public static function last_test() {
		$r = get_transient( self::TEST_TRANSIENT );
		return is_array( $r ) ? $r : null;
	}
}
