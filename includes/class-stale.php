<?php
/**
 * Stale copies: the previous version of a purged page, served for a few minutes while the
 * page is rebuilt, so visitors never wait for a build.
 *
 * Web servers cannot read file ages, so the age limit is enforced here: every preload run,
 * the hourly cron and a throttled shutdown sweep (at most every 30 s, only while stale
 * copies exist) delete stale copies older than "stale_max_minutes".
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stale registry and cleanup.
 */
final class OnWebs_Cache_Stale {

	const OPTION = 'onwebs_cache_stale_index';
	const SWEEP  = '.stale-sweep';
	const FLAG   = '.stale-any';
	const MAX    = 20000;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'shutdown', array( __CLASS__, 'maybe_sweep' ), 1000 );
	}

	/**
	 * Maximum age of a stale copy in seconds.
	 *
	 * @return int
	 */
	public static function max_age() {
		$minutes = max( 1, (int) OnWebs_Cache_Config::get( 'stale_max_minutes' ) );
		/**
		 * Maximum age (seconds) of a stale copy before it is deleted.
		 *
		 * @param int $seconds Seconds.
		 */
		return max( 10, (int) apply_filters( 'onwebs_cache_stale_max_age', $minutes * 60 ) );
	}

	/**
	 * Registry: relative folder => time it became stale.
	 *
	 * Stored with autoload off (it can hold thousands of entries after a stale purge-all) and
	 * always read fresh from the database, never from a copy the object cache loaded earlier.
	 *
	 * @return array
	 */
	public static function registry() {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::OPTION, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		$r = get_option( self::OPTION, array() );
		return is_array( $r ) ? $r : array();
	}

	/**
	 * Store the registry (or delete it when empty) and keep the "stale copies exist" flag file in step.
	 *
	 * @param array $r Registry.
	 */
	private static function store( array $r ) {
		$flag = ONWEBS_CACHE_DIR . '/' . self::FLAG;
		if ( $r ) {
			if ( count( $r ) > self::MAX ) {
				asort( $r );
				$r = array_slice( $r, -self::MAX, null, true );
			}
			update_option( self::OPTION, $r, false );
			if ( ! is_file( $flag ) && is_dir( ONWEBS_CACHE_DIR ) ) {
				@touch( $flag ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		} else {
			delete_option( self::OPTION );
			if ( is_file( $flag ) ) {
				@unlink( $flag ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			}
		}
	}

	/**
	 * Run a read-modify-write of the registry under the queue lock (no lost updates between
	 * concurrent purge, rebuild and cleanup requests).
	 *
	 * @param callable $fn Receives the registry by reference; returns true when it changed it.
	 * @return mixed
	 */
	private static function modify( $fn ) {
		$run = function () use ( $fn ) {
			$r = self::registry();
			if ( call_user_func_array( $fn, array( &$r ) ) ) {
				self::store( $r );
			}
			return true;
		};
		if ( class_exists( 'OnWebs_Cache_Queue' ) ) {
			// Without the lock (database busy) the update still happens: losing it is worse.
			return OnWebs_Cache_Queue::locked( $run, null, true );
		}
		return $run();
	}

	/**
	 * Remember a stale folder.
	 *
	 * @param string $rel Folder relative to the cache root.
	 * @param int    $ts  Time.
	 */
	public static function register( $rel, $ts ) {
		self::register_many( array( $rel ), $ts );
	}

	/**
	 * Remember several stale folders with one write.
	 *
	 * @param string[] $rels Folders relative to the cache root.
	 * @param int      $ts   Time.
	 */
	public static function register_many( array $rels, $ts ) {
		$rels = array_values( array_filter( array_map( 'strval', $rels ), 'strlen' ) );
		if ( ! $rels ) {
			return;
		}
		self::modify(
			function ( &$r ) use ( $rels, $ts ) {
				foreach ( $rels as $rel ) {
					$r[ $rel ] = (int) $ts;
				}
				return true;
			}
		);
	}

	/**
	 * Forget a folder (its stale copy was replaced).
	 *
	 * @param string $rel Folder.
	 */
	public static function unregister( $rel ) {
		self::modify(
			function ( &$r ) use ( $rel ) {
				if ( ! isset( $r[ $rel ] ) ) {
					return false;
				}
				unset( $r[ $rel ] );
				return true;
			}
		);
	}

	/**
	 * Forget everything.
	 */
	public static function clear() {
		self::store( array() );
	}

	/**
	 * Delete the stale copies of a folder.
	 *
	 * @param string $dir Folder.
	 */
	private static function delete_in( $dir ) {
		foreach ( array( false, true ) as $mobile ) {
			$f = $dir . '/' . OnWebs_Cache_Rules::file_name( true, $mobile );
			foreach ( array( $f . '.gz', $f ) as $x ) {
				if ( is_file( $x ) ) {
					@unlink( $x ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
				}
			}
		}
	}

	/**
	 * Delete stale copies older than the limit.
	 *
	 * @param bool     $sweep Also walk the cache folder for unregistered stale files.
	 * @param int|null $now   Current time (tests).
	 * @return int Folders cleaned.
	 */
	public static function cleanup( $sweep = true, $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$limit   = $now - self::max_age();
		$removed = 0;
		self::modify(
			function ( &$r ) use ( $limit, &$removed ) {
				$changed = false;
				foreach ( $r as $rel => $ts ) {
					$dir = ONWEBS_CACHE_DIR . '/' . $rel;
					if ( (int) $ts < $limit ) {
						self::delete_in( $dir );
						unset( $r[ $rel ] );
						$changed = true;
						++$removed;
					} elseif ( ! OnWebs_Cache_Storage::has_stale( $dir ) ) {
						unset( $r[ $rel ] ); // Already rebuilt.
						$changed = true;
					}
				}
				return $changed;
			}
		);
		if ( $sweep && is_dir( ONWEBS_CACHE_DIR ) ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( ONWEBS_CACHE_DIR, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( $f->isFile() && false !== strpos( $f->getFilename(), '-stale.html' ) && preg_match( OnWebs_Cache_Rules::PAGE_FILE_REGEX, $f->getFilename() ) && $f->getMTime() < $limit ) {
					@unlink( $f->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
					++$removed;
				}
			}
		}
		return $removed;
	}

	/**
	 * Shutdown: clean the registry at most every 30 seconds, only while stale copies exist.
	 * Costs two file checks per request; the registry is read only when a sweep is due.
	 */
	public static function maybe_sweep() {
		if ( ! is_file( ONWEBS_CACHE_DIR . '/' . self::FLAG ) ) {
			return;
		}
		$file = ONWEBS_CACHE_DIR . '/' . self::SWEEP;
		clearstatcache( true, $file );
		$last = @filemtime( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( $last && time() - $last < 30 ) {
			return;
		}
		@touch( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		self::cleanup( false );
	}
}
