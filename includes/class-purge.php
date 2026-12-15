<?php
/**
 * Smart purging: when content changes, retire exactly the pages that show it and rebuild them.
 *
 * @package OnWebs_Cache
 */

defined( 'ABSPATH' ) || exit;

/**
 * Purge rules.
 */
final class OnWebs_Cache_Purge {

	/**
	 * Posts already purged in this request: id => level.
	 *
	 * @var array
	 */
	private static $done_posts = array();

	/**
	 * URLs already purged in this request: url => mode.
	 *
	 * @var array
	 */
	private static $done_urls = array();

	/**
	 * Whether everything was purged in this request.
	 *
	 * @var bool
	 */
	private static $purged_all = false;

	/**
	 * Depth of WooCommerce stock updates in progress (order stock reduction).
	 *
	 * @var int
	 */
	private static $stock_ctx = 0;

	/**
	 * Template post types: they appear on every page.
	 *
	 * @var string[]
	 */
	const TEMPLATE_TYPES = array( 'elementor_library', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_block', 'e-floating-buttons', 'custom_css' );

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'save_post', array( __CLASS__, 'save_post' ), 20, 2 );
		// Every hook after a status/slug change sees the new permalink: delete the old one first.
		add_action( 'post_updated', array( __CLASS__, 'post_updated' ), 5, 3 );
		add_action( 'wp_trash_post', array( __CLASS__, 'before_gone' ), 5 );
		add_action( 'before_delete_post', array( __CLASS__, 'before_gone' ), 5 );
		add_action( 'before_delete_post', array( __CLASS__, 'post' ) );
		add_action( 'trashed_post', array( __CLASS__, 'post' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'transition' ), 20, 3 );
		// Terms removed from a product: those listings no longer show it.
		add_action( 'set_object_terms', array( __CLASS__, 'object_terms' ), 10, 6 );

		add_action( 'wp_insert_comment', array( __CLASS__, 'comment_inserted' ), 10, 2 );
		add_action( 'edit_comment', array( __CLASS__, 'comment' ) );
		add_action( 'transition_comment_status', array( __CLASS__, 'comment_status' ), 10, 3 );

		add_action( 'edited_term', array( __CLASS__, 'term' ), 10, 3 );
		add_action( 'delete_term', array( __CLASS__, 'term' ), 10, 4 );

		// WooCommerce: an order reduces stock inside before_set_stock ... set_stock.
		add_action( 'woocommerce_product_before_set_stock', array( __CLASS__, 'stock_begin' ) );
		add_action( 'woocommerce_variation_before_set_stock', array( __CLASS__, 'stock_begin' ) );
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'stock_end' ) );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'stock_end' ) );
		// Stock status, product edits, new products: product page and every listing.
		foreach ( array( 'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status', 'woocommerce_new_product' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'product_full' ) );
		}
		add_action( 'woocommerce_update_product', array( __CLASS__, 'product_update' ) );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'product_update' ) );
		// Scheduled sales start/end (price changes without a product save).
		add_action( 'wc_after_products_starting_sales', array( __CLASS__, 'products_full' ) );
		add_action( 'wc_after_products_ending_sales', array( __CLASS__, 'products_full' ) );
		// Direct meta writes (imports, price-sync plugins).
		add_action( 'updated_post_meta', array( __CLASS__, 'meta' ), 10, 4 );
		add_action( 'added_post_meta', array( __CLASS__, 'meta' ), 10, 4 );

		// Site-wide changes.
		// Automatic purge-alls keep every page as a stale copy while it is rebuilt (see all()).
		foreach ( array( 'switch_theme', 'wp_update_nav_menu', 'customize_save_after', 'update_option_sidebars_widgets', 'activated_plugin', 'deactivated_plugin', 'elementor/core/files/clear_cache', 'update_option_permalink_structure', 'update_option_blogname', 'update_option_blogdescription', 'woocommerce_settings_saved', 'onwebs_cache_purge_all' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'all' ), 10, 0 );
		}
		add_action( 'upgrader_process_complete', array( __CLASS__, 'upgraded' ), 10, 2 );
		add_action( 'onwebs_cache_purge_url', array( __CLASS__, 'url' ) );
		add_action( 'onwebs_cache_purge_post', array( __CLASS__, 'post' ) );
	}

	/**
	 * Purge one URL and schedule its rebuild.
	 *
	 * @param string      $url  URL.
	 * @param string|bool $mode 'page' or 'pages' (with its /page/N/ pagination); true = 'pages'.
	 * @param bool        $gone The page no longer exists at this URL: delete it (no stale copy, no rebuild).
	 */
	public static function url( $url, $mode = 'page', $gone = false ) {
		if ( ! $url || is_wp_error( $url ) || ! is_string( $url ) ) {
			return;
		}
		$mode = ( true === $mode || 'pages' === $mode ) ? 'pages' : 'page';
		if ( $gone ) {
			if ( isset( self::$done_urls[ $url ] ) && 'gone' === self::$done_urls[ $url ] ) {
				return;
			}
			self::$done_urls[ $url ] = 'gone';
			OnWebs_Cache_Storage::purge_url( $url, 'page', false );
			OnWebs_Cache_Queue::remove( array( $url ) );
			do_action( 'onwebs_cache_purged_url', $url, 'gone' );
			return;
		}
		if ( isset( self::$done_urls[ $url ] ) && ( 'page' === $mode || 'pages' === self::$done_urls[ $url ] ) ) {
			return;
		}
		self::$done_urls[ $url ] = $mode;
		$affected                = OnWebs_Cache_Storage::purge_url( $url, $mode );
		$main                    = OnWebs_Cache_Storage::dir_for_url( $url );
		$main_hit                = false;
		foreach ( $affected as $a ) {
			if ( OnWebs_Cache_Storage::dir_for_url( $a ) === $main ) {
				$main_hit = true;
			} else {
				OnWebs_Cache_Rebuild::schedule( $a, OnWebs_Cache_Queue::P_SECONDARY ); // Pagination.
			}
		}
		// Rebuild right away what was cached (or is still served as a stale copy); uncached pages wait for the preloader.
		OnWebs_Cache_Rebuild::schedule( $url, $main_hit ? OnWebs_Cache_Queue::P_URGENT : OnWebs_Cache_Queue::P_MISSING );
		do_action( 'onwebs_cache_purged_url', $url, $mode );
	}

	/**
	 * Purge everything.
	 *
	 * Automatic purge-alls (plugin/theme/core updates, plugin activation, Elementor CSS, theme
	 * and WooCommerce settings) keep every page as a stale copy while it is rebuilt, when stale
	 * serving is on: visitors keep getting cached pages instead of 3-second builds. The explicit
	 * "Purge all" button and `wp onwebs-cache purge` delete every page, unless "Keep old copies
	 * on purge all" is on.
	 *
	 * @param bool $explicit Requested by the site owner.
	 */
	public static function all( $explicit = false ) {
		if ( self::$purged_all ) {
			return;
		}
		self::$purged_all = true;
		$stale            = OnWebs_Cache_Config::get( 'stale_serve' ) && ( ! $explicit || OnWebs_Cache_Config::get( 'stale_on_purge_all' ) );
		/**
		 * Keep pages as stale copies on this purge-all.
		 *
		 * @param bool $stale    Keep stale copies.
		 * @param bool $explicit Requested by the site owner.
		 */
		$stale = (bool) apply_filters( 'onwebs_cache_purge_all_stale', $stale, (bool) $explicit );
		OnWebs_Cache_Storage::purge_all( $stale );
		do_action( 'onwebs_cache_purged_all' );
		if ( OnWebs_Cache_Config::get( 'preload' ) && OnWebs_Cache_Config::get( 'preload_on_purge' ) ) {
			// Heavy (every URL): done after the response is sent.
			OnWebs_Cache_Rebuild::queue_all_later( $stale ? OnWebs_Cache_Queue::P_SECONDARY : null );
		}
	}

	/**
	 * Plugin/theme/core updates purge everything; translation updates do not.
	 *
	 * @param object $upgrader   Upgrader.
	 * @param array  $hook_extra Details.
	 */
	public static function upgraded( $upgrader = null, $hook_extra = array() ) {
		unset( $upgrader );
		$type = is_array( $hook_extra ) && isset( $hook_extra['type'] ) ? $hook_extra['type'] : '';
		if ( in_array( $type, array( 'plugin', 'theme', 'core' ), true ) ) {
			self::all();
		}
	}

	/**
	 * Status changes (publish/unpublish).
	 *
	 * @param string  $new  New status.
	 * @param string  $old  Old status.
	 * @param WP_Post $post Post.
	 */
	public static function transition( $new, $old, $post ) {
		if ( $new !== $old && ( 'publish' === $new || 'publish' === $old ) && is_object( $post ) ) {
			self::post( $post->ID );
		}
	}

	/**
	 * A post was updated: when it left "publish" or its permalink changed, delete the page at its
	 * old URL (computed from the copy taken before the update) instead of keeping it as stale.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $after   Post after the update.
	 * @param WP_Post $before  Post before the update.
	 */
	public static function post_updated( $post_id, $after = null, $before = null ) {
		if ( ! is_object( $before ) || ! is_object( $after ) || 'publish' !== $before->post_status || wp_is_post_revision( $before ) ) {
			return;
		}
		$type = get_post_type_object( $before->post_type );
		if ( ! $type || ! $type->public ) {
			return;
		}
		$old = get_permalink( $before );
		if ( ! $old || ! is_string( $old ) ) {
			return;
		}
		if ( 'publish' !== $after->post_status ) {
			self::url( $old, 'page', true );
			return;
		}
		if ( $before->post_name !== $after->post_name || (int) $before->post_parent !== (int) $after->post_parent ) {
			$new = get_permalink( $after );
			if ( $new !== $old ) {
				self::url( $old, 'page', true );
			}
		}
		unset( $post_id );
	}

	/**
	 * A published post is about to be trashed or deleted: delete its page while its permalink
	 * still points to it.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function before_gone( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return;
		}
		if ( 'product_variation' === $post->post_type ) {
			return; // The product page stays; post() refreshes it.
		}
		$type = get_post_type_object( $post->post_type );
		if ( $type && $type->public ) {
			self::url( get_permalink( $post ), 'page', true );
		}
	}

	/**
	 * Terms of a post changed: the listings it was removed from must be purged too (post()
	 * only sees the current terms).
	 *
	 * @param int    $object_id  Post ID.
	 * @param array  $terms      Terms given.
	 * @param array  $tt_ids     New term taxonomy IDs.
	 * @param string $taxonomy   Taxonomy.
	 * @param bool   $append     Appended.
	 * @param array  $old_tt_ids Previous term taxonomy IDs.
	 */
	public static function object_terms( $object_id, $terms = array(), $tt_ids = array(), $taxonomy = '', $append = false, $old_tt_ids = array() ) {
		unset( $terms, $append );
		$removed = array_diff( array_map( 'intval', (array) $old_tt_ids ), array_map( 'intval', (array) $tt_ids ) );
		if ( ! $removed || in_array( $taxonomy, array( 'product_visibility', 'product_type', 'product_shipping_class' ), true ) ) {
			return;
		}
		$tax = get_taxonomy( $taxonomy );
		if ( ! $tax || empty( $tax->public ) || empty( $tax->publicly_queryable ) ) {
			return;
		}
		$post = get_post( $object_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return;
		}
		foreach ( $removed as $tt_id ) {
			$term = get_term_by( 'term_taxonomy_id', (int) $tt_id, $taxonomy );
			if ( $term && ! is_wp_error( $term ) ) {
				self::term_and_parents( $term );
			}
		}
	}

	/**
	 * save_post.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public static function save_post( $post_id, $post = null ) {
		unset( $post );
		self::post( $post_id );
	}

	/**
	 * Purge a post and (level "full") every listing that shows it.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $level   'full' or 'page' (the post's own page only).
	 */
	public static function post( $post_id, $level = 'full' ) {
		$level = 'page' === $level ? 'page' : 'full';
		$post  = get_post( $post_id );
		if ( ! $post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || 'auto-draft' === $post->post_status ) {
			return;
		}
		if ( in_array( $post->post_type, self::TEMPLATE_TYPES, true ) ) {
			self::all();
			return;
		}
		if ( 'product_variation' === $post->post_type && $post->post_parent ) {
			self::post( (int) $post->post_parent, $level );
			return;
		}
		$type = get_post_type_object( $post->post_type );
		if ( ! $type || ! $type->public ) {
			return;
		}
		$id = (int) $post->ID;
		if ( isset( self::$done_posts[ $id ] ) && ( 'page' === $level || 'full' === self::$done_posts[ $id ] ) ) {
			return;
		}
		self::$done_posts[ $id ] = $level;

		// Order matters: it is the immediate-rebuild order (product, home, shop, categories).
		// A post that is not published has no page of its own (its old URL was deleted by
		// post_updated()/before_gone(); get_permalink() would now give "?p=ID" or a __trashed slug).
		if ( 'publish' === $post->post_status ) {
			self::url( get_permalink( $post ) );
		}
		if ( 'page' === $level ) {
			return;
		}
		self::url( home_url( '/' ) );

		$page_for_posts = (int) get_option( 'page_for_posts' );
		if ( 'post' === $post->post_type && $page_for_posts ) {
			self::url( get_permalink( $page_for_posts ), 'pages' );
		}
		if ( 'product' === $post->post_type && function_exists( 'wc_get_page_id' ) && wc_get_page_id( 'shop' ) > 0 ) {
			self::url( get_permalink( wc_get_page_id( 'shop' ) ), 'pages' );
		}
		$archive = get_post_type_archive_link( $post->post_type );
		if ( $archive && 'post' !== $post->post_type ) {
			self::url( $archive, 'pages' );
		}

		$taxes = get_object_taxonomies( $post->post_type, 'objects' );
		// Product categories first (most visited listings).
		uksort(
			$taxes,
			function ( $a, $b ) {
				return ( 'product_cat' === $b ) - ( 'product_cat' === $a );
			}
		);
		foreach ( $taxes as $tax ) {
			if ( empty( $tax->public ) || empty( $tax->publicly_queryable ) ) {
				continue;
			}
			$terms = get_the_terms( $post, $tax->name );
			if ( ! $terms || is_wp_error( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				self::term_and_parents( $term );
			}
		}
		if ( 'product' !== $post->post_type && post_type_supports( $post->post_type, 'author' ) ) {
			self::url( get_author_posts_url( (int) $post->post_author ), 'pages' );
		}
		if ( 'product' === $post->post_type ) {
			self::upsell_referrers( $id );
		}
	}

	/**
	 * Product pages that show this product as an upsell (their price/stock box must follow it).
	 * Related products are picked at random from shared categories and are not tracked.
	 *
	 * @param int $id Product ID.
	 */
	private static function upsell_referrers( $id ) {
		global $wpdb;
		/**
		 * Purge the product pages that list a changed product as an upsell.
		 *
		 * @param bool $on Enabled.
		 */
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! apply_filters( 'onwebs_cache_purge_upsell_referrers', true ) ) {
			return;
		}
		// Serialised int arrays store values as ";i:ID;" (keys can match too: only extra purges).
		$like = '%' . $wpdb->esc_like( ';i:' . (int) $id . ';' ) . '%';
		$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_upsell_ids' AND pm.meta_value LIKE %s AND p.post_status = 'publish' AND p.post_type = 'product' LIMIT 20", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $ids as $ref ) {
			if ( (int) $ref !== (int) $id ) {
				self::url( get_permalink( (int) $ref ) ); // Not rebuilt first: queued after the listings.
			}
		}
	}

	/**
	 * Purge a term archive (with pagination) and its parents.
	 *
	 * @param WP_Term $term Term.
	 */
	private static function term_and_parents( $term ) {
		$seen = 0;
		while ( $term && ! is_wp_error( $term ) && $seen < 10 ) {
			$tax = get_taxonomy( $term->taxonomy );
			if ( $tax && $tax->public ) {
				self::url( get_term_link( $term ), 'pages' );
			}
			$term = $term->parent ? get_term( $term->parent, $term->taxonomy ) : null;
			++$seen;
		}
	}

	/**
	 * Term edited or deleted.
	 *
	 * @param int          $term_id      Term ID.
	 * @param int          $tt_id        Term taxonomy ID.
	 * @param string       $taxonomy     Taxonomy.
	 * @param WP_Term|null $deleted_term Copy of the deleted term (delete_term only).
	 */
	public static function term( $term_id, $tt_id = 0, $taxonomy = '', $deleted_term = null ) {
		unset( $tt_id );
		if ( in_array( $taxonomy, array( 'nav_menu', 'product_shipping_class', 'product_visibility', 'product_type' ), true ) ) {
			return;
		}
		$term = is_object( $deleted_term ) ? $deleted_term : get_term( (int) $term_id, $taxonomy );
		if ( $term && ! is_wp_error( $term ) ) {
			if ( is_object( $deleted_term ) ) {
				// The term row is gone: build its link from the copy, then purge the parents.
				$link = get_term_link( $deleted_term );
				if ( is_wp_error( $link ) && $deleted_term->slug ) {
					$tax_obj = get_taxonomy( $taxonomy );
					$base    = $tax_obj && ! empty( $tax_obj->rewrite['slug'] ) ? $tax_obj->rewrite['slug'] : $taxonomy;
					$link    = home_url( '/' . trim( $base, '/' ) . '/' . $deleted_term->slug . '/' );
				}
				self::url( $link, 'pages' );
				if ( $deleted_term->parent ) {
					self::term_and_parents( get_term( $deleted_term->parent, $taxonomy ) );
				}
			} else {
				self::term_and_parents( $term );
			}
		}
		self::url( home_url( '/' ) );
	}

	/**
	 * New comment: only approved ones are visible.
	 *
	 * @param int        $comment_id Comment ID.
	 * @param WP_Comment $comment    Comment.
	 */
	public static function comment_inserted( $comment_id, $comment = null ) {
		$comment = is_object( $comment ) ? $comment : get_comment( $comment_id );
		if ( $comment && '1' === (string) $comment->comment_approved ) {
			self::comment_post( $comment );
		}
	}

	/**
	 * Comment approved, unapproved, spammed or trashed.
	 *
	 * @param string     $new     New status.
	 * @param string     $old     Old status.
	 * @param WP_Comment $comment Comment.
	 */
	public static function comment_status( $new, $old, $comment ) {
		if ( $new !== $old && ( 'approved' === $new || 'approved' === $old ) && is_object( $comment ) ) {
			self::comment_post( $comment );
		}
	}

	/**
	 * Comment edited: only matters when it is visible.
	 *
	 * @param int $comment_id Comment ID.
	 */
	public static function comment( $comment_id ) {
		$comment = get_comment( $comment_id );
		if ( $comment && '1' === (string) $comment->comment_approved ) {
			self::comment_post( $comment );
		}
	}

	/**
	 * Purge the page a comment belongs to.
	 *
	 * @param WP_Comment $comment Comment.
	 */
	private static function comment_post( $comment ) {
		if ( ! empty( $comment->comment_post_ID ) ) {
			self::url( get_permalink( (int) $comment->comment_post_ID ) );
		}
	}

	/**
	 * Product ID of a product object, variation or ID (variations map to the parent).
	 *
	 * @param mixed $product Product or ID.
	 * @return int
	 */
	private static function product_id( $product ) {
		if ( is_object( $product ) && method_exists( $product, 'get_id' ) ) {
			return method_exists( $product, 'get_parent_id' ) && $product->get_parent_id() ? (int) $product->get_parent_id() : (int) $product->get_id();
		}
		if ( is_numeric( $product ) ) {
			$id     = (int) $product;
			$parent = wp_get_post_parent_id( $id );
			if ( $parent && 'product_variation' === get_post_type( $id ) ) {
				return (int) $parent;
			}
			return $id;
		}
		return 0;
	}

	/**
	 * Level for a stock-quantity change.
	 *
	 * @return string
	 */
	private static function qty_level() {
		return OnWebs_Cache_Config::get( 'purge_listings_on_qty' ) ? 'full' : 'page';
	}

	/**
	 * Stock is about to change (order, manual stock update).
	 *
	 * @param mixed $product Product.
	 */
	public static function stock_begin( $product = null ) {
		unset( $product );
		++self::$stock_ctx;
	}

	/**
	 * Stock changed: the product page (and listings when "purge_listings_on_qty" is on).
	 *
	 * @param mixed $product Product.
	 */
	public static function stock_end( $product = null ) {
		self::$stock_ctx = max( 0, self::$stock_ctx - 1 );
		$id              = self::product_id( $product );
		if ( $id ) {
			self::post( $id, self::qty_level() );
		}
	}

	/**
	 * Product saved. Inside a stock update (order) only the quantity changed.
	 *
	 * @param mixed $product Product or ID.
	 */
	public static function product_update( $product ) {
		$id = self::product_id( $product );
		if ( $id ) {
			self::post( $id, self::$stock_ctx > 0 ? self::qty_level() : 'full' );
		}
	}

	/**
	 * Product and every listing showing it.
	 *
	 * @param mixed $product Product or ID.
	 */
	public static function product_full( $product ) {
		$id = self::product_id( $product );
		if ( $id ) {
			self::post( $id, 'full' );
		}
	}

	/**
	 * Several products (scheduled sales).
	 *
	 * @param int[] $ids Product IDs.
	 */
	public static function products_full( $ids ) {
		foreach ( (array) $ids as $id ) {
			self::product_full( (int) $id );
		}
	}

	/**
	 * Price / stock meta written directly.
	 *
	 * @param int    $meta_id   Meta ID.
	 * @param int    $object_id Post ID.
	 * @param string $meta_key  Key.
	 * @param mixed  $value     Value.
	 */
	public static function meta( $meta_id, $object_id, $meta_key, $value = null ) {
		unset( $meta_id, $value );
		static $keys = array(
			'_price'         => 'full',
			'_sale_price'    => 'full',
			'_regular_price' => 'full',
			'_stock_status'  => 'full',
			'_stock'         => 'qty',
		);
		if ( ! isset( $keys[ $meta_key ] ) ) {
			return;
		}
		$type = get_post_type( $object_id );
		if ( 'product' !== $type && 'product_variation' !== $type ) {
			return;
		}
		$level = 'qty' === $keys[ $meta_key ] ? self::qty_level() : 'full';
		self::post( self::product_id( (int) $object_id ), $level );
	}

	/**
	 * Forget what was purged in this request (tests, long CLI runs).
	 */
	public static function reset() {
		self::$done_posts = array();
		self::$done_urls  = array();
		self::$purged_all = false;
		self::$stock_ctx  = 0;
	}
}
