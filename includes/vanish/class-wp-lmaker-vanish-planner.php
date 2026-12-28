<?php
/**
 * Read-only selection plan of the vanish export.
 */
class WP_LMaker_Vanish_Planner {

	const LIVE = "post_status NOT IN ('auto-draft','trash')";

	/**
	 * Schema.
	 *
	 * @var WP_LMaker_Vanish_Schema
	 */
	public $schema;

	/**
	 * Connection.
	 *
	 * @var WP_LMaker_Vanish_Connection
	 */
	public $conn;

	/**
	 * Rules.
	 *
	 * @var WP_LMaker_Vanish_Rules
	 */
	public $rules;

	/**
	 * Compats.
	 *
	 * @var WP_LMaker_Vanish_Compats
	 */
	public $compats;

	/**
	 * Manifest.
	 *
	 * @var WP_LMaker_Vanish_Manifest
	 */
	public $manifest;

	/**
	 * Entries by real table name.
	 *
	 * @var array
	 */
	public $entries = array();

	/**
	 * Selected post IDs by blog ID.
	 *
	 * @var array
	 */
	public $posts = array();

	/**
	 * Selected user IDs.
	 *
	 * @var array
	 */
	public $users = array();

	/**
	 * IDs of users with a staff role.
	 *
	 * @var array
	 */
	public $staff = array();

	/**
	 * IDs of users without any role.
	 *
	 * @var array
	 */
	public $roleless = array();

	/**
	 * Blocked post types.
	 *
	 * @var array
	 */
	public $blocked = array();

	/**
	 * Real names of tables excluded by rule.
	 *
	 * @var array
	 */
	public $excluded = array();

	/**
	 * Real names of tables neither a rule nor the manifest names.
	 *
	 * @var array
	 */
	public $unlisted = array();

	/**
	 * Set the collaborators.
	 *
	 * @param WP_LMaker_Vanish_Schema   $schema   Schema.
	 * @param WP_LMaker_Vanish_Rules    $rules    Rules.
	 * @param WP_LMaker_Vanish_Compats  $compats  Compats.
	 * @param WP_LMaker_Vanish_Manifest $manifest Manifest.
	 */
	public function __construct( $schema, $rules, $compats, $manifest ) {
		$this->schema   = $schema;
		$this->conn     = $schema->conn;
		$this->rules    = $rules;
		$this->compats  = $compats;
		$this->manifest = $manifest;
	}

	/**
	 * Get the table keys a general rule owns.
	 *
	 * @return array
	 */
	public function owned_keys() {
		return array_values( array_unique( array_merge( WP_LMaker_Vanish_Rules::owned_keys( $this->schema->infos() ), $this->compats->excluded_keys(), WP_LMaker_Vanish_Compats::planned_keys() ) ) );
	}

	/**
	 * Build the plan.
	 *
	 * @return array
	 */
	public function plan() {
		$infos = $this->schema->infos();
		$owned = $this->owned_keys();
		$this->manifest->check( $this->schema, $owned );
		$keys = array_merge( WP_LMaker_Vanish_Rules::excluded_keys( $infos ), $this->compats->excluded_keys() );
		foreach ( $infos as $info ) {
			if ( in_array( $info['key'], $keys, true ) ) {
				$this->entries[ $info['table'] ] = self::none();
				$this->excluded[]                = $info['table'];
			}
		}
		$blogs = $this->schema->blog_ids();
		rsort( $blogs );
		$this->blocked  = $this->rules->blocked_post_types( $this->schema->post_types() );
		$this->staff    = $this->schema->staff_ids();
		$this->roleless = $this->schema->roleless_ids();
		$this->plan_users();
		foreach ( $blogs as $blog ) {
			$this->plan_posts( $blog );
			$this->plan_terms( $blog );
			$this->set( $this->schema->name( 'options', $blog ), self::filter( $this->not_like( 'option_name', $this->manifest->drop_options, "option_name NOT LIKE '\\_transient%' AND option_name NOT LIKE '\\_site\\_transient%' AND option_name NOT LIKE '_wc_session%'" ) ) );
			$this->compats->plan_blog( $this, $blog );
		}
		$this->set( $this->schema->name( 'users' ), self::keys( 'ID', $this->users ) );
		$this->set( $this->schema->name( 'usermeta' ), self::keys( 'user_id', $this->users, $this->not_like( 'meta_key', $this->manifest->drop_meta_keys['usermeta'], "meta_key <> 'session_tokens'" ) ) );
		$this->set( $this->schema->name( 'sitemeta' ), self::filter( $this->not_like( 'meta_key', $this->manifest->drop_meta_keys['sitemeta'], "meta_key NOT LIKE '\\_site\\_transient%' AND meta_key NOT LIKE '\\_transient%'" ) ) );
		foreach ( $infos as $info ) {
			if ( $info['prefixed'] && in_array( $info['key'], array( 'users', 'usermeta' ), true ) && $info['table'] !== $this->schema->name( $info['key'] ) ) {
				$this->set( $info['table'], self::none() );
			}
		}
		$this->compats->plan_global( $this );
		$this->plan_manifest( $infos );
		foreach ( $infos as $info ) {
			if ( isset( $this->entries[ $info['table'] ] ) ) {
				continue;
			}
			if ( $info['prefixed'] && in_array( $info['key'], $owned, true ) ) {
				$this->entries[ $info['table'] ] = self::full();
				continue;
			}
			$this->entries[ $info['table'] ] = self::none();
			$this->unlisted[]                = $info['table'];
		}
		return $this->entries;
	}

	/**
	 * Plan the tables the manifest lists.
	 *
	 * @param array $infos Table info rows.
	 */
	private function plan_manifest( array $infos ) {
		foreach ( $infos as $info ) {
			if ( ! isset( $this->manifest->tables[ $info['key'] ] ) ) {
				continue;
			}
			$table = $this->manifest->tables[ $info['key'] ];
			if ( 'users' === $table['mode'] || 'posts' === $table['mode'] ) {
				$this->probe( $info, '`' . $table['column'] . '` IS NULL' );
				$posts = isset( $this->posts[ $info['blog'] ] ) ? $this->posts[ $info['blog'] ] : array();
				$entry = self::keys( $table['column'], 'users' === $table['mode'] ? $this->users : $posts );
			} elseif ( 'where' === $table['mode'] ) {
				$this->probe( $info, '(' . $table['where'] . ')' );
				$entry = self::filter( '(' . $table['where'] . ')' );
			} else {
				$entry = 'full' === $table['mode'] ? self::full() : self::none();
			}
			$this->set( $info['table'], $entry );
		}
	}

	/**
	 * Run a manifest condition on its table without reading rows.
	 *
	 * @param array  $info  Table info row.
	 * @param string $where Condition.
	 *
	 * @throws RuntimeException When the condition fails.
	 */
	private function probe( array $info, $where ) {
		try {
			$this->conn->col( "SELECT 1 FROM `{$info['table']}` WHERE {$where} LIMIT 0" );
		} catch ( RuntimeException $e ) {
			throw new RuntimeException( 'Invalid manifest: tables.' . $info['key'] . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Append a NOT LIKE condition per pattern to a condition.
	 *
	 * @param string $column   Column.
	 * @param array  $patterns LIKE patterns.
	 * @param string $sql      Condition to extend.
	 *
	 * @return string
	 */
	public function not_like( $column, array $patterns, $sql = '' ) {
		foreach ( $patterns as $pattern ) {
			$sql .= ( '' === $sql ? '' : ' AND ' ) . "`{$column}` NOT LIKE " . $this->conn->quote( $pattern );
		}
		return $sql;
	}

	/**
	 * Let the kept postmeta keys through a condition.
	 *
	 * @param string $sql Condition, empty for every row.
	 *
	 * @return string
	 */
	private function keep_images( $sql ) {
		return '' === $sql ? '' : "(({$sql})" . $this->or_kept() . ')';
	}

	/**
	 * Get the OR condition of the kept postmeta keys.
	 *
	 * @return string
	 */
	public function or_kept() {
		return ' OR `meta_key` IN (' . $this->conn->in_list( WP_LMaker_Vanish_Rules::kept_postmeta() ) . ')';
	}

	/**
	 * Select the posts of one blog.
	 *
	 * @param int $blog Blog ID.
	 */
	private function plan_posts( $blog ) {
		$posts = $this->schema->name( 'posts', $blog );
		$live  = self::LIVE;
		$ign   = array_merge( array( 'post', 'attachment', 'revision' ), $this->compats->ignored_post_types(), $this->blocked );
		$ids   = array();
		foreach ( $this->conn->col( "SELECT post_type FROM `{$posts}` WHERE {$live} AND post_type NOT IN (" . $this->conn->in_list( array_values( array_unique( $ign ) ) ) . ') GROUP BY post_type' ) as $type ) {
			$ids = self::add( $ids, $this->conn->col( "SELECT ID FROM `{$posts}` WHERE {$live} AND post_type = " . $this->conn->quote( $type ) ) );
		}
		$ids    = self::add( $ids, $this->conn->col( "SELECT ID FROM `{$posts}` WHERE {$live} AND post_type = 'post' ORDER BY post_date DESC LIMIT 50" ) );
		$ids    = $this->compats->after_posts( $this, $blog, $ids );
		$ids    = array_values( array_diff( $ids, array_keys( $this->unexportable( $posts, $ids ) ) ) );
		$ids    = self::add( $ids, $this->select_in( "SELECT ID FROM `{$posts}` WHERE {$live} AND post_type = 'attachment' AND post_parent IN ({IN})", $ids ) );
		$linked = array();
		foreach ( array_chunk( $ids, 500 ) as $batch ) {
			foreach ( $this->conn->col( "SELECT post_content FROM `{$posts}` WHERE ID IN (" . implode( ',', $batch ) . ')' ) as $content ) {
				$linked[] = self::block_image_ids( $content );
				$linked[] = self::class_image_ids( $content );
			}
		}
		$postmeta = $this->schema->name( 'postmeta', $blog );
		if ( null !== $postmeta ) {
			$linked[] = array_map( 'intval', $this->select_in( "SELECT meta_value FROM `{$postmeta}` WHERE meta_key = '_thumbnail_id' AND post_id IN ({IN})", $ids ) );
		}
		$ids   = self::add( $ids, $this->select_in( "SELECT ID FROM `{$posts}` WHERE post_type = 'attachment' AND ID IN ({IN})", array_values( array_unique( array_merge( array(), ...$linked ) ) ) ) );
		$ids   = self::add( $ids, $this->conn->col( "SELECT ID FROM `{$posts}` WHERE {$live} AND post_type = 'attachment' AND post_parent = 0 ORDER BY post_date DESC LIMIT 500" ) );
		$found = $ids;
		$bad   = array_keys( $this->unexportable( $posts, $ids ) );
		do {
			$missing = array_values( array_diff( array_map( 'intval', $this->select_in( "SELECT DISTINCT post_parent FROM `{$posts}` WHERE post_parent <> 0 AND ID IN ({IN})", $found ) ), $ids, $bad ) );
			$found   = $missing ? $this->select_in( "SELECT ID FROM `{$posts}` WHERE ID IN ({IN})", $missing ) : array();
			$ids     = self::add( $ids, $found );
		} while ( $found );
		$ids                  = array_values( array_diff( $ids, array_map( 'intval', $this->select_in( "SELECT ID FROM `{$posts}` WHERE ID IN ({IN}) AND " . $this->not_staff_author(), $ids ) ) ) );
		$this->posts[ $blog ] = $ids;
		$this->set( $posts, self::keys( 'ID', $ids ) );
		$this->set( $postmeta, self::keys( 'post_id', $ids, $this->keep_images( $this->not_like( 'meta_key', $this->manifest->drop_meta_keys['postmeta'] ) ) ) );
	}

	/**
	 * Get the posts and ancestors whose parent chain has a blocked type, a non-staff author or a missing post.
	 *
	 * @param string $posts Real posts table name.
	 * @param array  $ids   Post IDs.
	 *
	 * @return array
	 */
	private function unexportable( $posts, array $ids ) {
		$parent  = array();
		$bad     = array();
		$todo    = $ids;
		$blocked = $this->conn->in_list( $this->blocked );
		while ( $todo ) {
			foreach ( $this->conn->chunks( $todo ) as $chunk ) {
				foreach ( $this->conn->rows( "SELECT ID, post_parent, post_type IN ({$blocked}) OR (" . $this->not_staff_author() . ") AS bad FROM `{$posts}` WHERE ID IN (" . implode( ',', $chunk ) . ')' ) as $row ) {
					$parent[ (int) $row['ID'] ] = (int) $row['post_parent'];
					$bad[ (int) $row['ID'] ]    = (bool) $row['bad'];
				}
			}
			foreach ( $todo as $id ) {
				$bad    += array( (int) $id => true );
				$parent += array( (int) $id => 0 );
			}
			$todo = array_values( array_diff( array_unique( $parent ), array( 0 ), array_keys( $parent ) ) );
		}
		$out = array();
		foreach ( array_keys( $parent ) as $id ) {
			$seen = array();
			for ( $at = $id; $at && ! isset( $seen[ $at ] ); $at = $parent[ $at ] ) {
				if ( $bad[ $at ] ) {
					$out[ $id ] = true;
					break;
				}
				$seen[ $at ] = true;
			}
		}
		return $out;
	}

	/**
	 * Select the users with a staff role.
	 */
	private function plan_users() {
		$users = $this->schema->name( 'users' );
		$meta  = $this->schema->name( 'usermeta' );
		if ( null === $users || null === $meta ) {
			throw new RuntimeException( 'users table not found' );
		}
		$this->users = self::add( $this->users, $this->select_in( "SELECT ID FROM `{$users}` WHERE ID IN ({IN})", $this->staff ) );
	}

	/**
	 * Get the SQL condition for posts written by an existing user with a role but without a staff role.
	 *
	 * @return string
	 */
	public function not_staff_author() {
		return 'post_author <> 0 AND post_author NOT IN (' . implode( ',', array_merge( array( 0 ), $this->staff, $this->roleless ) ) . ') AND post_author IN (SELECT ID FROM `' . $this->schema->name( 'users' ) . '`)';
	}

	/**
	 * Select the term rows of one blog.
	 *
	 * @param int $blog Blog ID.
	 */
	private function plan_terms( $blog ) {
		$tr = $this->schema->name( 'term_relationships', $blog );
		$this->set( $tr, self::keys( 'object_id', self::add( $this->posts[ $blog ], $this->users ) ) );
		$this->dependent( $this->schema->name( 'term_taxonomy', $blog ), 'term_taxonomy_id', $tr, 'term_taxonomy_id' );
		$this->dependent( $this->schema->name( 'terms', $blog ), 'term_id', $this->schema->name( 'term_taxonomy', $blog ), 'term_id' );
		$this->dependent( $this->schema->name( 'termmeta', $blog ), 'term_id', $this->schema->name( 'terms', $blog ), 'term_id', $this->not_like( 'meta_key', $this->manifest->drop_meta_keys['termmeta'] ) );
	}

	/**
	 * Get the attachment IDs of wp:image blocks.
	 *
	 * @param string $content Post content.
	 *
	 * @return array
	 */
	public static function block_image_ids( $content ) {
		$ids = array();
		preg_match_all( '/<!-- wp:image ({.*?} )?-->/m', (string) $content, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			if ( empty( $match[1] ) ) {
				continue;
			}
			$props = json_decode( trim( $match[1] ), true );
			if ( is_array( $props ) && isset( $props['id'] ) ) {
				$ids[] = (int) $props['id'];
			}
		}
		return $ids;
	}

	/**
	 * Get the attachment IDs of wp-image-N classes.
	 *
	 * @param string $content Post content.
	 *
	 * @return array
	 */
	public static function class_image_ids( $content ) {
		$ids = array();
		preg_match_all( '/class=(["\']).*?wp-image-([0-9]+).*?\1/m', (string) $content, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			if ( ! empty( $match[2] ) ) {
				$ids[] = (int) $match[2];
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Set an entry unless the table is excluded by rule.
	 *
	 * @param string|null $table Real table name.
	 * @param array       $entry Entry.
	 */
	public function set( $table, array $entry ) {
		if ( null === $table || in_array( $table, $this->excluded, true ) ) {
			return;
		}
		$this->entries[ $table ] = $entry;
	}

	/**
	 * Run a query once per chunk of values and merge the first column.
	 *
	 * @param string $sql    SQL with an {IN} token.
	 * @param array  $values Values.
	 *
	 * @return array
	 */
	public function select_in( $sql, array $values ) {
		$out = array();
		foreach ( $this->conn->chunks( $values ) as $chunk ) {
			$out = array_merge( $out, $this->conn->col( str_replace( '{IN}', implode( ',', $chunk ), $sql ) ) );
		}
		return $out;
	}

	/**
	 * Get the distinct values of one column over the rows an entry selects.
	 *
	 * @param string $table  Real table name.
	 * @param string $column Column.
	 *
	 * @return array
	 */
	public function values_of( $table, $column ) {
		$entry = isset( $this->entries[ $table ] ) ? $this->entries[ $table ] : self::full();
		$where = self::where( $entry, $this->conn );
		if ( null === $where ) {
			return array();
		}
		if ( 'keys' === $entry['mode'] && $entry['column'] === $column && '' === $entry['filter'] ) {
			return $entry['values'];
		}
		if ( 'keys' !== $entry['mode'] ) {
			return $this->conn->col( "SELECT DISTINCT `{$column}` FROM `{$table}`" . ( '' === $where ? '' : ' WHERE ' . $where ) );
		}
		return array_values( array_unique( $this->select_in( "SELECT DISTINCT `{$column}` FROM `{$table}` WHERE " . self::in_where( $entry['column'], '{IN}', $entry['filter'] ), $entry['values'] ) ) );
	}

	/**
	 * Set a dependent table to the rows whose column matches the parent's selected values.
	 *
	 * @param string|null $child         Real child table name.
	 * @param string      $child_column  Child column.
	 * @param string|null $parent_table  Real parent table name.
	 * @param string      $parent_column Parent column.
	 * @param string      $filter        Extra condition.
	 */
	public function dependent( $child, $child_column, $parent_table, $parent_column, $filter = '' ) {
		if ( null === $child ) {
			return;
		}
		$values = null === $parent_table ? array() : $this->values_of( $parent_table, $parent_column );
		$this->set( $child, self::keys( $child_column, $values, $filter ) );
	}

	/**
	 * Merge new integer IDs into a list.
	 *
	 * @param array $ids Current IDs.
	 * @param array $added New IDs.
	 *
	 * @return array
	 */
	public static function add( array $ids, array $added ) {
		return array_values( array_unique( array_merge( $ids, array_map( 'intval', $added ) ) ) );
	}

	/**
	 * Get the WHERE condition of an entry: '' for all rows, null for structure only.
	 *
	 * @param array                       $entry Entry.
	 * @param WP_LMaker_Vanish_Connection $conn  Connection.
	 *
	 * @return string|null
	 */
	public static function where( array $entry, $conn ) {
		if ( 'full' === $entry['mode'] ) {
			return '';
		}
		if ( 'filter' === $entry['mode'] ) {
			return $entry['filter'];
		}
		if ( 'none' === $entry['mode'] || empty( $entry['values'] ) ) {
			return null;
		}
		return self::in_where( $entry['column'], $conn->in_list( $entry['values'] ), $entry['filter'] );
	}

	/**
	 * Build an IN condition from a literal list and an extra condition.
	 *
	 * @param string $column   Column.
	 * @param string $literals Comma-separated SQL literals.
	 * @param string $filter   Extra condition.
	 *
	 * @return string
	 */
	public static function in_where( $column, $literals, $filter ) {
		return '`' . $column . '` IN (' . $literals . ')' . ( '' === $filter ? '' : ' AND ' . $filter );
	}

	/**
	 * Build a full-copy entry.
	 *
	 * @return array
	 */
	public static function full() {
		return array( 'mode' => 'full' );
	}

	/**
	 * Build a structure-only entry.
	 *
	 * @return array
	 */
	public static function none() {
		return array( 'mode' => 'none' );
	}

	/**
	 * Build a condition entry.
	 *
	 * @param string $sql Condition.
	 *
	 * @return array
	 */
	public static function filter( $sql ) {
		return array(
			'mode'   => 'filter',
			'filter' => $sql,
		);
	}

	/**
	 * Build a value-list entry.
	 *
	 * @param string $column Column.
	 * @param array  $values Values.
	 * @param string $filter Extra condition.
	 *
	 * @return array
	 */
	public static function keys( $column, array $values, $filter = '' ) {
		return array(
			'mode'   => 'keys',
			'column' => $column,
			'values' => array_values( array_unique( $values ) ),
			'filter' => $filter,
		);
	}
}
