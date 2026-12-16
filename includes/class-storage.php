<?php
/**
 * Cache files on disk.
 *
 * Layout: {ONWEBS_CACHE_DIR}/{host}/{decoded/url/path}/index.html
 * plus, next to it, index.html.gz (precompressed), index-stale.html(.gz) (the previous copy
 * served while a purged page is rebuilt), index-mobile*.html (optional mobile copy) and a
 * ".purged" marker holding the time of the last purge of that folder.
 * The web server maps a request to those files with the rules in .htaccess or the nginx snippet.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * File operations for the page cache.
 */
final class OnWebs_Cache_Storage {

	const FILE       = 'index.html';
	const PURGED     = '.purged';
	const PURGED_ALL = '.purged-all';
	const ERROR      = 'onwebs_cache_write_error';

	/**
	 * Rules of the cache folder's own .htaccess.
	 *
	 * @return string
	 */
	public static function dir_htaccess() {
		return "# OnWebs Cache - served pages\n"
			. "Options -Indexes\n"
			. "AddDefaultCharset UTF-8\n"
			. "<IfModule mod_mime.c>\n"
			. "\tAddType text/html .html\n"
			. "\tAddEncoding gzip .gz\n"
			. "\t<FilesMatch \"\\.html\\.gz$\">\n"
			. "\t\tForceType text/html\n"
			. "\t</FilesMatch>\n"
			. "</IfModule>\n"
			. "<IfModule mod_setenvif.c>\n"
			. "\tSetEnvIfNoCase Request_URI \"\\.gz$\" no-gzip=1\n"
			. "</IfModule>\n"
			. "<IfModule mod_headers.c>\n"
			. "\tHeader set X-OnWebs-Cache \"HIT\"\n"
			. "\t<FilesMatch \"-stale\\.html(\\.gz)?$\">\n"
			. "\t\tHeader set X-OnWebs-Cache \"STALE\"\n"
			. "\t</FilesMatch>\n"
			. "\tHeader set Cache-Control \"no-cache, must-revalidate, max-age=0\"\n"
			. "\tHeader append Vary \"Accept-Encoding\"\n"
			. "\tHeader unset Pragma\n"
			. "</IfModule>\n"
			. "<FilesMatch \"(\\.(tmp|php)$|^\\.)\">\n"
			. "\tRequire all denied\n"
			. "</FilesMatch>\n";
	}

	/**
	 * Create the cache folder and its protective .htaccess (written only when it differs).
	 */
	public static function ensure_dir() {
		if ( ! is_dir( ONWEBS_CACHE_DIR ) ) {
			$parent = dirname( ONWEBS_CACHE_DIR );
			$fresh  = ! is_dir( $parent );
			wp_mkdir_p( ONWEBS_CACHE_DIR );
			// Created by root (WP-CLI): give it to the owner of wp-content (the web server user).
			if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() && defined( 'WP_CONTENT_DIR' ) && is_dir( WP_CONTENT_DIR ) ) {
				$uid = (int) @fileowner( WP_CONTENT_DIR ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$gid = (int) @filegroup( WP_CONTENT_DIR ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( $uid > 0 ) {
					foreach ( $fresh ? array( $parent, ONWEBS_CACHE_DIR ) : array( ONWEBS_CACHE_DIR ) as $d ) {
						@chown( $d, $uid ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
						@chgrp( $d, $gid ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
					}
					clearstatcache();
				}
			}
		}
		if ( ! is_writable( ONWEBS_CACHE_DIR ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return;
		}
		$rules = self::dir_htaccess();
		$file  = ONWEBS_CACHE_DIR . '/.htaccess';
		if ( ! is_file( $file ) || file_get_contents( $file ) !== $rules ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			$new = ! is_file( $file );
			if ( @file_put_contents( $file, $rules ) && $new ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
				self::fix_owner( $file );
			}
		}
		if ( ! is_file( ONWEBS_CACHE_DIR . '/index.php' ) ) {
			if ( @file_put_contents( ONWEBS_CACHE_DIR . '/index.php', "<?php\n// Silence is golden.\n" ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
				self::fix_owner( ONWEBS_CACHE_DIR . '/index.php' );
			}
		}
	}

	/**
	 * Normalise a host name; false when unsafe.
	 *
	 * @param string $host Host.
	 * @return string|false
	 */
	public static function clean_host( $host ) {
		$host = strtolower( (string) $host );
		return preg_match( '/^[a-z0-9.\-]+(:\d+)?$/', $host ) && false === strpos( $host, '..' ) ? $host : false;
	}

	/**
	 * Decoded URL path that always starts and ends with "/"; false when unsafe.
	 *
	 * @param string $path Raw or decoded path.
	 * @return string|false
	 */
	public static function clean_path( $path ) {
		$path = rawurldecode( (string) $path );
		if ( '' === $path || '/' !== $path[0] ) {
			$path = '/' . $path;
		}
		if ( '/' !== substr( $path, -1 ) ) {
			$path .= '/';
		}
		if ( false !== strpos( $path, '..' ) || false !== strpos( $path, "\0" ) || false !== strpos( $path, '\\' ) || false !== strpos( $path, '//' ) || false !== strpos( $path, '?' ) || strlen( $path ) > 700 ) {
			return false;
		}
		return $path;
	}

	/**
	 * Cache folder of a host + path.
	 *
	 * @param string $host Host.
	 * @param string $path URL path.
	 * @return string|false
	 */
	public static function dir_for( $host, $path ) {
		$host = self::clean_host( $host );
		$path = self::clean_path( $path );
		if ( ! $host || ! $path ) {
			return false;
		}
		return ONWEBS_CACHE_DIR . '/' . $host . rtrim( $path, '/' );
	}

	/**
	 * Cache folder of a full URL.
	 *
	 * @param string $url URL.
	 * @return string|false
	 */
	public static function dir_for_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( empty( $parts['host'] ) ) {
			return false;
		}
		$host = $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		return self::dir_for( $host, isset( $parts['path'] ) ? $parts['path'] : '/' );
	}

	/**
	 * Folder relative to ONWEBS_CACHE_DIR ("host/a/b").
	 *
	 * @param string $dir Absolute folder.
	 * @return string
	 */
	public static function rel( $dir ) {
		$base = wp_normalize_path( ONWEBS_CACHE_DIR ) . '/';
		$dir  = wp_normalize_path( $dir );
		return 0 === strpos( $dir . '/', $base ) ? (string) substr( $dir, strlen( $base ) ) : '';
	}

	/**
	 * Purge time recorded for a folder (0 = never).
	 *
	 * @param string $dir Folder.
	 * @return float
	 */
	public static function purged_at( $dir ) {
		$t = 0.0;
		foreach ( array( $dir . '/' . self::PURGED, ONWEBS_CACHE_DIR . '/' . self::PURGED_ALL ) as $f ) {
			if ( is_file( $f ) ) {
				$v = (float) @file_get_contents( $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
				if ( $v <= 0 ) {
					clearstatcache( true, $f );
					$v = (float) @filemtime( $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				}
				$t = max( $t, $v );
			}
		}
		return $t;
	}

	/**
	 * Write a purge marker.
	 *
	 * @param string $file Marker path.
	 */
	private static function mark( $file ) {
		$new = ! file_exists( $file );
		if ( false === @file_put_contents( $file, sprintf( '%.6F', microtime( true ) ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			self::note_error( 'cannot write purge marker ' . self::rel( dirname( $file ) ) . '/' . basename( $file ) );
		} elseif ( $new ) {
			self::fix_owner( $file );
		}
	}

	/**
	 * Owner (uid, gid) of the cache root, or null when unknown.
	 *
	 * @return int[]|null
	 */
	private static function root_owner() {
		static $owner = null;
		if ( null === $owner && is_dir( ONWEBS_CACHE_DIR ) ) {
			$uid = @fileowner( ONWEBS_CACHE_DIR ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$gid = @filegroup( ONWEBS_CACHE_DIR ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false !== $uid && false !== $gid ) {
				$owner = array( (int) $uid, (int) $gid );
			}
		}
		return $owner;
	}

	/**
	 * Whether this process runs as another user than the owner of the cache folder
	 * (e.g. WP-CLI run as root while PHP-FPM runs as www-data).
	 *
	 * @return bool
	 */
	public static function foreign_user() {
		if ( ! function_exists( 'posix_geteuid' ) ) {
			return false;
		}
		$owner = self::root_owner();
		return null !== $owner && posix_geteuid() !== $owner[0];
	}

	/**
	 * Hand a file or folder created by root (WP-CLI, system timer) over to the owner of the
	 * cache folder, so the PHP-FPM user can still replace it.
	 *
	 * @param string $path Path.
	 */
	private static function fix_owner( $path ) {
		if ( ! self::foreign_user() ) {
			return;
		}
		$owner = self::root_owner();
		if ( 0 === posix_geteuid() ) {
			@chown( $path, $owner[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			@chgrp( $path, $owner[1] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		} else {
			// Another non-root user cannot chown: at least let the owner write to it.
			@chmod( $path, is_dir( $path ) ? 0777 : 0666 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		}
	}

	/**
	 * Create a cache folder (and missing parents) owned like the cache root.
	 *
	 * @param string $dir Folder inside ONWEBS_CACHE_DIR.
	 * @return bool
	 */
	private static function make_dir( $dir ) {
		if ( is_dir( $dir ) ) {
			return true;
		}
		$missing = array();
		$d       = $dir;
		while ( '' !== $d && ! is_dir( $d ) && strlen( $d ) > strlen( ONWEBS_CACHE_DIR ) ) {
			$missing[] = $d;
			$d         = dirname( $d );
		}
		if ( ! wp_mkdir_p( $dir ) ) {
			self::note_error( 'cannot create folder ' . self::rel( $dir ) );
			return false;
		}
		foreach ( array_reverse( $missing ) as $m ) {
			self::fix_owner( $m );
		}
		return true;
	}

	/**
	 * Remember (at most once an hour) that the cache folder could not be written.
	 *
	 * @param string $what Message.
	 */
	public static function note_error( $what ) {
		static $done = false;
		if ( $done || ! function_exists( 'get_transient' ) ) {
			return;
		}
		$done = true;
		if ( ! get_transient( self::ERROR ) ) {
			set_transient(
				self::ERROR,
				array(
					'time' => time(),
					'what' => (string) $what,
				),
				HOUR_IN_SECONDS
			);
			if ( function_exists( 'error_log' ) ) {
				error_log( 'OnWebs Cache: ' . $what ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
		}
	}

	/**
	 * Last write problem (null when none in the last hour).
	 *
	 * @return array|null array( 'time' => int, 'what' => string ).
	 */
	public static function last_error() {
		$e = function_exists( 'get_transient' ) ? get_transient( self::ERROR ) : false;
		return is_array( $e ) ? $e : null;
	}

	/**
	 * Check that the web server user can write the cache folder.
	 *
	 * @return string '' when fine, otherwise the problem.
	 */
	public static function writable_problem() {
		if ( ! is_dir( ONWEBS_CACHE_DIR ) ) {
			self::ensure_dir();
		}
		if ( ! is_dir( ONWEBS_CACHE_DIR ) ) {
			return 'the cache folder ' . ONWEBS_CACHE_DIR . ' does not exist and cannot be created';
		}
		if ( ! is_writable( ONWEBS_CACHE_DIR ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return 'the cache folder ' . ONWEBS_CACHE_DIR . ' is not writable';
		}
		$probe = ONWEBS_CACHE_DIR . '/.probe-' . getmypid() . '.tmp';
		if ( false === @file_put_contents( $probe, '1' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			return 'a test file could not be written in ' . ONWEBS_CACHE_DIR;
		}
		@unlink( $probe ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		if ( function_exists( 'posix_geteuid' ) && self::foreign_user() ) {
			$owner = self::root_owner();
			return sprintf( 'this process runs as uid %d but the cache folder belongs to uid %d: run WP-CLI as the web server user (sudo -u ...)', posix_geteuid(), $owner[0] );
		}
		return '';
	}

	/**
	 * Latest purge time that concerns a folder: its own marker, the purge-all marker and, for a
	 * /page/N/ folder, the marker of its listing (a purge of the listing covers pagination folders
	 * that did not exist yet when it ran).
	 *
	 * @param string $dir Folder.
	 * @return float
	 */
	public static function purged_at_for_build( $dir ) {
		$t     = self::purged_at( $dir );
		$pbase = self::pagination_base();
		if ( preg_match( '#^(.+)/' . preg_quote( $pbase, '#' ) . '/\d+$#', $dir, $m ) && is_file( $m[1] . '/' . self::PURGED ) ) {
			$t = max( $t, self::purged_at( $m[1] ) );
		}
		return $t;
	}

	/**
	 * Pagination base ("page").
	 *
	 * @return string
	 */
	private static function pagination_base() {
		$base = 'pagination_base';
		return isset( $GLOBALS['wp_rewrite'] ) && is_object( $GLOBALS['wp_rewrite'] ) && ! empty( $GLOBALS['wp_rewrite']->$base ) ? (string) $GLOBALS['wp_rewrite']->$base : 'page';
	}

	/**
	 * A build was overtaken by a purge: rebuild it again (right after this request when possible).
	 *
	 * @param string $rel Folder relative to the cache root.
	 */
	private static function requeue( $rel ) {
		$url = self::url_from_rel( $rel );
		if ( class_exists( 'OnWebs_Cache_Rebuild' ) && function_exists( 'add_action' ) ) {
			OnWebs_Cache_Rebuild::schedule( $url, 0, true );
		} elseif ( class_exists( 'OnWebs_Cache_Queue' ) ) {
			OnWebs_Cache_Queue::add( array( $url ), OnWebs_Cache_Queue::P_URGENT );
		}
	}

	/**
	 * Write a page atomically (plus its .gz) and drop the stale copy.
	 *
	 * The write is discarded when the folder (or the whole cache) was purged after the
	 * build started: the HTML may show an old price or stock. The purge check runs again after
	 * the file is in place, so a purge that lands while the file is written is not lost either.
	 * The URL is rebuilt again.
	 *
	 * @param string $dir         Folder from dir_for().
	 * @param string $html        Page.
	 * @param float  $build_start Time the build started (REQUEST_TIME_FLOAT); 0 = skip the check.
	 * @param bool   $mobile      Mobile copy.
	 * @return bool
	 */
	public static function write( $dir, $html, $build_start = 0.0, $mobile = false ) {
		$rel = self::rel( $dir );
		if ( '' === $rel ) {
			return false;
		}
		$host = strtok( $rel, '/' );
		if ( class_exists( 'OnWebs_Cache_Rules' ) && function_exists( 'home_url' ) && ! OnWebs_Cache_Rules::request_host_allowed( $host ) ) {
			return false;
		}
		if ( ! is_file( ONWEBS_CACHE_DIR . '/.htaccess' ) ) {
			self::ensure_dir();
		}
		if ( ! self::make_dir( $dir ) ) {
			return false;
		}
		$build_start = (float) $build_start;
		if ( $build_start > 0 && self::purged_at_for_build( $dir ) >= $build_start ) {
			self::requeue( $rel );
			return false;
		}
		$name  = OnWebs_Cache_Rules::file_name( false, $mobile );
		$stale = OnWebs_Cache_Rules::file_name( true, $mobile );
		$uniq  = getmypid() . '.' . uniqid( '', true );
		$tmp   = $dir . '/' . $name . '.' . $uniq . '.tmp';
		if ( false === @file_put_contents( $tmp, $html ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			self::note_error( 'cannot write ' . $rel . '/' . $name );
			return false;
		}
		self::fix_owner( $tmp );
		$gz_ok = false;
		if ( OnWebs_Cache_Config::get( 'gzip_files' ) && function_exists( 'gzencode' ) ) {
			$gz     = gzencode( $html, 6 );
			$gz_tmp = $dir . '/' . $name . '.gz.' . $uniq . '.tmp';
			if ( false !== $gz && false !== @file_put_contents( $gz_tmp, $gz ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
				self::fix_owner( $gz_tmp );
				$gz_ok = @rename( $gz_tmp, $dir . '/' . $name . '.gz' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			}
			if ( ! $gz_ok ) {
				@unlink( $gz_tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			}
		}
		if ( ! $gz_ok && is_file( $dir . '/' . $name . '.gz' ) ) {
			@unlink( $dir . '/' . $name . '.gz' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- never serve an old .gz next to a new .html.
		}
		if ( ! @rename( $tmp, $dir . '/' . $name ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			self::note_error( 'cannot rename into ' . $rel . '/' . $name );
			return false;
		}
		// A purge may have landed between the check above and the rename: the file just put in
		// place would then hide the purge (its mtime is newer than the purge time).
		if ( $build_start > 0 && self::purged_at_for_build( $dir ) >= $build_start ) {
			if ( self::has_stale( $dir ) || ! OnWebs_Cache_Config::get( 'stale_serve' ) ) {
				self::unlink_pair( $dir . '/' . $name );
			} else {
				// Nothing else to show: keep this pre-purge copy as the stale copy.
				if ( is_file( $dir . '/' . $name . '.gz' ) ) {
					@rename( $dir . '/' . $name . '.gz', $dir . '/' . $stale . '.gz' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
				}
				@rename( $dir . '/' . $name, $dir . '/' . $stale ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
				if ( class_exists( 'OnWebs_Cache_Stale' ) && is_file( $dir . '/' . $stale ) ) {
					OnWebs_Cache_Stale::register( $rel, time() );
				}
			}
			self::requeue( $rel );
			return false;
		}
		$dropped = false;
		foreach ( array( $stale . '.gz', $stale ) as $f ) {
			if ( is_file( $dir . '/' . $f ) ) {
				@unlink( $dir . '/' . $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
				$dropped = true;
			}
		}
		if ( $dropped && class_exists( 'OnWebs_Cache_Stale' ) && ! self::has_stale( $dir ) ) {
			OnWebs_Cache_Stale::unregister( $rel );
		}
		return true;
	}

	/**
	 * Whether a folder still holds a stale copy.
	 *
	 * @param string $dir Folder.
	 * @return bool
	 */
	public static function has_stale( $dir ) {
		return is_file( $dir . '/' . OnWebs_Cache_Rules::file_name( true, false ) ) || is_file( $dir . '/' . OnWebs_Cache_Rules::file_name( true, true ) );
	}

	/**
	 * Folders to purge for a URL: the URL itself, and in "pages" mode its /page/N/ subtree.
	 * The same path under the www / non-www twin host is included.
	 *
	 * @param string $url  URL.
	 * @param string $mode 'page' or 'pages'.
	 * @return string[]
	 */
	private static function target_dirs( $url, $mode ) {
		$parts = wp_parse_url( (string) $url );
		if ( empty( $parts['host'] ) ) {
			return array();
		}
		$path = isset( $parts['path'] ) ? $parts['path'] : '/';
		$port = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$host = strtolower( $parts['host'] );
		$alt  = 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : 'www.' . $host;
		$out  = array();
		foreach ( array( $host . $port, $alt . $port ) as $h ) {
			$d = self::dir_for( $h, $path );
			if ( ! $d ) {
				continue;
			}
			$out[] = $d;
			$pbase = self::pagination_base();
			if ( 'pages' === $mode && is_dir( $d . '/' . $pbase ) ) {
				foreach ( (array) glob( $d . '/' . $pbase . '/*', GLOB_ONLYDIR ) as $sub ) {
					if ( preg_match( '/^\d+$/', basename( $sub ) ) ) {
						$out[] = $sub;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Purge the cached page of one URL.
	 *
	 * With stale serving on, the current copy becomes index-stale.html (served while the page
	 * is rebuilt, at most "stale_max_minutes"); otherwise it is deleted.
	 *
	 * @param string      $url   URL.
	 * @param string|bool $mode  'page' (default) or 'pages' (also its /page/N/ pagination). true = 'pages'.
	 * @param bool|null   $stale Keep a stale copy; null = the "stale_serve" setting, false = delete
	 *                           (pages that are gone: unpublished, trashed, renamed).
	 * @return string[] URLs whose folder held a page (fresh or stale): they need a rebuild.
	 */
	public static function purge_url( $url, $mode = 'page', $stale = null ) {
		if ( true === $mode ) {
			$mode = 'pages';
		} elseif ( 'pages' !== $mode ) {
			$mode = 'page';
		}
		$gone  = false === $stale;
		$stale = null === $stale ? (bool) OnWebs_Cache_Config::get( 'stale_serve' ) : (bool) $stale;
		$out   = array();
		$reg   = array();
		$now   = time();
		foreach ( self::target_dirs( $url, $mode ) as $i => $dir ) {
			if ( ! is_dir( $dir ) ) {
				// Not cached yet, but a build may be running: leave a marker so it is not stored.
				// Only for a page that will exist (a page that is gone needs no marker).
				if ( 0 !== $i || $gone || ! is_dir( ONWEBS_CACHE_DIR ) || ! OnWebs_Cache_Rules::request_host_allowed( (string) strtok( self::rel( $dir ), '/' ) ) || ! self::make_dir( $dir ) ) {
					continue;
				}
			}
			self::mark( $dir . '/' . self::PURGED );
			$r = self::retire_dir( $dir, $stale, $now );
			if ( $r['had'] ) {
				$out[] = self::url_from_rel( self::rel( $dir ) );
			}
			if ( $r['stale'] ) {
				$reg[] = self::rel( $dir );
			}
		}
		if ( $reg && class_exists( 'OnWebs_Cache_Stale' ) ) {
			OnWebs_Cache_Stale::register_many( $reg, $now );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Delete every copy (fresh and stale) of a URL that no longer exists or now redirects.
	 *
	 * @param string $url URL.
	 * @return bool Whether something was deleted.
	 */
	public static function delete_url( $url ) {
		$dir = self::dir_for_url( $url );
		if ( ! $dir || ! is_dir( $dir ) ) {
			return false;
		}
		$had = false;
		foreach ( array( false, true ) as $mobile ) {
			foreach ( array( false, true ) as $st ) {
				$f = $dir . '/' . OnWebs_Cache_Rules::file_name( $st, $mobile );
				if ( is_file( $f ) || is_file( $f . '.gz' ) ) {
					$had = true;
					self::unlink_pair( $f );
				}
			}
		}
		if ( $had ) {
			self::mark( $dir . '/' . self::PURGED );
		}
		return $had;
	}

	/**
	 * Turn the fresh copies of one folder into stale copies (or delete them).
	 *
	 * @param string $dir   Folder.
	 * @param bool   $stale Keep as stale.
	 * @param int    $now   Purge time.
	 * @return array{had:bool,stale:bool} had: a page (fresh, or a stale copy still waiting for its
	 *                                     rebuild) existed; stale: a stale copy must be registered.
	 */
	private static function retire_dir( $dir, $stale, $now ) {
		$had      = false;
		$register = false;
		foreach ( array( false, true ) as $mobile ) {
			$fresh = $dir . '/' . OnWebs_Cache_Rules::file_name( false, $mobile );
			$old   = $dir . '/' . OnWebs_Cache_Rules::file_name( true, $mobile );
			if ( ! is_file( $fresh ) ) {
				if ( is_file( $old ) ) {
					// Purged again before its rebuild finished: still needs an urgent rebuild.
					$had = true;
					if ( ! $stale ) {
						self::unlink_pair( $old );
					}
				}
				continue;
			}
			$had = true;
			if ( $stale ) {
				// The .gz first: a request between the two renames still finds a matching pair.
				if ( is_file( $fresh . '.gz' ) ) {
					@rename( $fresh . '.gz', $old . '.gz' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
					@touch( $old . '.gz', $now ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				} elseif ( is_file( $old . '.gz' ) ) {
					@unlink( $old . '.gz' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
				}
				if ( ! @rename( $fresh, $old ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
					self::note_error( 'cannot retire ' . self::rel( $dir ) );
				}
				@touch( $old, $now ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- rename keeps the old mtime; the stale age counts from the purge.
				$register = true;
			} else {
				self::unlink_pair( $fresh );
				self::unlink_pair( $old );
			}
		}
		return array(
			'had'   => $had,
			'stale' => $register,
		);
	}

	/**
	 * Delete a page file and its .gz (gzip first so the pair never mismatches).
	 *
	 * @param string $file HTML file.
	 */
	private static function unlink_pair( $file ) {
		foreach ( array( $file . '.gz', $file ) as $f ) {
			if ( is_file( $f ) ) {
				@unlink( $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			}
		}
	}

	/**
	 * Delete (or turn stale) every cached page.
	 *
	 * @param bool $as_stale Keep every page as a stale copy instead of deleting it.
	 * @param bool $marker   Write the ".purged-all" marker (pending builds are discarded).
	 */
	public static function purge_all( $as_stale = false, $marker = true ) {
		if ( ! is_dir( ONWEBS_CACHE_DIR ) ) {
			return;
		}
		if ( $marker ) {
			self::mark( ONWEBS_CACHE_DIR . '/' . self::PURGED_ALL );
		}
		if ( $as_stale ) {
			$now = time();
			$reg = array();
			foreach ( self::page_dirs() as $dir ) {
				$r = self::retire_dir( $dir, true, $now );
				if ( $r['stale'] ) {
					$reg[] = self::rel( $dir );
				}
			}
			if ( $reg && class_exists( 'OnWebs_Cache_Stale' ) ) {
				OnWebs_Cache_Stale::register_many( $reg, $now ); // One write, not one per page.
			}
			return;
		}
		foreach ( (array) glob( ONWEBS_CACHE_DIR . '/*', GLOB_ONLYDIR ) as $host_dir ) {
			self::delete_tree( $host_dir, false );
		}
		if ( class_exists( 'OnWebs_Cache_Stale' ) && function_exists( 'delete_option' ) ) {
			OnWebs_Cache_Stale::clear();
		}
	}

	/**
	 * Every folder holding a cached page file.
	 *
	 * @return string[]
	 */
	public static function page_dirs() {
		$dirs = array();
		if ( ! is_dir( ONWEBS_CACHE_DIR ) ) {
			return $dirs;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( ONWEBS_CACHE_DIR, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( $f->isFile() && preg_match( OnWebs_Cache_Rules::PAGE_FILE_REGEX, $f->getFilename() ) ) {
				$dirs[ dirname( $f->getPathname() ) ] = true;
			}
		}
		return array_keys( $dirs );
	}

	/**
	 * Delete the cached pages whose path is now excluded (after the exclusions changed).
	 *
	 * @return int Pages deleted.
	 */
	public static function purge_excluded() {
		$n = 0;
		foreach ( self::page_dirs() as $dir ) {
			$rel  = self::rel( $dir );
			$pos  = strpos( $rel, '/' );
			$path = '/' . ( false === $pos ? '' : trim( substr( $rel, $pos ), '/' ) . '/' );
			$path = '//' === $path ? '/' : $path;
			if ( OnWebs_Cache_Rules::uri_excluded( $path ) && self::delete_url( self::url_from_rel( $rel ) ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Delete page files, .gz, stale copies, temp files and markers under a folder (and empty folders).
	 *
	 * @param string $dir       Folder.
	 * @param bool   $keep_root Keep the folder itself.
	 * @return bool Whether a page was deleted.
	 */
	private static function delete_tree( $dir, $keep_root ) {
		$deleted = false;
		if ( ! is_dir( $dir ) || 0 !== strpos( wp_normalize_path( $dir ), wp_normalize_path( ONWEBS_CACHE_DIR ) . '/' ) ) {
			return false;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$name = $f->getFilename();
			if ( $f->isDir() ) {
				@rmdir( $f->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- only succeeds when empty.
			} elseif ( preg_match( OnWebs_Cache_Rules::PAGE_FILE_REGEX, $name ) || '.tmp' === substr( $name, -4 ) || self::PURGED === $name ) {
				$deleted = @unlink( $f->getPathname() ) || $deleted; // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			}
		}
		if ( ! $keep_root ) {
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		}
		return $deleted;
	}

	/**
	 * Walk the cache and report every fresh desktop page.
	 *
	 * @return array[] Each: array( 'url' => string, 'mtime' => int, 'dir' => string ).
	 */
	public static function pages() {
		$out = array();
		if ( ! is_dir( ONWEBS_CACHE_DIR ) ) {
			return $out;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( ONWEBS_CACHE_DIR, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( $f->isFile() && self::FILE === $f->getFilename() ) {
				$dir   = dirname( $f->getPathname() );
				$out[] = array(
					'url'   => self::url_from_rel( self::rel( $dir ) ),
					'mtime' => (int) $f->getMTime(),
					'dir'   => $dir,
				);
			}
		}
		return $out;
	}

	/**
	 * Delete temp files left by crashed builds (older than 5 minutes).
	 */
	public static function sweep_tmp() {
		if ( ! is_dir( ONWEBS_CACHE_DIR ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( ONWEBS_CACHE_DIR, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( $f->isFile() && '.tmp' === substr( $f->getFilename(), -4 ) && $f->getMTime() < time() - 300 ) {
				@unlink( $f->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			}
		}
	}

	/**
	 * Delete the fresh copy of a page (used when a lifespan is set and preloading is off).
	 *
	 * @param string $dir Folder.
	 */
	public static function delete_page( $dir ) {
		foreach ( array( false, true ) as $mobile ) {
			self::unlink_pair( $dir . '/' . OnWebs_Cache_Rules::file_name( false, $mobile ) );
		}
	}

	/**
	 * URL of a cache folder relative to ONWEBS_CACHE_DIR ("host/a/b").
	 *
	 * @param string $rel Relative folder.
	 * @return string
	 */
	public static function url_from_rel( $rel ) {
		$rel  = trim( (string) $rel, '/' );
		$pos  = strpos( $rel, '/' );
		$host = false === $pos ? $rel : substr( $rel, 0, $pos );
		$path = false === $pos ? '' : trim( substr( $rel, $pos ), '/' );
		$segs = '' === $path ? array() : array_map( 'rawurlencode', explode( '/', $path ) );
		$path = '/' . ( $segs ? implode( '/', $segs ) . '/' : '' );
		$scheme = wp_parse_url( home_url(), PHP_URL_SCHEME );
		return ( $scheme ? $scheme : 'https' ) . '://' . $host . $path;
	}

	/**
	 * Count and size of cached pages.
	 *
	 * @return array{pages:int,stale:int,bytes:int,oldest:int}
	 */
	public static function stats() {
		$stats = array(
			'pages'  => 0,
			'stale'  => 0,
			'bytes'  => 0,
			'oldest' => 0,
		);
		if ( ! is_dir( ONWEBS_CACHE_DIR ) ) {
			return $stats;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( ONWEBS_CACHE_DIR, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( ! $f->isFile() ) {
				continue;
			}
			$name = $f->getFilename();
			if ( ! preg_match( OnWebs_Cache_Rules::PAGE_FILE_REGEX, $name, $m ) ) {
				continue;
			}
			$stats['bytes'] += $f->getSize();
			if ( ! empty( $m[3] ) ) {
				continue; // .gz twin.
			}
			if ( ! empty( $m[2] ) ) {
				++$stats['stale'];
				continue;
			}
			++$stats['pages'];
			$t = $f->getMTime();
			if ( ! $stats['oldest'] || $t < $stats['oldest'] ) {
				$stats['oldest'] = $t;
			}
		}
		return $stats;
	}

	/**
	 * Modification time of a URL's fresh desktop copy (0 = not cached).
	 *
	 * @param string $url URL.
	 * @return int
	 */
	public static function mtime( $url ) {
		$dir = self::dir_for_url( $url );
		if ( ! $dir ) {
			return 0;
		}
		$file = $dir . '/' . self::FILE;
		clearstatcache( true, $file );
		return is_file( $file ) ? (int) filemtime( $file ) : 0;
	}

	/**
	 * Whether a URL currently has a fresh cached page.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function has( $url ) {
		return self::mtime( $url ) > 0;
	}
}
