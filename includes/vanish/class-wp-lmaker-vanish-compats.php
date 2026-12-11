<?php
/**
 * Read-only selection for third-party plugin tables.
 */
class WP_LMaker_Vanish_Compats {

	/**
	 * Schema.
	 *
	 * @var WP_LMaker_Vanish_Schema
	 */
	private $schema;

	/**
	 * Kept SCR endpoints as "type|site|id" keys.
	 *
	 * @var array
	 */
	private $scr = array();

	/**
	 * Set the schema.
	 *
	 * @param WP_LMaker_Vanish_Schema $schema Schema.
	 */
	public function __construct( $schema ) {
		$this->schema = $schema;
	}

	/**
	 * Get the compat keys that live at network level.
	 *
	 * @return array
	 */
	public static function global_keys() {
		return array( 'mcdata', 'scr_relationships', 'scr_relationshipmeta' );
	}

	/**
	 * Get the compat table keys exported as structure only.
	 *
	 * @return array
	 */
	public function excluded_keys() {
		$keys = array( 'wc_download_log', 'woocommerce_sessions', 'woocommerce_log', 'gf_entry', 'gf_entry_meta', 'gf_entry_notes', 'gf_form_view', 'rg_lead', 'rg_lead_detail', 'rg_lead_detail_long', 'rg_lead_meta', 'rg_lead_notes', 'rg_form_view', 'rg_incomplete_submissions', 'redirection_logs', 'redirection_404', 'stream', 'stream_meta', 'wpml_mails', 'ac_abandoned_cart_history', 'ac_guest_abandoned_cart_history', 'sch_smart_transients', 'fakenames', 'affiliate_wp_visits', 'post_views', 'oauth_access_tokens', 'oauth_authorization_codes', 'oauth_refresh_tokens' );
		if ( ! $this->schema->plugin_active( 'nextgen-gallery/nggallery.php' ) ) {
			$keys = array_merge( $keys, array( 'ngg_album', 'ngg_gallery', 'ngg_pictures' ) );
		}
		if ( ! $this->schema->plugin_active( 'halfdata-optin-downloads/halfdata-optin-downloads.php' ) ) {
			$keys[] = 'sad_users';
		}
		return $keys;
	}

	/**
	 * Get the post types the generic posts pass skips.
	 *
	 * @return array
	 */
	public function ignored_post_types() {
		$types = array( 'shop_order', 'shop_order_refund', 'shop_coupon', 'product', 'shop_subscription', 'wc_user_membership', 'jp_sitemap_master', 'jp_sitemap', 'jp_sitemap_index', 'jp_img_sitemap', 'jp_img_sitemap_index', 'jp_vid_sitemap', 'jp_vid_sitemap_index', 'algolia_log', 'scheduled-action' );
		if ( ! $this->schema->plugin_active( 'nextgen-gallery/nggallery.php' ) ) {
			$types[] = 'ngg_pictures';
		}
		return $types;
	}

	/**
	 * Add the coupons used by the selected posts and every live product.
	 *
	 * @param WP_LMaker_Vanish_Planner $planner Planner.
	 * @param int                      $blog    Blog ID.
	 * @param array                    $ids     Selected post IDs.
	 *
	 * @return array
	 */
	public function after_posts( $planner, $blog, array $ids ) {
		$posts = $this->schema->name( 'posts', $blog );
		$live  = WP_LMaker_Vanish_Planner::LIVE;
		$items = $this->schema->name( 'woocommerce_order_items', $blog );
		if ( null !== $items ) {
			$codes = array_values( array_unique( $planner->select_in( "SELECT DISTINCT order_item_name FROM `{$items}` WHERE order_item_type = 'coupon' AND order_id IN ({IN})", $ids ) ) );
			foreach ( array_chunk( $codes, 500 ) as $chunk ) {
				$ids = WP_LMaker_Vanish_Planner::add( $ids, $planner->conn->col( "SELECT ID FROM `{$posts}` WHERE {$live} AND post_type = 'shop_coupon' AND post_title IN (" . implode( ',', array_map( array( $planner->conn, 'quote' ), $chunk ) ) . ')' ) );
			}
		}
		return WP_LMaker_Vanish_Planner::add( $ids, $planner->conn->col( "SELECT ID FROM `{$posts}` WHERE {$live} AND post_type = 'product'" ) );
	}

	/**
	 * Get the post ID column of the compat tables planned by post.
	 *
	 * @return array
	 */
	private static function by_post() {
		return array(
			'woocommerce_order_items'                      => 'order_id',
			'woocommerce_downloadable_product_permissions' => 'order_id',
			'woocommerce_orders'                           => 'order_id',
			'wc_order_product_lookup'                      => 'order_id',
			'wc_order_tax_lookup'                          => 'order_id',
			'wc_order_coupon_lookup'                       => 'order_id',
			'wc_order_stats'                               => 'order_id',
			'wc_product_meta_lookup'                       => 'product_id',
			'wc_product_attributes_lookup'                 => 'product_id',
			'woocommerce_customer_order_index'             => 'order_id',
			'ewwwio_images'                                => 'attachment_id',
			'yoast_seo_meta'                               => 'object_id',
			'yoast_seo_links'                              => 'post_id',
			'yoast_primary_term'                           => 'post_id',
		);
	}

	/**
	 * Get the compat table keys this class plans.
	 *
	 * @return array
	 */
	public static function planned_keys() {
		return array_merge( array_keys( self::by_post() ), array( 'woocommerce_order_itemmeta', 'yoast_indexable', 'yoast_indexable_hierarchy' ), self::global_keys() );
	}

	/**
	 * Plan the blog-level compat tables.
	 *
	 * @param WP_LMaker_Vanish_Planner $planner Planner.
	 * @param int                      $blog    Blog ID.
	 */
	public function plan_blog( $planner, $blog ) {
		$s     = $this->schema;
		$posts = $s->name( 'posts', $blog );
		foreach ( self::by_post() as $key => $column ) {
			$planner->dependent( $s->name( $key, $blog ), $column, $posts, 'ID' );
		}
		$planner->dependent( $s->name( 'woocommerce_order_itemmeta', $blog ), 'order_item_id', $s->name( 'woocommerce_order_items', $blog ), 'order_item_id' );
		$this->plan_yoast_indexable( $planner, $blog );
		$planner->dependent( $s->name( 'yoast_indexable_hierarchy', $blog ), 'indexable_id', $s->name( 'yoast_indexable', $blog ), 'id' );
		$this->collect_scr( $planner, $blog );
	}

	/**
	 * Plan the Yoast indexables of one blog.
	 *
	 * @param WP_LMaker_Vanish_Planner $planner Planner.
	 * @param int                      $blog    Blog ID.
	 */
	private function plan_yoast_indexable( $planner, $blog ) {
		$table = $this->schema->name( 'yoast_indexable', $blog );
		if ( null === $table ) {
			return;
		}
		$terms = $this->schema->name( 'terms', $blog );
		$ids   = $planner->conn->col( "SELECT id FROM `{$table}` WHERE object_type NOT IN ('user','post','term')" );
		if ( null !== $terms ) {
			$ids = array_merge( $ids, $planner->select_in( "SELECT id FROM `{$table}` WHERE object_type = 'term' AND object_id IN ({IN})", $planner->values_of( $terms, 'term_id' ) ) );
		}
		$ids = array_merge( $ids, $planner->select_in( "SELECT id FROM `{$table}` WHERE object_type = 'post' AND object_id IN ({IN})", $planner->posts[ $blog ] ) );
		$ids = array_merge( $ids, $planner->select_in( "SELECT id FROM `{$table}` WHERE object_type = 'user' AND object_id IN ({IN})", $planner->users ) );
		$planner->set( $table, WP_LMaker_Vanish_Planner::keys( 'id', WP_LMaker_Vanish_Planner::add( array(), $ids ) ) );
	}

	/**
	 * Collect the SCR endpoints of one blog.
	 *
	 * @param WP_LMaker_Vanish_Planner $planner Planner.
	 * @param int                      $blog    Blog ID.
	 */
	private function collect_scr( $planner, $blog ) {
		if ( null === $this->schema->name( 'scr_relationships' ) ) {
			return;
		}
		foreach ( $planner->posts[ $blog ] as $id ) {
			$this->scr[ 'post|' . $blog . '|' . $id ] = true;
		}
		$tt = $this->schema->name( 'term_taxonomy', $blog );
		$t  = $this->schema->name( 'terms', $blog );
		if ( null !== $tt && null !== $t ) {
			foreach ( $planner->select_in( "SELECT CONCAT( tt.taxonomy, '|||', t.slug ) FROM `{$tt}` tt INNER JOIN `{$t}` t ON t.term_id = tt.term_id WHERE tt.term_taxonomy_id IN ({IN})", $planner->values_of( $tt, 'term_taxonomy_id' ) ) as $id ) {
				$this->scr[ strtolower( 'tax_term|' . $blog . '|' . $id ) ] = true;
			}
		}
	}

	/**
	 * Plan the network-level compat tables.
	 *
	 * @param WP_LMaker_Vanish_Planner $planner Planner.
	 */
	public function plan_global( $planner ) {
		$s = $this->schema;
		foreach ( $s->infos() as $info ) {
			if ( $info['prefixed'] && in_array( $info['key'], self::global_keys(), true ) && $info['table'] !== $s->name( $info['key'] ) ) {
				$planner->set( $info['table'], WP_LMaker_Vanish_Planner::none() );
			}
		}
		$mc = $s->name( 'mcdata' );
		if ( null !== $mc ) {
			$emails = $planner->select_in( 'SELECT user_email FROM `' . $s->name( 'users' ) . '` WHERE ID IN ({IN})', $planner->users );
			$planner->set( $mc, WP_LMaker_Vanish_Planner::keys( 'EMAIL', $emails ) );
		}
		$rel = $s->name( 'scr_relationships' );
		if ( null === $rel ) {
			return;
		}
		foreach ( $planner->users as $id ) {
			$this->scr[ 'user|1|' . $id ] = true;
		}
		$ids = array();
		// ponytail: full scr_relationships scan into PHP, memory grows with rows; SQL-side join or chunked scan if it gets large.
		foreach ( $planner->conn->rows( "SELECT rel_id, object1_type, object1_site, object1_id, object2_type, object2_site, object2_id FROM `{$rel}`" ) as $row ) {
			if ( isset( $this->scr[ strtolower( $row['object1_type'] . '|' . $row['object1_site'] . '|' . $row['object1_id'] ) ], $this->scr[ strtolower( $row['object2_type'] . '|' . $row['object2_site'] . '|' . $row['object2_id'] ) ] ) ) {
				$ids[] = (int) $row['rel_id'];
			}
		}
		$planner->set( $rel, WP_LMaker_Vanish_Planner::keys( 'rel_id', $ids ) );
		$planner->dependent( $s->name( 'scr_relationshipmeta' ), 'scr_relationship_id', $rel, 'rel_id' );
	}
}
