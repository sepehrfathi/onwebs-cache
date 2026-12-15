<?php
/**
 * Immediate rebuild of purged pages.
 *
 * When a product is saved or an order changes stock, the purged pages are rebuilt at the end
 * of that same request, after the response has been sent (fastcgi_finish_request), so the
 * stale window is seconds. Everything not rebuilt here stays in the queue (P0) for the preloader.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * Rebuild and loopback fetch.
 */
final class OnWebs_Cache_Rebuild {

	const USER_AGENT = 'OnWebsCache-Preload/1.1 (+https://github.com/sepehrfathi/onwebs-cache)';
	const SECRET     = 'onwebs_cache_secret';

	/**
	 * URLs to rebuild at the end of this request, in order.
	 *
	 * @var array url => true
	 */
	private static $now = array();

	/**
	 * URLs queued for the preloader by this request, per priority.
	 *
	 * @var array p => (url => ts)
	 */
	private static $queue = array();

	/**
	 * Re-discover every URL after the response (purge-all): false, or the priority (-1 = automatic).
	 *
	 * @var int|false
	 */
	private static $queue_all = false;

	/**
	 * Whether the shutdown hook is registered.
	 *
	 * @var bool
	 */
	private static $hooked = false;

	/**
	 * URLs whose build was discarded by a newer purge (wait briefly for their rebuild lock).
	 *
	 * @var array url => true
	 */
	private static $retry = array();

	/**
	 * Remember a purged URL.
	 *
	 * @param string $url   URL.
	 * @param int    $p     Queue priority (0 = rebuild right away).
	 * @param bool   $retry A build of it was just discarded because of a newer purge.
	 */
	public static function schedule( $url, $p = 0, $retry = false ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return;
		}
		if ( 0 === (int) $p ) {
			if ( $retry ) {
				// Ahead of the rest: its visitors already see a copy older than the last purge.
				self::$now           = array( $url => true ) + self::$now;
				self::$retry[ $url ] = true;
			} else {
				self::$now[ $url ] = true;
			}
		}
		self::$queue[ (int) $p ][ $url ] = microtime( true );
		self::hook();
	}

	/**
	 * Queue every URL at the end of the request (after a purge-all).
	 *
	 * @param int|null $prio Priority, or null to choose per URL.
	 */
	public static function queue_all_later( $prio = null ) {
		self::$queue_all = null === $prio ? -1 : (int) $prio;
		self::hook();
	}

	/**
	 * Register the shutdown hook once.
	 */
	private static function hook() {
		if ( ! self::$hooked && function_exists( 'add_action' ) ) {
			self::$hooked = true;
			add_action( 'shutdown', array( __CLASS__, 'flush' ), PHP_INT_MAX );
		}
	}

	/**
	 * Send the response to the visitor now and keep working (PHP-FPM / LiteSpeed).
	 *
	 * @return bool Whether the response was finished.
	 */
	private static function finish_response() {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return true; // Nobody is waiting.
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			return (bool) fastcgi_finish_request();
		}
		if ( function_exists( 'litespeed_finish_request' ) ) {
			return (bool) litespeed_finish_request();
		}
		return false;
	}

	/**
	 * URLs waiting for the immediate rebuild (tests, status).
	 *
	 * @return string[]
	 */
	public static function pending_now() {
		return array_keys( self::$now );
	}

	/**
	 * Shutdown: queue everything (crash-safe), then rebuild the most important pages now.
	 */
	public static function flush() {
		$queue           = self::$queue;
		$urls            = array_keys( self::$now );
		$retry           = self::$retry;
		$queue_all       = self::$queue_all;
		self::$queue     = array();
		self::$now       = array();
		self::$retry     = array();
		self::$queue_all = false;
		if ( $retry ) {
			// Discarded builds always go back to the queue (even with "preload on purge" off).
			OnWebs_Cache_Queue::add( array_fill_keys( array_keys( $retry ), microtime( true ) ), OnWebs_Cache_Queue::P_URGENT );
		}
		if ( OnWebs_Cache_Config::get( 'preload' ) && OnWebs_Cache_Config::get( 'preload_on_purge' ) ) {
			ksort( $queue );
			foreach ( $queue as $p => $rows ) {
				OnWebs_Cache_Queue::add( $rows, $p );
			}
		}
		$rebuild = $urls && OnWebs_Cache_Config::get( 'rebuild_now' ) && OnWebs_Cache_Config::get( 'enabled' );
		if ( ! $rebuild && false === $queue_all ) {
			return;
		}
		$finished = self::finish_response();
		if ( false !== $queue_all ) {
			OnWebs_Cache_Preload::queue_all( false, $queue_all >= 0 ? $queue_all : null );
		}
		if ( ! $rebuild ) {
			return;
		}
		$urls = array_slice( $urls, 0, max( 1, (int) OnWebs_Cache_Config::get( 'rebuild_now_max' ) ) );
		if ( ! $finished ) {
			// The visitor would wait for us (no fastcgi_finish_request: mod_php, CGI): only fire
			// one or two very short requests and leave the rest to the queue. A non-blocking cURL
			// request still waits for its timeout, so keep it tiny.
			/**
			 * Seconds a fire-and-forget rebuild request may delay the response (no fastcgi_finish_request).
			 *
			 * @param float $timeout Seconds.
			 */
			$timeout = max( 0.01, min( 1.0, (float) apply_filters( 'onwebs_cache_fire_timeout', 0.1 ) ) );
			foreach ( array_slice( $urls, 0, 2 ) as $url ) {
				self::fetch(
					$url,
					array(
						'blocking' => false,
						'timeout'  => $timeout,
					)
				);
			}
			return;
		}
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		// At most two rebuilds at the same time on the whole site.
		$slot = '';
		foreach ( array( 'owc_rb_slot_1', 'owc_rb_slot_2' ) as $name ) {
			$got = OnWebs_Cache_Queue::db_lock( $name, 0 );
			if ( null === $got ) {
				$slot = '-';
				break;
			}
			if ( $got ) {
				$slot = $name;
				break;
			}
		}
		if ( '' === $slot ) {
			return; // Both slots busy: the queue keeps the URLs.
		}
		$start = microtime( true );
		foreach ( $urls as $url ) {
			if ( microtime( true ) - $start > 45 ) {
				break;
			}
			$lock = 'owc_rb_' . md5( $url );
			// A discarded build's caller may still hold the lock for a moment: wait a little.
			$got = OnWebs_Cache_Queue::db_lock( $lock, isset( $retry[ $url ] ) ? 3 : 0 );
			if ( false === $got ) {
				continue; // Someone else is rebuilding it.
			}
			self::warm( $url, 30 );
			if ( true === $got ) {
				OnWebs_Cache_Queue::db_unlock( $lock );
			}
		}
		if ( '-' !== $slot ) {
			OnWebs_Cache_Queue::db_unlock( $slot );
		}
	}

	/**
	 * Build a page (and its mobile copy when that is enabled).
	 *
	 * A page that WordPress now answers with 404/410, or redirects with 301/308 (unpublished,
	 * trashed, slug changed), has every cached copy deleted, so the web server stops serving it.
	 *
	 * @param string $url     URL.
	 * @param int    $timeout Seconds.
	 * @return array{ok:bool,seconds:float,code:int,gone:bool,stored:bool}
	 */
	public static function warm( $url, $timeout = 30 ) {
		$t0  = time();
		$res = self::fetch( $url, array( 'timeout' => $timeout ) );
		$res['gone']   = false;
		$res['stored'] = false;
		if ( self::is_gone( $res ) ) {
			$res['gone'] = true;
			OnWebs_Cache_Storage::delete_url( $url );
			return $res;
		}
		if ( $res['ok'] && OnWebs_Cache_Config::get( 'mobile_separate' ) ) {
			$m              = self::fetch(
				$url,
				array(
					'timeout' => $timeout,
					'mobile'  => true,
				)
			);
			$res['seconds'] += $m['seconds'];
		}
		$res['stored'] = $res['ok'] && OnWebs_Cache_Storage::mtime( $url ) >= $t0 - 1;
		return $res;
	}

	/**
	 * Whether a rebuild response says the page no longer exists at this URL.
	 *
	 * Only answers that WordPress itself produced count (our X-OnWebs-Cache header on a 404,
	 * WordPress's X-Redirect-By on a redirect), so a misrouted loopback never deletes pages.
	 *
	 * @param array $res fetch() result.
	 * @return bool
	 */
	public static function is_gone( array $res ) {
		$code    = isset( $res['code'] ) ? (int) $res['code'] : 0;
		$headers = isset( $res['headers'] ) && is_array( $res['headers'] ) ? $res['headers'] : array();
		if ( in_array( $code, array( 404, 410 ), true ) ) {
			return isset( $headers['x-onwebs-cache'] ) && '' !== $headers['x-onwebs-cache'];
		}
		if ( in_array( $code, array( 301, 308 ), true ) ) {
			return isset( $headers['x-redirect-by'] ) && '' !== $headers['x-redirect-by'];
		}
		return false;
	}

	/**
	 * The secret carried by rebuild requests.
	 *
	 * @return string
	 */
	public static function secret() {
		$s = (string) get_option( self::SECRET, '' );
		if ( strlen( $s ) < 20 ) {
			$s = function_exists( 'wp_generate_password' ) ? wp_generate_password( 32, false ) : bin2hex( random_bytes( 16 ) );
			update_option( self::SECRET, $s, true );
		}
		return $s;
	}

	/**
	 * Whether the current request is our own rebuild request.
	 *
	 * @return bool
	 */
	public static function is_rebuild_request() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$h = isset( $_SERVER['HTTP_X_ONWEBS_CACHE_REBUILD'] ) ? (string) $_SERVER['HTTP_X_ONWEBS_CACHE_REBUILD'] : '';
		if ( '' === $h ) {
			return false;
		}
		$s = (string) get_option( self::SECRET, '' );
		return '' !== $s && hash_equals( $s, $h );
	}

	/**
	 * Request a page from our own server.
	 *
	 * @param string $url  URL.
	 * @param array  $opts timeout, blocking, mobile, rebuild (send the secret header, default true), accept.
	 * @return array{ok:bool,seconds:float,code:int,headers:array,body:string}
	 */
	public static function fetch( $url, array $opts = array() ) {
		$opts    = array_merge(
			array(
				'timeout'  => 30,
				'blocking' => true,
				'mobile'   => false,
				'rebuild'  => true,
				'accept'   => 'text/html',
			),
			$opts
		);
		$headers = array( 'Accept' => $opts['accept'] );
		if ( $opts['rebuild'] ) {
			$headers[ OnWebs_Cache_Rules::REBUILD_HEADER ] = self::secret();
		}
		$ua = self::USER_AGENT . ( $opts['mobile'] ? ' Mobile' : '' );

		$resolve = null;
		$ip      = (string) OnWebs_Cache_Config::get( 'loopback_ip' );
		$host    = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' !== $ip && '' !== $host ) {
			$entry   = array( $host . ':443:' . $ip, $host . ':80:' . $ip );
			$resolve = function ( $handle ) use ( $entry ) {
				if ( defined( 'CURLOPT_RESOLVE' ) ) {
					curl_setopt( $handle, CURLOPT_RESOLVE, $entry ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				}
			};
			add_action( 'http_api_curl', $resolve, 10, 1 );
		}
		$t0  = microtime( true );
		$res = wp_remote_get(
			$url,
			array(
				'timeout'     => $opts['timeout'],
				'blocking'    => (bool) $opts['blocking'],
				'redirection' => 0,
				/**
				 * Verify TLS on loopback requests (off by default: loopbacks often hit 127.0.0.1).
				 *
				 * @param bool $verify Verify.
				 */
				'sslverify'   => (bool) apply_filters( 'onwebs_cache_loopback_sslverify', false ),
				'user-agent'  => $ua,
				'headers'     => $headers,
				'cookies'     => array(),
			)
		);
		if ( $resolve ) {
			remove_action( 'http_api_curl', $resolve, 10 );
		}
		$code    = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		$headers = array();
		if ( $opts['blocking'] && ! is_wp_error( $res ) ) {
			foreach ( array( 'x-onwebs-cache', 'x-redirect-by' ) as $h ) {
				$v = wp_remote_retrieve_header( $res, $h );
				$headers[ $h ] = is_array( $v ) ? (string) end( $v ) : (string) $v;
			}
		}
		return array(
			'ok'      => ! $opts['blocking'] || 200 === $code,
			'seconds' => microtime( true ) - $t0,
			'code'    => $code,
			'headers' => $headers,
			'body'    => ( $opts['blocking'] && ! is_wp_error( $res ) ) ? (string) wp_remote_retrieve_body( $res ) : '',
		);
	}
}
