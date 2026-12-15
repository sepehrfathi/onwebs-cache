<?php
/**
 * Cache files on disk.
 *
 * Layout: {ONWEBS_CACHE_DIR}/{host}/{decoded/url/path}/index.html
 * The web server maps a request to that file with the rules in .htaccess.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * File operations for the page cache.
 */
final class OnWebs_Cache_Storage {

	const FILE = 'index.html';

	/**
	 * Create the cache folder and its protective .htaccess.
	 */
	public static function ensure_dir() {
		if ( ! is_dir( ONWEBS_CACHE_DIR ) ) {
			wp_mkdir_p( ONWEBS_CACHE_DIR );
		}
		$rules = "# OnWebs Cache - served pages\n"
			. "Options -Indexes\n"
			. "AddDefaultCharset UTF-8\n"
			. "<IfModule mod_mime.c>\n\tAddType text/html .html\n</IfModule>\n"
			. "<IfModule mod_headers.c>\n"
			. "\tHeader set X-OnWebs-Cache \"HIT\"\n"
			. "\tHeader set Cache-Control \"no-cache, must-revalidate, max-age=0\"\n"
			. "\tHeader unset Pragma\n"
			. "</IfModule>\n"
			. "<FilesMatch \"\\.(tmp|php)$\">\n\tRequire all denied\n</FilesMatch>\n";
		$file  = ONWEBS_CACHE_DIR . '/.htaccess';
		if ( ! is_file( $file ) || file_get_contents( $file ) !== $rules ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			@file_put_contents( $file, $rules ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		}
		if ( ! is_file( ONWEBS_CACHE_DIR . '/index.php' ) ) {
			@file_put_contents( ONWEBS_CACHE_DIR . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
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
		return preg_match( '/^[a-z0-9.\-]+(:\d+)?$/', $host ) ? $host : false;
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
		if ( false !== strpos( $path, '..' ) || false !== strpos( $path, "\0" ) || false !== strpos( $path, '\\' ) || false !== strpos( $path, '//' ) || strlen( $path ) > 700 ) {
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
	 * Write a page atomically.
	 *
	 * @param string $dir  Folder from dir_for().
	 * @param string $html Page.
	 * @return bool
	 */
	public static function write( $dir, $html ) {
		self::ensure_dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$tmp = $dir . '/' . self::FILE . '.' . getmypid() . '.' . wp_rand( 1000, 9999 ) . '.tmp';
		if ( false === @file_put_contents( $tmp, $html, LOCK_EX ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			return false;
		}
		if ( ! @rename( $tmp, $dir . '/' . self::FILE ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			return false;
		}
		return true;
	}

	/**
	 * Delete the cached page of one URL.
	 *
	 * @param string $url       URL.
	 * @param bool   $recursive Also delete every page below it (archive pagination, ...).
	 * @return bool Whether something was deleted.
	 */
	public static function purge_url( $url, $recursive = false ) {
		$dir = self::dir_for_url( $url );
		if ( ! $dir ) {
			return false;
		}
		$deleted = false;
		// Same page under www. and without it.
		$parts = wp_parse_url( $url );
		$host  = strtolower( $parts['host'] );
		$alt   = 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : 'www.' . $host;
		$dirs  = array( $dir );
		$alt_d = self::dir_for( $alt, isset( $parts['path'] ) ? $parts['path'] : '/' );
		if ( $alt_d ) {
			$dirs[] = $alt_d;
		}
		foreach ( $dirs as $d ) {
			// Never recurse from a host root: that would be "purge all" for the host.
			$is_host_root = 1 === substr_count( substr( $d, strlen( ONWEBS_CACHE_DIR ) ), '/' );
			if ( $recursive && ! $is_host_root && is_dir( $d ) ) {
				$deleted = self::delete_tree( $d, true ) || $deleted;
			} elseif ( is_file( $d . '/' . self::FILE ) ) {
				$deleted = @unlink( $d . '/' . self::FILE ) || $deleted; // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			}
		}
		return $deleted;
	}

	/**
	 * Delete every cached page.
	 */
	public static function purge_all() {
		if ( ! is_dir( ONWEBS_CACHE_DIR ) ) {
			return;
		}
		foreach ( (array) glob( ONWEBS_CACHE_DIR . '/*', GLOB_ONLYDIR ) as $host_dir ) {
			self::delete_tree( $host_dir, false );
		}
	}

	/**
	 * Delete index.html files under a folder (and empty folders).
	 *
	 * @param string $dir        Folder.
	 * @param bool   $keep_root  Keep the folder itself.
	 * @return bool Whether a page was deleted.
	 */
	private static function delete_tree( $dir, $keep_root ) {
		$deleted = false;
		if ( ! is_dir( $dir ) || 0 !== strpos( wp_normalize_path( $dir ), wp_normalize_path( ONWEBS_CACHE_DIR ) . '/' ) ) {
			return false;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			if ( $f->isDir() ) {
				@rmdir( $f->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- only succeeds when empty.
			} elseif ( self::FILE === $f->getFilename() || '.tmp' === substr( $f->getFilename(), -4 ) ) {
				$deleted = @unlink( $f->getPathname() ) || $deleted; // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			}
		}
		if ( ! $keep_root ) {
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		}
		return $deleted;
	}

	/**
	 * Delete pages older than $max_age seconds.
	 *
	 * @param int $max_age Seconds.
	 * @return string[] URLs of the deleted pages.
	 */
	public static function expire( $max_age ) {
		$urls = array();
		if ( ! is_dir( ONWEBS_CACHE_DIR ) ) {
			return $urls;
		}
		$limit = time() - (int) $max_age;
		$base  = wp_normalize_path( ONWEBS_CACHE_DIR ) . '/';
		$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( ONWEBS_CACHE_DIR, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( ! $f->isFile() ) {
				continue;
			}
			$name = $f->getFilename();
			if ( '.tmp' === substr( $name, -4 ) && $f->getMTime() < time() - 300 ) {
				@unlink( $f->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
				continue;
			}
			if ( self::FILE === $name && $f->getMTime() < $limit ) {
				$rel = substr( wp_normalize_path( dirname( $f->getPathname() ) ), strlen( $base ) );
				if ( @unlink( $f->getPathname() ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
					$urls[] = self::url_from_rel( $rel );
				}
			}
		}
		return array_filter( $urls );
	}

	/**
	 * URL of a cache folder relative to ONWEBS_CACHE_DIR ("host/a/b").
	 *
	 * @param string $rel Relative folder.
	 * @return string
	 */
	private static function url_from_rel( $rel ) {
		$pos  = strpos( $rel, '/' );
		$host = false === $pos ? $rel : substr( $rel, 0, $pos );
		$path = false === $pos ? '/' : substr( $rel, $pos ) . '/';
		$segs = array_map( 'rawurlencode', explode( '/', trim( $path, '/' ) ) );
		$path = '/' . implode( '/', $segs ) . ( '' === trim( $path, '/' ) ? '' : '/' );
		$scheme = wp_parse_url( home_url(), PHP_URL_SCHEME );
		return ( $scheme ? $scheme : 'https' ) . '://' . $host . $path;
	}

	/**
	 * Count and size of cached pages.
	 *
	 * @return array{pages:int,bytes:int,oldest:int}
	 */
	public static function stats() {
		$stats = array(
			'pages'  => 0,
			'bytes'  => 0,
			'oldest' => 0,
		);
		if ( ! is_dir( ONWEBS_CACHE_DIR ) ) {
			return $stats;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( ONWEBS_CACHE_DIR, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( $f->isFile() && self::FILE === $f->getFilename() ) {
				++$stats['pages'];
				$stats['bytes'] += $f->getSize();
				$m               = $f->getMTime();
				if ( ! $stats['oldest'] || $m < $stats['oldest'] ) {
					$stats['oldest'] = $m;
				}
			}
		}
		return $stats;
	}

	/**
	 * Whether a URL currently has a cached page.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function has( $url ) {
		$dir = self::dir_for_url( $url );
		return $dir && is_file( $dir . '/' . self::FILE );
	}
}
