<?php // phpcs:disable WordPress.Files.FileName.InvalidClassFileName
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.DB.SlowDBQuery, WordPress.DB.RestrictedClasses, WordPress.WP.GlobalVariablesOverride, WordPress.WP.AlternativeFunctions, PHPCompatibility.Classes.NewAnonymousClasses.Found, Universal.Files.SeparateFunctionsFromOO, WordPressVIPMinimum.Functions.RestrictedFunctions, WordPress.PHP.DiscouragedPHPFunctions
/**
 * Assert-based self-check of WP_LMaker_Vanish_Rules.
 */

'cli' === PHP_SAPI || exit( 1 );

foreach ( array( 'connection', 'wpdb-connection', 'schema', 'rules', 'planner', 'compats', 'guard', 'manifest', 'values', 'scan' ) as $wplm_class ) {
	require __DIR__ . '/../includes/vanish/class-wp-lmaker-vanish-' . $wplm_class . '.php';
}

$fails = 0;
$runs  = 0;

define( 'ARRAY_A', 'ARRAY_A' );
define( 'ARRAY_N', 'ARRAY_N' );
define( 'OBJECT', 'OBJECT' );
define( 'MB_IN_BYTES', 1048576 );

/**
 * Stub `$wpdb` that serves a stub connection's rows and the mysqldump-php queries.
 */
class WPLM_Test_Wpdb {

	/**
	 * Last error.
	 *
	 * @var string
	 */
	public $last_error = '';

	/**
	 * Saved queries, emptied by the PDO shim.
	 *
	 * @var array
	 */
	public $queries = array();

	/**
	 * Every query run.
	 *
	 * @var array
	 */
	public $log = array();

	/**
	 * Whether errors are suppressed.
	 *
	 * @var bool
	 */
	public $suppressed = false;

	/**
	 * SQL fragment that makes a query fail.
	 *
	 * @var string
	 */
	public $fail = '';

	/**
	 * Stub connection that serves the rows.
	 *
	 * @var WP_LMaker_Vanish_Connection
	 */
	private $inner;

	/**
	 * Seeded tables.
	 *
	 * @var array
	 */
	private $db;

	/**
	 * Seed the stub.
	 *
	 * @param array $db    Seeded tables.
	 * @param array $staff Staff user IDs.
	 */
	public function __construct( array $db, array $staff ) {
		$this->db    = $db;
		$this->inner = wplm_db( $db, $staff );
	}

	/**
	 * Set error suppression.
	 *
	 * @param bool $suppress Suppress.
	 *
	 * @return bool
	 */
	public function suppress_errors( $suppress = true ) {
		$prev             = $this->suppressed;
		$this->suppressed = $suppress;
		return $prev;
	}

	/**
	 * Run a statement.
	 *
	 * @param string $sql SQL.
	 *
	 * @return int|false
	 */
	public function query( $sql ) {
		$this->log[]      = $sql;
		$this->last_error = '' !== $this->fail && false !== strpos( $sql, $this->fail ) ? 'refused' : '';
		return '' === $this->last_error ? 0 : false;
	}

	/**
	 * Get the first column of the first row.
	 *
	 * @param string $sql SQL.
	 *
	 * @return string|null
	 */
	public function get_var( $sql ) {
		$rows = $this->get_results( $sql, ARRAY_A );
		return $rows ? reset( $rows[0] ) : null;
	}

	/**
	 * Get rows.
	 *
	 * @param string $sql  SQL.
	 * @param string $mode Output mode.
	 *
	 * @return array|null
	 */
	public function get_results( $sql, $mode ) {
		$this->log[]      = $sql;
		$this->last_error = '';
		if ( '' !== $this->fail && false !== strpos( $sql, $this->fail ) ) {
			$this->last_error = "Unknown column 'x' near 'secret'";
			return null;
		}
		if ( ARRAY_A !== $mode ) {
			return null;
		}
		if ( preg_match( '/^SELECT (VERSION|DATABASE)\(\)$/', $sql, $m ) ) {
			return array( array( $m[1] . '()' => 'VERSION' === $m[1] ? '8.0.36' : 'wplm_test' ) );
		}
		if ( false !== strpos( $sql, "TABLE_TYPE='BASE TABLE'" ) ) {
			return array_map(
				function ( $table ) {
					return array( 'tbl_name' => $table );
				},
				array_keys( $this->db )
			);
		}
		if ( false !== strpos( $sql, 'INFORMATION_SCHEMA' ) || 0 === strpos( $sql, 'SHOW TRIGGERS' ) ) {
			return array();
		}
		if ( preg_match( '/^SHOW CREATE TABLE `(\w+)`/', $sql, $m ) ) {
			$cols = array();
			foreach ( $this->db[ $m[1] ]['cols'] as $col => $type ) {
				$cols[] = "`{$col}` {$type}";
			}
			return array(
				array(
					'Table'        => $m[1],
					'Create Table' => "CREATE TABLE `{$m[1]}` (" . implode( ', ', $cols ) . ')',
				),
			);
		}
		if ( preg_match( '/^SHOW COLUMNS FROM `(\w+)`/', $sql, $m ) ) {
			$out = array();
			foreach ( $this->db[ $m[1] ]['cols'] as $col => $type ) {
				$out[] = array(
					'Field' => $col,
					'Type'  => $type,
					'Null'  => 'YES',
					'Key'   => '',
					'Extra' => '',
				);
			}
			return $out;
		}
		return $this->inner->rows( $sql );
	}

	/**
	 * Escape a string, with % as a placeholder.
	 *
	 * @param string $value Value.
	 *
	 * @return string
	 */
	public function _real_escape( $value ) { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore
		return str_replace( '%', '{ph}', addslashes( $value ) );
	}

	/**
	 * Restore the % placeholders.
	 *
	 * @param string $sql SQL.
	 *
	 * @return string
	 */
	public function remove_placeholder_escape( $sql ) {
		return str_replace( '{ph}', '%', $sql );
	}

	/**
	 * Quote one string.
	 *
	 * @param string $query Only '%s'.
	 * @param string $value Value.
	 *
	 * @return string
	 */
	public function prepare( $query, $value ) {
		return "'" . $this->_real_escape( (string) $value ) . "'";
	}
}

/**
 * Stub HyperDB that records its callbacks.
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound, PEAR.NamingConventions.ValidClassName.StartWithCapital
class hyperdb extends WPLM_Test_Wpdb {

	/**
	 * Callbacks.
	 *
	 * @var array
	 */
	public $callbacks = array();

	/**
	 * Record a callback.
	 *
	 * @param callable $callback Callback.
	 */
	public function add_callback( $callback ) {
		$this->callbacks[] = $callback;
	}
}

/**
 * Stub `$wpdb` whose row order across LIMIT pages is stable only with ORDER BY.
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
class WPLM_Test_Paged_Wpdb {

	/**
	 * Saved queries, emptied by the PDO shim.
	 *
	 * @var array
	 */
	public $queries = array();

	/**
	 * Data selects run.
	 *
	 * @var array
	 */
	public $data = array();

	/**
	 * Primary key columns.
	 *
	 * @var array
	 */
	private $pk;

	/**
	 * Seed the primary key.
	 *
	 * @param array $pk Primary key columns.
	 */
	public function __construct( array $pk ) {
		$this->pk = $pk;
	}

	/**
	 * Serve 2,500 rows; pages after the first come in reverse order without ORDER BY.
	 *
	 * @param string $sql  SQL.
	 * @param string $mode Output mode.
	 *
	 * @return array
	 */
	public function get_results( $sql, $mode ) {
		if ( 0 === strpos( $sql, 'SHOW KEYS' ) ) {
			return array_map(
				function ( $col ) {
					return array( 'Column_name' => $col );
				},
				$this->pk
			);
		}
		if ( 0 === strpos( $sql, 'SHOW COLUMNS' ) ) {
			return array( array( 'Field' => 'id' ), array( 'Field' => 'note' ) );
		}
		$this->data[] = $sql;
		preg_match( '/ LIMIT (\d+),(\d+)$/', $sql, $l );
		$ids = range( 1, 2500 );
		if ( false === strpos( $sql, ' ORDER BY ' ) && 0 < (int) $l[1] ) {
			$ids = array_reverse( $ids );
		}
		return array_map(
			function ( $id ) {
				return array(
					'id'   => $id,
					'note' => 'row',
				);
			},
			array_slice( $ids, (int) $l[1], (int) $l[2] )
		);
	}
}

if ( isset( $argv[1] ) && 'vip' === $argv[1] ) {
	exit( wplm_vip_export( $argv[2] ) );
}
if ( isset( $argv[1] ) && in_array( $argv[1], array( 'vip-cleanup', 'vip-blocked' ), true ) ) {
	wplm_vip_leftover( $argv[1], $argv[2] );
	exit( 0 );
}

/**
 * Record one assertion.
 *
 * @param bool   $ok    Result.
 * @param string $label Case name.
 */
function wplm_check( $ok, $label ) {
	global $fails, $runs;
	++$runs;
	if ( ! $ok ) {
		++$fails;
		fwrite( STDERR, "FAIL {$label}\n" );
	}
}

/**
 * Build an info row.
 *
 * @param string $table    Table.
 * @param string $key      Internal key.
 * @param bool   $prefixed Whether the table has the base prefix.
 *
 * @return array
 */
function wplm_info( $table, $key, $prefixed = true ) {
	return array(
		'table'    => $table,
		'key'      => $key,
		'blog'     => 1,
		'prefixed' => $prefixed,
	);
}

$infos = array(
	wplm_info( 'wp_posts', 'posts' ),
	wplm_info( 'wp_bwf_contact', 'bwf_contact' ),
	wplm_info( 'wp_wsal_metadata', 'wsal_metadata' ),
	wplm_info( 'wp_pmxi_posts', 'pmxi_posts' ),
	wplm_info( 'wp_postmeta_backup', 'postmeta_backup' ),
	wplm_info( 'stagging_wp_postmeta', 'stagging_wp_postmeta', false ),
	wplm_info( 'wp_learndash_pro_quiz_master', 'learndash_pro_quiz_master' ),
	wplm_info( 'wp_icl_translations', 'icl_translations' ),
	wplm_info( 'wp_icl_strings', 'icl_strings' ),
	wplm_info( 'wp_trp_dictionary_en_us_es_es', 'trp_dictionary_en_us_es_es' ),
	wplm_info( 'wp_woocommerce_attribute_taxonomies', 'woocommerce_attribute_taxonomies' ),
	wplm_info( 'wp_woocommerce_tax_rates', 'woocommerce_tax_rates' ),
	wplm_info( 'wp_email_log', 'email_log' ),
	wplm_info( 'wp_frm_items', 'frm_items' ),
	wplm_info( 'wp_2_signups', 'signups' ),
	wplm_info( 'wp_cfcbackup_options', 'cfcbackup_options' ),
	wplm_info( 'wp_cfcbackup_users', 'cfcbackup_users' ),
	wplm_info( 'wp_jetpack_sync_queue', 'jetpack_sync_queue' ),
);
$ex    = WP_LMaker_Vanish_Rules::excluded_keys( $infos );
$owned = WP_LMaker_Vanish_Rules::owned_keys( $infos );
foreach ( array( 'wsal_metadata', 'pmxi_posts', 'icl_strings', 'trp_dictionary_en_us_es_es', 'frm_items', 'signups', 'comments', 'wc_orders', 'jetpack_sync_queue' ) as $key ) {
	wplm_check( in_array( $key, $ex, true ) && in_array( $key, $owned, true ), "excluded {$key}" );
}
foreach ( array( 'posts', 'learndash_pro_quiz_master', 'icl_translations', 'woocommerce_attribute_taxonomies', 'woocommerce_tax_rates' ) as $key ) {
	wplm_check( ! in_array( $key, $ex, true ) && in_array( $key, $owned, true ), "kept {$key}" );
}
foreach ( array( 'bwf_contact', 'postmeta_backup', 'stagging_wp_postmeta', 'email_log', 'cfcbackup_options', 'cfcbackup_users' ) as $key ) {
	wplm_check( ! in_array( $key, $owned, true ), "left to the manifest {$key}" );
}
wplm_check( in_array( 'shop_manager', WP_LMaker_Vanish_Rules::staff_roles(), true ) && ! array_intersect( array( 'customer', 'subscriber' ), WP_LMaker_Vanish_Rules::staff_roles() ), 'staff roles' );

$found = array( 'post', 'product', 'sfwd-courses', 'postman_sent_mail', 'acme_lead', 'llar_digest_day', 'mphb_payment', 'shop_order' );
$rules = new WP_LMaker_Vanish_Rules();
$bt    = $rules->blocked_post_types( $found );
foreach ( array( 'postman_sent_mail', 'acme_lead', 'llar_digest_day', 'mphb_payment', 'shop_order', 'scheduled-action', 'user_request' ) as $ptype ) {
	wplm_check( in_array( $ptype, $bt, true ), "blocked {$ptype}" );
}
foreach ( array( 'post', 'product', 'sfwd-courses' ) as $ptype ) {
	wplm_check( ! in_array( $ptype, $bt, true ), "allowed {$ptype}" );
}
$rules = new WP_LMaker_Vanish_Rules( array( 'sfwd-courses' ) );
wplm_check( in_array( 'sfwd-courses', $rules->blocked_post_types( $found ), true ), 'drop_post_types blocks a type' );

foreach ( array( 'billing_email', 'order_id', 'Order_ID', 'customer_id', 'gateway_customer_id', 'pmpro_membership_order_id', 'id_order', 'buyer_id', 'ip', 'ip_address', 'user_ip', 'remote_ip', 'client_ip', 'ipaddress', 'REMOTE_ADDR' ) as $column ) {
	wplm_check( WP_LMaker_Vanish_Rules::pii_column( $column ), "pii column {$column}" );
}
foreach ( array( 'id', 'post_id', 'product_id', 'zone_order', 'menu_order', 'tax_rate_order', 'ordering', 'zip', 'description', 'ship', 'tooltip', 'client_ip_source' ) as $column ) {
	wplm_check( ! WP_LMaker_Vanish_Rules::pii_column( $column ), "not a pii column {$column}" );
}

wplm_check( array( 12 ) === WP_LMaker_Vanish_Planner::block_image_ids( '<!-- wp:image {"id":12,"sizeSlug":"large"} -->' ), 'block image id' );
wplm_check( array( 34 ) === WP_LMaker_Vanish_Planner::class_image_ids( '<img class="alignnone wp-image-34 size-full">' ), 'class image id' );
wplm_check( array() === WP_LMaker_Vanish_Planner::block_image_ids( '<!-- wp:image -->' ), 'block image without props' );

/**
 * Get the message a callable throws, or ''.
 *
 * @param callable $callback Callable.
 *
 * @return string
 */
function wplm_error( $callback ) {
	try {
		$callback();
	} catch ( Throwable $e ) {
		return $e->getMessage();
	}
	return '';
}

$manifest = array(
	'version'             => 1,
	'project'             => 'acme',
	'host'                => 'pressable',
	'scan'                => array(
		'at'     => '2026-01-01T00:00:00Z',
		'engine' => '1.0.0',
		'tables' => 30,
	),
	'tables'              => array(
		'listed_full'  => array( 'mode' => 'full' ),
		'listed_none'  => array( 'mode' => 'none' ),
		'listed_users' => array(
			'mode'   => 'users',
			'column' => 'user_id',
		),
		'listed_posts' => array(
			'mode'   => 'posts',
			'column' => 'post_id',
		),
		'listed_where' => array(
			'mode'  => 'where',
			'where' => "status = 'public'",
		),
	),
	'drop_post_types'     => array( 'acme_type' ),
	'drop_options'        => array( '%secret%' ),
	'drop_meta_keys'      => array(
		'postmeta' => array( '_billing%' ),
		'usermeta' => array( 'acme_%' ),
		'termmeta' => array( 'acme_%' ),
		'sitemeta' => array( 'acme_%' ),
	),
	'allow_emails'        => array( 'ops@acme.test' ),
	'allow_email_domains' => array( 'acme.test' ),
	'allow_ip_keys'       => array( 'options:acme_log', 'sitemeta:acme ip', 'listed_full.ip', 'acme_meta:acme ip' ),
	'notes'               => array( 'listed_full' => 'Plugin settings.' ),
);
$parsed   = WP_LMaker_Vanish_Manifest::parse( json_encode( $manifest ) );
wplm_check( 5 === count( $parsed->tables ) && 'user_id' === $parsed->tables['listed_users']['column'] && array( 'acme_type' ) === $parsed->drop_post_types && array( '_billing%' ) === $parsed->drop_meta_keys['postmeta'] && array( 'acme.test' ) === $parsed->allow_email_domains && 4 === count( $parsed->allow_ip_keys ), 'valid manifest parses' );
$bad = array(
	'tables: missing'                         => function ( &$m ) {
		unset( $m['tables'] );
	},
	'version: missing'                        => function ( &$m ) {
		unset( $m['version'] );
	},
	'version: must be 1'                      => function ( &$m ) {
		$m['version'] = 2;
	},
	'project: must be'                        => function ( &$m ) {
		$m['project'] = '';
	},
	'host: must be'                           => function ( &$m ) {
		$m['host'] = 'aws';
	},
	'extra: unknown key'                      => function ( &$m ) {
		$m['extra'] = 1;
	},
	'scan.rows: unknown key'                  => function ( &$m ) {
		$m['scan']['rows'] = 1;
	},
	'tables: must be an object'               => function ( &$m ) {
		$m['tables'] = array( 'listed_full' );
	},
	'tables.listed_full.mode: unknown mode'   => function ( &$m ) {
		$m['tables']['listed_full']['mode'] = 'copy';
	},
	'tables.listed_full.column: unknown key'  => function ( &$m ) {
		$m['tables']['listed_full']['column'] = 'id';
	},
	'tables.listed_users.column: missing'     => function ( &$m ) {
		unset( $m['tables']['listed_users']['column'] );
	},
	'tables.listed_posts.column: must be'     => function ( &$m ) {
		$m['tables']['listed_posts']['column'] = 'post_id` OR 1';
	},
	'tables.listed_where.where: missing'      => function ( &$m ) {
		unset( $m['tables']['listed_where']['where'] );
	},
	'tables.listed_none.mode: missing'        => function ( &$m ) {
		$m['tables']['listed_none'] = array( 'note' => 'x' );
	},
	'drop_meta_keys.commentmeta: unknown key' => function ( &$m ) {
		$m['drop_meta_keys']['commentmeta'] = array( '%' );
	},
	'drop_options[0]: must be'                => function ( &$m ) {
		$m['drop_options'] = array( 1 );
	},
	'allow_email_domains: must be an array'   => function ( &$m ) {
		$m['allow_email_domains'] = 'acme.test';
	},
	'allow_ip_keys[1]: must be options:'      => function ( &$m ) {
		$m['allow_ip_keys'][1] = 'usermeta:session_ip';
	},
	'allow_ip_keys[0]: must be options:'      => function ( &$m ) {
		$m['allow_ip_keys'][0] = 'options: ';
	},
	'allow_ip_keys[2]: must be options:'      => function ( &$m ) {
		$m['allow_ip_keys'][2] = 'listed_full';
	},
);
foreach ( $bad as $expected => $mutate ) {
	$copy = $manifest;
	$mutate( $copy );
	$error = wplm_error(
		function () use ( $copy ) {
			WP_LMaker_Vanish_Manifest::parse( json_encode( $copy ) );
		}
	);
	wplm_check( false !== strpos( $error, 'Invalid manifest: ' . $expected ), "manifest rejects {$expected}: {$error}" );
}
wplm_check(
	false !== strpos(
		wplm_error(
			function () {
				WP_LMaker_Vanish_Manifest::parse( '[]' );
			}
		),
		'not a JSON object'
	),
	'manifest rejects a non-object'
);

$schema_hosts = json_decode( file_get_contents( __DIR__ . '/../vanish-manifest.schema.json' ), true )['properties']['host']['enum'];
foreach ( array( 'kinsta', 'pressable', 'saucal', 'vip' ) as $host ) {
	$copy         = $manifest;
	$copy['host'] = $host;
	$error        = wplm_error(
		function () use ( $copy ) {
			WP_LMaker_Vanish_Manifest::parse( json_encode( $copy ) );
		}
	);
	wplm_check( '' === $error && in_array( $host, $schema_hosts, true ), "manifest and schema accept host {$host}: {$error}" );
}

foreach ( array( 'options.option_value', 'postmeta.meta_value', 'usermeta.meta_value', 'sitemeta.meta_key', 'termmeta.meta_value', 'Posts.post_content', 'comments:x' ) as $name ) {
	$copy                     = $manifest;
	$copy['allow_ip_keys'][3] = $name;
	$error                    = wplm_error(
		function () use ( $copy ) {
			WP_LMaker_Vanish_Manifest::parse( json_encode( $copy ) );
		}
	);
	wplm_check( false !== strpos( $error, 'Invalid manifest: allow_ip_keys[3]: must be' ), "manifest rejects allow_ip_keys {$name}: {$error}" );
}
$ip_key_pattern = '/' . json_decode( file_get_contents( __DIR__ . '/../vanish-manifest.schema.json' ), true )['properties']['allow_ip_keys']['items']['pattern'] . '/';
foreach ( array( array( 'listed_full', 'options: ', 'a.b.c' ), array( 'options:acme_log', 'listed_full.ip', 'acme_meta:acme ip', 'options.option_value', 'posts:x' ) ) as $shape => $names ) {
	foreach ( $names as $name ) {
		wplm_check( preg_match( $ip_key_pattern, $name ) === $shape, "schema allow_ip_keys pattern checks the shape of {$name} only" );
	}
}
$error = wplm_error(
	function () use ( $manifest ) {
		$copy                     = $manifest;
		$copy['allow_ip_keys'][3] = 'wc_orders.ip_address';
		$copy['tables']           = (object) array();
		WP_LMaker_Vanish_Manifest::parse( json_encode( $copy ) )->check( wplm_schema( array() ), array( 'wc_orders', 'options' ) );
	}
);
wplm_check( false !== strpos( $error, 'Invalid manifest: allow_ip_keys[3]: owned by a general rule' ), "manifest rejects allow_ip_keys on a rule table: {$error}" );
$kv_schema = wplm_schema(
	array(
		'wp_listed_full'          => array( 'id', 'ip' ),
		'wp_2_acme_kv'            => array( 'id', 'Meta_Key', 'payload' ),
		'wp_acme_kv'              => array( 'id', 'payload' ),
		'wp_frmt_form_entry_meta' => array( 'meta_id', 'meta_key', 'meta_value' ),
		'wp_backup_options'       => array( 'option_id', 'option_name', 'option_value' ),
		'wp_acme_log'             => array( 'id', 'meta_value' ),
	)
);
$kv_cases  = array(
	'frmt_form_entry_meta.meta_value' => 'wp_frmt_form_entry_meta',
	'backup_options.option_value'     => 'wp_backup_options',
	'acme_kv.payload'                 => 'wp_2_acme_kv',
	'acme_log.meta_value'             => 'wp_acme_log',
	'listed_full.ip'                  => '',
);
foreach ( $kv_cases as $name => $table ) {
	$copy                     = $manifest;
	$copy['allow_ip_keys'][3] = $name;
	$copy['tables']           = (object) array();
	$error                    = wplm_error(
		function () use ( $copy, $kv_schema ) {
			WP_LMaker_Vanish_Manifest::parse( json_encode( $copy ) )->check( $kv_schema, array() );
		}
	);
	$want                     = '' === $table ? '' : "Invalid manifest: allow_ip_keys[3]: {$name} names a column of key-value table {$table}";
	wplm_check( '' === $table ? '' === $error : false !== strpos( $error, $want ), "check of allow_ip_keys {$name}: {$error}" );
}

$dupes = array(
	'tables.listed_full: duplicate key' => '{"version":1,"project":"acme","host":"saucal","tables":{"listed_full":{"mode":"full"},"listed_full":{"mode":"none"}}}',
	'host: duplicate key'               => '{"version":1,"project":"acme","host":"saucal","host":"vip","tables":{}}',
	'tables.x.mode: duplicate key'      => '{"version":1,"project":"acme","host":"saucal","tables":{"x":{"mode":"none","mode":"full"}}}',
);
foreach ( $dupes as $expected => $json ) {
	$error = wplm_error(
		function () use ( $json ) {
			WP_LMaker_Vanish_Manifest::parse( $json );
		}
	);
	wplm_check( false !== strpos( $error, 'Invalid manifest: ' . $expected ), "manifest rejects {$expected}: {$error}" );
}
$error = wplm_error(
	function () {
		WP_LMaker_Vanish_Manifest::parse( '{"version":1,"project":"acme","host":"saucal","tables":{},"notes":{"a":"' . str_repeat( 'x\\"', 6667 ) . '"},"host":"vip"}' );
	}
);
wplm_check( false !== strpos( $error, 'Invalid manifest: host: duplicate key' ), "manifest rejects a duplicate key after a 20,000-char string: {$error}" );
$error = wplm_error(
	function () {
		WP_LMaker_Vanish_Manifest::parse( '{"version":1,"project":"acme","host":"saucal","tables":{"a":{"mode":"none"}},"notes":{"a":"{\"a\":1,\"a\":2} [x]","b":"a"}}' );
	}
);
wplm_check( '' === $error, "manifest keeps repeated keys inside strings and in sibling objects: {$error}" );

$infos = array();
foreach ( array( 'posts', 'comments', 'listed_full', 'listed_none', 'listed_users', 'listed_posts', 'listed_where' ) as $key ) {
	$infos[ 'wp_' . $key ] = array();
}
$infos = wplm_schema( $infos );
wplm_check(
	'' === wplm_error(
		function () use ( $parsed, $infos ) {
			$parsed->check( $infos, array( 'posts', 'comments' ) );
		}
	),
	'manifest matches the tables'
);
$checked = array(
	'tables.comments: owned by a general rule' => array( 'comments' => array( 'mode' => 'full' ) ),
	'tables.nosuch: matches no table'          => array( 'nosuch' => array( 'mode' => 'full' ) ),
);
foreach ( $checked as $expected => $tables ) {
	$copy           = $manifest;
	$copy['tables'] = $tables;
	$error          = wplm_error(
		function () use ( $copy, $infos ) {
			WP_LMaker_Vanish_Manifest::parse( json_encode( $copy ) )->check( $infos, array( 'posts', 'comments' ) );
		}
	);
	wplm_check( false !== strpos( $error, 'Invalid manifest: ' . $expected ), "manifest rejects {$expected}: {$error}" );
}

/**
 * Build a schema of empty stub tables.
 *
 * @param array $tables Column names by real table name.
 *
 * @return WP_LMaker_Vanish_Schema
 */
function wplm_schema( array $tables ) {
	$db = array();
	foreach ( $tables as $table => $cols ) {
		$db[ $table ] = wplm_table( array_fill_keys( $cols, 'varchar' ), array() );
	}
	return new WP_LMaker_Vanish_Schema( wplm_db( $db, array() ), 'wp_' );
}

/**
 * Plan seeded tables with a manifest.
 *
 * @param array  $tables   Table names.
 * @param array  $manifest Manifest.
 * @param array  $columns  Rows of t (table) and c (column).
 * @param string $fail     SQL fragment that makes a query fail.
 *
 * @return WP_LMaker_Vanish_Planner
 */
function wplm_plan( array $tables, array $manifest, array $columns = array(), $fail = '' ) {
	$conn    = new class( $tables, $columns, $fail ) extends WP_LMaker_Vanish_Connection {

		/**
		 * Seeded table names.
		 *
		 * @var array
		 */
		private $tables;

		/**
		 * Seeded information_schema rows.
		 *
		 * @var array
		 */
		private $columns;

		/**
		 * SQL fragment that makes a query fail.
		 *
		 * @var string
		 */
		private $fail;

		/**
		 * Seed the stub.
		 *
		 * @param array  $tables  Table names.
		 * @param array  $columns Rows of t (table) and c (column).
		 * @param string $fail    SQL fragment that makes a query fail.
		 */
		public function __construct( array $tables, array $columns = array(), $fail = '' ) {
			$this->tables  = $tables;
			$this->columns = $columns;
			$this->fail    = $fail;
		}

		/**
		 * Serve the seeded rows.
		 *
		 * @param string $sql SQL.
		 *
		 * @throws RuntimeException When the SQL holds the failing fragment.
		 *
		 * @return array
		 */
		public function rows( $sql ) {
			if ( '' !== $this->fail && false !== strpos( $sql, $this->fail ) ) {
				throw new RuntimeException( '[1054] Unknown column' );
			}
			if ( 0 === strpos( $sql, 'SHOW FULL TABLES' ) ) {
				return array_map(
					function ( $table ) {
						return array( 't' => $table );
					},
					$this->tables
				);
			}
			return false !== strpos( $sql, 'information_schema' ) ? $this->columns : array();
		}

		/**
		 * Quote a string literal.
		 *
		 * @param string $value Value.
		 *
		 * @return string
		 */
		public function quote( $value ) {
			return "'" . addslashes( (string) $value ) . "'";
		}
	};
	$schema  = new WP_LMaker_Vanish_Schema( $conn, 'wp_', WP_LMaker_Vanish_Compats::global_keys() );
	$parsed  = WP_LMaker_Vanish_Manifest::parse( json_encode( $manifest ) );
	$planner = new WP_LMaker_Vanish_Planner( $schema, new WP_LMaker_Vanish_Rules( $parsed->drop_post_types ), new WP_LMaker_Vanish_Compats( $schema ), $parsed );
	$planner->plan();
	return $planner;
}

$tables  = array( 'wp_posts', 'wp_postmeta', 'wp_users', 'wp_usermeta', 'wp_options', 'wp_terms', 'wp_term_taxonomy', 'wp_term_relationships', 'wp_termmeta', 'wp_links', 'wp_comments', 'wp_woocommerce_tax_rates', 'wp_wc_product_attributes_lookup', 'wp_trp_dictionary_x', 'wp_listed_full', 'wp_listed_none', 'wp_listed_users', 'wp_listed_posts', 'wp_listed_where', 'wp_unlisted', 'wp_cfcbackup_users', 'stagging_wp_postmeta' );
$planner = wplm_plan( $tables, $manifest );
$plan    = $planner->entries;
$modes   = array();
foreach ( $plan as $table => $entry ) {
	$modes[ $table ] = $entry['mode'] . ( isset( $entry['column'] ) ? ':' . $entry['column'] : '' ) . ( 'filter' === $entry['mode'] ? ':' . $entry['filter'] : '' );
}
$expected = array(
	'wp_listed_full'                  => 'full',
	'wp_listed_none'                  => 'none',
	'wp_listed_users'                 => 'keys:user_id',
	'wp_listed_posts'                 => 'keys:post_id',
	'wp_listed_where'                 => "filter:(status = 'public')",
	'wp_unlisted'                     => 'none',
	'wp_cfcbackup_users'              => 'none',
	'stagging_wp_postmeta'            => 'none',
	'wp_links'                        => 'full',
	'wp_woocommerce_tax_rates'        => 'full',
	'wp_wc_product_attributes_lookup' => 'keys:product_id',
	'wp_trp_dictionary_x'             => 'none',
	'wp_comments'                     => 'none',
);
foreach ( $expected as $table => $mode ) {
	wplm_check( isset( $modes[ $table ] ) && $mode === $modes[ $table ], "plan {$table} {$mode}: " . ( isset( $modes[ $table ] ) ? $modes[ $table ] : 'unplanned' ) );
}
wplm_check( count( $tables ) === count( $plan ), 'plan covers every table' );
$unlisted = $planner->unlisted;
sort( $unlisted );
wplm_check( array( 'stagging_wp_postmeta', 'wp_cfcbackup_users', 'wp_unlisted' ) === $unlisted, 'default-deny lists only the unnamed tables: ' . implode( ', ', $unlisted ) );
wplm_check( false !== strpos( $plan['wp_options']['filter'], "`option_name` NOT LIKE '%secret%'" ) && false !== strpos( $plan['wp_options']['filter'], 'transient' ), 'drop_options filter' );
wplm_check( "((`meta_key` NOT LIKE '_billing%') OR `meta_key` IN ('_wp_attached_file','_wp_attachment_metadata'))" === $plan['wp_postmeta']['filter'], 'drop_meta_keys postmeta filter keeps the image keys: ' . $plan['wp_postmeta']['filter'] );
wplm_check( "meta_key <> 'session_tokens' AND `meta_key` NOT LIKE 'acme_%'" === $plan['wp_usermeta']['filter'], 'drop_meta_keys usermeta filter' );
wplm_check( "`meta_key` NOT LIKE 'acme_%'" === $plan['wp_termmeta']['filter'], 'drop_meta_keys termmeta filter' );
wplm_check( in_array( 'acme_type', $planner->blocked, true ), 'drop_post_types joins the blocked types' );
$sitemeta = wplm_plan( array_merge( $tables, array( 'wp_sitemeta' ) ), $manifest )->entries['wp_sitemeta'];
wplm_check( 'filter' === $sitemeta['mode'] && false !== strpos( $sitemeta['filter'], "meta_key NOT LIKE '\\_site\\_transient%'" ) && false !== strpos( $sitemeta['filter'], "meta_key NOT LIKE '\\_transient%'" ), 'sitemeta leaves out site transients: ' . json_encode( $sitemeta ) );
wplm_check( false !== strpos( $sitemeta['filter'], "`meta_key` NOT LIKE 'acme_%'" ), 'drop_meta_keys sitemeta filter: ' . json_encode( $sitemeta ) );

foreach ( array( 'posts', 'comments', 'woocommerce_tax_rates', 'wc_product_attributes_lookup', 'yoast_indexable', 'gf_entry', 'trp_dictionary_x' ) as $key ) {
	$copy                   = $manifest;
	$copy['tables'][ $key ] = array( 'mode' => 'full' );
	$error                  = wplm_error(
		function () use ( $tables, $copy ) {
			wplm_plan( $tables, $copy );
		}
	);
	wplm_check( false !== strpos( $error, "Invalid manifest: tables.{$key}: owned by a general rule" ), "plan rejects rule-owned {$key}: {$error}" );
}
$error = wplm_error(
	function () use ( $tables, $manifest ) {
		wplm_plan( $tables, $manifest, array(), '`user_id` IS NULL' );
	}
);
wplm_check( false !== strpos( $error, 'Invalid manifest: tables.listed_users: [1054]' ), "plan rejects a column the table lacks: {$error}" );

$columns = array(
	array(
		't' => 'wp_unlisted',
		'c' => 'id',
	),
	array(
		't' => 'wp_unlisted',
		'c' => 'contact_email',
	),
	array(
		't' => 'wp_listed_none',
		'c' => 'billing_email',
	),
	array(
		't' => 'wp_cfcbackup_users',
		'c' => 'display_name',
	),
);
$planner = wplm_plan( $tables, $manifest, $columns );
$guard   = new WP_LMaker_Vanish_Guard( $planner->schema );
$found   = $guard->check_plan( $planner, $planner->rules, $planner->compats );
wplm_check( array( 'wp_unlisted: not in the manifest and has PII column contact_email' ) === $found, 'pre-flight blocks an unlisted table with a PII column: ' . implode( '; ', $found ) );
$copy                       = $manifest;
$copy['tables']['unlisted'] = array( 'mode' => 'none' );
$planner                    = wplm_plan( $tables, $copy, $columns );
$found                      = ( new WP_LMaker_Vanish_Guard( $planner->schema ) )->check_plan( $planner, $planner->rules, $planner->compats );
wplm_check( array() === $found, 'pre-flight passes once the manifest lists the table: ' . implode( '; ', $found ) );

/**
 * Build a seeded stub table.
 *
 * @param array      $cols Column types by name.
 * @param array      $rows Rows as value lists in column order.
 * @param array|null $pk   Primary key columns, the first column when null.
 *
 * @return array
 */
function wplm_table( array $cols, array $rows, $pk = null ) {
	return array(
		'cols' => $cols,
		'pk'   => null === $pk ? array( key( $cols ) ) : $pk,
		'rows' => array_map(
			function ( $row ) use ( $cols ) {
				return array_combine( array_keys( $cols ), $row );
			},
			$rows
		),
	);
}

/**
 * Build a SQLite connection over seeded tables, with the MySQL-only queries served by the stub.
 *
 * @param array $db    Tables by name, from wplm_table().
 * @param array $staff Staff user IDs.
 *
 * @return WP_LMaker_Vanish_Connection
 */
function wplm_sqlite( array $db, array $staff ) {
	$pdo = new PDO( 'sqlite::memory:' );
	$pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
	$pdo->sqliteCreateFunction(
		'regexp',
		function ( $pattern, $value ) {
			return (int) preg_match( '/' . $pattern . '/', (string) $value );
		}
	);
	$pdo->sqliteCreateFunction(
		'like',
		function ( $pattern, $value ) {
			$regex = preg_replace_callback(
				'/\\\\.|./s',
				function ( $c ) {
					return '%' === $c[0] ? '.*' : ( '_' === $c[0] ? '.' : preg_quote( substr( $c[0], -1 ), '/' ) );
				},
				(string) $pattern
			);
			return null === $value ? null : (int) preg_match( '/^' . $regex . '$/is', (string) $value );
		}
	);
	foreach ( $db as $table => $def ) {
		$cols = array();
		foreach ( $def['cols'] as $col => $type ) {
			$cols[] = "`{$col}` {$type}";
		}
		$pdo->exec( "CREATE TABLE `{$table}` (" . implode( ', ', $cols ) . ')' );
		foreach ( $def['rows'] as $row ) {
			$pdo->prepare( "INSERT INTO `{$table}` VALUES (" . implode( ',', array_fill( 0, count( $row ), '?' ) ) . ')' )->execute( array_values( $row ) );
		}
	}
	return new class( $pdo, wplm_db( $db, $staff ), $staff ? '/^SHOW |information_schema|meta_key REGEXP/' : '/^SHOW |information_schema/' ) extends WP_LMaker_Vanish_Connection {

		/**
		 * SQLite database.
		 *
		 * @var PDO
		 */
		private $pdo;

		/**
		 * Stub for the MySQL-only queries.
		 *
		 * @var WP_LMaker_Vanish_Connection
		 */
		private $stub;

		/**
		 * Pattern of the queries the stub serves.
		 *
		 * @var string
		 */
		private $stubbed;

		/**
		 * Set the databases.
		 *
		 * @param PDO                         $pdo     SQLite database.
		 * @param WP_LMaker_Vanish_Connection $stub    Stub connection.
		 * @param string                      $stubbed Pattern of the queries the stub serves.
		 */
		public function __construct( $pdo, $stub, $stubbed ) {
			$this->pdo     = $pdo;
			$this->stub    = $stub;
			$this->stubbed = $stubbed;
		}

		/**
		 * Run a query on SQLite or on the stub.
		 *
		 * @param string $sql SQL.
		 *
		 * @return array
		 */
		public function rows( $sql ) {
			if ( preg_match( $this->stubbed, $sql ) ) {
				return $this->stub->rows( $sql );
			}
			return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_ASSOC );
		}

		/**
		 * Quote a string literal.
		 *
		 * @param string $value Value.
		 *
		 * @return string
		 */
		public function quote( $value ) {
			return $this->pdo->quote( (string) $value );
		}
	};
}

/**
 * Build a stub connection that serves seeded tables.
 *
 * @param array $db    Tables by name, from wplm_table().
 * @param array $staff Staff user IDs.
 *
 * @return WP_LMaker_Vanish_Connection
 */
function wplm_db( array $db, array $staff ) {
	return new class( $db, $staff ) extends WP_LMaker_Vanish_Connection {

		/**
		 * Seeded tables.
		 *
		 * @var array
		 */
		private $db;

		/**
		 * Staff user IDs.
		 *
		 * @var array
		 */
		private $staff;

		/**
		 * Queries run.
		 *
		 * @var array
		 */
		public $queries = array();

		/**
		 * Seed the stub.
		 *
		 * @param array $db    Seeded tables.
		 * @param array $staff Staff user IDs.
		 */
		public function __construct( array $db, array $staff ) {
			$this->db    = $db;
			$this->staff = $staff;
		}

		/**
		 * Serve the seeded rows for the query shapes the engine sends.
		 *
		 * @param string $sql SQL.
		 *
		 * @return array
		 */
		public function rows( $sql ) {
			$this->queries[] = $sql;
			if ( 0 === strpos( $sql, 'SHOW FULL TABLES' ) ) {
				return array_map(
					function ( $table ) {
						return array( 't' => $table );
					},
					array_keys( $this->db )
				);
			}
			if ( false !== strpos( $sql, 'information_schema' ) ) {
				$out = array();
				foreach ( $this->db as $table => $def ) {
					foreach ( $def['cols'] as $col => $type ) {
						$out[] = array(
							't' => $table,
							'c' => $col,
							'd' => $type,
						);
					}
				}
				return $out;
			}
			if ( false !== strpos( $sql, 'meta_key REGEXP' ) ) {
				$seeded = isset( $this->db['wp_usermeta'] ) ? $this->db['wp_usermeta']['rows'] : array();
				return array_merge(
					array_map(
						function ( $id ) {
							return array(
								'user_id'    => $id,
								'meta_key'   => 'wp_capabilities',
								'meta_value' => 'a:1:{s:13:"administrator";b:1;}',
							);
						},
						$this->staff
					),
					array_values(
						array_filter(
							$seeded,
							function ( $row ) {
								return (bool) preg_match( '/capabilities$/', $row['meta_key'] );
							}
						)
					)
				);
			}
			if ( ! preg_match( '/FROM `(\w+)`/', $sql, $m ) || ! isset( $this->db[ $m[1] ] ) ) {
				return array();
			}
			$def  = $this->db[ $m[1] ];
			$rows = $def['rows'];
			if ( 0 === strpos( $sql, 'SHOW KEYS' ) ) {
				$out = array();
				foreach ( $def['pk'] as $i => $col ) {
					$out[] = array(
						'Seq_in_index' => $i + 1,
						'Column_name'  => $col,
					);
				}
				return $out;
			}
			if ( preg_match( "/option_name = '(\w+)'/", $sql, $o ) ) {
				$out = array();
				foreach ( $rows as $row ) {
					if ( $row['option_name'] === $o[1] ) {
						$out[] = array( 'option_value' => $row['option_value'] );
					}
				}
				return $out;
			}
			if ( preg_match( '/AS s FROM `(\w+)` GROUP BY post_type/', $sql, $p ) ) {
				$users = array_column( $this->db['wp_users']['rows'], 'ID' );
				$out   = array();
				foreach ( $this->db[ $p[1] ]['rows'] as $row ) {
					$type         = $row['post_type'];
					$prev         = isset( $out[ $type ] ) ? $out[ $type ] : array(
						't' => $type,
						'n' => 0,
						's' => 0,
						'd' => 0,
					);
					$out[ $type ] = array(
						't' => $type,
						'n' => $prev['n'] + 1,
						'r' => 0,
						's' => $prev['s'] + (int) ( 0 !== $row['post_author'] && ! in_array( $row['post_author'], $this->staff, true ) && in_array( $row['post_author'], $users, true ) ),
						'd' => $prev['d'] + (int) ( 0 !== $row['post_author'] && ! in_array( $row['post_author'], $users, true ) ),
					);
				}
				return array_values( $out );
			}
			if ( 0 === strpos( $sql, 'SELECT COUNT(*)' ) ) {
				return array( array( 'n' => count( $rows ) ) );
			}
			if ( preg_match( '/^SELECT ID FROM `\w+` WHERE ID IN \(([^)]*)\)$/', $sql, $u ) ) {
				return array_values( array_intersect_key( array_column( $rows, null, 'ID' ), array_flip( explode( ',', $u[1] ) ) ) );
			}
			if ( preg_match( '/^SELECT (user_email|`)/', $sql, $s ) && preg_match( '/`?(\w+)`? IN \(([^)]*)\)/', $sql, $f ) ) {
				$rows = array_filter(
					$rows,
					function ( $row ) use ( $f ) {
						return in_array( (string) $row[ $f[1] ], explode( ',', $f[2] ), true );
					}
				);
				if ( 'user_email' === $s[1] ) {
					return array_map(
						function ( $row ) {
							return array_merge( array( 'user_email' => $row['user_email'] ), isset( $row['user_login'] ) ? array( 'user_login' => $row['user_login'] ) : array() );
						},
						array_values( $rows )
					);
				}
			}
			if ( preg_match( "/^SELECT id FROM `\w+` WHERE object_type = '(\w+)' AND object_id IN \(([^)]*)\)$/", $sql, $y ) ) {
				$out = array();
				foreach ( $rows as $row ) {
					if ( $row['object_type'] === $y[1] && in_array( (string) $row['object_id'], explode( ',', $y[2] ), true ) ) {
						$out[] = array( 'id' => $row['id'] );
					}
				}
				return $out;
			}
			if ( 0 !== strpos( $sql, 'SELECT `' ) ) {
				return array();
			}
			if ( preg_match( "/`(\w+)` > '([^']*)'/", $sql, $f ) ) {
				$rows = array_filter(
					$rows,
					function ( $row ) use ( $f ) {
						return $row[ $f[1] ] > $f[2];
					}
				);
			}
			if ( preg_match( "/`(\w+)` <= '([^']*)'/", $sql, $f ) ) {
				$rows = array_filter(
					$rows,
					function ( $row ) use ( $f ) {
						return $row[ $f[1] ] <= $f[2];
					}
				);
			}
			preg_match_all( '/LIMIT (\d+)(?:,(\d+))?/', $sql, $limits, PREG_SET_ORDER );
			$limit = end( $limits );
			return isset( $limit[2] ) ? array_slice( array_values( $rows ), (int) $limit[1], (int) $limit[2] ) : array_slice( array_values( $rows ), 0, (int) $limit[1] );
		}

		/**
		 * Quote a string literal.
		 *
		 * @param string $value Value.
		 *
		 * @return string
		 */
		public function quote( $value ) {
			return "'" . addslashes( (string) $value ) . "'";
		}
	};
}

$site_db        = array(
	'wp_posts'       => wplm_table(
		array(
			'ID'          => 'bigint',
			'post_type'   => 'varchar',
			'post_author' => 'bigint',
		),
		array()
	),
	'wp_users'       => wplm_table(
		array(
			'ID'         => 'bigint',
			'user_login' => 'varchar',
			'user_email' => 'varchar',
		),
		array( array( 1, 'admin', 'Admin@StaffCo.test' ) )
	),
	'wp_usermeta'    => wplm_table(
		array(
			'umeta_id'   => 'bigint',
			'user_id'    => 'bigint',
			'meta_key'   => 'varchar',
			'meta_value' => 'longtext',
		),
		array( array( 1, 1, 'wp_capabilities', 'a:1:{s:13:"administrator";b:1;}' ) )
	),
	'wp_options'     => wplm_table(
		array(
			'option_id'    => 'bigint',
			'option_name'  => 'varchar',
			'option_value' => 'longtext',
		),
		array( array( 1, 'siteurl', 'https://www.acme-site.test/wp' ), array( 2, 'home', 'https://www.acme-site.test' ) )
	),
	'wp_listed_full' => wplm_table(
		array(
			'id'         => 'bigint',
			'note'       => 'longtext',
			'version'    => 'varchar',
			'ip_address' => 'varchar',
			'kind'       => 'enum',
		),
		array(
			array( 1, 'admin@staffco.test wrote', '1.2.3.4', '', 'enum.canary@gmail.test' ),
			array( 2, 'ops@acme.test and team@sub.allowed.test', '1.2.3.4', '', '' ),
			array( 3, 'info@example.com, x@mail.example.org', '', '', '' ),
			array( 4, 'shop@acme-site.test a:1:{s:4:"logo";s:11:"logo@2x.png";}', '', '', '' ),
		)
	),
	'wp_big'         => wplm_table(
		array(
			'id'  => 'bigint',
			'val' => 'varchar',
		),
		array_map(
			function ( $i ) {
				return array( $i, 'row ' . $i );
			},
			range( 1, 1203 )
		)
	),
	'wp_nopk'        => wplm_table(
		array(
			'a' => 'varchar',
			'b' => 'text',
		),
		array( array( 'x', 'y' ) ),
		array()
	),
);
$value_manifest = WP_LMaker_Vanish_Manifest::parse(
	json_encode(
		array(
			'version'             => 1,
			'project'             => 'acme',
			'host'                => 'saucal',
			'tables'              => array( 'listed_full' => array( 'mode' => 'full' ) ),
			'allow_emails'        => array( 'ops@acme.test' ),
			'allow_email_domains' => array( 'allowed.test' ),
		)
	)
);

/**
 * Get the value scan lines of seeded tables.
 *
 * @param array $db       Seeded tables.
 * @param mixed $manifest Parsed manifest.
 *
 * @return array
 */
function wplm_hits( array $db, $manifest ) {
	$values = new WP_LMaker_Vanish_Values( new WP_LMaker_Vanish_Schema( wplm_db( $db, array( 1 ) ), 'wp_' ), $manifest );
	return $values->hits();
}

$found = wplm_hits( $site_db, $value_manifest );
wplm_check( array() === $found, 'verify passes staff, allowed, example and site emails, retina names, versions and enums: ' . implode( '; ', $found ) );
$login_db                     = $site_db;
$login_db['wp_users']['rows'] = wplm_table( $site_db['wp_users']['cols'], array( array( 1, 'staff.login@offsite.test', 'Admin@StaffCo.test' ), array( 2, 'buyer.login@offsite.test', 'buyer@example.com' ) ) )['rows'];
$found                        = wplm_hits( $login_db, $value_manifest );
wplm_check( array( 'wp_users.user_login: 1 emails (offsite.test 1)' ) === $found, 'verify allows a staff login and counts a non-staff login on the same domain: ' . implode( '; ', $found ) );
$dirty                                = $site_db;
$dirty['wp_listed_full']['rows'][]    = array(
	'id'         => 5,
	'note'       => 'Call canary.customer@gmail.test',
	'version'    => '',
	'ip_address' => '203.0.113.9',
	'kind'       => '',
);
$dirty['wp_listed_full']['rows'][]    = array(
	'id'         => 6,
	'note'       => '',
	'version'    => '',
	'ip_address' => '2001:db8::1',
	'kind'       => '',
);
$dirty['wp_big']['rows'][1202]['val'] = 'late.canary@gmail.test';
$dirty['wp_nopk']['rows'][0]['b']     = 'nopk.canary@gmail.test';
$found                                = wplm_hits( $dirty, $value_manifest );
wplm_check( array( 'wp_listed_full.note: 1 emails (gmail.test 1)', 'wp_listed_full.ip_address: 2 IPs', 'wp_big.val: 1 emails (gmail.test 1)', 'wp_nopk.b: 1 emails (gmail.test 1)' ) === $found, 'verify counts canary emails and IPs: ' . implode( '; ', $found ) );
wplm_check( false === strpos( implode( "\n", $found ), '@' ) && false === strpos( implode( "\n", $found ), 'canary' ) && false === strpos( implode( "\n", $found ), '203.0' ), 'verify output holds no value' );
$conn = wplm_db( $dirty, array( 1 ) );
( new WP_LMaker_Vanish_Values( new WP_LMaker_Vanish_Schema( $conn, 'wp_' ), $value_manifest ) )->scan( 'wp_big' );
$reads = preg_grep( '/^SELECT `id`,`val` FROM `wp_big` WHERE \(`val` LIKE \'%@%\' OR `val` REGEXP \'\[0-9\]\{1,3\}\[\.\]/', $conn->queries );
wplm_check( 3 === count( $reads ) && 1 === count( preg_grep( "/`id` > '1000' ORDER BY `id` LIMIT 500$/", $reads ) ), 'verify reads in primary-key batches: ' . implode( ' | ', $reads ) );
foreach ( array( '`val` LIKE \'%\\\\%40%\'', '`val` LIKE \'%\\\\%2540%\'', '`val` LIKE \'%&#64;%\'', '`val` LIKE \'%&#x40;%\'', '`val` LIKE \'%\\\\\\\\u0040%\'' ) as $like ) {
	wplm_check( 3 === count( preg_grep( '/' . preg_quote( $like, '/' ) . '/', $reads ) ), "verify reads values with encoded @: {$like}" );
}
$values = new WP_LMaker_Vanish_Values( new WP_LMaker_Vanish_Schema( wplm_db( $site_db, array( 1 ) ), 'wp_' ), $value_manifest );
foreach ( array( '%40', '%2540', '&#64;', '&#x40;', '&commat;', '\\u0040' ) as $at ) {
	wplm_check( array( 'gmail.test' ) === $values->customer_domains( "Mail jo{$at}Gmail.test" ), "an email with {$at} for @ counts" );
}
wplm_check( array() === $values->customer_domains( 'Save 50%40 today' ), 'a %40 without an address does not count' );
$encoded                             = $site_db;
$encoded['wp_big']['rows'][5]['val'] = 'jo%40gmail.test';
$encoded['wp_big']['rows'][6]['val'] = '{"to":"jo\u0040gmail.test"}';
$found                               = wplm_hits( $encoded, $value_manifest );
wplm_check( array( 'wp_big.val: 2 emails (gmail.test 2)' ) === $found, 'verify counts encoded emails: ' . implode( '; ', $found ) );
foreach ( array( '%40', '%2540', '&#64;', '&#064;', '&#x40;', '&#x040;', '&commat;', '\u0040' ) as $at ) {
	$at_db = array(
		'wp_at' => wplm_table(
			array(
				'id'  => 'bigint',
				'val' => 'text',
			),
			array( array( 1, "Mail jo{$at}gmail.test" ) )
		),
	);
	$found = ( new WP_LMaker_Vanish_Values( new WP_LMaker_Vanish_Schema( wplm_sqlite( $at_db, array( 1 ) ), 'wp_' ), $value_manifest ) )->scan( 'wp_at' );
	wplm_check( array( 'val' => 1 ) === $found['emails'], "the scan reads and counts a value whose only @ is {$at}" );
}
$wplm_ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.6099.109 Safari/537.36';
foreach ( array( array( 1, 'http://81.2.69.142' ), array( 1, 'a:2:{s:2:"ip";s:11:"81.2.69.142";s:2:"ua";s:' . strlen( $wplm_ua ) . ':"' . $wplm_ua . '";}' ), array( 0, $wplm_ua ) ) as $wplm_case ) {
	$ipc_db = array(
		'wp_ipc' => wplm_table(
			array(
				'id' => 'bigint',
				'ip' => 'text',
			),
			array( array( 1, $wplm_case[1] ) )
		),
	);
	$found  = ( new WP_LMaker_Vanish_Values( new WP_LMaker_Vanish_Schema( wplm_sqlite( $ipc_db, array( 1 ) ), 'wp_' ), $value_manifest ) )->scan( 'wp_ipc' );
	wplm_check( ( $wplm_case[0] ? array( 'ip' => 1 ) : array() ) === $found['ips'], "an IP column counts {$wplm_case[0]} for {$wplm_case[1]}: " . json_encode( $found['ips'] ) );
}
wplm_check( WP_LMaker_Vanish_Rules::ip_column( 'ip_address' ) && ! WP_LMaker_Vanish_Rules::ip_column( 'version' ) && WP_LMaker_Vanish_Values::has_ip( '10.0.0.1, 2001:db8::2' ) && ! WP_LMaker_Vanish_Values::has_ip( '1.2.3' ), 'IP column and value shapes' );
$ip_db                       = $site_db;
$ip_db['wp_options']['rows'] = array_merge(
	$ip_db['wp_options']['rows'],
	array(
		array( 3, 'limit_login_retries', 'a:2:{s:11:"81.2.69.142";i:3;s:7:"8.8.4.4";i:1;}' ),
		array( 4, 'private_hosts', '10.0.0.1, 192.168.1.1' ),
		array( 5, 'foo_version', '2.4.1.2' ),
		array( 6, 'dotted', 'build 1.2.3.4.5' ),
	)
);
$ip_db['wp_options']['rows'] = array_map(
	function ( $row ) {
		return array_combine( array( 'option_id', 'option_name', 'option_value' ), array_values( $row ) );
	},
	$ip_db['wp_options']['rows']
);
$ip_db['wp_postmeta']        = wplm_table(
	array(
		'meta_id'    => 'bigint',
		'post_id'    => 'bigint',
		'meta_key'   => 'varchar',
		'meta_value' => 'longtext',
	),
	array( array( 1, 1, '_forminator_user_ip', '81.2.69.142' ), array( 2, 1, 'plugin_version', '1.12.4.1' ) )
);
$ip_db['wp_plugin_state']    = wplm_table(
	array(
		'id'         => 'bigint',
		'db_version' => 'varchar',
	),
	array( array( 1, '2.4.1.2' ) )
);
$found                       = wplm_hits( $ip_db, $value_manifest );
wplm_check( array( 'wp_options.option_value: 1 IPs (limit_login_retries 1)', 'wp_postmeta.meta_value: 1 IPs (_forminator_user_ip 1)' ) === $found, 'verify counts public IPs in any text column, not private, version or longer dotted values: ' . implode( '; ', $found ) );

$label_db                         = $ip_db;
$label_db['wp_options']['rows'][] = array(
	'option_id'    => 8,
	'option_name'  => 'blocked_81_2_69_142',
	'option_value' => '8.8.4.4',
);
$found                            = wplm_hits( $label_db, $value_manifest );
wplm_check( in_array( 'wp_options.option_value: 2 IPs ([list item] 1, limit_login_retries 1)', $found, true ) && false === strpos( implode( "\n", $found ), '81_2' ), 'verify IP lines list the row labels without IP digits: ' . implode( '; ', $found ) );

$regexp_conn = new class( wplm_db( $ip_db, array( 1 ) ) ) extends WP_LMaker_Vanish_Connection {

	/**
	 * Stub connection to serve.
	 *
	 * @var WP_LMaker_Vanish_Connection
	 */
	private $inner;

	/**
	 * Queries refused.
	 *
	 * @var int
	 */
	public $refused = 0;

	/**
	 * Wrap a stub connection.
	 *
	 * @param WP_LMaker_Vanish_Connection $inner Stub connection.
	 */
	public function __construct( $inner ) {
		$this->inner = $inner;
	}

	/**
	 * Fail value REGEXP queries with a MySQL 8 regexp timeout, serve the rest.
	 *
	 * @param string $sql SQL.
	 *
	 * @throws RuntimeException On a value REGEXP query.
	 *
	 * @return array
	 */
	public function rows( $sql ) {
		if ( false !== strpos( $sql, "REGEXP '[0-9]" ) ) {
			++$this->refused;
			throw new RuntimeException( '[3699] Timeout exceeded in regular expression match. [SELECT]' );
		}
		return $this->inner->rows( $sql );
	}

	/**
	 * Quote a string literal.
	 *
	 * @param string $value Value.
	 *
	 * @return string
	 */
	public function quote( $value ) {
		return $this->inner->quote( $value );
	}
};
$error       = wplm_error(
	function () use ( $regexp_conn, $value_manifest, &$found ) {
		$found = ( new WP_LMaker_Vanish_Values( new WP_LMaker_Vanish_Schema( $regexp_conn, 'wp_' ), $value_manifest ) )->hits();
	}
);
wplm_check( '' === $error && $regexp_conn->refused > 0 && wplm_hits( $ip_db, $value_manifest ) === $found, 'verify retries a regexp timeout with LIKE and checks IPs in PHP: ' . $error . ' ' . implode( '; ', (array) $found ) );

$ip_db['wp_usermeta']['rows'][] = array_combine( array( 'umeta_id', 'user_id', 'meta_key', 'meta_value' ), array( 2, 1, 'community-events-location', 'a:1:{s:2:"ip";s:11:"81.2.69.142";}' ) );
$found                          = wplm_hits( $ip_db, $value_manifest );
wplm_check( array( 'wp_options.option_value: 1 IPs (limit_login_retries 1)', 'wp_postmeta.meta_value: 1 IPs (_forminator_user_ip 1)' ) === $found, 'verify counts no IP in usermeta: ' . implode( '; ', $found ) );
$allow_db                                      = $ip_db;
$allow_db['wp_options']['rows'][]              = array(
	'option_id'    => 7,
	'option_name'  => 'other_ips',
	'option_value' => '8.8.4.4',
);
$allow_db['wp_postmeta']['rows'][]             = array(
	'meta_id'    => 3,
	'post_id'    => 1,
	'meta_key'   => '_other_ip',
	'meta_value' => '8.8.4.4',
);
$allow_db['wp_listed_full']['rows'][]          = array(
	'id'         => 7,
	'note'       => '8.8.4.4',
	'version'    => '',
	'ip_address' => '8.8.4.4',
	'kind'       => '',
);
$allow_db['wp_listed_full']['cols']['payload'] = 'text';
foreach ( $allow_db['wp_listed_full']['rows'] as $i => $row ) {
	$allow_db['wp_listed_full']['rows'][ $i ]['payload'] = 7 === $row['id'] ? 'a:1:{s:4:"from";s:7:"8.8.4.4";}' : '';
}
$allow_manifest                = clone $value_manifest;
$allow_manifest->allow_ip_keys = array( 'options:limit_login_retries', 'postmeta:_forminator_user_ip', 'listed_full.payload', 'listed_full.ip_address' );
$found                         = wplm_hits( $allow_db, $allow_manifest );
wplm_check( array( 'wp_options.option_value: 1 IPs (other_ips 1)', 'wp_listed_full.note: 1 IPs', 'wp_postmeta.meta_value: 1 IPs (_other_ip 1)' ) === $found, 'allow_ip_keys skips the named option row, meta row and columns only: ' . implode( '; ', $found ) );
$meta_db                 = $allow_db;
$meta_db['wp_acme_meta'] = wplm_table(
	array(
		'meta_id'    => 'bigint',
		'acme_id'    => 'bigint',
		'meta_key'   => 'varchar',
		'meta_value' => 'longtext',
	),
	array( array( 1, 1, 'acme ip', '8.8.4.4' ), array( 2, 1, 'acme_other', '8.8.4.4' ) )
);
$meta_manifest           = WP_LMaker_Vanish_Manifest::parse(
	json_encode(
		array(
			'version'       => 1,
			'project'       => 'acme',
			'host'          => 'saucal',
			'tables'        => array( 'listed_full' => array( 'mode' => 'full' ) ),
			'allow_ip_keys' => array( 'acme_meta:acme ip' ),
		)
	)
);
$found                   = preg_grep( '/^wp_acme_meta/', wplm_hits( $meta_db, $meta_manifest ) );
wplm_check( array( 'wp_acme_meta.meta_value: 1 IPs (acme_other 1)' ) === array_values( $found ), 'allow_ip_keys skips the named row of a plugin meta table only: ' . implode( '; ', $found ) );
foreach ( $allow_db['wp_options']['rows'] as $i => $row ) {
	if ( 'limit_login_retries' === $row['option_name'] ) {
		$allow_db['wp_options']['rows'][ $i ]['option_value'] = 'a:1:{s:11:"81.2.69.142";s:16:"leak@customer.io";}';
	}
}
$found = wplm_hits( $allow_db, $allow_manifest );
wplm_check( in_array( 'wp_options.option_value: 1 emails (customer.io 1)', $found, true ) && in_array( 'wp_options.option_value: 1 IPs (other_ips 1)', $found, true ), 'allow_ip_keys leaves emails counted: ' . implode( '; ', $found ) );
$ip_shapes = array(
	'array key'             => 'a:2:{s:11:"81.2.69.142";i:3;s:9:"10.0.0.1";i:1;}',
	'serialized ip'         => 'a:2:{s:2:"ip";s:11:"81.2.69.142";s:4:"time";i:1;}',
	'serialized last_ip'    => 'a:1:{s:7:"last_ip";s:7:"8.8.4.4";}',
	'JSON value'            => '[{"name":"app","last_ip":"81.2.69.142","ua":"Chrome/120.0.0.0"}]',
	'escaped JSON value'    => 's:30:"{\\"user_ip\\":\\"81.2.69.142\\"}";',
	'whole value'           => " 81.2.69.142\n",
	'IP and CIDR list'      => "192.0.64.0/18, 8.8.4.4\n2001:db8::/32",
	'serialized CIDR list'  => 'a:1:{s:3:"ips";a:2:{i:0;s:13:"192.0.64.0/18";i:1;s:16:"198.181.116.0/22";}}',
	'double serialized IPs' => 's:46:"a:2:{i:0;s:11:"81.2.69.142";i:1;s:7:"8.8.4.4";}";',
	'JSON server_ip'        => '{"server_ip":"81.2.69.142"}',
);
foreach ( $ip_shapes as $label => $value ) {
	wplm_check( WP_LMaker_Vanish_Values::ip_contexts( $value ), "public IP counts: {$label}" );
}
$not_ips = array(
	'user agent'          => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0 Safari/537.36',
	'serialized agent'    => 'a:1:{s:10:"user_agent";s:31:"Mozilla/5.0 Chrome/120.0.0.0 X";}',
	'serialized version'  => 'a:2:{s:7:"version";s:7:"4.1.2.3";s:4:"slug";s:1:"x";}',
	'JSON version'        => '{"name":"x","version":"6.2.3.1"}',
	'JSON db_ver'         => '{"db_ver":"1.0.0.3"}',
	'serial db_version'   => 'a:1:{s:10:"db_version";s:7:"4.1.2.3";}',
	'JSON _ver'           => '{"_ver":"6.2.3.1"}',
	'changelog HTML'      => '<h4>Version 1.2.3.4</h4><ul><li>Fix</li></ul>',
	'log message'         => 'Upgraded WPForms to 1.8.4.1',
	'path'                => '/1.2.3.4',
	'longer dotted value' => '{"build":"1.2.3.4.5"}',
);
foreach ( $not_ips as $label => $value ) {
	wplm_check( ! WP_LMaker_Vanish_Values::ip_contexts( $value ), "not an IP: {$label}" );
}
wplm_check( WP_LMaker_Vanish_Values::ip_contexts( '{"ip":"81.2.69.142"}' ) && ! WP_LMaker_Vanish_Values::ip_contexts( '10.0.0.1 192.168.1.1 127.0.0.1' ) && ! WP_LMaker_Vanish_Values::ip_contexts( '1.2.3.4.5' ), 'public IPv4 token shapes' );
foreach ( array( 'logo@2x-300x249.png', 'hero@2x-scaled-1.jpg', 'a@goingcustom.jpeg', 'icon@3x.webp' ) as $file_name ) {
	wplm_check( 0 === preg_match( WP_LMaker_Vanish_Values::EMAIL, $file_name ), "file name {$file_name} is not an email" );
}
foreach ( array( 'jane.doe@mail.example.co.uk', 'x@shop.jpg.com', 'p@pngx.com' ) as $address ) {
	wplm_check( 1 === preg_match( WP_LMaker_Vanish_Values::EMAIL, $address ), "{$address} is an email" );
}
wplm_check( array( '[list item]' ) === WP_LMaker_Vanish_Values::ip_contexts( '{"12345":"8.8.4.4",' ), 'IP after a digit-only key in broken JSON counts' );

$scan_db                         = $site_db;
$scan_db['wp_posts']['rows']     = array(
	array(
		'ID'          => 1,
		'post_type'   => 'post',
		'post_author' => 1,
	),
	array(
		'ID'          => 2,
		'post_type'   => 'club',
		'post_author' => 2,
	),
	array(
		'ID'          => 3,
		'post_type'   => 'club',
		'post_author' => 99,
	),
);
$scan_db['wp_users']['rows'][]   = array(
	'ID'         => 2,
	'user_login' => 'buyer',
	'user_email' => 'buyer.canary@gmail.test',
);
$scan_db['wp_usermeta']          = wplm_table(
	$site_db['wp_usermeta']['cols'],
	array(
		array( 1, 1, 'wp_capabilities', 'a:1:{s:13:"administrator";b:1;}' ),
		array( 2, 1, 'billing_email', 'personal.canary@gmail.test' ),
		array( 3, 2, 'billing_email', 'buyer.canary@gmail.test' ),
		array( 4, 2, 'customer_note', 'buyer.canary@gmail.test' ),
	)
);
$scan_db['wp_postmeta']          = wplm_table(
	array(
		'meta_id'    => 'bigint',
		'post_id'    => 'bigint',
		'meta_key'   => 'varchar',
		'meta_value' => 'longtext',
	),
	array( array( 1, 3, '_billing_email', 'buyer.canary@gmail.test' ), array( 2, 2, '_price', '10' ), array( 3, 1, 'contact', 'admin@staffco.test' ), array( 4, 2, 'unexported_email', 'buyer.canary@gmail.test' ) )
);
$scan_db['wp_termmeta']          = wplm_table( $scan_db['wp_postmeta']['cols'], array() );
$scan_db['wp_options']['rows'][] = array(
	'option_id'    => 3,
	'option_name'  => 'wc_notify_email',
	'option_value' => 'orders.canary@gmail.test',
);
$scan_db['wp_open_pii']          = wplm_table(
	array(
		'id'            => 'bigint',
		'contact_email' => 'varchar',
	),
	array()
);
$scan_db['wp_open_hit']          = wplm_table(
	array(
		'id'   => 'bigint',
		'note' => 'text',
	),
	array( array( 1, 'canary.customer@gmail.test' ) )
);
$scan_db['wp_open_users']        = wplm_table(
	array(
		'id'            => 'bigint',
		'owner_user_id' => 'bigint',
		'post_id'       => 'bigint',
	),
	array( array( 1, 1, 1 ) )
);
$scan_db['wp_open_posts']        = wplm_table(
	array(
		'id'      => 'bigint',
		'post_id' => 'bigint',
	),
	array()
);
$scan_db['wp_open_objects']      = wplm_table(
	array(
		'id'        => 'bigint',
		'object_id' => 'bigint',
		'post_type' => 'varchar',
	),
	array()
);
$scan_db['wp_open_terms']        = wplm_table(
	array(
		'id'        => 'bigint',
		'object_id' => 'bigint',
	),
	array( array( 1, 5 ) )
);
$scan_db['wp_2_posts']           = $scan_db['wp_posts'];
$scan_db['wp_2_open_terms']      = wplm_table( $scan_db['wp_open_terms']['cols'], array( array( 1, '10.0.0.1' ) ) );
$scan_db['wp_2_open_terms']['cols']['object_id']    = 'varchar';
$scan_db['wp_2_open_terms']['cols']['client_ip']    = 'varchar';
$scan_db['wp_2_open_terms']['rows'][0]['client_ip'] = '10.0.0.1';
unset( $scan_db['wp_big'], $scan_db['wp_nopk'] );

/**
 * Run the scan report over seeded tables.
 *
 * @param array $db       Seeded tables.
 * @param mixed $manifest Parsed manifest.
 * @param mixed $conn     Connection, a stub over the tables when null.
 * @param array $entries  Plan entries to set after plan().
 *
 * @return array
 */
function wplm_scan( array $db, $manifest, $conn = null, array $entries = array() ) {
	$schema  = new WP_LMaker_Vanish_Schema( null === $conn ? wplm_db( $db, array( 1 ) ) : $conn, 'wp_', WP_LMaker_Vanish_Compats::global_keys() );
	$planner = new WP_LMaker_Vanish_Planner( $schema, new WP_LMaker_Vanish_Rules( $manifest->drop_post_types ), new WP_LMaker_Vanish_Compats( $schema ), $manifest );
	$planner->plan();
	$planner->entries = array_merge( $planner->entries, $entries );
	return json_decode( json_encode( WP_LMaker_Vanish_Scan::report( $planner, new WP_LMaker_Vanish_Values( $schema, $manifest ), '1.0.0' ) ), true );
}

$exported = array( 'wp_postmeta' => WP_LMaker_Vanish_Planner::keys( 'post_id', array( 1, 3 ) ) );
$report   = wplm_scan( $scan_db, new WP_LMaker_Vanish_Manifest(), null, $exported );
$json     = json_encode( $report );
$draft    = $report['draft'];
$owners   = array_map(
	function ( $row ) {
		return $row['owner'] . ' ' . $row['draft'];
	},
	$report['tables']
);
$expect   = array(
	'wp_posts'        => 'rule ',
	'wp_listed_full'  => 'open none',
	'wp_open_pii'     => 'open none',
	'wp_open_hit'     => 'open none',
	'wp_open_users'   => 'open users:owner_user_id',
	'wp_open_posts'   => 'open posts:post_id',
	'wp_open_objects' => 'open posts:object_id',
	'wp_open_terms'   => 'open full',
	'wp_2_open_terms' => 'open none',
);
foreach ( $expect as $table => $want ) {
	wplm_check( isset( $owners[ $table ] ) && $want === $owners[ $table ], "scan {$table} {$want}: " . ( isset( $owners[ $table ] ) ? $owners[ $table ] : 'missing' ) );
}
wplm_check( array( 'mode' => 'none' ) === $draft['tables']['open_terms'] && 'blogs differ: full, none' === $draft['notes']['open_terms'], 'scan drafts none when blogs differ' );
wplm_check( array( 'contact_email' ) === $report['tables']['wp_open_pii']['pii_columns'] && 'PII column contact_email' === $draft['notes']['open_pii'], 'scan reason PII column' );
wplm_check( array( 'note' => 1 ) === $report['tables']['wp_open_hit']['emails'] && 'customer emails or IPs in note' === $draft['notes']['open_hit'], 'scan reason email hit' );
wplm_check( array( 'client_ip' => 1 ) === $report['tables']['wp_2_open_terms']['ips'], 'scan counts IPs' );
wplm_check(
	array(
		'mode'   => 'users',
		'column' => 'owner_user_id',
	) === $draft['tables']['open_users'] && array( 'owner_user_id' ) === $report['tables']['wp_open_users']['user_columns'] && array( 'post_id' ) === $report['tables']['wp_open_users']['post_columns'],
	'scan prefers the user column'
);
wplm_check( 'no PII column, email or IP' === $report['tables']['wp_open_terms']['reason'], 'scan reason full' );
wplm_check( array() === $report['tables']['wp_users']['emails'] && 4 === $report['tables']['wp_usermeta']['rows'], 'scan evidence on rule tables counts only exported rows' );
wplm_check(
	array(
		'post' => array(
			'posts'             => 2,
			'non_staff_authors' => 0,
			'deleted_authors'   => 0,
			'roleless_authors'  => 0,
			'emails'            => 0,
		),
		'club' => array(
			'posts'             => 4,
			'non_staff_authors' => 2,
			'deleted_authors'   => 2,
			'roleless_authors'  => 0,
			'emails'            => 0,
		),
	) === $report['post_types'],
	'scan post types: ' . json_encode( $report['post_types'] )
);
wplm_check(
	array(
		'postmeta' => array( '_billing_email' => 1 ),
		'usermeta' => array( 'billing_email' => 1 ),
		'termmeta' => array(),
		'sitemeta' => array(),
	) === $report['meta_keys'] && array( 'wc_notify_email' => 1 ) === $report['options'],
	'scan meta keys and options: ' . json_encode( array( $report['meta_keys'], $report['options'] ) )
);
wplm_check( ! isset( $report['meta_keys']['postmeta']['unexported_email'] ), 'scan skips postmeta of posts the export leaves out' );
wplm_check( array( 'wc\\_notify\\_email' ) === $draft['drop_options'] && array( '\\_billing\\_email' ) === $draft['drop_meta_keys']['postmeta'] && array( 'billing\\_email' ) === $draft['drop_meta_keys']['usermeta'], 'scan proposes exact LIKE drops: ' . json_encode( array( $draft['drop_options'], $draft['drop_meta_keys'] ) ) );
wplm_check( 'acme-site' === $draft['project'] && 'saucal' === $draft['host'] && isset( $draft['notes']['host'] ) && 1 === $draft['version'] && count( $scan_db ) === $draft['scan']['tables'], 'scan draft header' );
foreach ( array( 'canary', 'staffco', '10.0.0.1', '@' ) as $needle ) {
	wplm_check( false === strpos( $json, $needle ), "scan output holds no value {$needle}" );
}
$infos = ( new WP_LMaker_Vanish_Schema( wplm_db( $scan_db, array( 1 ) ), 'wp_', WP_LMaker_Vanish_Compats::global_keys() ) )->infos();
$error = wplm_error(
	function () use ( $draft, $scan_db ) {
		$schema  = new WP_LMaker_Vanish_Schema( wplm_db( $scan_db, array( 1 ) ), 'wp_', WP_LMaker_Vanish_Compats::global_keys() );
		$planner = new WP_LMaker_Vanish_Planner( $schema, new WP_LMaker_Vanish_Rules(), new WP_LMaker_Vanish_Compats( $schema ), WP_LMaker_Vanish_Manifest::parse( json_encode( $draft ) ) );
		$planner->plan();
		if ( $planner->unlisted ) {
			throw new RuntimeException( 'unlisted ' . implode( ', ', $planner->unlisted ) );
		}
	}
);
wplm_check( '' === $error, 'scan draft loads, matches the tables and leaves none unlisted: ' . $error );

$from   = WP_LMaker_Vanish_Manifest::parse(
	json_encode(
		array(
			'version'      => 1,
			'project'      => 'acme',
			'host'         => 'pressable',
			'tables'       => array( 'open_hit' => array( 'mode' => 'full' ) ),
			'drop_options' => array( '%secret%' ),
			'allow_emails' => array( 'canary.customer@gmail.test' ),
			'notes'        => array( 'open_hit' => 'Reviewed.' ),
		)
	)
);
$report = wplm_scan( $scan_db, $from );
$draft  = $report['draft'];
wplm_check( false !== strpos( json_encode( $report ), 'canary' ), 'the no-value check sees an allow-listed address' );
wplm_check( 'manifest full' === $report['tables']['wp_open_hit']['owner'] . ' ' . $report['tables']['wp_open_hit']['draft'] && 'Reviewed.' === $report['tables']['wp_open_hit']['reason'] && array() === $report['tables']['wp_open_hit']['emails'], 'scan keeps a manifest entry and its allow list' );
wplm_check( array( 'mode' => 'full' ) === $draft['tables']['open_hit'] && 'Reviewed.' === $draft['notes']['open_hit'] && 'acme' === $draft['project'] && 'pressable' === $draft['host'] && ! isset( $draft['notes']['host'] ) && array( '%secret%', 'wc\\_notify\\_email' ) === $draft['drop_options'], 'scan draft starts from the manifest' );
$conflict_db                      = $scan_db;
$conflict_db['wp_open_ips']       = wplm_table(
	array(
		'id'      => 'bigint',
		'user_id' => 'bigint',
		'payload' => 'text',
	),
	array( array( 1, 1, '{"from":"81.2.69.142"}' ) )
);
$conflict_db['wp_open_ips_where'] = $conflict_db['wp_open_ips'];
$conflict                         = wplm_scan(
	$conflict_db,
	WP_LMaker_Vanish_Manifest::parse(
		json_encode(
			array(
				'version' => 1,
				'project' => 'acme',
				'host'    => 'saucal',
				'tables'  => array(
					'open_hit'       => array( 'mode' => 'full' ),
					'open_ips_where' => array(
						'mode'  => 'where',
						'where' => 'id > 0',
					),
					'open_users'     => array( 'mode' => 'full' ),
				),
				'notes'   => array( 'open_hit' => 'Reviewed.' ),
			)
		)
	)
);
$hit_row                          = $conflict['tables']['wp_open_hit'];
wplm_check( true === $hit_row['conflict'] && 'none' === $hit_row['draft'] && 'manifest full, but customer emails or IPs in note' === $hit_row['reason'], 'scan flags a manifest full table with customer emails: ' . json_encode( $hit_row ) );
wplm_check( array( 'mode' => 'none' ) === $conflict['draft']['tables']['open_hit'] && 'manifest full, but customer emails or IPs in note' === $conflict['draft']['notes']['open_hit'], 'scan drafts none for a conflicting full table: ' . json_encode( $conflict['draft']['tables']['open_hit'] ) );
$where_row = $conflict['tables']['wp_open_ips_where'];
wplm_check(
	true === $where_row['conflict'] && 'where' === $where_row['draft'] && 'manifest where, but customer emails or IPs in payload' === $where_row['reason'] && array(
		'mode'  => 'where',
		'where' => 'id > 0',
	) === $conflict['draft']['tables']['open_ips_where'],
	'scan flags a manifest where table with IPs and keeps its entry: ' . json_encode( $where_row )
);
wplm_check( ! isset( $conflict['tables']['wp_open_users']['conflict'] ) && array( 'mode' => 'full' ) === $conflict['draft']['tables']['open_users'], 'scan keeps a clean manifest full table' );
$mail_db                = $scan_db;
$mail_db['wp_posts']    = wplm_table(
	array(
		'ID'           => 'bigint',
		'post_type'    => 'varchar',
		'post_author'  => 'bigint',
		'post_content' => 'longtext',
	),
	array(
		array( 1, 'post', 1, 'Mail zq7local@gmail.test or zq7other@Yahoo.test' ),
		array( 2, 'club', 2, 'zq7club@gmail.test' ),
		array( 3, 'club', 99, 'zq7dropped@hotmail.test' ),
		array( 4, 'page', 1, 'no address' ),
	)
);
$mail_db['wp_comments'] = wplm_table(
	array(
		'comment_ID'           => 'bigint',
		'comment_author_email' => 'varchar',
	),
	array( array( 1, 'zq7comment@aol.test' ) )
);
$report                 = wplm_scan( $mail_db, new WP_LMaker_Vanish_Manifest(), null, $exported + array( 'wp_posts' => WP_LMaker_Vanish_Planner::keys( 'ID', array( 1, 2, 4 ) ) ) );
$domains                = array(
	'gmail.test' => 2,
	'yahoo.test' => 1,
);
wplm_check( array( 'post_content' => 2 ) === $report['tables']['wp_posts']['emails'] && array( 'post_content' => $domains ) === $report['tables']['wp_posts']['email_domains'], 'scan gives the email domains of exported posts: ' . json_encode( $report['tables']['wp_posts'] ) );
wplm_check( 1 === $report['post_types']['post']['emails'] && 1 === $report['post_types']['club']['emails'] && 0 === $report['post_types']['page']['emails'], 'scan counts exported posts with emails per post type: ' . json_encode( $report['post_types'] ) );
wplm_check( array() === $report['tables']['wp_comments']['emails'] && array() === $report['tables']['wp_comments']['email_domains'], 'scan counts no email in a structure-only rule table' );
wplm_check( false === strpos( json_encode( $report ), 'zq7' ) && false === strpos( json_encode( $report ), 'hotmail' ), 'scan output holds no local part and no dropped row' );
$found = wplm_hits( $mail_db, $value_manifest );
wplm_check( in_array( 'wp_posts.post_content: 3 emails (gmail.test 2, hotmail.test 1, yahoo.test 1) by post type: club 2, post 1', $found, true ) && in_array( 'wp_comments.comment_author_email: 1 emails (aol.test 1)', $found, true ), 'verify lists the domains and post types: ' . implode( '; ', $found ) );
wplm_check( false === strpos( implode( "\n", $found ), 'zq7' ), 'verify output holds no local part' );

$ip_scan                          = $scan_db;
$ip_scan['wp_options']['rows'][]  = array(
	'option_id'    => 4,
	'option_name'  => 'limit_login_retries',
	'option_value' => 'a:1:{s:11:"81.2.69.142";i:3;}',
);
$ip_scan['wp_options']['rows'][]  = array(
	'option_id'    => 5,
	'option_name'  => 'foo_version',
	'option_value' => '2.4.1.2',
);
$ip_scan['wp_postmeta']['rows'][] = array(
	'meta_id'    => 5,
	'post_id'    => 1,
	'meta_key'   => '_forminator_user_ip',
	'meta_value' => '81.2.69.142',
);
$ip_scan['wp_open_ips']           = wplm_table(
	array(
		'id'      => 'bigint',
		'payload' => 'text',
	),
	array( array( 1, '{"from":"81.2.69.142"}' ) )
);
$ip_scan['wp_sitemeta']           = wplm_table(
	array(
		'meta_id'    => 'bigint',
		'site_id'    => 'bigint',
		'meta_key'   => 'varchar',
		'meta_value' => 'longtext',
	),
	array( array( 1, 1, 'vip_jetpack_ips', 'a:1:{s:3:"ips";a:1:{i:0;s:13:"192.0.64.0/18";}}' ) )
);
$report                           = wplm_scan( $ip_scan, new WP_LMaker_Vanish_Manifest(), null, $exported );
wplm_check( array( 'vip\\_jetpack\\_ips' ) === $report['draft']['drop_meta_keys']['sitemeta'], 'scan proposes the sitemeta key with a public IP: ' . json_encode( $report['draft']['drop_meta_keys'] ) );
wplm_check( in_array( 'limit\\_login\\_retries', $report['draft']['drop_options'], true ) && ! in_array( 'foo\\_version', $report['draft']['drop_options'], true ) && in_array( '\\_forminator\\_user\\_ip', $report['draft']['drop_meta_keys']['postmeta'], true ), 'scan proposes the option and meta key with a public IP: ' . json_encode( array( $report['draft']['drop_options'], $report['draft']['drop_meta_keys'] ) ) );
wplm_check( array( 'mode' => 'none' ) === $report['draft']['tables']['open_ips'] && 'customer emails or IPs in payload' === $report['draft']['notes']['open_ips'], 'scan drafts none for an open table with a public IP: ' . json_encode( $report['tables']['wp_open_ips'] ) );
wplm_check( false === strpos( json_encode( $report ), '81.2' ), 'scan output holds no IP' );
$contexts = array(
	'wp_options'  => array( 'limit_login_retries' => array( '[array key]' => 1 ) ),
	'wp_postmeta' => array( '_forminator_user_ip' => array( '[whole value]' => 1 ) ),
	'wp_open_ips' => array( 'payload' => array( 'from' => 1 ) ),
	'wp_sitemeta' => array( 'vip_jetpack_ips' => array( '[list item]' => 1 ) ),
);
foreach ( $contexts as $table => $expected ) {
	wplm_check( $expected === $report['tables'][ $table ]['ip_context'], "scan reports ip_context of {$table}: " . json_encode( $report['tables'][ $table ]['ip_context'] ) );
}
$label_scan                          = $scan_db;
$label_scan['wp_options']['rows'][]  = array(
	'option_id'    => 4,
	'option_name'  => 'external_ip_address_81.2.69.142',
	'option_value' => '81.2.69.142',
);
$label_scan['wp_postmeta']['rows'][] = array(
	'meta_id'    => 5,
	'post_id'    => 1,
	'meta_key'   => '_ip_81_2_69_142',
	'meta_value' => '81.2.69.142',
);
$report                              = wplm_scan( $label_scan, new WP_LMaker_Vanish_Manifest(), null, $exported );
$masked                              = json_encode( array( $report['tables'], $report['options'], $report['meta_keys'] ) );
wplm_check( array( '[list item]' => array( '[whole value]' => 1 ) ) === $report['tables']['wp_options']['ip_context'] && array( '[list item]' => array( '[whole value]' => 1 ) ) === $report['tables']['wp_postmeta']['ip_context'], 'scan ip_context masks IP-digit labels: ' . $masked );
wplm_check( 1 === $report['options']['[list item]'] && 1 === $report['meta_keys']['postmeta']['[list item]'] && ! preg_match( '/81[._]2/', $masked ), 'scan options and meta_keys mask IP-digit labels: ' . $masked );
wplm_check( in_array( 'external\\_ip\\_address\\_81.2.69.142', $report['draft']['drop_options'], true ) && in_array( '\\_ip\\_81\\_2\\_69\\_142', $report['draft']['drop_meta_keys']['postmeta'], true ), 'scan drafts drops of the exact names: ' . json_encode( $report['draft']['drop_options'] ) );
$shapes = array(
	'[whole value]'           => ' 81.2.69.142 ',
	'[list item]'             => '81.2.69.142, 10.0.0.1',
	'required'                => 'a:2:{s:8:"required";s:7:"8.8.4.4";s:4:"name";s:1:"x";}',
	'[array key]|ip'          => '{"81.2.69.142":{"ip":"8.8.4.4","version":"1.2.3.4"}}',
	'last_ip'                 => 's:24:"{"last_ip":"81.2.69.142"}";',
	'user_ip'                 => 's:30:"{\\"user_ip\\":\\"81.2.69.142\\"}";',
	'[list item]|stable_tag'  => '[{"a@b.co":"8.8.4.4"},{"stable_tag":"1.2.3.4"}]',
	'akismet/akismet.php'     => '{"akismet/akismet.php":"8.8.4.4"}',
	'1699999999'              => 'a:1:{i:1699999999;s:7:"8.8.4.4";}',
	'[array key]|[list item]' => '{"8.8.8.8":"1.1.1.1"}',
);
foreach ( array( '{"81_2_69_142":"8.8.4.4"}', '{"81.2.69":"8.8.4.4"}', '{"x-81-2-69":"8.8.4.4"}', 'a:2:{s:5:"12345";s:7:"8.8.4.4";', 'a:1:{i:4242;s:7:"8.8.4.4";}' ) as $value ) {
	$got = implode( '|', WP_LMaker_Vanish_Values::ip_contexts( $value ) );
	wplm_check( '[list item]' === $got, "ip_contexts hides digit keys of {$value}: {$got}" );
}
wplm_check( array( '1699999999' ) === WP_LMaker_Vanish_Values::ip_contexts( 'a:2:{s:10:"1699999999";s:7:"8.8.4.4";' ), 'ip_contexts shows a timestamp key' );
foreach ( $shapes as $expected => $value ) {
	$got = implode( '|', WP_LMaker_Vanish_Values::ip_contexts( $value ) );
	wplm_check( (string) $expected === $got, "ip_contexts {$expected}: {$got}" );
}
$schema = new WP_LMaker_Vanish_Schema( wplm_db( $scan_db, array( 1 ) ), 'wp_' );
$values = new WP_LMaker_Vanish_Values( $schema, new WP_LMaker_Vanish_Manifest() );
$found  = $values->scan( 'wp_usermeta', 2 );
wplm_check( array( 'meta_value' => 2 ) === $found['emails'], 'scan caps the values with an @ per column, not the rows: ' . json_encode( $found ) );

$yoast_db                       = $scan_db;
$yoast_db['wp_terms']           = wplm_table( array( 'term_id' => 'bigint' ), array( array( 5 ), array( 7 ) ) );
$yoast_db['wp_yoast_indexable'] = wplm_table(
	array(
		'id'          => 'bigint',
		'object_type' => 'varchar',
		'object_id'   => 'bigint',
	),
	array( array( 2, 'term', 5 ), array( 7, 'term', 7 ), array( 8, 'user', 1 ) )
);
$yoast_db['wp_ewwwio_images']   = wplm_table(
	array(
		'id'            => 'bigint',
		'attachment_id' => 'bigint',
	),
	array()
);
$schema                         = new WP_LMaker_Vanish_Schema( wplm_db( $yoast_db, array( 1 ) ), 'wp_', WP_LMaker_Vanish_Compats::global_keys() );
$planner                        = new WP_LMaker_Vanish_Planner( $schema, new WP_LMaker_Vanish_Rules(), new WP_LMaker_Vanish_Compats( $schema ), new WP_LMaker_Vanish_Manifest() );
$planner->posts                 = array( 1 => array() );
$planner->users                 = array( 1 );
$planner->entries['wp_terms']   = WP_LMaker_Vanish_Planner::keys( 'term_id', array( 5 ) );
$planner->compats->plan_blog( $planner, 1 );
$yoast = $planner->entries['wp_yoast_indexable']['values'];
sort( $yoast );
wplm_check( array( 2, 8 ) === $yoast, 'Yoast term indexables follow the exported term IDs: ' . implode( ',', $yoast ) );
wplm_check( 'attachment_id' === $planner->entries['wp_ewwwio_images']['column'], 'EWWW images follow the exported attachment IDs' );

$coupon_conn = new class( null ) extends WP_LMaker_Vanish_Connection {

	/**
	 * Serve the coupon queries and fail a query that compares two tables.
	 *
	 * @param string $sql SQL.
	 *
	 * @throws RuntimeException When a query reads two tables.
	 *
	 * @return array
	 */
	public function rows( $sql ) {
		if ( 0 === strpos( $sql, 'SHOW FULL TABLES' ) ) {
			return array( array( 't' => 'wp_posts' ), array( 't' => 'wp_woocommerce_order_items' ) );
		}
		if ( false !== strpos( $sql, 'wp_posts' ) && false !== strpos( $sql, 'wp_woocommerce_order_items' ) ) {
			throw new RuntimeException( '[1267] Illegal mix of collations [SELECT]' );
		}
		if ( preg_match( "/^SELECT DISTINCT order_item_name FROM `wp_woocommerce_order_items` WHERE order_item_type = 'coupon' AND order_id IN \(5\)$/", $sql ) ) {
			return array( array( 'order_item_name' => "o'save" ) );
		}
		if ( false !== strpos( $sql, "post_type = 'shop_coupon' AND post_title IN ('o\\'save')" ) ) {
			return array( array( 'ID' => 77 ) );
		}
		return array();
	}

	/**
	 * Quote a string literal.
	 *
	 * @param string $value Value.
	 *
	 * @return string
	 */
	public function quote( $value ) {
		return "'" . addslashes( (string) $value ) . "'";
	}
};
$schema      = new WP_LMaker_Vanish_Schema( $coupon_conn, 'wp_' );
$planner     = new WP_LMaker_Vanish_Planner( $schema, new WP_LMaker_Vanish_Rules(), new WP_LMaker_Vanish_Compats( $schema ), new WP_LMaker_Vanish_Manifest() );
$error       = wplm_error(
	function () use ( $planner, &$coupon_ids ) {
		$coupon_ids = $planner->compats->after_posts( $planner, 1, array( 5 ) );
	}
);
wplm_check( '' === $error && array( 5, 77 ) === $coupon_ids, 'coupons of exported orders match by code without comparing columns of two tables: ' . $error );

$tree_db                          = array(
	'wp_posts'    => wplm_table(
		array(
			'ID'           => 'bigint',
			'post_type'    => 'varchar',
			'post_status'  => 'varchar',
			'post_author'  => 'bigint',
			'post_parent'  => 'bigint',
			'post_date'    => 'datetime',
			'post_content' => 'longtext',
		),
		array(
			array( 1, 'page', 'publish', 1, 0, '2026-01-01', '<img class="wp-image-30">' ),
			array( 2, 'page', 'publish', 1, 1, '2026-01-01', '' ),
			array( 3, 'page', 'publish', 1, 4, '2026-01-01', '' ),
			array( 4, 'page', 'trash', 1, 0, '2026-01-01', '' ),
			array( 10, 'mphb_booking', 'publish', 1, 0, '2026-01-01', '' ),
			array( 11, 'mphb_reserved_room', 'publish', 1, 10, '2026-01-01', '' ),
			array( 12, 'mphb_reserved_room', 'publish', 1, 999, '2026-01-01', '' ),
			array( 13, 'mphb_reserved_room', 'publish', 0, 11, '2026-01-01', '' ),
			array( 20, 'page', 'publish', 2, 0, '2026-01-01', '' ),
			array( 21, 'page', 'publish', 1, 20, '2026-01-01', '' ),
			array( 30, 'attachment', 'inherit', 1, 10, '2026-01-01', '' ),
			array( 31, 'attachment', 'inherit', 1, 1, '2026-01-01', '' ),
		)
	),
	'wp_postmeta' => wplm_table(
		array(
			'meta_id'    => 'bigint',
			'post_id'    => 'bigint',
			'meta_key'   => 'varchar',
			'meta_value' => 'longtext',
		),
		array( array( 1, 11, '_mphb_guest_name', 'x' ) )
	),
	'wp_users'    => $site_db['wp_users'],
	'wp_usermeta' => $site_db['wp_usermeta'],
	'wp_options'  => $site_db['wp_options'],
);
$tree_db['wp_users']['rows'][]    = array(
	'ID'         => 2,
	'user_login' => 'member',
	'user_email' => 'member@acme.test',
);
$tree_db['wp_usermeta']['rows'][] = array(
	'umeta_id'   => 2,
	'user_id'    => 2,
	'meta_key'   => 'wp_capabilities',
	'meta_value' => serialize( array( 'customer' => true ) ),
);
$schema                           = new WP_LMaker_Vanish_Schema( wplm_sqlite( $tree_db, array( 1 ) ), 'wp_' );
$rules                            = new WP_LMaker_Vanish_Rules();
$planner                          = new WP_LMaker_Vanish_Planner( $schema, $rules, new WP_LMaker_Vanish_Compats( $schema ), new WP_LMaker_Vanish_Manifest() );
$planner->plan();
$kept = $planner->posts[1];
sort( $kept );
foreach ( array(
	'child of a blocked type'         => 11,
	'orphan child'                    => 12,
	'grandchild of a blocked type'    => 13,
	'child of a non-staff parent'     => 21,
	'blocked parent of an attachment' => 10,
) as $case => $id ) {
	wplm_check( ! in_array( $id, $kept, true ), "posts drop the {$case}: " . implode( ',', $kept ) );
}
wplm_check( array( 1, 2, 3, 4, 30, 31 ) === $kept, 'posts keep children of kept pages, their exportable parents and the attachments: ' . implode( ',', $kept ) );
wplm_check( ! in_array( 20, $kept, true ), 'a customer-role author\'s page is dropped' );
wplm_check( ! in_array( 11, $planner->entries['wp_postmeta']['values'], true ), 'postmeta of a dropped child is left out' );
wplm_check( array() === ( new WP_LMaker_Vanish_Guard( $schema ) )->check_plan( $planner, $rules, $planner->compats ), 'the guard passes a plan with blocked and orphan parents' );

$tree_db['wp_posts']['rows'][] = array_combine( array_keys( $tree_db['wp_posts']['cols'] ), array( 40, 'nav_menu_item', 'publish', 77, 0, '2026-01-01', '' ) );
$schema                        = new WP_LMaker_Vanish_Schema( wplm_sqlite( $tree_db, array( 1 ) ), 'wp_' );
$planner                       = new WP_LMaker_Vanish_Planner( $schema, $rules, new WP_LMaker_Vanish_Compats( $schema ), new WP_LMaker_Vanish_Manifest() );
$planner->plan();
wplm_check( in_array( 40, $planner->posts[1], true ), 'posts by a deleted author are kept: ' . implode( ',', $planner->posts[1] ) );
$report = wplm_scan( $tree_db, new WP_LMaker_Vanish_Manifest(), wplm_sqlite( $tree_db, array( 1 ) ) );
wplm_check( 1 === $report['post_types']['nav_menu_item']['deleted_authors'] && 0 === $report['post_types']['page']['deleted_authors'], 'scan counts posts by a deleted author per post type: ' . json_encode( $report['post_types'] ) );

$roles_db = array(
	'wp_posts'     => wplm_table( $tree_db['wp_posts']['cols'], array( array( 53, 'post', 'publish', 14, 0, '2026-01-01', '' ), array( 54, 'post', 'publish', 15, 0, '2026-01-01', '' ), array( 55, 'post', 'publish', 16, 0, '2026-01-01', '' ) ) ),
	'wp_2_posts'   => wplm_table( $tree_db['wp_posts']['cols'], array( array( 50, 'page', 'publish', 11, 0, '2026-01-01', '' ), array( 51, 'post', 'publish', 13, 0, '2026-01-01', '' ), array( 52, 'post', 'publish', 12, 0, '2026-01-01', '' ), array( 56, 'page', 'publish', 18, 0, '2026-01-01', '' ) ) ),
	'wp_users'     => wplm_table(
		array(
			'ID'         => 'bigint',
			'user_login' => 'varchar',
			'user_email' => 'varchar',
		),
		array( array( 1, 'admin', 'admin@staffco.test' ), array( 11, 'netadmin', 'net@staffco.test' ), array( 12, 'boss', 'boss@staffco.test' ), array( 13, 'member', 'member@acme.test' ), array( 14, 'direct', 'direct@staffco.test' ), array( 15, 'former', 'former@acme.test' ), array( 16, 'elsewhere', 'elsewhere@acme.test' ), array( 17, 'lister', 'lister@acme.test' ), array( 18, 'nobody', 'nobody@acme.test' ) )
	),
	'wp_usermeta'  => wplm_table(
		$site_db['wp_usermeta']['cols'],
		array(
			array( 1, 1, 'wp_capabilities', serialize( array( 'administrator' => true ) ) ),
			array( 2, 12, 'wp_2_capabilities', serialize( array( 'store_boss' => true ) ) ),
			array( 3, 13, 'wp_2_capabilities', serialize( array( 'member' => true ) ) ),
			array(
				4,
				14,
				'wp_capabilities',
				serialize(
					array(
						'subscriber'     => true,
						'manage_options' => true,
					)
				),
			),
			array( 5, 15, 'wp_capabilities', serialize( array( 'administrator' => false ) ) ),
			array( 6, 16, 'wp_capabilities', serialize( array( 'store_boss' => true ) ) ),
			array( 7, 17, 'wp_2_capabilities', serialize( array( 'lister' => true ) ) ),
		)
	),
	'wp_options'   => wplm_table(
		$site_db['wp_options']['cols'],
		array(
			array(
				1,
				'wp_user_roles',
				serialize(
					array(
						'subscriber' => array(
							'name'         => 'Subscriber',
							'capabilities' => array(
								'read'    => true,
								'level_0' => true,
							),
						),
					)
				),
			),
		)
	),
	'wp_2_options' => wplm_table(
		$site_db['wp_options']['cols'],
		array(
			array(
				1,
				'wp_2_user_roles',
				serialize(
					array(
						'store_boss' => array(
							'name'         => 'Store Boss',
							'capabilities' => array(
								'read'               => true,
								'manage_woocommerce' => true,
							),
						),
						'member'     => array(
							'name'         => 'Member',
							'capabilities' => array(
								'read'    => true,
								'level_0' => true,
							),
						),
						'lister'     => array(
							'name'         => 'Lister',
							'capabilities' => array(
								'list_users'              => true,
								'edit_products'           => true,
								'edit_shop_orders'        => true,
								'edit_others_shop_orders' => true,
							),
						),
					)
				),
			),
		)
	),
	'wp_sitemeta'  => wplm_table(
		array(
			'meta_id'    => 'bigint',
			'site_id'    => 'bigint',
			'meta_key'   => 'varchar',
			'meta_value' => 'longtext',
		),
		array( array( 1, 1, 'site_admins', serialize( array( 'netadmin' ) ) ) )
	),
);
$schema   = new WP_LMaker_Vanish_Schema( wplm_sqlite( $roles_db, array() ), 'wp_' );
$staff    = $schema->staff_ids();
sort( $staff );
wplm_check( array( 1, 11, 12, 14 ) === $staff, 'staff are the fixed roles, roles and direct grants of a staff capability, and super admins: ' . implode( ',', $staff ) );
$planner = new WP_LMaker_Vanish_Planner( $schema, $rules, new WP_LMaker_Vanish_Compats( $schema ), new WP_LMaker_Vanish_Manifest() );
$planner->plan();
wplm_check( in_array( 11, $planner->users, true ) && in_array( 50, $planner->posts[2], true ), 'a super admin without a capabilities row and their page are kept' );
wplm_check( in_array( 12, $planner->users, true ) && in_array( 52, $planner->posts[2], true ), 'a custom role with manage_woocommerce is staff' );
wplm_check( ! in_array( 13, $planner->users, true ) && ! in_array( 51, $planner->posts[2], true ), 'a custom role with only read is not staff and its posts are dropped' );
wplm_check( in_array( 14, $planner->users, true ) && in_array( 53, $planner->posts[1], true ), 'a direct manage_options capability is staff' );
wplm_check( ! in_array( 15, $planner->users, true ) && in_array( 54, $planner->posts[1], true ), 'a fixed role set to false leaves a role-less user whose post is kept' );
wplm_check( ! in_array( 16, $planner->users, true ) && ! in_array( 55, $planner->posts[1], true ), 'a role only another blog defines as staff is not staff and its post is dropped' );
wplm_check( ! in_array( 18, $planner->users, true ) && in_array( 56, $planner->posts[2], true ), 'a role-less author\'s page is kept and the user is not' );
wplm_check( array() === ( new WP_LMaker_Vanish_Guard( $schema ) )->check_plan( $planner, $rules, $planner->compats ), 'the guard passes posts by role-less users' );
$report = wplm_scan( $roles_db, new WP_LMaker_Vanish_Manifest(), wplm_sqlite( $roles_db, array() ) );
wplm_check( 1 === $report['post_types']['page']['roleless_authors'] && 0 === $report['post_types']['page']['non_staff_authors'] && 1 === $report['post_types']['post']['roleless_authors'] && 2 === $report['post_types']['post']['non_staff_authors'], 'scan counts posts by role-less users per post type: ' . json_encode( $report['post_types'] ) );
wplm_check( ! in_array( 17, $staff, true ), 'a custom role with list_users, edit_products and shop order caps only is not staff' );
$staff_db                        = $roles_db;
$staff_db['wp_usermeta']['rows'] = array_slice( $staff_db['wp_usermeta']['rows'], 0, 2 );
$report                          = wplm_scan( $staff_db, new WP_LMaker_Vanish_Manifest(), wplm_sqlite( $staff_db, array() ) );
wplm_check(
	array(
		'administrator' => 1,
		'store_boss'    => 1,
		'[super admin]' => 1,
	) == $report['staff'],
	'scan counts staff users by role and reason: ' . json_encode( $report['staff'] )
);

$drop_db                                   = $tree_db;
$drop_db['wp_postmeta']['rows']            = array_map(
	function ( $row ) {
		return array_combine( array( 'meta_id', 'post_id', 'meta_key', 'meta_value' ), $row );
	},
	array( array( 1, 1, '_elementor_data', '{"to":"info@acme.test"}' ), array( 2, 2, '_elementor_data', '[]' ), array( 3, 1, 'billing_email', 'buyer.canary@gmail.test' ), array( 4, 11, '_elementor_data', 'gone.canary@gmail.test' ) )
);
$drop_db['wp_options']['rows'][]           = array(
	'option_id'    => 9,
	'option_name'  => 'wc_notify_email',
	'option_value' => 'orders.canary@gmail.test',
);
$drop_manifest                             = new WP_LMaker_Vanish_Manifest();
$drop_manifest->drop_meta_keys['postmeta'] = array( '_elementor_data', 'billing%' );
$drop_manifest->drop_options               = array( 'wc_notify_email' );
$drop_manifest->allow_email_domains        = array( 'acme.test' );
$report                                    = wplm_scan( $drop_db, $drop_manifest, wplm_sqlite( $drop_db, array( 1 ) ) );
wplm_check(
	array(
		'postmeta' => array(
			'_elementor_data' => array(
				'rows' => 2,
				'hits' => 0,
			),
			'billing%'        => array(
				'rows' => 1,
				'hits' => 1,
			),
		),
		'usermeta' => array(),
		'termmeta' => array(),
		'sitemeta' => array(),
		'options'  => array(
			'wc_notify_email' => array(
				'rows' => 1,
				'hits' => 1,
			),
		),
	) === $report['drops'],
	'scan counts the rows and hits of each manifest drop: ' . json_encode( $report['drops'] )
);
$drop_manifest->drop_options = array( 'wc_notify_email', 'wc\\_notify\\_%' );
$report                      = wplm_scan( $drop_db, $drop_manifest, wplm_sqlite( $drop_db, array( 1 ) ) );
wplm_check(
	array(
		'wc_notify_email' => array(
			'rows' => 1,
			'hits' => 1,
		),
		'wc\\_notify\\_%' => array(
			'rows' => 1,
			'hits' => 1,
		),
	) === $report['drops']['options'],
	'scan counts a row two drops match under each: ' . json_encode( $report['drops']['options'] )
);
$error = wplm_error(
	function () use ( $drop_db, $drop_manifest ) {
		wplm_scan( $drop_db, $drop_manifest, wplm_sqlite( $drop_db, array( 1 ) ), array( 'wp_options' => WP_LMaker_Vanish_Planner::filter( "`option_name` NOT LIKE 'wc_notify_email'" ) ) );
	}
);
wplm_check( 'drops.options: wp_options has no filter for wc\\_notify\\_%' === $error, "scan fails on a drop the table filter lacks: {$error}" );
$schema  = new WP_LMaker_Vanish_Schema( wplm_sqlite( $drop_db, array( 1 ) ), 'wp_' );
$planner = new WP_LMaker_Vanish_Planner( $schema, new WP_LMaker_Vanish_Rules(), new WP_LMaker_Vanish_Compats( $schema ), new WP_LMaker_Vanish_Manifest() );
$planner->plan();
$drops = json_encode( WP_LMaker_Vanish_Scan::report( $planner, new WP_LMaker_Vanish_Values( $schema, new WP_LMaker_Vanish_Manifest() ), '1.0.0' )['drops'] );
wplm_check( '{"postmeta":{},"usermeta":{},"termmeta":{},"sitemeta":{},"options":{}}' === $drops, 'scan without a manifest lists no drops: ' . $drops );

$image_db                                   = $drop_db;
$image_db['wp_postmeta']['rows'][]          = array_combine( array( 'meta_id', 'post_id', 'meta_key', 'meta_value' ), array( 5, 1, '_wp_attached_file', 'image.canary@gmail.test.jpg' ) );
$image_db['wp_postmeta']['rows'][]          = array_combine( array( 'meta_id', 'post_id', 'meta_key', 'meta_value' ), array( 6, 1, '_wp_attachment_metadata', 'a:1:{s:6:"credit";s:22:"image.canary@gmail.test";}' ) );
$image_manifest                             = new WP_LMaker_Vanish_Manifest();
$image_manifest->drop_meta_keys['postmeta'] = array( '_wp%', 'billing%' );
$report                                     = wplm_scan( $image_db, $image_manifest, wplm_sqlite( $image_db, array( 1 ) ) );
wplm_check( '{"_wp%":{"rows":0,"hits":0},"billing%":{"rows":1,"hits":1}}' === json_encode( $report['drops']['postmeta'] ), 'a drop pattern never removes the image keys: ' . json_encode( $report['drops']['postmeta'] ) );
$report = wplm_scan( $image_db, new WP_LMaker_Vanish_Manifest(), wplm_sqlite( $image_db, array( 1 ) ) );
wplm_check( array( 'billing_email' => 1 ) === array_diff_key( $report['meta_keys']['postmeta'], array( '_elementor_data' => 1 ) ), 'an email in an image key is not reported, others are: ' . json_encode( $report['meta_keys']['postmeta'] ) );

$deep_db                        = $scan_db;
$deep_db['wp_postmeta']['rows'] = array_merge(
	$deep_db['wp_postmeta']['rows'],
	array_map(
		function ( $i ) {
			return array_combine( array( 'meta_id', 'post_id', 'meta_key', 'meta_value' ), array( $i, 3, '_price', 'x' ) );
		},
		range( 5, 20004 )
	),
	array( array_combine( array( 'meta_id', 'post_id', 'meta_key', 'meta_value' ), array( 20005, 3, 'customer-email', 'deep.canary@gmail.test' ) ) )
);
$deep_db['wp_open_deep']        = wplm_table(
	array(
		'id'   => 'bigint',
		'note' => 'text',
	),
	array_map(
		function ( $i ) {
			return array( $i, 20001 === $i ? 'deep.canary@gmail.test' : 'row ' . $i );
		},
		range( 1, 20001 )
	)
);

$report = wplm_scan( $deep_db, new WP_LMaker_Vanish_Manifest(), null, $exported );
wplm_check(
	array(
		'_billing_email' => 1,
		'customer-email' => 1,
	) === $report['meta_keys']['postmeta'] && in_array( 'customer-email', $report['draft']['drop_meta_keys']['postmeta'], true ),
	'scan finds a meta key past the first 20,000 rows: ' . json_encode( $report['meta_keys']['postmeta'] )
);
wplm_check( array( 'mode' => 'none' ) === $report['draft']['tables']['open_deep'] && array( 'note' => 1 ) === $report['tables']['wp_open_deep']['emails'], 'scan drafts none for an email past the first 20,000 rows: ' . json_encode( $report['tables']['wp_open_deep'] ) );

$wpdb                             = new WPLM_Test_Wpdb( $scan_db, array( 1 ) );
$wpdb_conn                        = WP_LMaker_Vanish_Wpdb_Connection::wpdb();
$from_wpdb                        = wplm_scan( $scan_db, new WP_LMaker_Vanish_Manifest(), $wpdb_conn );
$from_stub                        = wplm_scan( $scan_db, new WP_LMaker_Vanish_Manifest() );
$from_wpdb['draft']['scan']['at'] = $from_stub['draft']['scan']['at'];
wplm_check( $from_stub === $from_wpdb, 'the wpdb connection drives the planner and the scan like the stub' );
wplm_check( $wpdb->suppressed && 'SET SESSION TRANSACTION READ ONLY' === $wpdb->log[0], 'the wpdb connection suppresses errors and asks for READ ONLY first' );
wplm_check( array() === preg_grep( '/^(SELECT|SHOW) /', array_slice( $wpdb->log, 1 ), PREG_GREP_INVERT ), 'the wpdb connection only reads: ' . implode( ' | ', preg_grep( '/^(SELECT|SHOW) /', array_slice( $wpdb->log, 1 ), PREG_GREP_INVERT ) ) );
wplm_check( "'it\\'s 100%'" === $wpdb_conn->quote( "it's 100%" ), 'the wpdb connection quotes without placeholders: ' . $wpdb_conn->quote( "it's 100%" ) );
$wpdb->fail = '`missing`';
$error      = wplm_error(
	function () use ( $wpdb_conn ) {
		$wpdb_conn->col( 'SELECT `missing` FROM `wp_posts`' );
	}
);
wplm_check( "Unknown column 'x' [SELECT]" === $error, "the wpdb connection throws the error without the SQL: {$error}" );
define( 'DB_HOST', '127.0.0.1:1' );
define( 'DB_USER', 'none' );
define( 'DB_PASSWORD', 'none' );
define( 'DB_NAME', 'none' );
$error = wplm_error(
	function () {
		WP_LMaker_Vanish_Connection::open();
	}
);
wplm_check( 0 === strpos( $error, 'connect: ' ), "without VIP_GO_ENV the connection is mysqli: {$error}" );

$wplm_base = sys_get_temp_dir() . '/wplm-vip-' . getmypid() . '-' . mt_rand();
mkdir( $wplm_base . '/tmp', 0777, true );
$proc = proc_open(
	escapeshellarg( PHP_BINARY ) . ' -d disable_functions=proc_open,shell_exec,exec,system,passthru,popen ' . escapeshellarg( __FILE__ ) . ' vip ' . escapeshellarg( $wplm_base ),
	array(
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	),
	$pipes
);
$out  = stream_get_contents( $pipes[1] );
$err  = stream_get_contents( $pipes[2] );
$rc   = proc_close( $proc );
wplm_check( 0 === $rc && false === strpos( $err, 'FAIL' ), "VIP export with shell functions disabled exits 0: {$rc} {$err}" );
$lines = explode( "\n", rtrim( $out, "\n" ) );
wplm_check( 1 === count( $lines ) && preg_match( '#^https://acme-site\.test/wp-content/uploads/wplm/vanish-[0-9a-f]{32}\.zip$#', $lines[0] ), "VIP prints only the file URL: {$out}" );
$sql = (string) @file_get_contents( 'zip://' . $wplm_base . '/uploads/wplm/' . basename( $lines[0] ) . '#vanish.sql' );
wplm_check( 0 === strpos( $sql, "SET FOREIGN_KEY_CHECKS=0;\n" ) && "SET UNIQUE_CHECKS=1;\n" === substr( $sql, -21 ) && false !== strpos( $sql, "INSERT INTO `wp_listed_full` VALUES (1,'kept row 100%')" ) && false !== strpos( $sql, 'CREATE TABLE `wp_secret`' ), 'VIP dump file holds the plan: ' . strlen( $sql ) . ' bytes' );
wplm_check( '' !== $sql && false === strpos( $sql, 'canary' ), 'VIP dump leaves out the rows of a none table' );
wplm_check( array( '.', '..' ) === scandir( $wplm_base . '/tmp' ), 'VIP deletes the temp dump' );
wplm_check( 1 === substr_count( $err, 'Warning: READ ONLY session refused: refused' ), "VIP warns once when READ ONLY is refused: {$err}" );

$left = $wplm_base . '/uploads/wplm/' . basename( $lines[0] );
foreach ( array(
	'vip-cleanup' => 0,
	'vip-blocked' => 1,
) as $mode => $code ) {
	file_put_contents( $left, 'left over' );
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . " {$mode} " . escapeshellarg( $wplm_base ) . ' 2>&1', $said, $rc );
	clearstatcache();
	wplm_check( $code === $rc && ! file_exists( $left ), "{$mode} deletes the export file: {$rc} " . implode( ' ', $said ) );
}

/**
 * Stub of WP_CLI.
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
class WP_CLI {

	/**
	 * Print a line to STDOUT.
	 *
	 * @param string $message Message.
	 */
	public static function line( $message ) {
		echo $message . "\n";
	}

	/**
	 * Print an error to STDERR and exit.
	 *
	 * @param string $message Message.
	 */
	public static function error( $message ) {
		fwrite( STDERR, "Error: {$message}\n" );
		exit( 1 );
	}
}

/**
 * Get the stub uploads folder.
 *
 * @return array
 */
function wp_get_upload_dir() {
	return array(
		'basedir' => $GLOBALS['wplm_base'] . '/uploads',
		'baseurl' => 'https://acme-site.test/wp-content/uploads',
	);
}

/**
 * Hash a text with the site salt.
 *
 * @param string $data Text.
 *
 * @return string
 */
function wp_hash( $data ) {
	return hash_hmac( 'md5', $data, 'salt' );
}

/**
 * Run wp vanish cleanup, or an export with a bad manifest, as on VIP.
 *
 * @param string $mode vip-cleanup or vip-blocked.
 * @param string $base Folder for the uploads and temp files.
 */
function wplm_vip_leftover( $mode, $base ) {
	define( 'VIP_GO_ENV', 'production' );
	$GLOBALS['wplm_base'] = $base;
	require __DIR__ . '/../includes/class-wp-lmaker-cli-command-base.php';
	require __DIR__ . '/../includes/vanish/class-wp-lmaker-vanish-command.php';
	$command = new WP_LMaker_Vanish_Command();
	if ( 'vip-cleanup' === $mode ) {
		$command->cleanup();
	} else {
		$command->export( array(), array( 'manifest-json' => '!' ) );
	}
}

/**
 * Create a folder with its parents.
 *
 * @param string $dir Folder.
 *
 * @return bool
 */
function wp_mkdir_p( $dir ) {
	return is_dir( $dir ) || mkdir( $dir, 0777, true );
}

/**
 * Get the stub temp folder.
 *
 * @return string
 */
function get_temp_dir() {
	return $GLOBALS['wplm_base'] . '/tmp/';
}

/**
 * Delete a file.
 *
 * @param string $file File.
 */
function wp_delete_file( $file ) {
	unlink( $file );
}

/**
 * Escape HTML.
 *
 * @param string $text Text.
 *
 * @return string
 */
function esc_html( $text ) {
	return htmlspecialchars( $text );
}

/**
 * Run wp vanish export as on VIP, with WordPress loaded and HyperDB.
 *
 * @param string $base Folder for the uploads and temp files.
 *
 * @return int Exit code.
 */
function wplm_vip_export( $base ) {
	global $wpdb, $table_prefix, $fails, $wplm_base;
	define( 'VIP_GO_ENV', 'production' );
	define( 'WPINC', 'wp-includes' );
	define( 'DB_HOST', 'localhost' );
	define( 'DB_USER', 'wp' );
	define( 'DB_PASSWORD', 'wp' );
	$wplm_base    = $base;
	$table_prefix = 'wp_';
	error_reporting( E_CORE_ERROR | E_CORE_WARNING | E_COMPILE_ERROR | E_ERROR | E_WARNING | E_PARSE | E_USER_ERROR | E_USER_WARNING | E_RECOVERABLE_ERROR );
	$cols = array(
		'id'   => 'bigint',
		'note' => 'text',
	);
	$wpdb = new hyperdb(
		array(
			'wp_users'       => wplm_table(
				array(
					'ID'         => 'bigint',
					'user_email' => 'varchar',
				),
				array( array( 1, 'admin@staffco.test' ), array( 2, 'buyer.canary@gmail.test' ) )
			),
			'wp_usermeta'    => wplm_table(
				array(
					'umeta_id'   => 'bigint',
					'user_id'    => 'bigint',
					'meta_key'   => 'varchar',
					'meta_value' => 'longtext',
				),
				array( array( 1, 1, 'wp_capabilities', 'a:1:{s:13:"administrator";b:1;}' ) )
			),
			'wp_posts'       => wplm_table(
				array(
					'ID'          => 'bigint',
					'post_type'   => 'varchar',
					'post_author' => 'bigint',
				),
				array()
			),
			'wp_options'     => wplm_table(
				array(
					'option_id'    => 'bigint',
					'option_name'  => 'varchar',
					'option_value' => 'longtext',
				),
				array( array( 1, 'siteurl', 'https://acme-site.test' ) )
			),
			'wp_listed_full' => wplm_table( $cols, array( array( 1, 'kept row 100%' ) ) ),
			'wp_secret'      => wplm_table( $cols, array( array( 1, 'secret.canary@gmail.test' ) ) ),
		),
		array( 1 )
	);
	wplm_check( WP_LMaker_Vanish_Connection::open() instanceof WP_LMaker_Vanish_Wpdb_Connection, 'VIP picks the wpdb connection' );
	wplm_check(
		false !== strpos(
			wplm_error(
				function () {
					WP_LMaker_Vanish_Connection::open( 'copy' );
				}
			),
			'--dbname is not supported on VIP'
		),
		'VIP refuses --dbname'
	);
	wplm_check( array( array( 'WP_LMaker_Vanish_Wpdb_Connection', 'use_master' ) ) === $wpdb->callbacks && array( 'use_master' => true ) === call_user_func( $wpdb->callbacks[0] ), 'HyperDB reads from the primary' );
	require_once __DIR__ . '/../includes/class-pdo-wp.php';
	$stub = $wpdb;
	$wpdb = new WPLM_Test_Paged_Wpdb( array( 'id' ) );
	$seen = array();
	foreach ( ( new PDO_WP() )->query( 'SELECT `id`,`note` FROM `wp_big` WHERE id > 0' ) as $row ) {
		$seen[] = $row['id'];
	}
	wplm_check( range( 1, 2500 ) === $seen, 'the PDO shim pages a select in primary key order: ' . count( $seen ) . ' rows, ' . count( array_unique( $seen ) ) . ' distinct' );
	wplm_check( ' WHERE id > 0 ORDER BY `id` LIMIT 0,1000' === substr( $wpdb->data[0], -40 ), 'the PDO shim adds ORDER BY before LIMIT: ' . $wpdb->data[0] );
	$wpdb = new WPLM_Test_Paged_Wpdb( array() );
	foreach ( ( new PDO_WP() )->query( 'SELECT `id`,`note` FROM `wp_big`' ) as $row ) {
		break;
	}
	wplm_check( 'SELECT `id`,`note` FROM `wp_big` ORDER BY `id`,`note` LIMIT 0,1000' === $wpdb->data[0], 'the PDO shim orders a keyless table by every column: ' . $wpdb->data[0] );
	$wpdb = $stub;
	$wpdb->fail = 'SET SESSION TRANSACTION READ ONLY';
	require __DIR__ . '/../includes/class-wp-lmaker-cli-command-base.php';
	require __DIR__ . '/../includes/vanish/class-wp-lmaker-vanish-command.php';
	$manifest = array(
		'version' => 1,
		'project' => 'acme',
		'host'    => 'vip',
		'tables'  => array(
			'listed_full' => array( 'mode' => 'full' ),
			'secret'      => array( 'mode' => 'none' ),
		),
	);
	( new WP_LMaker_Vanish_Command() )->export( array(), array( 'manifest-json' => base64_encode( json_encode( $manifest ) ) ) );
	return $fails ? 1 : 0;
}

/**
 * Stub of WP_CLI_Command.
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
class WP_CLI_Command {
}

echo ( $fails ? 'FAIL' : 'PASS' ) . " rules {$runs} checks, {$fails} failed\n";
exit( $fails ? 1 : 0 );
// phpcs:enable
