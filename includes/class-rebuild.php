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
	 * Remember a purged URL.
	 *
	 * @param string $url URL.
	 * @param int    $p   Queue priority (0 = rebuild right away).
	 */
	public static function schedule( $url, $p = 0 ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return;
		}
		if ( 0 === (int) $p ) {
			self::$now[ $url ] = true;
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
		$queue_all       = self::$queue_all;
		self::$queue     = array();
		self::$now       = array();
		self::$queue_all = false;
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
			// The visitor would wait for us: fire and forget, the queue does the rest.
			foreach ( $urls as $url ) {
				self::fetch(
					$url,
					array(
						'blocking' => false,
						'timeout'  => 1,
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
			$got  = OnWebs_Cache_Queue::db_lock( $lock, 0 );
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
	 * @param string $url     URL.
	 * @param int    $timeout Seconds.
	 * @return array{ok:bool,seconds:float,code:int}
	 */
	public static function warm( $url, $timeout = 30 ) {
		$res = self::fetch( $url, array( 'timeout' => $timeout ) );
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
		return $res;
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
	 * @return array{ok:bool,seconds:float,code:int,body:string}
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
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		return array(
			'ok'      => ! $opts['blocking'] || 200 === $code,
			'seconds' => microtime( true ) - $t0,
			'code'    => $code,
			'body'    => ( $opts['blocking'] && ! is_wp_error( $res ) ) ? (string) wp_remote_retrieve_body( $res ) : '',
		);
	}
}
