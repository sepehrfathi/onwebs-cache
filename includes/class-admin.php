<?php
/**
 * Settings page, admin bar buttons and notices.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard UI.
 */
final class OnWebs_Cache_Admin {

	const SLUG = 'onwebs-cache';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
		add_action( 'admin_post_onwebs_cache', array( __CLASS__, 'action' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ONWEBS_CACHE_FILE ), array( __CLASS__, 'links' ) );
	}

	/**
	 * Settings page URL.
	 *
	 * @return string
	 */
	private static function page_url() {
		return admin_url( 'options-general.php?page=' . self::SLUG );
	}

	/**
	 * Signed action URL.
	 *
	 * @param string $do   Action.
	 * @param array  $args Extra args.
	 * @return string
	 */
	private static function action_url( $do, $args = array() ) {
		return wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'onwebs_cache', 'do' => $do ), $args ), admin_url( 'admin-post.php' ) ), 'onwebs_cache_' . $do );
	}

	/**
	 * Menu entry.
	 */
	public static function menu() {
		add_options_page( __( 'OnWebs Cache', 'onwebs-cache' ), __( 'OnWebs Cache', 'onwebs-cache' ), 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Plugins list link.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'onwebs-cache' ) . '</a>' );
		return $links;
	}

	/**
	 * Admin bar menu.
	 *
	 * @param WP_Admin_Bar $bar Bar.
	 */
	public static function admin_bar( $bar ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'onwebs-cache',
				'title' => '<span class="ab-icon dashicons dashicons-performance" style="top:2px"></span>' . esc_html__( 'Cache', 'onwebs-cache' ),
				'href'  => self::page_url(),
			)
		);
		$bar->add_node(
			array(
				'parent' => 'onwebs-cache',
				'id'     => 'onwebs-cache-purge-all',
				'title'  => esc_html__( 'Purge all pages', 'onwebs-cache' ),
				'href'   => self::action_url( 'purge_all' ),
			)
		);
		if ( ! is_admin() ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$current = home_url( isset( $_SERVER['REQUEST_URI'] ) ? strtok( (string) wp_unslash( $_SERVER['REQUEST_URI'] ), '?' ) : '/' );
			$bar->add_node(
				array(
					'parent' => 'onwebs-cache',
					'id'     => 'onwebs-cache-purge-this',
					'title'  => esc_html__( 'Purge this page', 'onwebs-cache' ),
					'href'   => self::action_url( 'purge_url', array( 'url' => rawurlencode( $current ) ) ),
				)
			);
		}
		$bar->add_node(
			array(
				'parent' => 'onwebs-cache',
				'id'     => 'onwebs-cache-preload',
				'title'  => esc_html__( 'Preload all pages', 'onwebs-cache' ),
				'href'   => self::action_url( 'preload' ),
			)
		);
	}

	/**
	 * Handle buttons and the settings form.
	 */
	public static function action() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification
		$do = isset( $_REQUEST['do'] ) ? sanitize_key( $_REQUEST['do'] ) : '';
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'onwebs_cache_' . $do ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'onwebs-cache' ) );
		}
		$msg = '';
		switch ( $do ) {
			case 'purge_all':
				OnWebs_Cache_Purge::all();
				$msg = 'purged';
				break;
			case 'purge_url':
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				$url = isset( $_GET['url'] ) ? esc_url_raw( wp_unslash( $_GET['url'] ) ) : '';
				OnWebs_Cache_Purge::url( $url );
				$msg = 'purged_url';
				break;
			case 'preload':
				OnWebs_Cache_Preload::queue_all();
				$msg = 'preload';
				break;
			case 'save':
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				$input = isset( $_POST['onwebs_cache'] ) && is_array( $_POST['onwebs_cache'] ) ? $_POST['onwebs_cache'] : array();
				OnWebs_Cache_Config::save( $input );
				OnWebs_Cache_Htaccess::write();
				OnWebs_Cache_Preload::schedule_events();
				OnWebs_Cache_Purge::all();
				$msg = 'saved';
				break;
		}
		$back = wp_get_referer();
		if ( 'purge_url' === $do && ! empty( $url ) ) {
			$back = $url;
		}
		wp_safe_redirect( add_query_arg( 'onwebs_cache_msg', $msg, $back ? $back : self::page_url() ) );
		exit;
	}

	/**
	 * Notices.
	 */
	public static function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		$msg   = isset( $_GET['onwebs_cache_msg'] ) ? sanitize_key( $_GET['onwebs_cache_msg'] ) : '';
		$texts = array(
			'purged'     => __( 'All cached pages were deleted. They will be rebuilt in the background.', 'onwebs-cache' ),
			'purged_url' => __( 'The cached copy of this page was deleted.', 'onwebs-cache' ),
			'preload'    => __( 'Every page was queued for preloading.', 'onwebs-cache' ),
			'saved'      => __( 'Settings saved. The cache was purged and is being rebuilt.', 'onwebs-cache' ),
		);
		if ( isset( $texts[ $msg ] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p><strong>OnWebs Cache:</strong> ' . esc_html( $texts[ $msg ] ) . '</p></div>';
		}
		if ( OnWebs_Cache_Config::get( 'enabled' ) && ! OnWebs_Cache_Htaccess::is_current() ) {
			echo '<div class="notice notice-warning"><p><strong>OnWebs Cache:</strong> ' . esc_html__( 'The .htaccess rules are missing or outdated, so cached pages are not being served.', 'onwebs-cache' ) . ' <a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Open settings and save to fix it.', 'onwebs-cache' ) . '</a></p></div>';
		}
		foreach ( array( 'litespeed-cache/litespeed-cache.php', 'wp-rocket/wp-rocket.php', 'w3-total-cache/w3-total-cache.php', 'wp-super-cache/wp-cache.php', 'wp-fastest-cache/wpFastestCache.php' ) as $other ) {
			if ( is_plugin_active( $other ) ) {
				echo '<div class="notice notice-warning"><p><strong>OnWebs Cache:</strong> ' . esc_html( sprintf( /* translators: %s plugin file */ __( 'Another page-cache plugin is active (%s). Run only one page cache.', 'onwebs-cache' ), dirname( $other ) ) ) . '</p></div>';
			}
		}
	}

	/**
	 * A checkbox row.
	 *
	 * @param string $key   Setting.
	 * @param string $label Label.
	 * @param string $help  Help.
	 */
	private static function checkbox( $key, $label, $help = '' ) {
		printf(
			'<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="onwebs_cache[%2$s]" value="1" %3$s> %4$s</label>%5$s</td></tr>',
			esc_html( $label ),
			esc_attr( $key ),
			checked( (int) OnWebs_Cache_Config::get( $key ), 1, false ),
			esc_html__( 'Enabled', 'onwebs-cache' ),
			$help ? '<p class="description">' . esc_html( $help ) . '</p>' : ''
		);
	}

	/**
	 * A number row.
	 *
	 * @param string $key   Setting.
	 * @param string $label Label.
	 * @param string $help  Help.
	 */
	private static function number( $key, $label, $help = '' ) {
		printf(
			'<tr><th scope="row"><label for="ow-%2$s">%1$s</label></th><td><input id="ow-%2$s" type="number" min="0" class="small-text" name="onwebs_cache[%2$s]" value="%3$d">%4$s</td></tr>',
			esc_html( $label ),
			esc_attr( $key ),
			(int) OnWebs_Cache_Config::get( $key ),
			$help ? '<p class="description">' . esc_html( $help ) . '</p>' : ''
		);
	}

	/**
	 * A textarea row.
	 *
	 * @param string $key   Setting.
	 * @param string $label Label.
	 * @param string $help  Help.
	 */
	private static function textarea( $key, $label, $help = '' ) {
		printf(
			'<tr><th scope="row"><label for="ow-%2$s">%1$s</label></th><td><textarea id="ow-%2$s" dir="ltr" rows="5" class="large-text code" name="onwebs_cache[%2$s]">%3$s</textarea>%4$s</td></tr>',
			esc_html( $label ),
			esc_attr( $key ),
			esc_textarea( (string) OnWebs_Cache_Config::get( $key ) ),
			$help ? '<p class="description">' . esc_html( $help ) . '</p>' : ''
		);
	}

	/**
	 * Settings page.
	 */
	public static function render() {
		$stats = OnWebs_Cache_Storage::stats();
		$last  = get_option( 'onwebs_cache_preload_last' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'OnWebs Cache', 'onwebs-cache' ); ?></h1>

			<div class="card" style="max-width:none">
				<h2><?php esc_html_e( 'Status', 'onwebs-cache' ); ?></h2>
				<p>
					<?php
					printf(
						/* translators: 1: pages, 2: size */
						esc_html__( 'Cached pages: %1$s (%2$s)', 'onwebs-cache' ),
						'<strong>' . esc_html( number_format_i18n( $stats['pages'] ) ) . '</strong>',
						esc_html( size_format( $stats['bytes'] ) )
					);
					?>
					&nbsp;|&nbsp;
					<?php
					printf(
						/* translators: %s: count */
						esc_html__( 'Waiting to preload: %s', 'onwebs-cache' ),
						'<strong>' . esc_html( number_format_i18n( OnWebs_Cache_Preload::pending() ) ) . '</strong>'
					);
					?>
					&nbsp;|&nbsp;
					<?php esc_html_e( '.htaccess rules:', 'onwebs-cache' ); ?>
					<strong><?php echo OnWebs_Cache_Htaccess::is_current() ? esc_html__( 'OK', 'onwebs-cache' ) : '<span style="color:#b32d2e">' . esc_html__( 'missing', 'onwebs-cache' ) . '</span>'; ?></strong>
					<?php if ( is_array( $last ) && ! empty( $last['time'] ) ) : ?>
						&nbsp;|&nbsp;
						<?php
						printf(
							/* translators: 1: time ago, 2: pages */
							esc_html__( 'Last preload run: %1$s ago, %2$d pages warmed', 'onwebs-cache' ),
							esc_html( human_time_diff( (int) $last['time'] ) ),
							(int) $last['warmed']
						);
						?>
					<?php endif; ?>
				</p>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( self::action_url( 'purge_all' ) ); ?>"><?php esc_html_e( 'Purge all pages', 'onwebs-cache' ); ?></a>
					<a class="button" href="<?php echo esc_url( self::action_url( 'preload' ) ); ?>"><?php esc_html_e( 'Preload all pages', 'onwebs-cache' ); ?></a>
				</p>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="onwebs_cache">
				<input type="hidden" name="do" value="save">
				<?php wp_nonce_field( 'onwebs_cache_save' ); ?>

				<h2><?php esc_html_e( 'Page cache', 'onwebs-cache' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					self::checkbox( 'enabled', __( 'Page cache', 'onwebs-cache' ), __( 'Anonymous visitors get a static HTML copy served directly by the web server.', 'onwebs-cache' ) );
					self::number( 'ttl_hours', __( 'Lifetime (hours)', 'onwebs-cache' ), __( 'Older pages are deleted and rebuilt. Keep it under 12 so form security tokens stay valid.', 'onwebs-cache' ) );
					self::checkbox( 'cache_home', __( 'Home page', 'onwebs-cache' ) );
					self::checkbox( 'cache_singular', __( 'Posts, pages and products', 'onwebs-cache' ) );
					self::checkbox( 'cache_archives', __( 'Categories, shop and archives', 'onwebs-cache' ) );
					self::textarea( 'exclude_paths', __( 'Never cache paths', 'onwebs-cache' ), __( 'One URL path prefix per line, e.g. /landing/. Cart, checkout, account, search and logged-in users are always excluded.', 'onwebs-cache' ) );
					self::textarea( 'bypass_cookies', __( 'Bypass cookies', 'onwebs-cache' ), __( 'Visitors carrying one of these cookies (part of the name is enough) always get a fresh page.', 'onwebs-cache' ) );
					self::textarea( 'ignored_params', __( 'Ignored query parameters', 'onwebs-cache' ), __( 'Tracking parameters that do not change the page; such requests are still served from cache.', 'onwebs-cache' ) );
					self::checkbox( 'browser_cache', __( 'Browser caching and compression', 'onwebs-cache' ), __( 'Long expiry headers for images, fonts, CSS and JS; gzip for text.', 'onwebs-cache' ) );
					?>
				</table>

				<h2><?php esc_html_e( 'Preload', 'onwebs-cache' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					self::checkbox( 'preload', __( 'Preload', 'onwebs-cache' ), __( 'Visit every product, page, post and category in the background so visitors never wait for a page to be built.', 'onwebs-cache' ) );
					self::checkbox( 'preload_on_purge', __( 'Rebuild after purge', 'onwebs-cache' ), __( 'Re-warm pages right after they are purged by an edit, order or comment.', 'onwebs-cache' ) );
					self::number( 'preload_per_run', __( 'Pages per minute', 'onwebs-cache' ), __( 'Lower it on small hosting plans.', 'onwebs-cache' ) );
					?>
				</table>

				<h2><?php esc_html_e( 'Front-end optimisation', 'onwebs-cache' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					self::checkbox( 'defer_js', __( 'Defer JavaScript', 'onwebs-cache' ), __( 'Uses the WordPress script-loading API, which only defers scripts where it is safe.', 'onwebs-cache' ) );
					self::textarea( 'defer_exclude', __( 'Do not defer (script handles)', 'onwebs-cache' ) );
					self::checkbox( 'lazy_images', __( 'Lazy-load images and iframes', 'onwebs-cache' ) );
					self::number( 'lazy_skip', __( 'Skip first images', 'onwebs-cache' ), __( 'Images at the top of the page load immediately.', 'onwebs-cache' ) );
					self::checkbox( 'cart_fragments', __( 'Smart cart fragments', 'onwebs-cache' ), __( 'Skip the WooCommerce cart refresh request while the cart is empty.', 'onwebs-cache' ) );
					self::checkbox( 'disable_emojis', __( 'Disable emoji script', 'onwebs-cache' ) );
					self::checkbox( 'heartbeat', __( 'Limit Heartbeat', 'onwebs-cache' ), __( 'Off for visitors, every 60 seconds in the dashboard.', 'onwebs-cache' ) );
					self::checkbox( 'remove_migrate', __( 'Remove jQuery Migrate', 'onwebs-cache' ), __( 'Only if no plugin needs old jQuery APIs (check the browser console).', 'onwebs-cache' ) );
					self::checkbox( 'minify_html', __( 'Minify HTML', 'onwebs-cache' ) );
					?>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
