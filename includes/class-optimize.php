<?php
/**
 * Safe front-end optimisations.
 *
 * Everything here uses WordPress' own APIs (script loading strategies, enqueue
 * queue) or touches only tags it fully understands, so themes and page builders keep working.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * Front-end tweaks.
 */
final class OnWebs_Cache_Optimize {

	/**
	 * Hooks.
	 */
	public static function init() {
		if ( OnWebs_Cache_Config::get( 'disable_emojis' ) ) {
			add_action( 'init', array( __CLASS__, 'disable_emojis' ) );
		}
		if ( OnWebs_Cache_Config::get( 'heartbeat' ) ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'frontend_heartbeat' ), 100 );
			add_filter( 'heartbeat_settings', array( __CLASS__, 'heartbeat_interval' ) );
		}
		if ( OnWebs_Cache_Config::get( 'remove_migrate' ) ) {
			add_action( 'wp_default_scripts', array( __CLASS__, 'remove_migrate' ) );
		}
		if ( OnWebs_Cache_Config::get( 'cart_fragments' ) ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'cart_fragments' ), 999 );
			// Widgets (e.g. Elementor menu cart) enqueue it while the page renders.
			add_action( 'wp_print_footer_scripts', array( __CLASS__, 'cart_fragments' ), 0 );
		}
		if ( OnWebs_Cache_Config::get( 'defer_js' ) ) {
			add_action( 'wp_print_scripts', array( __CLASS__, 'defer_scripts' ), PHP_INT_MAX );
			add_action( 'wp_print_footer_scripts', array( __CLASS__, 'defer_scripts' ), 1 );
		}
		add_filter( 'onwebs_cache_html', array( __CLASS__, 'html' ), 10, 2 );
	}

	/**
	 * Whether we are rendering a normal front-end page.
	 *
	 * @return bool
	 */
	private static function is_frontend() {
		if ( is_admin() || wp_doing_ajax() || is_customize_preview() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		// Page-builder editors and previews.
		// phpcs:ignore WordPress.Security.NonceVerification
		if ( isset( $_GET['elementor-preview'] ) || isset( $_GET['fl_builder'] ) || isset( $_GET['et_fb'] ) || isset( $_GET['ct_builder'] ) || isset( $_GET['preview'] ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Remove the emoji detection script and styles.
	 */
	public static function disable_emojis() {
		remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
		remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
		remove_action( 'wp_print_styles', 'print_emoji_styles' );
		remove_action( 'admin_print_styles', 'print_emoji_styles' );
		remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_styles' );
		remove_action( 'admin_enqueue_scripts', 'wp_enqueue_emoji_styles' );
		remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
		remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
		remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );
		add_filter(
			'wp_resource_hints',
			function ( $urls, $relation ) {
				if ( 'dns-prefetch' === $relation ) {
					$urls = array_filter(
						$urls,
						function ( $u ) {
							return false === strpos( is_array( $u ) ? (string) ( isset( $u['href'] ) ? $u['href'] : '' ) : (string) $u, 's.w.org' );
						}
					);
				}
				return $urls;
			},
			10,
			2
		);
	}

	/**
	 * No heartbeat on the front end.
	 */
	public static function frontend_heartbeat() {
		if ( ! is_user_logged_in() ) {
			wp_deregister_script( 'heartbeat' );
		}
	}

	/**
	 * Slower heartbeat in the dashboard.
	 *
	 * @param array $settings Settings.
	 * @return array
	 */
	public static function heartbeat_interval( $settings ) {
		$settings['interval'] = 60;
		return $settings;
	}

	/**
	 * Drop jQuery Migrate on the front end.
	 *
	 * @param WP_Scripts $scripts Scripts.
	 */
	public static function remove_migrate( $scripts ) {
		if ( is_admin() || empty( $scripts->registered['jquery'] ) ) {
			return;
		}
		$scripts->registered['jquery']->deps = array_diff( $scripts->registered['jquery']->deps, array( 'jquery-migrate' ) );
	}

	/**
	 * WooCommerce cart fragments make an uncached AJAX request on every page view.
	 * With an empty cart there is nothing to refresh, and add-to-cart responses carry
	 * their own fragments, so the script is only needed once the cart has items.
	 */
	public static function cart_fragments() {
		// Cart visitors are served cached pages built without a cart: those pages must keep the
		// fragments script, or the mini-cart would look empty for them.
		if ( OnWebs_Cache_Config::get( 'cache_cart_visitors' ) ) {
			return;
		}
		if ( ! self::is_frontend()|| ! function_exists( 'WC' ) || ! wp_script_is( 'wc-cart-fragments', 'enqueued' ) ) {
			return;
		}
		if ( is_cart() || is_checkout() ) {
			return;
		}
		// Another queued script (e.g. a custom mini-cart) relies on it: keep it.
		$wp_scripts = wp_scripts();
		foreach ( $wp_scripts->queue as $handle ) {
			if ( 'wc-cart-fragments' !== $handle && ! empty( $wp_scripts->registered[ $handle ] ) && in_array( 'wc-cart-fragments', (array) $wp_scripts->registered[ $handle ]->deps, true ) ) {
				return;
			}
		}
		$empty = ! WC()->cart || WC()->cart->is_empty();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$has_cookie = isset( $_COOKIE['woocommerce_items_in_cart'] ) && '0' !== (string) $_COOKIE['woocommerce_items_in_cart'];
		if ( $empty && ! $has_cookie ) {
			wp_dequeue_script( 'wc-cart-fragments' );
		}
	}

	/**
	 * Mark every queued script as "defer" through the core loading-strategy API.
	 * Core only applies it where it is safe (no inline "after" code, all dependents deferrable).
	 */
	public static function defer_scripts() {
		if ( ! self::is_frontend() ) {
			return;
		}
		$wp_scripts = wp_scripts();
		$exclude    = array_map( 'strtolower', OnWebs_Cache_Config::lines( 'defer_exclude' ) );
		$handles    = array();
		$stack      = $wp_scripts->queue;
		while ( $stack ) {
			$h = array_pop( $stack );
			if ( isset( $handles[ $h ] ) || empty( $wp_scripts->registered[ $h ] ) ) {
				continue;
			}
			$handles[ $h ] = true;
			foreach ( (array) $wp_scripts->registered[ $h ]->deps as $dep ) {
				$stack[] = $dep;
			}
		}
		foreach ( array_keys( $handles ) as $h ) {
			$obj = $wp_scripts->registered[ $h ];
			if ( in_array( strtolower( $h ), $exclude, true ) || ! $obj->src || $wp_scripts->get_data( $h, 'strategy' ) || $wp_scripts->get_data( $h, 'conditional' ) ) {
				continue;
			}
			$wp_scripts->add_data( $h, 'strategy', 'defer' );
		}
	}

	/**
	 * HTML pass: lazy media, optional light minification.
	 *
	 * @param string $html  Page.
	 * @param bool   $store Whether the page will be cached.
	 * @return string
	 */
	public static function html( $html, $store ) {
		unset( $store );
		if ( ! self::is_frontend() ) {
			return $html;
		}
		if ( OnWebs_Cache_Config::get( 'lazy_images' ) ) {
			$html = self::lazy( $html );
		}
		if ( OnWebs_Cache_Config::get( 'minify_html' ) ) {
			$html = self::minify( $html );
		}
		return $html;
	}

	/**
	 * Add loading="lazy" + decoding="async" to images and iframes in the body,
	 * leaving the first few images (likely above the fold) untouched.
	 *
	 * @param string $html Page.
	 * @return string
	 */
	private static function lazy( $html ) {
		$body = stripos( $html, '<body' );
		if ( false === $body ) {
			return $html;
		}
		$head  = substr( $html, 0, $body );
		$rest  = substr( $html, $body );
		$skip  = (int) OnWebs_Cache_Config::get( 'lazy_skip' );
		$count = 0;
		// Leave <noscript>, <script>, <template>, <textarea> contents alone.
		$parts = preg_split( '#(<(noscript|script|template|textarea)\b.*?</\2>)#is', $rest, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return $html;
		}
		$out = '';
		for ( $i = 0, $n = count( $parts ); $i < $n; $i++ ) {
			$chunk = $parts[ $i ];
			if ( 1 === $i % 3 ) {
				$out .= $chunk; // Protected block.
				continue;
			}
			if ( 2 === $i % 3 ) {
				continue; // Tag name capture.
			}
			$out .= preg_replace_callback(
				'#<(img|iframe)\b[^>]*>#i',
				function ( $m ) use ( &$count, $skip ) {
					$tag  = $m[0];
					$name = strtolower( $m[1] );
					if ( 'img' === $name ) {
						++$count;
					}
					if ( preg_match( '/\sloading\s*=|data-no-lazy|skip-lazy|fetchpriority\s*=\s*["\']?high|data-src\s*=|data-lazy/i', $tag ) ) {
						return $tag;
					}
					if ( 'img' === $name && $count <= $skip ) {
						return $tag;
					}
					$add = ' loading="lazy"';
					if ( 'img' === $name && ! preg_match( '/\sdecoding\s*=/i', $tag ) ) {
						$add .= ' decoding="async"';
					}
					return preg_replace( '#\s*/?>$#', $add . ( '/>' === substr( $tag, -2 ) ? ' />' : '>' ), $tag, 1 );
				},
				$chunk
			);
		}
		return $head . $out;
	}

	/**
	 * Light, safe HTML minification: drop comments and whitespace between tags,
	 * never inside <pre>, <textarea>, <script> or <style>.
	 *
	 * @param string $html Page.
	 * @return string
	 */
	private static function minify( $html ) {
		$parts = preg_split( '#(<(pre|textarea|script|style)\b.*?</\2>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return $html;
		}
		$out = '';
		for ( $i = 0, $n = count( $parts ); $i < $n; $i++ ) {
			if ( 1 === $i % 3 ) {
				$out .= $parts[ $i ];
				continue;
			}
			if ( 2 === $i % 3 ) {
				continue;
			}
			$chunk = preg_replace( '/<!--(?!\s*\[if|\s*<!\[endif|\s*(?:Cached by|OnWebs))(?:(?!-->).)*-->/s', '', $parts[ $i ] );
			$chunk = preg_replace( '/>\s{2,}</', '> <', $chunk );
			$chunk = preg_replace( '/[\t ]{2,}/', ' ', $chunk );
			$chunk = preg_replace( '/\n\s*\n+/', "\n", $chunk );
			$out  .= $chunk;
		}
		return $out;
	}
}
