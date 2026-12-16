<?php
/**
 * Plugin Name:       OnWebs Cache
 * Plugin URI:        https://github.com/sepehrfathi/onwebs-cache
 * Description:       Fast static page cache for WordPress and WooCommerce. Pages are written to disk as plain HTML (plus precompressed .gz) and served by the web server through .htaccess rules or an nginx snippet (no PHP, no database). Stale-while-rebuild, smart WooCommerce purging, prioritised preloading and WP-CLI commands.
 * Version:           1.1.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            ویرا وب آریا (OnWebs)
 * Author URI:        https://onwebs.ir
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       onwebs-cache
 * Domain Path:       /languages
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

define( 'ONWEBS_CACHE_VERSION', '1.1.0' );
define( 'ONWEBS_CACHE_FILE', __FILE__ );
define( 'ONWEBS_CACHE_PATH', plugin_dir_path( __FILE__ ) );
define( 'ONWEBS_CACHE_URL', plugin_dir_url( __FILE__ ) );
if ( ! defined( 'ONWEBS_CACHE_DIR' ) ) {
	define( 'ONWEBS_CACHE_DIR', WP_CONTENT_DIR . '/cache/onwebs-cache' );
}

require_once ONWEBS_CACHE_PATH . 'includes/class-config.php';
require_once ONWEBS_CACHE_PATH . 'includes/class-rules.php';
require_once ONWEBS_CACHE_PATH . 'includes/class-storage.php';
require_once ONWEBS_CACHE_PATH . 'includes/class-queue.php';
require_once ONWEBS_CACHE_PATH . 'includes/class-stale.php';
require_once ONWEBS_CACHE_PATH . 'includes/class-rebuild.php';
require_once ONWEBS_CACHE_PATH . 'includes/class-sitemap.php';
require_once ONWEBS_CACHE_PATH . 'includes/class-htaccess.php';
require_once ONWEBS_CACHE_PATH . 'includes/class-nginx.php';
require_once ONWEBS_CACHE_PATH . 'includes/class-cache.php';
require_once ONWEBS_CACHE_PATH . 'includes/class-purge.php';
require_once ONWEBS_CACHE_PATH . 'includes/class-preload.php';
require_once ONWEBS_CACHE_PATH . 'includes/class-optimize.php';
require_once ONWEBS_CACHE_PATH . 'includes/class-migrate.php';
require_once ONWEBS_CACHE_PATH . 'includes/class-admin.php';

/**
 * Plugin bootstrap.
 */
final class OnWebs_Cache {

	/**
	 * Wire every module.
	 */
	public static function boot() {
		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );

		OnWebs_Cache_Migrate::init();
		OnWebs_Cache_Cache::init();
		OnWebs_Cache_Purge::init();
		OnWebs_Cache_Stale::init();
		OnWebs_Cache_Preload::init();
		OnWebs_Cache_Optimize::init();
		OnWebs_Cache_Admin::init();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once ONWEBS_CACHE_PATH . 'includes/class-cli.php';
			WP_CLI::add_command( 'onwebs-cache', 'OnWebs_Cache_CLI' );
		}
	}

	/**
	 * Translations.
	 */
	public static function load_textdomain() {
		load_plugin_textdomain( 'onwebs-cache', false, dirname( plugin_basename( ONWEBS_CACHE_FILE ) ) . '/languages' );
	}

	/**
	 * Activation: write rules, prepare the cache folder, start a full preload.
	 */
	public static function activate() {
		OnWebs_Cache_Rebuild::secret();
		update_option( OnWebs_Cache_Migrate::VERSION_OPTION, ONWEBS_CACHE_VERSION, true );
		OnWebs_Cache_Queue::legacy_import();
		OnWebs_Cache_Storage::ensure_dir();
		OnWebs_Cache_Htaccess::write();
		OnWebs_Cache_Preload::schedule_events();
		OnWebs_Cache_Preload::queue_all();
	}

	/**
	 * Deactivation: stop serving, drop the cache, stop crons.
	 */
	public static function deactivate() {
		OnWebs_Cache_Htaccess::remove();
		OnWebs_Cache_Storage::purge_all();
		OnWebs_Cache_Preload::unschedule_events();
	}
}

register_activation_hook( __FILE__, array( 'OnWebs_Cache', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'OnWebs_Cache', 'deactivate' ) );

OnWebs_Cache::boot();
