<?php
/**
 * Self-contained tests for the pure logic (no WordPress needed).
 *
 * Run: php tests/run-tests.php
 *
 * @package OnWebs_Cache
 */

// phpcs:disable

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );
set_error_handler(
	function ( $no, $str, $file, $line ) {
		if ( ! ( error_reporting() & $no ) ) {
			return false; // Silenced with @.
		}
		throw new ErrorException( $str, 0, $no, $file, $line );
	}
);

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/owc-test-' . getmypid() . '/wp-content' );
define( 'ONWEBS_CACHE_DIR', WP_CONTENT_DIR . '/cache/onwebs-cache' );
define( 'ONWEBS_CACHE_VERSION', '1.1.0' );

// ---------------------------------------------------------------- WP stubs.
$GLOBALS['__options']  = array();
$GLOBALS['__filters']  = array();
$GLOBALS['__wc_pages'] = array();

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['__options'] ) ? $GLOBALS['__options'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
	if ( 'onwebs_cache_stale_index' === $name ) {
		$GLOBALS['__writes'] = isset( $GLOBALS['__writes'] ) ? $GLOBALS['__writes'] + 1 : 1;
		$GLOBALS['__autoload'][ $name ] = $autoload;
	}
	$GLOBALS['__options'][ $name ] = $value;
	return true;
}
function delete_option( $name ) {
	unset( $GLOBALS['__options'][ $name ] );
	return true;
}
function get_transient( $n ) {
	return get_option( '_t_' . $n );
}
function set_transient( $n, $v, $e = 0 ) {
	return update_option( '_t_' . $n, $v );
}
function delete_transient( $n ) {
	return delete_option( '_t_' . $n );
}
function wp_parse_args( $args, $defaults ) {
	return array_merge( $defaults, (array) $args );
}
function apply_filters( $tag, $value ) {
	return isset( $GLOBALS['__filters'][ $tag ] ) ? call_user_func( $GLOBALS['__filters'][ $tag ], $value ) : $value;
}
function do_action() {}
function add_action() {}
function remove_action() {}
function home_url( $path = '' ) {
	return 'https://boomshopp.com' . ( '' === $path ? '' : '/' . ltrim( $path, '/' ) );
}
function content_url() {
	return 'https://boomshopp.com/wp-content';
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
function wp_normalize_path( $p ) {
	return preg_replace( '#/+#', '/', str_replace( '\\', '/', $p ) );
}
function trailingslashit( $s ) {
	return rtrim( $s, '/\\' ) . '/';
}
function wp_mkdir_p( $d ) {
	return is_dir( $d ) || @mkdir( $d, 0777, true );
}
function wp_unslash( $v ) {
	return is_array( $v ) ? array_map( 'wp_unslash', $v ) : stripslashes( (string) $v );
}
function wp_slash( $v ) {
	return is_array( $v ) ? array_map( 'wp_slash', $v ) : ( is_string( $v ) ? addslashes( $v ) : $v );
}
function sanitize_textarea_field( $s ) {
	return trim( strip_tags( (string) $s ) );
}
function wp_cache_delete() {
	return true;
}
function is_wp_error( $x ) {
	return $x instanceof WP_Error;
}
class WP_Error {
	public $m;
	public function __construct( $c = '', $m = '' ) {
		$this->m = $m;
	}
	public function get_error_message() {
		return $this->m;
	}
}
function __( $s ) {
	return $s;
}
function wc_get_page_id( $page ) {
	return isset( $GLOBALS['__wc_pages'][ $page ] ) ? $GLOBALS['__wc_pages'][ $page ] : -1;
}
function get_permalink( $id ) {
	$map = array(
		10 => 'https://boomshopp.com/cart/',
		11 => 'https://boomshopp.com/checkout/',
		12 => 'https://boomshopp.com/my-account/',
		13 => 'https://boomshopp.com/%D8%B3%D8%A8%D8%AF-%D8%AE%D8%B1%DB%8C%D8%AF/', // "سبد-خرید"
	);
	return isset( $map[ $id ] ) ? $map[ $id ] : 'https://boomshopp.com/?p=' . $id;
}

require dirname( __DIR__ ) . '/includes/class-config.php';
require dirname( __DIR__ ) . '/includes/class-rules.php';
require dirname( __DIR__ ) . '/includes/class-storage.php';
require dirname( __DIR__ ) . '/includes/class-queue.php';
require dirname( __DIR__ ) . '/includes/class-stale.php';
require dirname( __DIR__ ) . '/includes/class-rebuild.php';
require dirname( __DIR__ ) . '/includes/class-sitemap.php';
require dirname( __DIR__ ) . '/includes/class-htaccess.php';
require dirname( __DIR__ ) . '/includes/class-nginx.php';
require dirname( __DIR__ ) . '/includes/class-cache.php';
require dirname( __DIR__ ) . '/includes/class-preload.php';
require dirname( __DIR__ ) . '/includes/class-migrate.php';

// ---------------------------------------------------------------- Mini test runner.
$GLOBALS['__pass'] = 0;
$GLOBALS['__fail'] = 0;
function ok( $cond, $name ) {
	if ( $cond ) {
		++$GLOBALS['__pass'];
	} else {
		++$GLOBALS['__fail'];
		echo "FAIL: $name\n";
	}
}
function eq( $a, $b, $name ) {
	ok( $a === $b, $name . ( $a === $b ? '' : ' (got ' . var_export( $a, true ) . ', want ' . var_export( $b, true ) . ')' ) );
}
function settings( array $s ) {
	$GLOBALS['__options']['onwebs_cache_settings'] = $s;
	OnWebs_Cache_Config::reset();
}
function rrmdir( $d ) {
	if ( ! is_dir( $d ) ) {
		return;
	}
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $d, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $f ) {
		$f->isDir() ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() );
	}
	rmdir( $d );
}
function server( $uri, $extra = array() ) {
	$qs = (string) parse_url( $uri, PHP_URL_QUERY );
	return array_merge(
		array(
			'REQUEST_METHOD' => 'GET',
			'REQUEST_URI'    => $uri,
			'QUERY_STRING'   => $qs,
			'HTTP_HOST'      => 'boomshopp.com',
		),
		$extra
	);
}

$GLOBALS['__wc_pages'] = array(
	'cart'      => 10,
	'checkout'  => 11,
	'myaccount' => 12,
);
class WooCommerce {} // "WooCommerce is active".

// ================================================================ 1. Bypass decision.
settings( array() );
$r = 'OnWebs_Cache_Cache::request_skip_reason';
eq( $r( server( '/' ), array() ), '', 'home is cacheable' );
eq( $r( server( '/product/x/' ), array( '_ga' ) ), '', 'analytics cookie does not bypass' );
eq( $r( server( '/product/x/' ), array( 'wordpress_logged_in_abc' ) ), 'cookie', 'logged-in bypasses' );
eq( $r( server( '/product/x/' ), array( 'wp-postpass_123' ) ), 'cookie', 'post password bypasses' );
eq( $r( server( '/product/x/' ), array( 'comment_author_x' ) ), 'cookie', 'comment author bypasses' );
eq( $r( server( '/product/x/' ), array( 'woocommerce_items_in_cart', 'wp_woocommerce_session_abc' ) ), OnWebs_Cache_Cache::SHOPPER_REASON, 'cart visitor: served but not stored' );
eq( $r( server( '/product/x/' ), array( 'foo' ) ), '', 'unrelated cookie ok' );
eq( $r( server( '/product/x/' ), array( 'pref_digits_xyz' ) ), 'cookie', 'digits substring of a name bypasses' );
eq( OnWebs_Cache_Rules::bypass_cookie_present( array( 'theme' ) ), false, 'cookie values are not checked in PHP' );
eq( $r( server( '/product/x/', array( 'REQUEST_METHOD' => 'POST' ) ), array() ), 'method', 'POST not stored' );
eq( $r( server( '/product/x/', array( 'REQUEST_METHOD' => 'HEAD' ) ), array() ), 'method', 'HEAD not stored' );
eq( $r( server( '/product/x/?utm_source=a&gclid=b' ), array() ), OnWebs_Cache_Cache::TRACKING_REASON, 'tracking params: served, never stored' );
eq( $r( server( '/product/x/' ), array( 'woocommerce_recently_viewed' ) ), OnWebs_Cache_Cache::PERSONAL_REASON, 'recently viewed cookie: served, never stored' );
eq( $r( server( '/product/x/?wd=1' ), array() ), 'query string', '?wd= stays uncached' );
eq( $r( server( '/product/x/?utm_source=a&color=red' ), array() ), 'query string', 'mixed params not cached' );
eq( $r( server( '/product/x' ), array() ), 'no trailing slash', 'no trailing slash' );
eq( $r( server( '/cart/' ), array() ), 'excluded path', 'cart excluded' );
eq( $r( server( '/checkout/order-received/5/' ), array() ), 'excluded path', 'checkout subpath excluded' );
eq( $r( server( '/my-account/orders/' ), array() ), 'excluded path', 'account excluded' );
eq( $r( server( '/wp-json/boompay-client/v1/return/' ), array() ), 'excluded path', 'boompay REST excluded' );
eq( $r( server( '/some/boompay_return/' ), array() ), 'excluded path', 'boompay_return excluded' );
eq( $r( server( '/wc-api/boompay/' ), array() ), 'excluded path', 'wc-api excluded' );
eq( $r( server( '/product/x/feed/' ), array() ), 'excluded path', 'feed excluded' );
eq( $r( server( '/wp-admin/' ), array() ), 'excluded path', 'wp-admin excluded' );
eq( $r( server( '/x.php/' ), array() ), 'excluded path', '.php excluded' );
eq( $r( server( '/', array( 'HTTP_HOST' => 'evil.example' ) ), array() ), 'unknown host', 'foreign host refused' );
eq( $r( server( '/', array( 'HTTP_HOST' => 'www.boomshopp.com' ) ), array() ), '', 'www twin allowed' );
eq( $r( server( '/', array( 'HTTP_HOST' => 'BoomShopp.com:443' ) ), array() ), '', 'host with :443 allowed' );

// Cart visitors off: cart cookies bypass (WooCommerce active).
settings( array( 'cache_cart_visitors' => 0 ) );
eq( $r( server( '/product/x/' ), array( 'woocommerce_items_in_cart' ) ), 'cookie', 'cache_cart_visitors=0: cart cookie bypasses' );
ok( false !== strpos( OnWebs_Cache_Rules::cookie_pattern(), 'woocommerce_cart_hash' ), 'cache_cart_visitors=0: pattern has cart cookies' );

// Always-bypass cookies survive the user deleting them.
settings( array( 'bypass_cookies' => 'my_cookie' ) );
$c = OnWebs_Cache_Rules::bypass_cookies();
ok( in_array( 'wordpress_logged_in', $c, true ) && in_array( 'my_cookie', $c, true ), 'always-bypass merged' );
ok( ! in_array( 'woocommerce_items_in_cart', $c, true ), 'cart cookies not bypassed by default' );

// Persian excluded path + regex.
settings(
	array(
		'exclude_paths' => "/لندینگ/\n/promo/",
		'exclude_regex' => "^/product/gift-\nbad regex here\n(unclosed",
	)
);
eq( $r( server( '/' . rawurlencode( 'لندینگ' ) . '/a/' ), array() ), 'excluded path', 'Persian excluded path (encoded request)' );
eq( $r( server( '/promo/x/' ), array() ), 'excluded path', 'exclude_paths' );
eq( $r( server( '/product/gift-card/' ), array() ), 'excluded path', 'exclude_regex' );
eq( $r( server( '/product/other/' ), array() ), '', 'regex does not over-match' );
eq( OnWebs_Cache_Config::regex_lines( "^/a\nbad regex\n(x\n\"q\"" ), array( '^/a' ), 'regex_lines validation' );

// WC page in Persian slug.
$GLOBALS['__wc_pages']['cart'] = 13;
settings( array() );
eq( $r( server( '/' . rawurlencode( 'سبد-خرید' ) . '/' ), array() ), 'excluded path', 'Persian cart slug excluded' );
$GLOBALS['__wc_pages']['cart'] = 10;

// ================================================================ 2. File paths.
eq( OnWebs_Cache_Storage::clean_path( '/%D9%85%D8%AD%D8%B5%D9%88%D9%84/x' ), '/محصول/x/', 'decoded path with trailing slash' );
eq( OnWebs_Cache_Storage::clean_path( '' ), '/', 'empty path is root' );
eq( OnWebs_Cache_Storage::clean_path( '/a/../b/' ), false, '.. rejected' );
eq( OnWebs_Cache_Storage::clean_path( '/a//b/' ), false, '// rejected' );
eq( OnWebs_Cache_Storage::clean_path( '/a%00/' ), false, 'NUL rejected' );
eq( OnWebs_Cache_Storage::clean_path( '/a%3Fb/' ), false, 'encoded ? rejected' );
eq( OnWebs_Cache_Storage::clean_path( '/' . str_repeat( 'a', 800 ) . '/' ), false, 'too long rejected' );
eq( OnWebs_Cache_Storage::dir_for( 'BoomShopp.com', '/shop/' ), ONWEBS_CACHE_DIR . '/boomshopp.com/shop', 'dir_for' );
eq( OnWebs_Cache_Storage::dir_for( 'boomshopp.com', '/' ), ONWEBS_CACHE_DIR . '/boomshopp.com', 'dir_for root' );
eq( OnWebs_Cache_Storage::dir_for( 'evil/../x', '/' ), false, 'bad host rejected' );
eq( OnWebs_Cache_Storage::dir_for_url( 'https://boomshopp.com/product-category/%DA%A9%D9%81%D8%B4/page/2/' ), ONWEBS_CACHE_DIR . '/boomshopp.com/product-category/کفش/page/2', 'dir_for_url Persian pagination' );
eq( OnWebs_Cache_Storage::url_from_rel( 'boomshopp.com/product-category/کفش' ), 'https://boomshopp.com/product-category/%DA%A9%D9%81%D8%B4/', 'url_from_rel encodes' );
eq( OnWebs_Cache_Storage::url_from_rel( 'boomshopp.com' ), 'https://boomshopp.com/', 'url_from_rel root' );
eq( OnWebs_Cache_Rules::file_name( true, true ), 'index-mobile-stale.html', 'file name mobile stale' );
ok( preg_match( OnWebs_Cache_Rules::PAGE_FILE_REGEX, 'index-stale.html.gz' ) && ! preg_match( OnWebs_Cache_Rules::PAGE_FILE_REGEX, 'index.html.1.tmp' ), 'page file regex' );

// ================================================================ 3. Write, purge to stale, race guard, gzip.
rrmdir( dirname( WP_CONTENT_DIR ) );
wp_mkdir_p( ONWEBS_CACHE_DIR );
settings( array() );
$url  = 'https://boomshopp.com/product/' . rawurlencode( 'کفش' ) . '/';
$dir  = OnWebs_Cache_Storage::dir_for_url( $url );
$html = '<html>' . str_repeat( 'x', 3000 ) . '</html>';
ok( OnWebs_Cache_Storage::write( $dir, $html, microtime( true ) ), 'write ok' );
ok( is_file( $dir . '/index.html' ) && is_file( $dir . '/index.html.gz' ), 'html + gz written' );
eq( gzdecode( file_get_contents( $dir . '/index.html.gz' ) ), $html, 'gz content matches' );
ok( is_file( ONWEBS_CACHE_DIR . '/.htaccess' ), 'cache dir .htaccess created' );
ok( ! glob( $dir . '/*.tmp' ), 'no temp files left' );
ok( ! OnWebs_Cache_Storage::write( ONWEBS_CACHE_DIR . '/evil.example/x', $html ), 'foreign host write refused' );

$t_before = microtime( true );
usleep( 2000 );
$affected = OnWebs_Cache_Storage::purge_url( $url );
eq( $affected, array( $url ), 'purge returns affected url' );
ok( ! is_file( $dir . '/index.html' ) && is_file( $dir . '/index-stale.html' ) && is_file( $dir . '/index-stale.html.gz' ), 'purge renames to stale (html + gz)' );
ok( isset( OnWebs_Cache_Stale::registry()[ OnWebs_Cache_Storage::rel( $dir ) ] ), 'stale registered' );
// A build that started before the purge must not be stored.
ok( ! OnWebs_Cache_Storage::write( $dir, $html . 'OLD', $t_before ), 'pre-purge build discarded' );
ok( ! is_file( $dir . '/index.html' ), 'nothing stored by stale build' );
ok( in_array( $url, OnWebs_Cache_Rebuild::pending_now(), true ), 'discarded build scheduled for an immediate rebuild' );
// Purged again while only the stale copy exists: still counts as cached (urgent rebuild).
eq( OnWebs_Cache_Storage::purge_url( $url ), array( $url ), 'second purge with only a stale copy still affects the url' );
ok( is_file( $dir . '/index-stale.html' ), 'stale copy kept on second purge' );
usleep( 2000 );
// A build that started after the purge replaces the stale copy.
ok( OnWebs_Cache_Storage::write( $dir, $html, microtime( true ) ), 'post-purge build stored' );
ok( is_file( $dir . '/index.html' ) && ! is_file( $dir . '/index-stale.html' ) && ! is_file( $dir . '/index-stale.html.gz' ), 'stale removed after rebuild' );
ok( ! isset( OnWebs_Cache_Stale::registry()[ OnWebs_Cache_Storage::rel( $dir ) ] ), 'stale unregistered' );

// A purge of a listing also covers /page/N/ folders that did not exist yet (race guard).
$lst   = OnWebs_Cache_Storage::dir_for_url( 'https://boomshopp.com/product-category/race/' );
$t_pre = microtime( true );
usleep( 2000 );
OnWebs_Cache_Storage::purge_url( 'https://boomshopp.com/product-category/race/', 'pages' );
ok( ! OnWebs_Cache_Storage::write( $lst . '/page/3', $html, $t_pre ), 'new /page/N/ build older than the listing purge discarded' );
ok( OnWebs_Cache_Storage::write( $lst . '/page/3', $html, microtime( true ) ), 'new /page/N/ build after the purge stored' );

// Gone pages: deleted, no stale copy, no marker folder for uncached URLs.
$gone_url = 'https://boomshopp.com/product/gone/';
$gdir     = OnWebs_Cache_Storage::dir_for_url( $gone_url );
OnWebs_Cache_Storage::write( $gdir, $html );
eq( OnWebs_Cache_Storage::purge_url( $gone_url, 'page', false ), array( $gone_url ), 'gone purge reports the url' );
ok( ! is_file( $gdir . '/index.html' ) && ! is_file( $gdir . '/index-stale.html' ), 'gone purge deletes without stale copy' );
OnWebs_Cache_Storage::purge_url( 'https://boomshopp.com/product/x__trashed/', 'page', false );
ok( ! is_dir( OnWebs_Cache_Storage::dir_for_url( 'https://boomshopp.com/product/x__trashed/' ) ), 'gone purge creates no junk folder' );
OnWebs_Cache_Storage::write( $gdir, $html );
OnWebs_Cache_Storage::purge_url( $gone_url );
ok( OnWebs_Cache_Storage::delete_url( $gone_url ) && ! OnWebs_Cache_Storage::has_stale( $gdir ), 'delete_url removes the stale copy too' );
ok( OnWebs_Cache_Rebuild::is_gone( array( 'code' => 404, 'headers' => array( 'x-onwebs-cache' => 'BYPASS (page type)' ) ) ), '404 from WordPress is gone' );
ok( ! OnWebs_Cache_Rebuild::is_gone( array( 'code' => 404, 'headers' => array( 'x-onwebs-cache' => '' ) ) ), '404 from elsewhere is not gone' );
ok( OnWebs_Cache_Rebuild::is_gone( array( 'code' => 301, 'headers' => array( 'x-redirect-by' => 'WordPress' ) ) ), 'WordPress 301 is gone' );
ok( ! OnWebs_Cache_Rebuild::is_gone( array( 'code' => 302, 'headers' => array( 'x-redirect-by' => 'WordPress' ) ) ), '302 is not gone' );
ok( ! OnWebs_Cache_Rebuild::is_gone( array( 'code' => 500, 'headers' => array() ) ), '500 is not gone' );

// Pagination mode only touches /page/N/.
$cat  = 'https://boomshopp.com/product-category/shoes/';
$cdir = OnWebs_Cache_Storage::dir_for_url( $cat );
OnWebs_Cache_Storage::write( $cdir, $html );
OnWebs_Cache_Storage::write( $cdir . '/page/2', $html );
OnWebs_Cache_Storage::write( $cdir . '/sub', $html );
$aff = OnWebs_Cache_Storage::purge_url( $cat, 'pages' );
sort( $aff );
eq( $aff, array( $cat, $cat . 'page/2/' ), 'pages mode affects page and /page/N/' );
ok( is_file( $cdir . '/sub/index.html' ), 'subcategory untouched (B5)' );

// Stale serving off: purge deletes.
settings( array( 'stale_serve' => 0 ) );
OnWebs_Cache_Storage::purge_url( $url );
ok( ! is_file( $dir . '/index.html' ) && ! is_file( $dir . '/index-stale.html' ) && ! is_file( $dir . '/index.html.gz' ), 'stale off: purge deletes' );
settings( array() );

// Stats.
$s = OnWebs_Cache_Storage::stats();
eq( array( $s['pages'], $s['stale'] ), array( 2, 2 ), 'stats pages/stale' );

// ================================================================ 4. Stale max-age cleanup.
$old_rel = OnWebs_Cache_Storage::rel( $cdir );
OnWebs_Cache_Stale::register( $old_rel, time() - 3600 );
touch( $cdir . '/index-stale.html', time() - 3600 );
touch( $cdir . '/page/2/index-stale.html', time() - 3600 ); // Orphan (registered fresh below) is swept by mtime.
OnWebs_Cache_Stale::register( OnWebs_Cache_Storage::rel( $cdir . '/page/2' ), time() );
$n = OnWebs_Cache_Stale::cleanup( false );
ok( ! is_file( $cdir . '/index-stale.html' ) && ! is_file( $cdir . '/index-stale.html.gz' ), 'old registered stale deleted' );
ok( is_file( $cdir . '/page/2/index-stale.html' ), 'registry pass keeps entry within limit' );
OnWebs_Cache_Stale::cleanup( true );
ok( ! is_file( $cdir . '/page/2/index-stale.html' ), 'filesystem sweep deletes stale by mtime' );
$GLOBALS['__filters']['onwebs_cache_stale_max_age'] = function () {
	return 5;
};
eq( OnWebs_Cache_Stale::max_age(), 10, 'max age floor is 10 s' );
unset( $GLOBALS['__filters']['onwebs_cache_stale_max_age'] );
eq( OnWebs_Cache_Stale::max_age(), 600, 'default max age 10 minutes' );

// Stale purge-all registers every folder with one write and sets the flag file.
$GLOBALS['__writes'] = 0;
OnWebs_Cache_Stale::clear();
OnWebs_Cache_Storage::write( $cdir, $html );
OnWebs_Cache_Storage::write( $cdir . '/page/2', $html );
OnWebs_Cache_Storage::write( $dir, $html );
$GLOBALS['__writes'] = 0;
OnWebs_Cache_Storage::purge_all( true, false );
eq( $GLOBALS['__writes'], 1, 'stale purge-all: one registry write' );
ok( count( OnWebs_Cache_Stale::registry() ) >= 3 && is_file( ONWEBS_CACHE_DIR . '/.stale-any' ), 'stale purge-all registered + flag file' );
OnWebs_Cache_Stale::clear();
ok( ! is_file( ONWEBS_CACHE_DIR . '/.stale-any' ), 'flag file removed with the registry' );

// Purge all.
OnWebs_Cache_Storage::purge_all();
$s = OnWebs_Cache_Storage::stats();
eq( $s['pages'] + $s['stale'], 0, 'purge_all removes html, gz and stale' );
ok( is_file( ONWEBS_CACHE_DIR . '/.purged-all' ), 'purge_all marker written' );
ok( ! OnWebs_Cache_Storage::write( $dir, $html, microtime( true ) - 10 ), 'build older than purge-all discarded' );

// ================================================================ 5. Queue priority ordering.
OnWebs_Cache_Queue::clear();
OnWebs_Cache_Queue::add( array( 'https://boomshopp.com/a/', 'https://boomshopp.com/b/' ), OnWebs_Cache_Queue::P_MISSING );
OnWebs_Cache_Queue::add( array( 'https://boomshopp.com/old/' => 100.0 ), OnWebs_Cache_Queue::P_REFRESH );
OnWebs_Cache_Queue::add( array( 'https://boomshopp.com/older/' => 50.0 ), OnWebs_Cache_Queue::P_REFRESH );
OnWebs_Cache_Queue::add( array( 'https://boomshopp.com/p/' ), OnWebs_Cache_Queue::P_URGENT );
OnWebs_Cache_Queue::add( array( 'https://boomshopp.com/cat/page/2/' ), OnWebs_Cache_Queue::P_SECONDARY );
eq( OnWebs_Cache_Queue::add( array( 'https://boomshopp.com/p/' ), OnWebs_Cache_Queue::P_MISSING ), 0, 'lower priority duplicate not added' );
OnWebs_Cache_Queue::add( array( 'https://boomshopp.com/b/' ), OnWebs_Cache_Queue::P_URGENT ); // Promoted.
$order = array();
while ( $items = OnWebs_Cache_Queue::claim( 1 ) ) {
	$it = $items[0];
	if ( isset( $order[ $it['url'] ] ) ) {
		continue; // Leftover lower-priority copy.
	}
	$order[ $it['url'] ] = $it['p'];
}
eq(
	array_keys( $order ),
	array( 'https://boomshopp.com/p/', 'https://boomshopp.com/b/', 'https://boomshopp.com/cat/page/2/', 'https://boomshopp.com/a/', 'https://boomshopp.com/older/', 'https://boomshopp.com/old/' ),
	'claim order: urgent FIFO, secondary, missing, refresh oldest first'
);
eq( OnWebs_Cache_Queue::total(), 0, 'queue drained' );
OnWebs_Cache_Queue::add( array( 'https://boomshopp.com/x/' ), 2 );
$b = OnWebs_Cache_Queue::claim( 5 );
OnWebs_Cache_Queue::put_back( $b );
eq( OnWebs_Cache_Queue::pending(), array( 0, 0, 1, 0 ), 'put_back restores bucket' );
ok( OnWebs_Cache_Queue::requeue_failed( 'https://boomshopp.com/f/', 0 ) && OnWebs_Cache_Queue::requeue_failed( 'https://boomshopp.com/f/', 2 ), 'failed url retried twice' );
ok( ! OnWebs_Cache_Queue::requeue_failed( 'https://boomshopp.com/f/', 2 ), 'failed url dropped after 3 failures' );
$GLOBALS['__options']['onwebs_cache_preload_queue'] = array( 'https://boomshopp.com/legacy/' );
OnWebs_Cache_Queue::clear();
eq( OnWebs_Cache_Queue::legacy_import(), 1, 'legacy queue imported' );
ok( ! isset( $GLOBALS['__options']['onwebs_cache_preload_queue'] ), 'legacy option deleted' );

// Preload "done" check (B1: cached entries cost nothing).
rrmdir( ONWEBS_CACHE_DIR );
wp_mkdir_p( ONWEBS_CACHE_DIR );
$u = 'https://boomshopp.com/done/';
OnWebs_Cache_Storage::write( OnWebs_Cache_Storage::dir_for_url( $u ), $html );
$m = OnWebs_Cache_Storage::mtime( $u );
ok( OnWebs_Cache_Preload::is_done( array( 'url' => $u, 'p' => 2, 'ts' => microtime( true ) ) ), 'missing entry done once cached' );
ok( OnWebs_Cache_Preload::is_done( array( 'url' => $u, 'p' => 0, 'ts' => $m - 5.5 ) ), 'urgent entry done when rebuilt after purge' );
ok( ! OnWebs_Cache_Preload::is_done( array( 'url' => $u, 'p' => 0, 'ts' => $m + 5.5 ) ), 'urgent entry not done when copy is older' );
ok( ! OnWebs_Cache_Preload::is_done( array( 'url' => $u, 'p' => 3, 'ts' => (float) $m ) ), 'refresh entry not done at same mtime' );
ok( ! OnWebs_Cache_Preload::is_done( array( 'url' => 'https://boomshopp.com/none/', 'p' => 2, 'ts' => 0 ) ), 'uncached entry not done' );
eq( OnWebs_Cache_Preload::pagination_urls( 'https://boomshopp.com/c/', 50, 12 ), array( 'https://boomshopp.com/c/page/2/', 'https://boomshopp.com/c/page/3/', 'https://boomshopp.com/c/page/4/', 'https://boomshopp.com/c/page/5/' ), 'term pagination bounded by preload_term_pages' );
eq( OnWebs_Cache_Preload::pagination_urls( 'https://boomshopp.com/c/', 5, 12 ), array(), 'single page listing' );

// Queue lock busy: nothing is written without the lock, additions are deferred.
class Fake_Wpdb {
	public $lock = '0';
	public $prefix = 'wp_';
	public function prepare( $q ) {
		return $q;
	}
	public function get_var( $q ) {
		return $this->lock;
	}
	public function query( $q ) {
		return true;
	}
}
OnWebs_Cache_Queue::clear();
$GLOBALS['wpdb'] = new Fake_Wpdb();
eq( OnWebs_Cache_Queue::add( array( 'https://boomshopp.com/locked/' ), 0 ), -1, 'add refused while the lock is busy' );
eq( OnWebs_Cache_Queue::claim( 1 ), array(), 'claim gets nothing while the lock is busy' );
$GLOBALS['wpdb']->lock = '1';
OnWebs_Cache_Queue::flush_deferred();
eq( array_keys( OnWebs_Cache_Queue::read( 0 ) ), array( 'https://boomshopp.com/locked/' ), 'deferred addition written at shutdown' );
unset( $GLOBALS['wpdb'] );
OnWebs_Cache_Queue::clear();
eq( $GLOBALS['__autoload']['onwebs_cache_stale_index'], false, 'stale registry not autoloaded' );

// ================================================================ 6. Sitemaps.
$xml = '<?xml version="1.0"?><urlset><url><loc>https://boomshopp.com/product/a/</loc></url><url><loc><![CDATA[https://boomshopp.com/cart/]]></loc></url>'
	. '<url><loc>https://other.com/x/</loc></url><url><loc>https://boomshopp.com/p/?a=1</loc></url><url><loc>https://boomshopp.com/product-category/c/page/2/</loc></url><url><loc>https://boomshopp.com/a&amp;b/</loc></url></urlset>';
eq( OnWebs_Cache_Sitemap::filter_urls( OnWebs_Cache_Sitemap::parse_locs( $xml ) ), array( 'https://boomshopp.com/product/a/', 'https://boomshopp.com/product-category/c/page/2/', 'https://boomshopp.com/a&b/' ), 'sitemap filtering' );
ok( OnWebs_Cache_Sitemap::is_index( '<sitemapindex><sitemap><loc>x</loc></sitemap></sitemapindex>' ), 'sitemap index detection' );
ok( OnWebs_Cache_Sitemap::own_sitemap( 'https://boomshopp.com/product-sitemap.xml' ) && ! OnWebs_Cache_Sitemap::own_sitemap( 'https://cdn.example.com/sitemap.xml' ), 'child sitemaps on other hosts skipped' );

// ================================================================ 7. Server rules.
settings( array() );
$nx = OnWebs_Cache_Nginx::snippet();
$sx = OnWebs_Cache_Nginx::suffix();
ok( 1 === preg_match( '/^_[0-9a-f]{6}$/', $sx ), 'nginx per-site suffix' );
ok( false === strpos( $nx, '$owc_ok ' ) && false === strpos( $nx, '$owc_status ' ) && false !== strpos( $nx, '$owc_ok' . $sx . ' ' ), 'nginx variables carry the suffix' );
$nx = str_replace( $sx, '', $nx ); // Compare the rest without the suffix.
ok( false !== strpos( $nx, 'map $request_method $owc_m { default 0; GET 1; HEAD 1; }' ), 'nginx method map' );
ok( false !== strpos( $nx, '"~*(wordpress_logged_in|wp\-postpass|comment_author|otino_session|digits)" 0;' ), 'nginx cookie map' );
ok( false !== strpos( $nx, '"~*^((utm_source|utm_medium|utm_campaign|utm_term|utm_content|utm_id|fbclid|gclid|gad_source|gbraid|wbraid|msclkid|yclid|_ga|_gl|srsltid|ref)=[^&]*(&|$))+$" 1;' ), 'nginx args map' );
ok( false !== strpos( $nx, '"~*^/cart/" 0;' ) && false !== strpos( $nx, '"~*^/checkout/" 0;' ) && false !== strpos( $nx, '"~*^/my\-account/" 0;' ), 'nginx WC pages' );
ok( false !== strpos( $nx, '"~*boompay" 0;' ) && false !== strpos( $nx, '"~*\.php" 0;' ), 'nginx builtin uris' );
ok( false !== strpos( $nx, 'map $http_x_onwebs_cache_rebuild $owc_r { default 0; "" 1; }' ), 'nginx rebuild header map' );
ok( false !== strpos( $nx, 'map $owc_ok $owc_key { default ""; 1 "$host${uri}index"; }' ), 'nginx key without mobile' );
ok( false !== strpos( $nx, 'try_files /wp-content/cache/onwebs-cache/${owc_key}.html /wp-content/cache/onwebs-cache/${owc_key}-stale.html $uri $uri/ /index.php?$args;' ), 'nginx try_files fresh then stale' );
ok( false !== strpos( $nx, 'if (-f "' . ONWEBS_CACHE_DIR . '/${owc_key}-stale.html") { set $owc_status STALE; }' ), 'nginx stale status' );
ok( false !== strpos( $nx, 'add_header X-OnWebs-Cache $owc_status always;' ) && false !== strpos( $nx, 'gzip_static on;' ), 'nginx headers + gzip_static' );
ok( false === strpos( OnWebs_Cache_Nginx::snippet( 'http', true ), '~*^((utm_source' ), '--strict-args drops params map' );
ok( false === strpos( OnWebs_Cache_Nginx::snippet( 'http' ), 'location /' ), 'part=http has no server part' );
settings( array( 'stale_serve' => 0, 'mobile_separate' => 1 ) );
$nx = str_replace( $sx, '', OnWebs_Cache_Nginx::snippet() );
ok( false === strpos( $nx, 'stale' ), 'nginx without stale' );
ok( false !== strpos( $nx, '"~*(Mobile|Android|Silk/|Kindle|BlackBerry|Opera Mini|Opera Mobi)" "-mobile"' ) && false !== strpos( $nx, 'index${owc_dev}' ), 'nginx mobile variant' );
eq( OnWebs_Cache_Nginx::str( 'a\\\\b"c\\.d' ), '"a\\\\\\b\\"c\\.d"', 'nginx string escaping' );

settings( array() );
$ht = OnWebs_Cache_Htaccess::rules();
ok( false !== strpos( $ht, 'RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$' ), 'htaccess GET|HEAD' );
ok( false !== strpos( $ht, 'RewriteCond %{HTTP_COOKIE} !(wordpress_logged_in|wp\-postpass|comment_author|otino_session|digits) [NC]' ), 'htaccess cookies from rules' );
ok( false !== strpos( $ht, 'RewriteCond %{HTTP:X-OnWebs-Cache-Rebuild} ^$' ), 'htaccess rebuild header' );
ok( false !== strpos( $ht, '(?:^/cart/)' ), 'htaccess WC page exclusion' );
eq( substr_count( $ht, 'RewriteRule ' ), 4, 'htaccess: 4 rules (gz, html, stale gz, stale)' );
ok( false !== strpos( $ht, 'Header set Content-Encoding gzip' ) && false !== strpos( $ht, '<FilesMatch "\.html\.gz$">' ), 'htaccess root block sets gzip encoding' );
ok( strpos( $ht, 'index.html.gz" [L]' ) < strpos( $ht, 'index.html" [L]' ) && strpos( $ht, 'index.html" [L]' ) < strpos( $ht, 'index-stale.html.gz" [L]' ), 'htaccess order fresh before stale' );
settings( array( 'gzip_files' => 0, 'stale_serve' => 0, 'mobile_separate' => 1 ) );
$ht = OnWebs_Cache_Htaccess::rules();
eq( substr_count( $ht, 'RewriteRule ' ), 2, 'htaccess mobile + plain without gz/stale' );
ok( false !== strpos( $ht, 'Opera\ Mini' ) && false !== strpos( $ht, 'index-mobile.html' ), 'htaccess mobile rule' );
// Parity: same lists in PHP, Apache and nginx.
settings( array( 'bypass_cookies' => "my_cookie\nwordpress_logged_in" ) );
ok( false !== strpos( OnWebs_Cache_Htaccess::rules(), 'my_cookie' ) && false !== strpos( OnWebs_Cache_Nginx::snippet(), 'my_cookie' ) && OnWebs_Cache_Rules::bypass_cookie_present( array( 'my_cookie_1' ) ), 'cookie list parity' );

// ================================================================ 8. WP Rocket mapping.
settings( array() );
$wpr = array(
	'cache_reject_uri'         => array( '/landing/(.*)', '/product/gift-.*', '/(.*)/special/', '/plain/', '/%D8%B3%D8%A8%D8%AF/', '/(.*)' ),
	'cache_reject_cookies'     => array( 'woocommerce_items_in_cart', 'my_session' ),
	'cache_query_strings'      => array( 'lang' ),
	'cache_ignored_parameters' => array( 'utm_source', 'mc_cid' ),
	'do_caching_mobile_files'  => 1,
	'cache_mobile'             => 0,
	'cache_logged_user'        => 1,
	'minify_css'               => 1,
	'purge_cron_interval'      => 10,
	'purge_cron_unit'          => 'HOUR_IN_SECONDS',
);
$map = OnWebs_Cache_Migrate::map_wp_rocket( $wpr, OnWebs_Cache_Config::all() );
$new = $map['settings'];
eq( $new['exclude_paths'], "/landing/\n/product/gift-", 'reject_uri prefixes -> exclude_paths' );
eq( $new['exclude_regex'], "^(?:/(.*)/special/)$\n^/plain/$\n^/سبد/$", 'reject_uri: anchored regex, exact paths, decoded Persian' );
settings( $new );
ok( OnWebs_Cache_Rules::uri_excluded( '/سبد/' ), 'decoded Persian reject uri matches the decoded path' );
ok( OnWebs_Cache_Rules::uri_excluded( '/plain/' ) && ! OnWebs_Cache_Rules::uri_excluded( '/plain/page/2/' ), 'plain reject uri is an exact path, as in WP Rocket' );
ok( OnWebs_Cache_Rules::uri_excluded( '/a/special/' ) && ! OnWebs_Cache_Rules::uri_excluded( '/a/special/x/' ), 'regex reject uri anchored' );
settings( array() );
ok( false !== strpos( $new['bypass_cookies'], 'my_session' ) && false === strpos( $new['bypass_cookies'], 'woocommerce_items_in_cart' ), 'cookies merged, cart cookie skipped' );
ok( false !== strpos( $new['ignored_params'], 'mc_cid' ) && 1 === substr_count( $new['ignored_params'], 'utm_source' ) && false === strpos( $new['ignored_params'], 'lang' ), 'ignored params unioned, query strings not mapped by default' );
eq( $new['mobile_separate'], 0, 'mobile files without cache_mobile: no separate mobile cache' );
eq( $new['ttl_hours'], 0, 'lifespan not imported by default' );
$actions = implode( '|', array_column( $map['rows'], 3 ) );
ok( false !== strpos( $actions, 'skipped: cart cookies are cached by design' ), 'cart cookie skip reported' );
ok( false !== strpos( $actions, 'full PHP build' ), 'query strings warning states the CPU cost' );
ok( false !== strpos( $actions, 'percent-encoded entry decoded' ), 'decoding reported' );
ok( false !== strpos( $actions, 'whole site' ), 'catch-all reject uri skipped' );
ok( false !== strpos( $actions, 'not supported' ) && false !== strpos( $actions, 'Perfmatters' ) && false !== strpos( $actions, '--with-lifespan' ), 'logged-in warning + minify note + lifespan note' );
$map2 = OnWebs_Cache_Migrate::map_wp_rocket( array( 'purge_cron_interval' => 10, 'cache_mobile' => 1, 'do_caching_mobile_files' => 1, 'cache_query_strings' => array( 'wd' ) ), OnWebs_Cache_Config::all(), array( 'lifespan' => true, 'query_strings' => true ) );
eq( array( $map2['settings']['ttl_hours'], $map2['settings']['mobile_separate'] ), array( 10, 1 ), 'opt-in lifespan, mobile only when both mobile options are on' );
ok( false !== strpos( $map2['settings']['ignored_params'], 'wd' ), '--query-strings-as-ignored maps cache_query_strings' );
$map3 = OnWebs_Cache_Migrate::map_wp_rocket( array( 'purge_cron_interval' => 0 ), OnWebs_Cache_Config::all(), array( 'lifespan' => true ) );
eq( $map3['settings']['ttl_hours'], 0, 'lifespan 0 stays 0' );

// Cached pages that become excluded are deleted.
wp_mkdir_p( ONWEBS_CACHE_DIR );
$ex = OnWebs_Cache_Storage::dir_for_url( 'https://boomshopp.com/promo/' );
OnWebs_Cache_Storage::write( $ex, $html );
settings( array( 'exclude_paths' => '/promo/' ) );
eq( OnWebs_Cache_Storage::purge_excluded(), 1, 'purge_excluded deletes newly excluded pages' );
ok( ! is_file( $ex . '/index.html' ), 'excluded page file gone' );
settings( array() );

// ================================================================ 9. Config save clamps + upgrade.
$saved = OnWebs_Cache_Config::save(
	array(
		'ttl_hours'         => 0,
		'stale_max_minutes' => 500,
		'rebuild_now_max'   => 0,
		'loopback_ip'       => 'not-an-ip',
		'exclude_regex'     => "^/ok/\n(broken",
	)
);
eq( array( $saved['ttl_hours'], $saved['stale_max_minutes'], $saved['rebuild_now_max'], $saved['loopback_ip'], $saved['exclude_regex'] ), array( 0, 120, 1, '', '^/ok/' ), 'save clamps' );
eq( OnWebs_Cache_Config::save( array( 'loopback_ip' => '127.0.0.1' ) )['loopback_ip'], '127.0.0.1', 'valid loopback ip kept' );
eq( OnWebs_Cache_Config::save( array( 'exclude_paths' => '/%D8%B3%D8%A8%D8%AF/' ) )['exclude_paths'], '/سبد/', 'encoded exclude path decoded on save' );

// Clean up.
rrmdir( dirname( WP_CONTENT_DIR ) );

printf( "\n%d passed, %d failed\n", $GLOBALS['__pass'], $GLOBALS['__fail'] );
exit( $GLOBALS['__fail'] ? 1 : 0 );
