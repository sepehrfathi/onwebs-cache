<?php
/**
 * Prioritised preload queue.
 *
 * Four small options (autoload off), each a map url => timestamp:
 *   P0 urgent    - purged pages (ts = purge time), first in first out.
 *   P1 secondary - purged /page/N/ pages and pages kept stale after a purge-all.
 *   P2 missing   - never cached (ts = discovery order).
 *   P3 refresh   - cached but old (ts = file time, oldest first).
 * A URL is only added when no higher-priority bucket holds it. Every change runs under a
 * MySQL named lock and re-reads the rows (bypassing the object cache), so a checkout request
 * and the preloader never overwrite each other's work.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * Preload queue.
 */
final class OnWebs_Cache_Queue {

	const PREFIX      = 'onwebs_cache_queue_';
	const FAIL        = 'onwebs_cache_queue_fail';
	const LEGACY      = 'onwebs_cache_preload_queue';
	const MAX         = 20000;
	const P_URGENT    = 0;
	const P_SECONDARY = 1;
	const P_MISSING   = 2;
	const P_REFRESH   = 3;

	/**
	 * In-request fallback when the database has no named locks.
	 *
	 * @var bool
	 */
	private static $held = false;

	/**
	 * Lock name unique to this site (named locks are shared by every database on the MySQL server).
	 *
	 * @param string $name Short name.
	 * @return string
	 */
	private static function lock_name( $name ) {
		global $wpdb;
		$site = ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . ( isset( $wpdb->prefix ) ? $wpdb->prefix : '' );
		return substr( 'owc' . substr( md5( $site ), 0, 8 ) . '_' . $name, 0, 64 );
	}

	/**
	 * Take a MySQL named lock.
	 *
	 * @param string $name    Lock name (max 64 chars).
	 * @param int    $timeout Seconds to wait.
	 * @return bool|null True = taken, false = busy, null = named locks unavailable.
	 */
	public static function db_lock( $name, $timeout = 0 ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return null;
		}
		$res = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name( $name ), (int) $timeout ) );
		if ( null === $res ) {
			return null;
		}
		return '1' === (string) $res;
	}

	/**
	 * Release a MySQL named lock.
	 *
	 * @param string $name Lock name.
	 */
	public static function db_unlock( $name ) {
		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'query' ) ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $name ) ) );
		}
	}

	/**
	 * Run $fn while holding the queue lock.
	 *
	 * The lock is waited for (3 x 3 s). When it still cannot be taken, $fn is NOT run without
	 * it (concurrent read-modify-writes would lose entries): $default is returned instead, unless
	 * $run_anyway is set.
	 *
	 * @param callable $fn         Callback.
	 * @param mixed    $default    Returned when the lock could not be taken.
	 * @param bool     $run_anyway Run without the lock rather than not at all.
	 * @return mixed Callback result.
	 */
	public static function locked( $fn, $default = null, $run_anyway = false ) {
		if ( self::$held ) {
			return call_user_func( $fn ); // Re-entrant.
		}
		$got      = null;
		$fallback = false;
		for ( $try = 0; $try < 3; $try++ ) {
			$got = self::db_lock( 'onwebs_cache_queue', 3 );
			if ( false !== $got ) {
				break;
			}
		}
		if ( null === $got && function_exists( 'wp_cache_add' ) ) {
			// No named locks (some proxies): best effort with the object cache.
			$until = microtime( true ) + 9;
			while ( ! ( $fallback = wp_cache_add( 'onwebs_cache_queue_lock', 1, 'onwebs_cache', 10 ) ) && microtime( true ) < $until ) {
				usleep( 50000 );
			}
			if ( ! $fallback ) {
				$got = false;
			}
		}
		if ( false === $got && ! $run_anyway ) {
			return $default;
		}
		self::$held = true;
		try {
			return call_user_func( $fn );
		} finally {
			self::$held = false;
			if ( true === $got ) {
				self::db_unlock( 'onwebs_cache_queue' );
			} elseif ( $fallback ) {
				wp_cache_delete( 'onwebs_cache_queue_lock', 'onwebs_cache' );
			}
		}
	}

	/**
	 * Entries that could not be added because the lock was busy: retried at shutdown.
	 *
	 * @var array p => (url => ts)
	 */
	private static $deferred = array();

	/**
	 * Retry deferred additions once at the very end of the request.
	 */
	public static function flush_deferred() {
		$rows           = self::$deferred;
		self::$deferred = array();
		foreach ( $rows as $p => $list ) {
			if ( -1 === self::add( $list, $p, false ) ) {
				if ( function_exists( 'error_log' ) ) {
					error_log( 'OnWebs Cache: queue lock busy, ' . count( $list ) . ' URL(s) not queued' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				}
			}
		}
	}

	/**
	 * Fresh copy of one bucket (never from a stale object-cache copy).
	 *
	 * @param int $p Priority.
	 * @return array url => ts
	 */
	public static function read( $p ) {
		$name = self::PREFIX . (int) $p;
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $name, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		$v = get_option( $name, array() );
		return is_array( $v ) ? $v : array();
	}

	/**
	 * Store one bucket.
	 *
	 * @param int   $p    Priority.
	 * @param array $rows url => ts.
	 */
	private static function write( $p, array $rows ) {
		$name = self::PREFIX . (int) $p;
		if ( $rows ) {
			update_option( $name, $rows, false );
		} else {
			delete_option( $name );
		}
	}

	/**
	 * Add URLs at a priority.
	 *
	 * @param string[]|array $urls  List of URLs, or url => ts.
	 * @param int            $p     Priority.
	 * @param bool           $defer Retry at shutdown when the lock is busy.
	 * @return int Added (-1 = lock busy, nothing written).
	 */
	public static function add( array $urls, $p, $defer = true ) {
		$p    = max( 0, min( 3, (int) $p ) );
		$rows = array();
		$now  = microtime( true );
		$i    = 0;
		foreach ( $urls as $k => $v ) {
			if ( is_string( $k ) ) {
				$rows[ $k ] = (float) $v;
			} elseif ( is_string( $v ) && '' !== $v ) {
				$rows[ $v ] = $now + ( $i++ ) / 100000;
			}
		}
		if ( ! $rows ) {
			return 0;
		}
		$res = self::locked(
			function () use ( $rows, $p ) {
				for ( $h = 0; $h < $p; $h++ ) {
					$higher = self::read( $h );
					if ( $higher ) {
						$rows = array_diff_key( $rows, $higher );
					}
				}
				if ( ! $rows ) {
					return 0;
				}
				$bucket = self::read( $p );
				$added  = 0;
				foreach ( $rows as $url => $ts ) {
					if ( ! isset( $bucket[ $url ] ) ) {
						++$added;
						$bucket[ $url ] = $ts;
					} elseif ( self::P_URGENT === $p || self::P_SECONDARY === $p ) {
						$bucket[ $url ] = max( $bucket[ $url ], $ts ); // Purged again: newest purge time.
					}
				}
				if ( count( $bucket ) > self::MAX ) {
					asort( $bucket );
					$bucket = array_slice( $bucket, 0, self::MAX, true );
				}
				self::write( $p, $bucket );
				return $added;
			},
			-1
		);
		if ( -1 === $res ) {
			if ( $defer ) {
				foreach ( $rows as $url => $ts ) {
					self::$deferred[ $p ][ $url ] = $ts;
				}
				if ( function_exists( 'add_action' ) ) {
					add_action( 'shutdown', array( __CLASS__, 'flush_deferred' ), PHP_INT_MAX );
				}
			}
			return -1;
		}
		return (int) $res;
	}

	/**
	 * Take the next entries, highest priority first, oldest timestamp first.
	 *
	 * @param int $n How many.
	 * @return array[] Each: array( 'url' => string, 'p' => int, 'ts' => float ).
	 */
	public static function claim( $n = 1 ) {
		$n = max( 1, (int) $n );
		return (array) self::locked(
			function () use ( $n ) {
				$out = array();
				for ( $p = 0; $p <= 3 && count( $out ) < $n; $p++ ) {
					$bucket = self::read( $p );
					if ( ! $bucket ) {
						continue;
					}
					asort( $bucket );
					$take = array_slice( $bucket, 0, $n - count( $out ), true );
					foreach ( $take as $url => $ts ) {
						$out[] = array(
							'url' => (string) $url,
							'p'   => $p,
							'ts'  => (float) $ts,
						);
					}
					self::write( $p, array_diff_key( $bucket, $take ) );
				}
				return $out;
			},
			array()
		);
	}

	/**
	 * Put claimed entries back (a guard stopped the run before they were visited).
	 *
	 * @param array[] $items Items from claim().
	 */
	public static function put_back( array $items ) {
		$by = array();
		foreach ( $items as $it ) {
			$by[ (int) $it['p'] ][ $it['url'] ] = (float) $it['ts'];
		}
		foreach ( $by as $p => $rows ) {
			self::add( $rows, $p );
		}
	}

	/**
	 * Remove URLs from every bucket.
	 *
	 * @param string[] $urls URLs.
	 */
	public static function remove( array $urls ) {
		$flip = array_flip( $urls );
		self::locked(
			function () use ( $flip ) {
				for ( $p = 0; $p <= 3; $p++ ) {
					$bucket = self::read( $p );
					$left   = array_diff_key( $bucket, $flip );
					if ( count( $left ) !== count( $bucket ) ) {
						self::write( $p, $left );
					}
				}
			}
		);
	}

	/**
	 * A visit failed: retry later at the end of its bucket, drop after 3 failures.
	 *
	 * @param string $url URL.
	 * @param int    $p   Priority it had.
	 * @return bool Whether it was queued again.
	 */
	public static function requeue_failed( $url, $p ) {
		$fail = get_option( self::FAIL, array() );
		$fail = is_array( $fail ) ? $fail : array();
		$n    = isset( $fail[ $url ] ) ? (int) $fail[ $url ] + 1 : 1;
		if ( $n >= 3 ) {
			unset( $fail[ $url ] );
			update_option( self::FAIL, $fail, false );
			return false;
		}
		$fail[ $url ] = $n;
		if ( count( $fail ) > 2000 ) {
			$fail = array_slice( $fail, -2000, null, true );
		}
		update_option( self::FAIL, $fail, false );
		self::add( array( $url => microtime( true ) ), max( (int) $p, self::P_MISSING ) );
		return true;
	}

	/**
	 * Entries per bucket.
	 *
	 * @return int[] p => count
	 */
	public static function pending() {
		$out = array();
		for ( $p = 0; $p <= 3; $p++ ) {
			$out[ $p ] = count( self::read( $p ) );
		}
		return $out;
	}

	/**
	 * Total entries.
	 *
	 * @return int
	 */
	public static function total() {
		return (int) array_sum( self::pending() );
	}

	/**
	 * Empty every bucket.
	 */
	public static function clear() {
		for ( $p = 0; $p <= 3; $p++ ) {
			delete_option( self::PREFIX . $p );
		}
		delete_option( self::FAIL );
	}

	/**
	 * Move the 1.0.0 flat queue into the "missing" bucket.
	 *
	 * @return int Imported.
	 */
	public static function legacy_import() {
		$old = get_option( self::LEGACY, null );
		if ( null === $old ) {
			return 0;
		}
		delete_option( self::LEGACY );
		if ( ! is_array( $old ) || ! $old ) {
			return 0;
		}
		return max( 0, self::add( array_values( array_filter( $old, 'is_string' ) ), self::P_MISSING ) );
	}
}
