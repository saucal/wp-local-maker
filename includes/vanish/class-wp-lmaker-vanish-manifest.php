<?php
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Per-site vanish manifest.
 */
class WP_LMaker_Vanish_Manifest {

	const HOSTS = array( 'kinsta', 'pressable', 'saucal', 'vip' );

	const MODES = array(
		'full'  => array(),
		'none'  => array(),
		'users' => array( 'column' ),
		'posts' => array( 'column' ),
		'where' => array( 'where' ),
	);

	/**
	 * Project slug.
	 *
	 * @var string
	 */
	public $project = '';

	/**
	 * Host type.
	 *
	 * @var string
	 */
	public $host = '';

	/**
	 * Notes by key.
	 *
	 * @var array
	 */
	public $notes = array();

	/**
	 * Table entries by key.
	 *
	 * @var array
	 */
	public $tables = array();

	/**
	 * Post types to drop.
	 *
	 * @var array
	 */
	public $drop_post_types = array();

	/**
	 * Option name LIKE patterns to drop.
	 *
	 * @var array
	 */
	public $drop_options = array();

	/**
	 * Meta key LIKE patterns to drop by meta table key.
	 *
	 * @var array
	 */
	public $drop_meta_keys = array(
		'postmeta' => array(),
		'usermeta' => array(),
		'termmeta' => array(),
		'sitemeta' => array(),
	);

	/**
	 * Emails allowed in the dump.
	 *
	 * @var array
	 */
	public $allow_emails = array();

	/**
	 * Email domains allowed in the dump.
	 *
	 * @var array
	 */
	public $allow_email_domains = array();

	/**
	 * Option names, meta keys and columns whose IPs the value scans accept.
	 *
	 * @var array
	 */
	public $allow_ip_keys = array();

	/**
	 * Parse and validate a manifest.
	 *
	 * @param string $json Manifest JSON.
	 *
	 * @throws RuntimeException When the manifest is invalid.
	 *
	 * @return WP_LMaker_Vanish_Manifest
	 */
	public static function parse( $json ) {
		$data = json_decode( (string) $json );
		if ( ! $data instanceof stdClass ) {
			throw new RuntimeException( 'Invalid manifest: not a JSON object.' );
		}
		self::unique_keys( (string) $json );
		$vars = self::fields( $data, '', array( 'version', 'project', 'host', 'scan', 'tables', 'drop_post_types', 'drop_options', 'drop_meta_keys', 'allow_emails', 'allow_email_domains', 'allow_ip_keys', 'notes' ), array( 'version', 'project', 'host', 'tables' ) );
		if ( 1 !== $vars['version'] ) {
			self::fail( 'version', 'must be 1' );
		}
		self::text( $vars['project'], 'project' );
		if ( ! in_array( $vars['host'], self::HOSTS, true ) ) {
			self::fail( 'host', 'must be one of ' . implode( ', ', self::HOSTS ) );
		}
		if ( isset( $vars['scan'] ) ) {
			$scan = self::fields( $vars['scan'], 'scan', array( 'at', 'engine', 'tables' ), array( 'at', 'engine', 'tables' ) );
			self::text( $scan['at'], 'scan.at' );
			self::text( $scan['engine'], 'scan.engine' );
			if ( ! is_int( $scan['tables'] ) || 0 > $scan['tables'] ) {
				self::fail( 'scan.tables', 'must be a non-negative integer' );
			}
		}
		$out          = new self();
		$out->project = $vars['project'];
		$out->host    = $vars['host'];
		foreach ( self::fields( $vars['tables'], 'tables' ) as $key => $entry ) {
			$out->tables[ (string) $key ] = self::entry( $entry, 'tables.' . $key );
		}
		foreach ( array( 'drop_post_types', 'drop_options', 'allow_emails', 'allow_email_domains', 'allow_ip_keys' ) as $name ) {
			if ( isset( $vars[ $name ] ) ) {
				$out->$name = self::strings( $vars[ $name ], $name );
			}
		}
		foreach ( $out->allow_ip_keys as $i => $name ) {
			if ( ! preg_match( '/\A(?:(?:options|postmeta|termmeta|sitemeta):.*\S|(?!(?i:' . implode( '|', WP_LMaker_Vanish_Schema_Keys::core() ) . ')[.:])\w+(?:\.\w+|:.*\S))\z/s', $name ) ) {
				self::fail( 'allow_ip_keys[' . $i . ']', 'must be options:<option_name>, <postmeta|termmeta|sitemeta>:<meta_key>, <plugin table key>:<meta_key or option_name> or <plugin table key>.<column>' );
			}
		}
		if ( isset( $vars['drop_meta_keys'] ) ) {
			foreach ( self::fields( $vars['drop_meta_keys'], 'drop_meta_keys', array_keys( $out->drop_meta_keys ) ) as $key => $patterns ) {
				$out->drop_meta_keys[ $key ] = self::strings( $patterns, 'drop_meta_keys.' . $key );
			}
		}
		if ( isset( $vars['notes'] ) ) {
			foreach ( self::fields( $vars['notes'], 'notes' ) as $key => $note ) {
				self::text( $note, 'notes.' . $key );
				$out->notes[ $key ] = $note;
			}
		}
		return $out;
	}

	/**
	 * Check the table and allow_ip_keys entries against the schema and the keys the general rules own.
	 *
	 * @param WP_LMaker_Vanish_Schema $schema Schema.
	 * @param array                   $owned  Table keys owned by a general rule.
	 *
	 * @throws RuntimeException When an entry is owned by a rule, matches no table or allows a key-value table column.
	 */
	public function check( $schema, array $owned ) {
		$infos = $schema->infos();
		$keys  = array_column( $infos, 'key' );
		foreach ( array_keys( $this->tables ) as $key ) {
			if ( in_array( (string) $key, $owned, true ) ) {
				self::fail( 'tables.' . $key, 'owned by a general rule' );
			}
			if ( ! in_array( (string) $key, $keys, true ) ) {
				self::fail( 'tables.' . $key, 'matches no table' );
			}
		}
		$columns = null;
		foreach ( $this->allow_ip_keys as $i => $name ) {
			$key = strtok( $name, '.:' );
			if ( in_array( $key, $owned, true ) && ! in_array( $key, WP_LMaker_Vanish_Schema_Keys::core(), true ) ) {
				self::fail( 'allow_ip_keys[' . $i . ']', 'owned by a general rule' );
			}
			if ( preg_match( '/\A(\w+)\.(\w+)\z/', $name, $m ) ) {
				$columns = null === $columns ? self::columns( $schema ) : $columns;
				foreach ( $infos as $info ) {
					$cols = isset( $columns[ $info['table'] ] ) ? $columns[ $info['table'] ] : array();
					if ( $m[1] === $info['key'] && ( in_array( strtolower( $m[2] ), array( 'meta_value', 'option_value' ), true ) || array_intersect( array( 'meta_key', 'option_name' ), $cols ) ) ) {
						self::fail( 'allow_ip_keys[' . $i . ']', $name . ' names a column of key-value table ' . $info['table'] . ', use ' . $m[1] . ':<meta_key or option_name>' );
					}
				}
			}
		}
	}

	/**
	 * Get the lowercase column names by real table name.
	 *
	 * @param WP_LMaker_Vanish_Schema $schema Schema.
	 *
	 * @return array
	 */
	private static function columns( $schema ) {
		$out = array();
		foreach ( $schema->conn->rows( 'SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()' ) as $row ) {
			$out[ $row['t'] ][] = strtolower( $row['c'] );
		}
		return $out;
	}

	/**
	 * Reject a key that appears twice in one JSON object.
	 *
	 * @param string $json Valid JSON.
	 */
	private static function unique_keys( $json ) {
		if ( false === preg_match_all( '/"(?:[^"\\\\]++|\\\\.)*+"(\s*:)?|[{}\[\]]/', $json, $tokens, PREG_SET_ORDER ) ) {
			self::fail( '', 'cannot check for duplicate keys' );
		}
		$stack = array( array( '', null ) );
		$key   = '';
		foreach ( $tokens as $token ) {
			$top = end( $stack );
			if ( '{' === $token[0] || '[' === $token[0] ) {
				$stack[] = array( null === $top[1] ? $top[0] : ltrim( $top[0] . '.' . $key, '.' ), '{' === $token[0] ? array() : null );
			} elseif ( '}' === $token[0] || ']' === $token[0] ) {
				array_pop( $stack );
			} elseif ( isset( $token[1] ) ) {
				$key = (string) json_decode( rtrim( $token[0], " \t\n\r:" ) );
				if ( isset( $top[1][ $key ] ) ) {
					self::fail( ltrim( $top[0] . '.' . $key, '.' ), 'duplicate key' );
				}
				$stack[ count( $stack ) - 1 ][1][ $key ] = true;
			}
		}
	}

	/**
	 * Validate one table entry.
	 *
	 * @param mixed  $entry Entry.
	 * @param string $path  Key path.
	 *
	 * @return array
	 */
	private static function entry( $entry, $path ) {
		$vars = self::fields( $entry, $path, null, array( 'mode' ) );
		if ( ! is_string( $vars['mode'] ) || ! isset( self::MODES[ $vars['mode'] ] ) ) {
			self::fail( $path . '.mode', 'unknown mode, use one of ' . implode( ', ', array_keys( self::MODES ) ) );
		}
		$need = self::MODES[ $vars['mode'] ];
		$vars = self::fields( $entry, $path, array_merge( array( 'mode' ), $need ), $need );
		if ( isset( $vars['column'] ) && ( ! is_string( $vars['column'] ) || ! preg_match( '/^\w+$/', $vars['column'] ) ) ) {
			self::fail( $path . '.column', 'must be a column name' );
		}
		if ( isset( $vars['where'] ) ) {
			self::text( $vars['where'], $path . '.where' );
		}
		return $vars;
	}

	/**
	 * Get the fields of a JSON object, rejecting unknown and missing keys.
	 *
	 * @param mixed      $value    Decoded value.
	 * @param string     $path     Key path.
	 * @param array|null $allowed  Allowed keys, null for any.
	 * @param array      $required Required keys.
	 *
	 * @return array
	 */
	private static function fields( $value, $path, $allowed = null, array $required = array() ) {
		if ( ! $value instanceof stdClass ) {
			self::fail( $path, 'must be an object' );
		}
		$vars = array();
		foreach ( get_object_vars( $value ) as $key => $field ) {
			$vars[ (string) $key ] = $field;
		}
		foreach ( array_keys( $vars ) as $key ) {
			if ( null !== $allowed && ! in_array( $key, $allowed, true ) ) {
				self::fail( ltrim( $path . '.' . $key, '.' ), 'unknown key' );
			}
		}
		foreach ( $required as $key ) {
			if ( ! array_key_exists( $key, $vars ) ) {
				self::fail( ltrim( $path . '.' . $key, '.' ), 'missing' );
			}
		}
		return $vars;
	}

	/**
	 * Validate a list of non-empty strings.
	 *
	 * @param mixed  $value Decoded value.
	 * @param string $path  Key path.
	 *
	 * @return array
	 */
	private static function strings( $value, $path ) {
		if ( ! is_array( $value ) ) {
			self::fail( $path, 'must be an array of strings' );
		}
		foreach ( $value as $i => $item ) {
			self::text( $item, $path . '[' . $i . ']' );
		}
		return array_values( $value );
	}

	/**
	 * Validate a non-empty string.
	 *
	 * @param mixed  $value Decoded value.
	 * @param string $path  Key path.
	 */
	private static function text( $value, $path ) {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			self::fail( $path, 'must be a non-empty string' );
		}
	}

	/**
	 * Throw a validation error naming the key.
	 *
	 * @param string $path    Key path.
	 * @param string $problem Problem.
	 *
	 * @throws RuntimeException Always.
	 */
	private static function fail( $path, $problem ) {
		throw new RuntimeException( 'Invalid manifest: ' . ( '' === $path ? '' : $path . ': ' ) . $problem . '.' );
	}
}

// phpcs:enable
