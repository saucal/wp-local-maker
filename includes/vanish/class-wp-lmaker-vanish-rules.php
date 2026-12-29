<?php
/**
 * Pure classification rules of the vanish export.
 */
class WP_LMaker_Vanish_Rules {

	/**
	 * Post types the manifest drops.
	 *
	 * @var array
	 */
	private $drop_types;

	/**
	 * Set the post types the manifest drops.
	 *
	 * @param array $drop_types Post types to drop.
	 */
	public function __construct( array $drop_types = array() ) {
		$this->drop_types = $drop_types;
	}

	/**
	 * Get the fixed post types that hold customer data.
	 *
	 * @return array
	 */
	public static function fixed_post_types() {
		return array( 'shop_order', 'shop_order_refund', 'shop_order_placehold', 'shop_subscription', 'wc_user_membership', 'scheduled-action', 'sfwd-essays', 'sfwd-assignment', 'sfwd-transactions', 'user_request', 'nf_sub', 'feedback', 'flamingo_contact', 'flamingo_inbound' );
	}

	/**
	 * Get the fixed table keys exported as structure only.
	 *
	 * @return array
	 */
	public static function fixed_tables() {
		return array( 'signups', 'registration_log', 'comments', 'commentmeta', 'wc_orders', 'wc_orders_meta', 'wc_order_addresses', 'wc_order_operational_data', 'woocommerce_order_items', 'woocommerce_order_itemmeta', 'wc_order_stats', 'woocommerce_payment_tokens', 'woocommerce_payment_tokenmeta', 'wc_customer_lookup', 'woocommerce_sessions', 'actionscheduler_actions', 'actionscheduler_claims', 'actionscheduler_groups', 'actionscheduler_logs', 'learndash_user_activity', 'learndash_user_activity_meta', 'learndash_pro_quiz_statistic', 'learndash_pro_quiz_statistic_ref', 'learndash_pro_quiz_toplist', 'learndash_pro_quiz_lock', 'ld_notifications_delayed_emails', 'learndash_certificate_credentials', 'frm_items', 'frm_item_metas', 'db7_forms', 'wflogins', 'stream', 'stream_meta', 'simple_history', 'simple_history_contexts', 'redirection_404', 'itsec_lockouts', 'mailchimp_jobs', 'affiliate_wp_visits', 'wc_order_composite_lookup', 'wfacp_stats', 'scuf_events', 'taxjar_record_queue', 'wcs_payment_retries', 'wc_zapier_history', 'bwfan_automation_events', 'jetpack_sync_queue' );
	}

	/**
	 * Get the postmeta keys every export keeps, whatever they hold: images need them.
	 *
	 * @return array
	 */
	public static function kept_postmeta() {
		return array( '_wp_attached_file', '_wp_attachment_metadata' );
	}

	/**
	 * Get the roles whose users are exported.
	 *
	 * @return array
	 */
	public static function staff_roles() {
		return array( 'administrator', 'editor', 'author', 'contributor', 'shop_manager', 'wpseo_manager', 'wpseo_editor' );
	}

	/**
	 * Get the capabilities that make a role or user staff.
	 *
	 * @return array
	 */
	public static function staff_caps() {
		return array( 'manage_options', 'manage_woocommerce', 'edit_others_posts', 'edit_users', 'moderate_comments' );
	}

	/**
	 * Get the definition table keys that stay filled.
	 *
	 * @return array
	 */
	public static function kept_keys() {
		return array( 'learndash_pro_quiz_master', 'learndash_pro_quiz_question', 'learndash_pro_quiz_category', 'learndash_pro_quiz_form', 'learndash_pro_quiz_prerequisite', 'learndash_pro_quiz_template', 'icl_translations', 'icl_languages', 'woocommerce_attribute_taxonomies', 'woocommerce_tax_rates', 'woocommerce_tax_rate_locations', 'woocommerce_shipping_zones', 'woocommerce_shipping_zone_locations', 'woocommerce_shipping_zone_methods', 'wc_product_download_directories' );
	}

	/**
	 * Get the table keys a general rule exports as structure only.
	 *
	 * @param array $infos Table info rows.
	 *
	 * @return array
	 */
	public static function excluded_keys( array $infos ) {
		$keys = self::fixed_tables();
		foreach ( $infos as $info ) {
			if ( preg_match( '/^(trp_|icl_string|wsal_|pmxi_)/', $info['key'] ) ) {
				$keys[] = $info['key'];
			}
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Get the table keys a general rule plans.
	 *
	 * @param array $infos Table info rows.
	 *
	 * @return array
	 */
	public static function owned_keys( array $infos ) {
		$keys = array_merge( self::excluded_keys( $infos ), self::kept_keys() );
		foreach ( $infos as $info ) {
			if ( $info['prefixed'] && in_array( strtolower( $info['key'] ), WP_LMaker_Vanish_Schema_Keys::core(), true ) ) {
				$keys[] = $info['key'];
			}
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Check whether a column name holds customer data.
	 *
	 * @param string $column Column name.
	 *
	 * @return bool
	 */
	public static function pii_column( $column ) {
		return self::ip_column( $column ) || (bool) preg_match( '/email|(^|_)(order|customer|buyer)_?id$|^id_order$/i', $column );
	}

	/**
	 * Check whether a column name holds an IP address.
	 *
	 * @param string $column Column name.
	 *
	 * @return bool
	 */
	public static function ip_column( $column ) {
		return (bool) preg_match( '/(^|_)ip(_?address)?$|^remote_addr$/i', $column );
	}

	/**
	 * Get the blocked post types for the post types found in the database.
	 *
	 * @param array $found_types Post types found.
	 *
	 * @return array
	 */
	public function blocked_post_types( array $found_types ) {
		$generic = array();
		foreach ( $found_types as $type ) {
			if ( preg_match( '/(^|[-_])(mail|logs?|leads?|entr(y|ies)|submissions?|subscribers?|payments?|bookings?|digest|attendees?|inbound|carts?)([-_]|$)/i', strtolower( $type ) ) ) {
				$generic[] = $type;
			}
		}
		return array_values( array_unique( array_merge( self::fixed_post_types(), $generic, $this->drop_types ) ) );
	}
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound

/**
 * WordPress core table keys, without needing WordPress.
 */
class WP_LMaker_Vanish_Schema_Keys {

	/**
	 * Get the internal keys of the core tables.
	 *
	 * @return array
	 */
	public static function core() {
		return array( 'termmeta', 'terms', 'term_taxonomy', 'term_relationships', 'commentmeta', 'comments', 'links', 'options', 'postmeta', 'posts', 'users', 'usermeta', 'blogs', 'blog_versions', 'blogmeta', 'registration_log', 'signups', 'site', 'sitemeta' );
	}

	/**
	 * Get the internal keys of the network-wide core tables.
	 *
	 * @return array
	 */
	public static function global_keys() {
		return array( 'users', 'usermeta', 'blogs', 'blog_versions', 'blogmeta', 'registration_log', 'signups', 'site', 'sitemeta' );
	}
}

// phpcs:enable
