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
				OnWebs_Cache_Purge::all( true );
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
			case 'nginx_test':
				$r   = OnWebs_Cache_Nginx::test();
				$msg = $r['ok'] ? 'test_ok' : 'test_fail';
				break;
			case 'import_wp_rocket':
				$rows = OnWebs_Cache_Migrate::import_wp_rocket( false );
				if ( is_wp_error( $rows ) ) {
					$msg = 'import_none';
				} else {
					set_transient( 'onwebs_cache_import_rows_' . get_current_user_id(), $rows, 10 * MINUTE_IN_SECONDS );
					$msg = 'imported';
				}
				break;
			case 'save':
				$before = OnWebs_Cache_Config::all();
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				$input = isset( $_POST['onwebs_cache'] ) && is_array( $_POST['onwebs_cache'] ) ? $_POST['onwebs_cache'] : array();
				$after = OnWebs_Cache_Config::save( $input );
				OnWebs_Cache_Htaccess::write();
				OnWebs_Cache_Preload::schedule_events();
				$html_changed = false;
				foreach ( OnWebs_Cache_Config::html_keys() as $key ) {
					if ( (string) $before[ $key ] !== (string) $after[ $key ] ) {
						$html_changed = true;
						break;
					}
				}
				if ( $html_changed ) {
					OnWebs_Cache_Purge::all( true );
					$msg = 'saved';
				} else {
					$msg = 'saved_rules';
				}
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
			'purged'      => __( 'All cached pages were purged. They will be rebuilt in the background.', 'onwebs-cache' ),
			'purged_url'  => __( 'This page was purged and is being rebuilt.', 'onwebs-cache' ),
			'preload'     => __( 'Every page was queued for preloading.', 'onwebs-cache' ),
			'saved'       => __( 'Settings saved. The cache was purged and is being rebuilt.', 'onwebs-cache' ),
			'saved_rules' => __( 'Settings saved. Cached pages were kept (no setting that changes the HTML was modified).', 'onwebs-cache' ),
			'test_ok'     => __( 'Test passed: the web server serves cached pages.', 'onwebs-cache' ),
			'test_fail'   => __( 'Test failed: cached pages are not served by the web server. Check the server configuration below.', 'onwebs-cache' ),
			'imported'    => __( 'WP Rocket settings were imported. WP Rocket was NOT deactivated: deactivate it yourself.', 'onwebs-cache' ),
			'import_none' => __( 'No WP Rocket settings were found.', 'onwebs-cache' ),
		);
		if ( isset( $texts[ $msg ] ) ) {
			$class = in_array( $msg, array( 'test_fail', 'import_none' ), true ) ? 'notice-warning' : 'notice-success';
			echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p><strong>OnWebs Cache:</strong> ' . esc_html( $texts[ $msg ] ) . '</p></div>';
		}
		if ( OnWebs_Cache_Config::get( 'enabled' ) ) {
			$problem = OnWebs_Cache_Storage::writable_problem();
			$err     = OnWebs_Cache_Storage::last_error();
			if ( '' !== $problem || $err ) {
				echo '<div class="notice notice-error"><p><strong>OnWebs Cache:</strong> ' . esc_html__( 'Pages cannot be stored in the cache folder, so every visit is built by PHP.', 'onwebs-cache' ) . ' <code dir="ltr">' . esc_html( '' !== $problem ? $problem : $err['what'] ) . '</code> ' . esc_html__( 'Make the folder writable by the web server user (and never run WP-CLI as root).', 'onwebs-cache' ) . '</p></div>';
			}
			if ( OnWebs_Cache_Htaccess::is_nginx() ) {
				$test = OnWebs_Cache_Nginx::last_test();
				if ( $test && ! $test['ok'] ) {
					echo '<div class="notice notice-warning"><p><strong>OnWebs Cache:</strong> ' . esc_html__( 'The nginx snippet was not detected, so cached pages are not being served.', 'onwebs-cache' ) . ' <a href="' . esc_url( self::page_url() . '#onwebs-server' ) . '">' . esc_html__( 'Open the server settings.', 'onwebs-cache' ) . '</a></p></div>';
				}
			} elseif ( ! OnWebs_Cache_Htaccess::is_current() ) {
				echo '<div class="notice notice-warning"><p><strong>OnWebs Cache:</strong> ' . esc_html__( 'The .htaccess rules are missing or outdated, so cached pages are not being served.', 'onwebs-cache' ) . ' <a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Open settings and save to fix it.', 'onwebs-cache' ) . '</a></p></div>';
			}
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
	 * @param int    $min   Minimum.
	 * @param int    $max   Maximum (0 = none).
	 */
	private static function number( $key, $label, $help = '', $min = 0, $max = 0 ) {
		printf(
			'<tr><th scope="row"><label for="ow-%2$s">%1$s</label></th><td><input id="ow-%2$s" type="number" min="%5$d"%6$s class="small-text" name="onwebs_cache[%2$s]" value="%3$d">%4$s</td></tr>',
			esc_html( $label ),
			esc_attr( $key ),
			(int) OnWebs_Cache_Config::get( $key ),
			$help ? '<p class="description">' . esc_html( $help ) . '</p>' : '',
			(int) $min,
			$max ? ' max="' . (int) $max . '"' : ''
		);
	}

	/**
	 * A one-line text row.
	 *
	 * @param string $key   Setting.
	 * @param string $label Label.
	 * @param string $help  Help.
	 */
	private static function text( $key, $label, $help = '' ) {
		printf(
			'<tr><th scope="row"><label for="ow-%2$s">%1$s</label></th><td><input id="ow-%2$s" type="text" dir="ltr" class="regular-text code" name="onwebs_cache[%2$s]" value="%3$s">%4$s</td></tr>',
			esc_html( $label ),
			esc_attr( $key ),
			esc_attr( (string) OnWebs_Cache_Config::get( $key ) ),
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
	 * Status line pieces.
	 *
	 * @return string HTML.
	 */
	private static function status_html() {
		$stats = OnWebs_Cache_Storage::stats();
		$q     = OnWebs_Cache_Queue::pending();
		$last  = get_option( OnWebs_Cache_Preload::LAST );
		$seen  = (int) get_option( OnWebs_Cache_Preload::CLI_SEEN, 0 );
		$parts = array();

		$parts[] = sprintf(
			/* translators: 1: pages, 2: size */
			esc_html__( 'Cached pages: %1$s (%2$s)', 'onwebs-cache' ),
			'<strong>' . esc_html( number_format_i18n( $stats['pages'] ) ) . '</strong>',
			esc_html( size_format( $stats['bytes'] ) )
		);
		$parts[] = sprintf(
			/* translators: %s: count */
			esc_html__( 'Stale copies: %s', 'onwebs-cache' ),
			'<strong>' . esc_html( number_format_i18n( $stats['stale'] ) ) . '</strong>'
		);
		$parts[] = sprintf(
			/* translators: 1: urgent, 2: secondary, 3: missing, 4: refresh */
			esc_html__( 'Queue: urgent %1$s, pagination %2$s, missing %3$s, refresh %4$s', 'onwebs-cache' ),
			'<strong>' . esc_html( number_format_i18n( $q[0] ) ) . '</strong>',
			esc_html( number_format_i18n( $q[1] ) ),
			esc_html( number_format_i18n( $q[2] ) ),
			esc_html( number_format_i18n( $q[3] ) )
		);
		if ( OnWebs_Cache_Htaccess::is_nginx() ) {
			$test    = OnWebs_Cache_Nginx::last_test();
			$parts[] = esc_html__( 'nginx:', 'onwebs-cache' ) . ' <strong>' . ( $test ? ( $test['ok'] ? esc_html__( 'OK', 'onwebs-cache' ) : '<span style="color:#b32d2e">' . esc_html( $test['status'] ) . '</span>' ) : esc_html__( 'not tested', 'onwebs-cache' ) ) . '</strong>';
		} else {
			$parts[] = esc_html__( '.htaccess rules:', 'onwebs-cache' ) . ' <strong>' . ( OnWebs_Cache_Htaccess::is_current() ? esc_html__( 'OK', 'onwebs-cache' ) : '<span style="color:#b32d2e">' . esc_html__( 'missing', 'onwebs-cache' ) . '</span>' ) . '</strong>';
		}
		if ( is_array( $last ) && ! empty( $last['time'] ) ) {
			$parts[] = sprintf(
				/* translators: 1: time ago, 2: pages */
				esc_html__( 'Last preload run: %1$s ago, %2$d pages warmed', 'onwebs-cache' ),
				esc_html( human_time_diff( (int) $last['time'] ) ),
				(int) $last['warmed']
			);
		}
		if ( $seen ) {
			$parts[] = sprintf(
				/* translators: %s: time ago */
				esc_html__( 'System timer (WP-CLI) last ran %s ago', 'onwebs-cache' ),
				esc_html( human_time_diff( $seen ) )
			);
		}
		return implode( ' &nbsp;|&nbsp; ', $parts );
	}

	/**
	 * Settings page.
	 */
	public static function render() {
		$nginx = OnWebs_Cache_Htaccess::is_nginx();
		$rows  = get_transient( 'onwebs_cache_import_rows_' . get_current_user_id() );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'OnWebs Cache', 'onwebs-cache' ); ?></h1>

			<div class="card" style="max-width:none">
				<h2><?php esc_html_e( 'Status', 'onwebs-cache' ); ?></h2>
				<p><?php echo self::status_html(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped piece by piece. ?></p>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( self::action_url( 'purge_all' ) ); ?>"><?php esc_html_e( 'Purge all pages', 'onwebs-cache' ); ?></a>
					<a class="button" href="<?php echo esc_url( self::action_url( 'preload' ) ); ?>"><?php esc_html_e( 'Preload all pages', 'onwebs-cache' ); ?></a>
					<?php if ( is_array( get_option( 'wp_rocket_settings' ) ) ) : ?>
						<a class="button" href="<?php echo esc_url( self::action_url( 'import_wp_rocket' ) ); ?>"><?php esc_html_e( 'Import WP Rocket settings', 'onwebs-cache' ); ?></a>
					<?php endif; ?>
				</p>
				<?php if ( is_array( $rows ) && $rows ) : ?>
					<table class="widefat striped" style="max-width:1100px">
						<thead><tr><th><?php esc_html_e( 'WP Rocket setting', 'onwebs-cache' ); ?></th><th><?php esc_html_e( 'WP Rocket value', 'onwebs-cache' ); ?></th><th><?php esc_html_e( 'OnWebs value', 'onwebs-cache' ); ?></th><th><?php esc_html_e( 'Action', 'onwebs-cache' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( $rows as $r ) : ?>
							<tr><td><code><?php echo esc_html( $r[0] ); ?></code></td><td dir="ltr"><?php echo esc_html( $r[1] ); ?></td><td dir="ltr"><?php echo esc_html( $r[2] ); ?></td><td><?php echo esc_html( $r[3] ); ?></td></tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="onwebs_cache">
				<input type="hidden" name="do" value="save">
				<?php wp_nonce_field( 'onwebs_cache_save' ); ?>

				<h2><?php esc_html_e( 'Page cache', 'onwebs-cache' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					self::checkbox( 'enabled', __( 'Page cache', 'onwebs-cache' ), __( 'Anonymous visitors get a static HTML copy served directly by the web server.', 'onwebs-cache' ) );
					self::checkbox( 'cache_home', __( 'Home page', 'onwebs-cache' ) );
					self::checkbox( 'cache_singular', __( 'Posts, pages and products', 'onwebs-cache' ) );
					self::checkbox( 'cache_archives', __( 'Categories, shop and archives', 'onwebs-cache' ) );
					self::textarea( 'exclude_paths', __( 'Never cache paths', 'onwebs-cache' ), __( 'One URL path prefix per line, e.g. /landing/. Cart, checkout, account, search and logged-in users are always excluded.', 'onwebs-cache' ) );
					self::textarea( 'exclude_regex', __( 'Never cache (regular expressions)', 'onwebs-cache' ), __( 'One regular expression per line, matched case-insensitively against the decoded path, e.g. ^/product/gift-card. Lines with spaces or quotes are ignored.', 'onwebs-cache' ) );
					self::textarea( 'bypass_cookies', __( 'Bypass cookies', 'onwebs-cache' ), __( 'Visitors carrying one of these cookies (part of the name is enough) always get a fresh page. Logged-in, password and comment-author cookies are always included.', 'onwebs-cache' ) );
					self::textarea( 'ignored_params', __( 'Ignored query parameters', 'onwebs-cache' ), __( 'Tracking parameters that do not change the page; such requests are still served from cache. Remove "ref" if an affiliate plugin uses it.', 'onwebs-cache' ) );
					self::checkbox( 'browser_cache', __( 'Browser caching and compression', 'onwebs-cache' ), __( 'Long expiry headers for images, fonts, CSS and JS; gzip for text (Apache/LiteSpeed only).', 'onwebs-cache' ) );
					?>
				</table>

				<h2><?php esc_html_e( 'Shoppers & stale cache', 'onwebs-cache' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					self::checkbox( 'cache_cart_visitors', __( 'Serve cached pages to visitors with a cart', 'onwebs-cache' ), __( 'Like WP Rocket: visitors with items in the cart get cached pages and the mini-cart is filled by WooCommerce cart fragments. Pages built for them are never stored. Turn off if your theme prints the cart in the HTML without cart fragments.', 'onwebs-cache' ) );
					self::checkbox( 'stale_serve', __( 'Serve the old copy while rebuilding', 'onwebs-cache' ), __( 'When a page is purged, its previous copy is served for a short time while the new one is built, so nobody waits for a build.', 'onwebs-cache' ) );
					self::number( 'stale_max_minutes', __( 'Maximum age of an old copy (minutes)', 'onwebs-cache' ), __( 'Older copies are deleted. Default 10.', 'onwebs-cache' ), 1, 120 );
					self::checkbox( 'stale_on_purge_all', __( 'Keep old copies on "purge all"', 'onwebs-cache' ), __( 'For the "Purge all pages" button and saving settings that change the HTML. Automatic purges (plugin, theme and core updates, WooCommerce and theme settings) always keep old copies while pages are rebuilt. On a big site most pages still become misses after the maximum age above.', 'onwebs-cache' ) );
					self::checkbox( 'rebuild_now', __( 'Rebuild purged pages immediately', 'onwebs-cache' ), __( 'Right after a product is saved or an order changes stock, the product, home, shop and category pages are rebuilt in the background of that request.', 'onwebs-cache' ) );
					self::number( 'rebuild_now_max', __( 'Pages rebuilt immediately per change', 'onwebs-cache' ), __( 'Each rebuild keeps one PHP worker busy for a few seconds. Use 2 on small PHP-FPM pools.', 'onwebs-cache' ), 1, 10 );
					self::checkbox( 'purge_listings_on_qty', __( 'Purge listings when only the stock quantity changes', 'onwebs-cache' ), __( 'Off: an order only refreshes the product page (listings are refreshed when stock status or price changes). Turn on if your listings show quantities.', 'onwebs-cache' ) );
					?>
				</table>

				<h2 id="onwebs-server"><?php esc_html_e( 'Server', 'onwebs-cache' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					self::checkbox( 'gzip_files', __( 'Precompressed files', 'onwebs-cache' ), __( 'Also store index.html.gz so nginx (gzip_static) and Apache serve compressed pages without CPU.', 'onwebs-cache' ) );
					self::checkbox( 'mobile_separate', __( 'Separate mobile cache', 'onwebs-cache' ), __( 'Only for themes that print different HTML for phones (wp_is_mobile). Most responsive themes do not need it.', 'onwebs-cache' ) );
					self::text( 'loopback_ip', __( 'Loopback IP', 'onwebs-cache' ), __( 'Rebuild and preload requests connect to this IP instead of the public DNS (e.g. 127.0.0.1), so they skip the CDN. Leave empty to use DNS.', 'onwebs-cache' ) );
					?>
					<tr>
						<th scope="row"><?php esc_html_e( 'nginx configuration', 'onwebs-cache' ); ?></th>
						<td>
							<?php if ( $nginx ) : ?>
								<p><?php esc_html_e( 'This site runs on nginx, which ignores .htaccess. Ask the server owner to add this configuration and reload nginx; the plugin never writes nginx files. It mirrors the rules above: copy it again after changing them.', 'onwebs-cache' ); ?></p>
							<?php else : ?>
								<p><?php esc_html_e( 'Only needed on nginx (this site uses .htaccess).', 'onwebs-cache' ); ?></p>
							<?php endif; ?>
							<textarea readonly dir="ltr" rows="<?php echo $nginx ? 18 : 6; ?>" class="large-text code" onclick="this.select()"><?php echo esc_textarea( OnWebs_Cache_Nginx::snippet() ); ?></textarea>
							<p class="description"><code>wp onwebs-cache nginx</code></p>
							<p><a class="button" href="<?php echo esc_url( self::action_url( 'nginx_test' ) ); ?>"><?php esc_html_e( 'Test: is the cache served by the web server?', 'onwebs-cache' ); ?></a></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Preload', 'onwebs-cache' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					self::checkbox( 'preload', __( 'Preload', 'onwebs-cache' ), __( 'Visit every product, page, post and category in the background so visitors never wait for a page to be built.', 'onwebs-cache' ) );
					self::checkbox( 'preload_on_purge', __( 'Rebuild after purge', 'onwebs-cache' ), __( 'Queue pages right after they are purged by an edit, order or comment.', 'onwebs-cache' ) );
					self::number( 'preload_per_run', __( 'Pages per minute', 'onwebs-cache' ), __( 'For WP-Cron runs. A system timer (wp onwebs-cache preload --run) works through the queue as fast as the server allows.', 'onwebs-cache' ), 1, 100 );
					self::checkbox( 'sitemap_preload', __( 'Read XML sitemaps', 'onwebs-cache' ), __( 'Once a day, also queue the URLs listed in the Rank Math, Yoast or WordPress sitemap.', 'onwebs-cache' ) );
					self::number( 'preload_term_pages', __( 'Listing pages to preload', 'onwebs-cache' ), __( 'Pages 2..N of every category and the shop (0 = only the first page).', 'onwebs-cache' ), 0, 50 );
					self::number( 'refresh_hours', __( 'Refresh pages older than (hours)', 'onwebs-cache' ), __( 'Re-render old pages in place when the server is idle, so security tokens in forms stay valid. Keep it under 24. 0 = off.', 'onwebs-cache' ), 0, 720 );
					self::number( 'ttl_hours', __( 'Lifetime (hours)', 'onwebs-cache' ), __( '0 = never (purges keep pages fresh). Otherwise pages are re-rendered in place after this many hours.', 'onwebs-cache' ), 0, 720 );
					?>
				</table>

				<h2><?php esc_html_e( 'Front-end optimisation', 'onwebs-cache' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					self::checkbox( 'defer_js', __( 'Defer JavaScript', 'onwebs-cache' ), __( 'Uses the WordPress script-loading API, which only defers scripts where it is safe. Leave off if another plugin optimises JavaScript.', 'onwebs-cache' ) );
					self::textarea( 'defer_exclude', __( 'Do not defer (script handles)', 'onwebs-cache' ) );
					self::checkbox( 'lazy_images', __( 'Lazy-load images and iframes', 'onwebs-cache' ) );
					self::number( 'lazy_skip', __( 'Skip first images', 'onwebs-cache' ), __( 'Images at the top of the page load immediately.', 'onwebs-cache' ), 0, 50 );
					self::checkbox( 'cart_fragments', __( 'Smart cart fragments', 'onwebs-cache' ), __( 'Skip the WooCommerce cart refresh request while the cart is empty. Has no effect while cart visitors are served from cache (they need the fragments script).', 'onwebs-cache' ) );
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
