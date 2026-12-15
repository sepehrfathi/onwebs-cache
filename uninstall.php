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
require_once __DIR__ . '/includes/class-rules.php';
require_once __DIR__ . '/includes/class-storage.php';
require_once __DIR__ . '/includes/class-htaccess.php';

OnWebs_Cache_Htaccess::remove();
OnWebs_Cache_Storage::purge_all( false, false );
foreach ( array( '.htaccess', 'index.php', '.activity', '.stale-sweep', '.stale-any', '.purged-all' ) as $f ) {
	if ( is_file( ONWEBS_CACHE_DIR . '/' . $f ) ) {
		@unlink( ONWEBS_CACHE_DIR . '/' . $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
	}
}
@rmdir( ONWEBS_CACHE_DIR ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions

foreach ( array( 'onwebs_cache_preload_run', 'onwebs_cache_expire', 'onwebs_cache_preload_daily' ) as $hook ) {
	wp_clear_scheduled_hook( $hook );
}
foreach ( array(
	'onwebs_cache_settings',
	'onwebs_cache_preload_queue',
	'onwebs_cache_preload_last',
	'onwebs_cache_queue_0',
	'onwebs_cache_queue_1',
	'onwebs_cache_queue_2',
	'onwebs_cache_queue_3',
	'onwebs_cache_queue_fail',
	'onwebs_cache_stale_index',
	'onwebs_cache_secret',
	'onwebs_cache_version',
	'onwebs_cache_cli_seen',
) as $option ) {
	delete_option( $option );
}
delete_transient( 'onwebs_cache_preload_lock' );
delete_transient( 'onwebs_cache_nginx_test' );
delete_transient( 'onwebs_cache_write_error' );
