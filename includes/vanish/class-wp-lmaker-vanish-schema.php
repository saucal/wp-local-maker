<?php
/**
 * Read-only view of the database schema.
 */
class WP_LMaker_Vanish_Schema {

	/**
	 * Connection.
	 *
	 * @var WP_LMaker_Vanish_Connection
	 */
	public $conn;

	/**
	 * Base table prefix.
	 *
	 * @var string
	 */
	public $prefix;

	/**
	 * Compat keys that live at network level.
	 *
	 * @var array
	 */
	private $extra_global;

	/**
	 * Cached base tables.
	 *
	 * @var array|null
	 */
	private $tables = null;

	/**
	 * Set the connection and prefix.
	 *
	 * @param WP_LMaker_Vanish_Connection $conn         Connection.
	 * @param string                      $prefix       Base table prefix.
	 * @param array                       $extra_global Compat keys at network level.
	 */
	public function __construct( $conn, $prefix, array $extra_global = array() ) {
		$this->conn         = $conn;
		$this->prefix       = $prefix;
		$this->extra_global = $extra_global;
	}

	/**
	 * Get the base tables.
	 *
	 * @return array
	 */
	public function tables() {
		if ( null === $this->tables ) {
			$this->tables = $this->conn->col( "SHOW FULL TABLES WHERE Table_Type = 'BASE TABLE'" );
		}
		return $this->tables;
	}

	/**
	 * Split a table name into internal key, blog ID and prefixed flag.
	 *
	 * @param string $table Real table name.
	 *
	 * @return array
	 */
	public function info( $table ) {
		if ( ! preg_match( '/^' . preg_quote( $this->prefix, '/' ) . '(?:([0-9]+)_)?/', $table, $m ) ) {
			return array( $table, 1, false );
		}
		return array( substr( $table, strlen( $m[0] ) ), empty( $m[1] ) ? 1 : (int) $m[1], true );
	}

	/**
	 * Get the info rows of every base table.
	 *
	 * @return array
	 */
	public function infos() {
		$out = array();
		foreach ( $this->tables() as $table ) {
			list( $key, $blog, $prefixed ) = $this->info( $table );
			$out[]                         = array(
				'table'    => $table,
				'key'      => $key,
				'blog'     => $blog,
				'prefixed' => $prefixed,
			);
		}
		return $out;
	}

	/**
	 * Get the blog IDs that have a posts table.
	 *
	 * @return array
	 */
	public function blog_ids() {
		$ids = array();
		foreach ( $this->infos() as $info ) {
			if ( $info['prefixed'] && 'posts' === $info['key'] ) {
				$ids[] = $info['blog'];
			}
		}
		return $ids;
	}

	/**
	 * Get the table prefix of one blog.
	 *
	 * @param int $blog Blog ID.
	 *
	 * @return string
	 */
	public function blog_prefix( $blog ) {
		return 1 === (int) $blog ? $this->prefix : $this->prefix . (int) $blog . '_';
	}

	/**
	 * Check whether a key lives at network level.
	 *
	 * @param string $key Internal key.
	 *
	 * @return bool
	 */
	public function is_global( $key ) {
		return in_array( $key, array_merge( WP_LMaker_Vanish_Schema_Keys::global_keys(), $this->extra_global ), true );
	}

	/**
	 * Get the real name of a table, or null.
	 *
	 * @param string $key  Internal key.
	 * @param int    $blog Blog ID.
	 *
	 * @return string|null
	 */
	public function name( $key, $blog = 1 ) {
		$name = ( $this->is_global( $key ) ? $this->prefix : $this->blog_prefix( $blog ) ) . $key;
		return in_array( $name, $this->tables(), true ) ? $name : null;
	}

	/**
	 * Get the primary key columns of a table.
	 *
	 * @param string $table Real table name.
	 *
	 * @return array
	 */
	public function pk( $table ) {
		$cols = array();
		foreach ( $this->conn->rows( "SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'" ) as $row ) {
			$cols[ (int) $row['Seq_in_index'] ] = $row['Column_name'];
		}
		ksort( $cols );
		return array_values( $cols );
	}

	/**
	 * Get the last column that holds customer data, by real table name.
	 *
	 * @return array
	 */
	public function pii_columns() {
		$out = array();
		foreach ( $this->conn->rows( 'SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION' ) as $row ) {
			if ( WP_LMaker_Vanish_Rules::pii_column( $row['c'] ) ) {
				$out[ $row['t'] ] = $row['c'];
			}
		}
		return $out;
	}

	/**
	 * Get the IDs of users with a staff role or capability on any blog, and of super admins.
	 *
	 * @return array
	 */
	public function staff_ids() {
		$ids = array();
		foreach ( $this->staff() as $users ) {
			$ids = array_merge( $ids, $users );
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Get the IDs of staff users by the role or reason that makes them staff.
	 *
	 * @return array
	 */
	public function staff() {
		$meta = $this->name( 'usermeta' );
		if ( null === $meta ) {
			return array();
		}
		$caps  = WP_LMaker_Vanish_Rules::staff_caps();
		$fixed = WP_LMaker_Vanish_Rules::staff_roles();
		$roles = array();
		$names = array_merge( $fixed, $caps );
		foreach ( $this->blog_ids() as $blog ) {
			$opts           = $this->name( 'options', $blog );
			$roles[ $blog ] = null === $opts ? array() : self::staff_role_names( (string) $this->conn->value( "SELECT option_value FROM `{$opts}` WHERE option_name = " . $this->conn->quote( $this->blog_prefix( $blog ) . 'user_roles' ) ) );
			$names          = array_merge( $names, $roles[ $blog ] );
		}
		$likes = array();
		foreach ( array_unique( $names ) as $name ) {
			$likes[] = 'meta_value LIKE ' . $this->conn->quote( '%"' . $name . '"%' );
		}
		$regex = $this->conn->quote( '^' . preg_quote( $this->prefix, '' ) . '([0-9]+_)?capabilities$' );
		$out   = array();
		$ids   = array();
		foreach ( $this->conn->rows( "SELECT user_id, meta_key, meta_value FROM `{$meta}` WHERE meta_key REGEXP {$regex} AND (" . implode( ' OR ', $likes ) . ')' ) as $row ) {
			$blog  = max( 1, (int) substr( $row['meta_key'], strlen( $this->prefix ) ) );
			$grant = self::granted( $row['meta_value'] );
			$keys  = array_intersect( $grant, isset( $roles[ $blog ] ) ? array_merge( $fixed, $roles[ $blog ] ) : $fixed );
			if ( array_intersect( $grant, $caps ) ) {
				$keys[] = '[direct capability]';
			}
			foreach ( $keys as $key ) {
				$id                 = (int) $row['user_id'];
				$out[ $key ][ $id ] = $id;
				$ids[]              = $id;
			}
		}
		$out    = array_map( 'array_values', $out );
		$admins = array_values( array_diff( $this->super_admin_ids(), $ids ) );
		if ( $admins ) {
			$out['[super admin]'] = $admins;
		}
		return $out;
	}

	/**
	 * Get the IDs of users who hold no role or capability set to true on any blog, super admins excepted.
	 *
	 * @return array
	 */
	public function roleless_ids() {
		$meta  = $this->name( 'usermeta' );
		$users = $this->name( 'users' );
		if ( null === $meta || null === $users ) {
			return array();
		}
		$regex = $this->conn->quote( '^' . preg_quote( $this->prefix, '' ) . '([0-9]+_)?capabilities$' );
		$roled = array_flip( $this->super_admin_ids() );
		foreach ( $this->conn->rows( "SELECT user_id, meta_value FROM `{$meta}` WHERE meta_key REGEXP {$regex}" ) as $row ) {
			if ( self::granted( $row['meta_value'] ) ) {
				$roled[ (int) $row['user_id'] ] = true;
			}
		}
		$out = array();
		foreach ( $this->conn->col( "SELECT ID FROM `{$users}`" ) as $id ) {
			if ( ! isset( $roled[ (int) $id ] ) ) {
				$out[] = (int) $id;
			}
		}
		return $out;
	}

	/**
	 * Get the keys a serialized capabilities array sets to true.
	 *
	 * @param string $value Serialized capabilities.
	 *
	 * @return array
	 */
	private static function granted( $value ) {
		preg_match_all( '/s:\d+:"([^"]*)";(?:b:1|i:1|s:1:"1");/', (string) $value, $m );
		return $m[1];
	}

	/**
	 * Get the roles of a serialized role option that grant a staff capability.
	 *
	 * @param string $value Serialized role option.
	 *
	 * @return array
	 */
	private static function staff_role_names( $value ) {
		preg_match_all( '/s:\d+:"([^"]+)";a:\d+:\{(?:s:4:"name";s:\d+:"[^"]*";)?s:12:"capabilities";a:\d+:\{([^}]*)\}/', $value, $m, PREG_SET_ORDER );
		$out = array();
		foreach ( $m as $role ) {
			if ( array_intersect( self::granted( $role[2] ), WP_LMaker_Vanish_Rules::staff_caps() ) ) {
				$out[] = $role[1];
			}
		}
		return $out;
	}

	/**
	 * Get the IDs of the network super admins.
	 *
	 * @return array
	 */
	private function super_admin_ids() {
		$site  = $this->name( 'sitemeta' );
		$users = $this->name( 'users' );
		if ( null === $site || null === $users ) {
			return array();
		}
		$logins = array();
		foreach ( $this->conn->col( "SELECT meta_value FROM `{$site}` WHERE meta_key = 'site_admins'" ) as $value ) {
			preg_match_all( '/s:\d+:"([^"]*)";/', (string) $value, $m );
			$logins = array_merge( $logins, $m[1] );
		}
		return $logins ? array_map( 'intval', $this->conn->col( "SELECT ID FROM `{$users}` WHERE user_login IN (" . implode( ',', array_map( array( $this->conn, 'quote' ), $logins ) ) . ')' ) ) : array();
	}

	/**
	 * Get the distinct post types of every blog.
	 *
	 * @return array
	 */
	public function post_types() {
		$found = array();
		foreach ( $this->blog_ids() as $blog ) {
			$found = array_merge( $found, $this->conn->col( 'SELECT DISTINCT post_type FROM `' . $this->name( 'posts', $blog ) . '`' ) );
		}
		return array_values( array_unique( $found ) );
	}

	/**
	 * Check whether a plugin is active on the main site or network-wide.
	 *
	 * @param string $plugin_file Plugin file, e.g. 'nextgen-gallery/nggallery.php'.
	 *
	 * @return bool
	 */
	public function plugin_active( $plugin_file ) {
		$needle = '"' . $plugin_file . '"';
		$opts   = $this->name( 'options' );
		if ( null !== $opts && false !== strpos( (string) $this->conn->value( "SELECT option_value FROM `{$opts}` WHERE option_name = 'active_plugins'" ), $needle ) ) {
			return true;
		}
		$meta = $this->name( 'sitemeta' );
		return null !== $meta && false !== strpos( (string) $this->conn->value( "SELECT meta_value FROM `{$meta}` WHERE meta_key = 'active_sitewide_plugins'" ), $needle );
	}
}
