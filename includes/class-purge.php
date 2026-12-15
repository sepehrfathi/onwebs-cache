<?php
/**
 * Smart purging: when content changes, delete exactly the pages that show it.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * Purge rules.
 */
final class OnWebs_Cache_Purge {

	/**
	 * URLs purged in this request (re-warmed at shutdown).
	 *
	 * @var string[]
	 */
	private static $purged = array();

	/**
	 * Whether everything was purged in this request.
	 *
	 * @var bool
	 */
	private static $purged_all = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'save_post', array( __CLASS__, 'post' ), 20 );
		add_action( 'deleted_post', array( __CLASS__, 'post' ) );
		add_action( 'trashed_post', array( __CLASS__, 'post' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'transition' ), 20, 3 );

		add_action( 'wp_insert_comment', array( __CLASS__, 'comment' ) );
		add_action( 'edit_comment', array( __CLASS__, 'comment' ) );
		add_action( 'wp_set_comment_status', array( __CLASS__, 'comment' ) );

		add_action( 'edited_term', array( __CLASS__, 'term' ), 10, 3 );
		add_action( 'delete_term', array( __CLASS__, 'term' ), 10, 3 );

		// WooCommerce stock / price changes (orders reduce stock without saving the product).
		foreach ( array( 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock', 'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status', 'woocommerce_update_product', 'woocommerce_update_product_variation' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'product' ) );
		}

		// Site-wide changes.
		foreach ( array( 'switch_theme', 'wp_update_nav_menu', 'customize_save_after', 'update_option_sidebars_widgets', 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete', 'elementor/core/files/clear_cache', 'update_option_permalink_structure', 'update_option_blogname', 'update_option_blogdescription', 'woocommerce_settings_saved', 'onwebs_cache_purge_all' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'all' ) );
		}
		// Elementor / theme templates (header, footer, popups) appear everywhere.
		add_action( 'onwebs_cache_purge_url', array( __CLASS__, 'url' ) );
		add_action( 'onwebs_cache_purge_post', array( __CLASS__, 'post' ) );

		add_action( 'shutdown', array( __CLASS__, 'rewarm' ) );
	}

	/**
	 * Purge one URL (and remember it for re-warming).
	 *
	 * @param string $url       URL.
	 * @param bool   $recursive Include pages below it (pagination).
	 */
	public static function url( $url, $recursive = false ) {
		if ( ! $url || is_wp_error( $url ) ) {
			return;
		}
		OnWebs_Cache_Storage::purge_url( $url, $recursive );
		self::$purged[ $url ] = true;
	}

	/**
	 * Purge everything.
	 */
	public static function all() {
		if ( self::$purged_all ) {
			return;
		}
		OnWebs_Cache_Storage::purge_all();
		self::$purged_all = true;
		do_action( 'onwebs_cache_purged_all' );
	}

	/**
	 * Status changes (publish/unpublish).
	 *
	 * @param string  $new  New status.
	 * @param string  $old  Old status.
	 * @param WP_Post $post Post.
	 */
	public static function transition( $new, $old, $post ) {
		if ( $new !== $old && ( 'publish' === $new || 'publish' === $old ) ) {
			self::post( $post->ID );
		}
	}

	/**
	 * Purge a post and every listing that shows it.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || 'auto-draft' === $post->post_status ) {
			return;
		}
		if ( in_array( $post->post_type, array( 'elementor_library', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_block', 'e-floating-buttons', 'custom_css' ), true ) ) {
			self::all();
			return;
		}
		if ( in_array( $post->post_type, array( 'shop_order', 'shop_order_placehold', 'shop_coupon', 'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request', 'scheduled-action' ), true ) ) {
			return;
		}
		$type = get_post_type_object( $post->post_type );
		if ( ! $type || ! $type->public ) {
			return;
		}

		self::url( get_permalink( $post ) );
		self::url( home_url( '/' ) );

		$page_for_posts = (int) get_option( 'page_for_posts' );
		if ( 'post' === $post->post_type && $page_for_posts ) {
			self::url( get_permalink( $page_for_posts ), true );
		}
		if ( 'product' === $post->post_type && function_exists( 'wc_get_page_id' ) && wc_get_page_id( 'shop' ) > 0 ) {
			self::url( get_permalink( wc_get_page_id( 'shop' ) ), true );
		}
		$archive = get_post_type_archive_link( $post->post_type );
		if ( $archive && 'post' !== $post->post_type ) {
			self::url( $archive, true );
		}

		foreach ( get_object_taxonomies( $post->post_type ) as $tax ) {
			$terms = get_the_terms( $post, $tax );
			if ( ! $terms || is_wp_error( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				self::term_and_parents( $term );
			}
		}
		if ( post_type_supports( $post->post_type, 'author' ) ) {
			self::url( get_author_posts_url( (int) $post->post_author ), true );
		}
	}

	/**
	 * Purge a term archive and its parents.
	 *
	 * @param WP_Term $term Term.
	 */
	private static function term_and_parents( $term ) {
		$seen = 0;
		while ( $term && ! is_wp_error( $term ) && $seen < 10 ) {
			$tax = get_taxonomy( $term->taxonomy );
			if ( $tax && $tax->public ) {
				self::url( get_term_link( $term ), true );
			}
			$term = $term->parent ? get_term( $term->parent, $term->taxonomy ) : null;
			++$seen;
		}
	}

	/**
	 * Term edited or deleted.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function term( $term_id, $tt_id, $taxonomy ) {
		if ( in_array( $taxonomy, array( 'nav_menu', 'product_shipping_class', 'product_visibility', 'product_type' ), true ) ) {
			return;
		}
		$term = get_term( (int) $term_id, $taxonomy );
		if ( $term && ! is_wp_error( $term ) ) {
			self::term_and_parents( $term );
		}
		self::url( home_url( '/' ) );
	}

	/**
	 * Comment / review changed.
	 *
	 * @param int $comment_id Comment ID.
	 */
	public static function comment( $comment_id ) {
		$comment = get_comment( $comment_id );
		if ( $comment && $comment->comment_post_ID ) {
			self::url( get_permalink( (int) $comment->comment_post_ID ) );
		}
	}

	/**
	 * WooCommerce product object or ID changed.
	 *
	 * @param mixed $product Product or ID.
	 */
	public static function product( $product ) {
		$id = 0;
		if ( is_object( $product ) && method_exists( $product, 'get_id' ) ) {
			$id = method_exists( $product, 'get_parent_id' ) && $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		} elseif ( is_numeric( $product ) ) {
			$id = (int) $product;
			$parent = wp_get_post_parent_id( $id );
			if ( $parent && 'product_variation' === get_post_type( $id ) ) {
				$id = $parent;
			}
		}
		if ( $id ) {
			self::post( $id );
		}
	}

	/**
	 * Queue purged URLs for re-warming.
	 */
	public static function rewarm() {
		if ( ! OnWebs_Cache_Config::get( 'preload' ) || ! OnWebs_Cache_Config::get( 'preload_on_purge' ) ) {
			return;
		}
		if ( self::$purged_all ) {
			OnWebs_Cache_Preload::queue_all();
		} elseif ( self::$purged ) {
			OnWebs_Cache_Preload::queue( array_keys( self::$purged ), true );
		}
	}
}
