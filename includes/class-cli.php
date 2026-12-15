<?php
/**
 * WP-CLI commands.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manage the OnWebs page cache.
 */
class OnWebs_Cache_CLI {

	/**
	 * Delete cached pages.
	 *
	 * ## OPTIONS
	 *
	 * [--url=<url>]
	 * : Only this URL.
	 *
	 * [--post=<id>]
	 * : A post/product and every listing that shows it.
	 *
	 * ## EXAMPLES
	 *
	 *     wp onwebs-cache purge
	 *     wp onwebs-cache purge --url=https://example.com/shop/
	 *     wp onwebs-cache purge --post=42
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Options.
	 */
	public function purge( $args, $assoc_args ) {
		if ( ! empty( $assoc_args['url'] ) ) {
			OnWebs_Cache_Purge::url( $assoc_args['url'] );
			WP_CLI::success( 'Purged ' . $assoc_args['url'] );
		} elseif ( ! empty( $assoc_args['post'] ) ) {
			OnWebs_Cache_Purge::post( (int) $assoc_args['post'] );
			WP_CLI::success( 'Purged post ' . (int) $assoc_args['post'] . ' and its listings.' );
		} else {
			OnWebs_Cache_Purge::all();
			WP_CLI::success( 'Purged all pages.' );
		}
	}

	/**
	 * Queue every page and warm it now.
	 *
	 * ## OPTIONS
	 *
	 * [--budget=<seconds>]
	 * : Stop after this many seconds. Default 300.
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Options.
	 */
	public function preload( $args, $assoc_args ) {
		OnWebs_Cache_Preload::queue_all();
		$budget = isset( $assoc_args['budget'] ) ? (int) $assoc_args['budget'] : 300;
		$start  = time();
		$total  = 0;
		while ( OnWebs_Cache_Preload::pending() && time() - $start < $budget ) {
			delete_transient( OnWebs_Cache_Preload::LOCK );
			$total += OnWebs_Cache_Preload::run( 30 );
			WP_CLI::log( sprintf( 'Warmed %d, %d left', $total, OnWebs_Cache_Preload::pending() ) );
		}
		WP_CLI::success( sprintf( 'Warmed %d pages.', $total ) );
	}

	/**
	 * Show cache status.
	 */
	public function status() {
		$s = OnWebs_Cache_Storage::stats();
		WP_CLI::log( 'Enabled:        ' . ( OnWebs_Cache_Config::get( 'enabled' ) ? 'yes' : 'no' ) );
		WP_CLI::log( '.htaccess:      ' . ( OnWebs_Cache_Htaccess::is_current() ? 'ok' : 'missing/outdated' ) );
		WP_CLI::log( 'Cached pages:   ' . $s['pages'] . ' (' . size_format( $s['bytes'] ) . ')' );
		WP_CLI::log( 'Preload queue:  ' . OnWebs_Cache_Preload::pending() );
	}

	/**
	 * Rewrite the .htaccess rules.
	 */
	public function rules() {
		if ( OnWebs_Cache_Htaccess::write() ) {
			WP_CLI::success( '.htaccess updated.' );
		} else {
			WP_CLI::error( '.htaccess is not writable.' );
		}
	}
}
