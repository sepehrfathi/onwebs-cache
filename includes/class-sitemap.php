<?php
/**
 * URL discovery from XML sitemaps (Rank Math, Yoast or the WordPress core sitemap).
 *
 * Runs only from the daily cron or WP-CLI, never during a visitor request.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sitemap reader (no libxml needed).
 */
final class OnWebs_Cache_Sitemap {

	const MAX_FILES = 50;

	/**
	 * Index URLs to try, best first.
	 *
	 * @return string[]
	 */
	public static function index_urls() {
		$seo  = home_url( '/sitemap_index.xml' );
		$core = home_url( '/wp-sitemap.xml' );
		$list = ( defined( 'WPSEO_VERSION' ) || class_exists( 'RankMath' ) ) ? array( $seo, $core ) : array( $core, $seo );
		return $list;
	}

	/**
	 * Every <loc> in an XML document.
	 *
	 * @param string $xml XML.
	 * @return string[]
	 */
	public static function parse_locs( $xml ) {
		if ( ! preg_match_all( '#<loc>\s*(?:<!\[CDATA\[)?\s*(.*?)\s*(?:\]\]>)?\s*</loc>#is', (string) $xml, $m ) ) {
			return array();
		}
		return array_values(
			array_filter(
				array_map(
					function ( $u ) {
						return trim( html_entity_decode( $u, ENT_QUOTES | ENT_XML1, 'UTF-8' ) );
					},
					$m[1]
				),
				'strlen'
			)
		);
	}

	/**
	 * Whether an XML document is a sitemap index.
	 *
	 * @param string $xml XML.
	 * @return bool
	 */
	public static function is_index( $xml ) {
		return false !== stripos( (string) $xml, '<sitemapindex' );
	}

	/**
	 * Keep cacheable page URLs of this site only.
	 *
	 * @param string[] $urls URLs.
	 * @return string[]
	 */
	public static function filter_urls( array $urls ) {
		$out = array();
		foreach ( $urls as $url ) {
			$p = wp_parse_url( $url );
			if ( empty( $p['host'] ) || ! empty( $p['query'] ) || ! empty( $p['fragment'] ) ) {
				continue;
			}
			$host = strtolower( $p['host'] ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
			if ( ! OnWebs_Cache_Rules::request_host_allowed( $host ) ) {
				continue;
			}
			$path = isset( $p['path'] ) ? $p['path'] : '/';
			if ( '/' !== substr( $path, -1 ) || preg_match( '/\.(xml|xsl|txt|gz)$/i', $path ) ) {
				continue;
			}
			if ( OnWebs_Cache_Rules::uri_excluded( rawurldecode( $path ) ) ) {
				continue;
			}
			$out[ $url ] = true;
		}
		return array_keys( $out );
	}

	/**
	 * Whether a child sitemap URL belongs to this site.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function own_sitemap( $url ) {
		$p = wp_parse_url( (string) $url );
		if ( empty( $p['host'] ) || ( isset( $p['scheme'] ) && ! in_array( strtolower( $p['scheme'] ), array( 'http', 'https' ), true ) ) ) {
			return false;
		}
		return OnWebs_Cache_Rules::request_host_allowed( strtolower( $p['host'] ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) );
	}

	/**
	 * Fetch one sitemap file through the loopback ('' on failure).
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function get( $url ) {
		$res = OnWebs_Cache_Rebuild::fetch(
			$url,
			array(
				'timeout' => 15,
				'rebuild' => false,
				'accept'  => 'application/xml,text/xml',
			)
		);
		return ( $res['ok'] && false !== stripos( $res['body'], '<loc>' ) ) ? $res['body'] : '';
	}

	/**
	 * Page URLs listed in the site's sitemaps.
	 *
	 * @param int $limit Maximum URLs.
	 * @return string[]
	 */
	public static function urls( $limit = 3000 ) {
		$found = array();
		$todo  = array();
		$first = '';
		foreach ( self::index_urls() as $index ) {
			$res = self::get( $index );
			if ( '' !== $res ) {
				$todo[] = $index;
				$first  = $res;
				break;
			}
		}
		$done = array();
		/**
		 * Seconds the sitemap read may take in total (it runs inside the daily cron).
		 *
		 * @param int $seconds Seconds.
		 */
		$until = microtime( true ) + max( 5, (int) apply_filters( 'onwebs_cache_sitemap_budget', 90 ) );
		while ( $todo && count( $done ) < self::MAX_FILES && count( $found ) < $limit && microtime( true ) < $until ) {
			$file = array_shift( $todo );
			if ( isset( $done[ $file ] ) ) {
				continue;
			}
			$done[ $file ] = true;
			$body          = '' !== $first ? $first : self::get( $file );
			$first         = '';
			$locs          = self::parse_locs( $body );
			if ( self::is_index( $body ) ) {
				foreach ( $locs as $child ) {
					if ( self::own_sitemap( $child ) ) {
						$todo[] = $child; // Child sitemaps on other hosts (CDN, injected) are never fetched.
					}
				}
				continue;
			}
			foreach ( self::filter_urls( $locs ) as $u ) {
				$found[ $u ] = true;
			}
		}
		/**
		 * URLs discovered from sitemaps.
		 *
		 * @param string[] $urls URLs.
		 */
		$urls = (array) apply_filters( 'onwebs_cache_sitemap_urls', array_keys( $found ) );
		return array_slice( array_values( array_filter( $urls, 'is_string' ) ), 0, max( 0, (int) $limit ) );
	}
}
