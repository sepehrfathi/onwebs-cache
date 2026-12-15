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
	 * @return array
	 */
	public static function registry() {
		$r = get_option( self::OPTION, array() );
		return is_array( $r ) ? $r : array();
	}

	/**
	 * Remember a stale folder.
	 *
	 * @param string $rel Folder relative to the cache root.
	 * @param int    $ts  Time.
	 */
	public static function register( $rel, $ts ) {
		if ( '' === (string) $rel ) {
			return;
		}
		$r         = self::registry();
		$r[ $rel ] = (int) $ts;
		if ( count( $r ) > 20000 ) {
			asort( $r );
			$r = array_slice( $r, -20000, null, true );
		}
		update_option( self::OPTION, $r, true );
	}

	/**
	 * Forget a folder (its stale copy was replaced).
	 *
	 * @param string $rel Folder.
	 */
	public static function unregister( $rel ) {
		$r = self::registry();
		if ( isset( $r[ $rel ] ) ) {
			unset( $r[ $rel ] );
			update_option( self::OPTION, $r, true );
		}
	}

	/**
	 * Forget everything.
	 */
	public static function clear() {
		delete_option( self::OPTION );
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
		$r       = self::registry();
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
		if ( $changed ) {
			if ( $r ) {
				update_option( self::OPTION, $r, true );
			} else {
				delete_option( self::OPTION );
			}
		}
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
	 */
	public static function maybe_sweep() {
		$r = self::registry(); // Autoloaded: no extra query.
		if ( ! $r ) {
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
