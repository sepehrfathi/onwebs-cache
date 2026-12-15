<?php
/**
 * Remove everything the plugin created.
 *
 * @package OnWebs_Cache
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! defined( 'ONWEBS_CACHE_DIR' ) ) {
	define( 'ONWEBS_CACHE_DIR', WP_CONTENT_DIR . '/cache/onwebs-cache' );
}
if ( ! defined( 'ONWEBS_CACHE_FILE' ) ) {
	define( 'ONWEBS_CACHE_FILE', __DIR__ . '/onwebs-cache.php' );
}
require_once __DIR__ . '/includes/class-config.php';
require_once __DIR__ . '/includes/class-storage.php';
require_once __DIR__ . '/includes/class-htaccess.php';

OnWebs_Cache_Htaccess::remove();
OnWebs_Cache_Storage::purge_all();
foreach ( array( '.htaccess', 'index.php' ) as $f ) {
	if ( is_file( ONWEBS_CACHE_DIR . '/' . $f ) ) {
		@unlink( ONWEBS_CACHE_DIR . '/' . $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
	}
}
@rmdir( ONWEBS_CACHE_DIR ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions

foreach ( array( 'onwebs_cache_preload_run', 'onwebs_cache_expire', 'onwebs_cache_preload_daily' ) as $hook ) {
	wp_clear_scheduled_hook( $hook );
}
delete_option( 'onwebs_cache_settings' );
delete_option( 'onwebs_cache_preload_queue' );
delete_option( 'onwebs_cache_preload_last' );
delete_transient( 'onwebs_cache_preload_lock' );
