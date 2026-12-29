<?php
/**
 * Customer email and IP counts of table values.
 */
class WP_LMaker_Vanish_Values {

	const EMAIL = '/[a-z0-9._%+-]+@(?!\d+x\.)((?:[a-z0-9-]+\.)+(?!(?:png|jpe?g|gif|webp|avif|svg|bmp|ico|tiff?|heic|pdf|mp4|webm|css|js)\b)[a-z]{2,})/i';

	const AT_FORMS = array( '%40', '%2540', '&#64;', '&#064;', '&#x40;', '&#x040;', '&commat;', '\\u0040' );

	const TEXT_TYPES = array( 'char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'json' );

	const BATCH = 500;

	const PARTS = array( 'emails', 'ips', 'domains', 'groups', 'by_group', 'ip_context', 'ip_rows' );

	/**
	 * Schema.
	 *
	 * @var WP_LMaker_Vanish_Schema
	 */
	private $schema;

	/**
	 * Allowed emails, lowercase.
	 *
	 * @var array
	 */
	private $allowed;

	/**
	 * Allowed email domains, lowercase.
	 *
	 * @var array
	 */
	private $domains;

	/**
	 * Option names, meta keys and columns whose IPs are allowed.
	 *
	 * @var array
	 */
	private $allow_ip;

	/**
	 * Column types by table, then column.
	 *
	 * @var array|null
	 */
	private $columns = null;

	/**
	 * Load the staff emails and the allowed emails and domains.
	 *
	 * @param WP_LMaker_Vanish_Schema   $schema   Schema.
	 * @param WP_LMaker_Vanish_Manifest $manifest Manifest.
	 */
	public function __construct( $schema, $manifest ) {
		$this->schema   = $schema;
		$this->allowed  = array_map( 'strtolower', array_merge( $manifest->allow_emails, $this->staff_emails() ) );
		$this->allow_ip = $manifest->allow_ip_keys;
		$this->domains  = array_map( 'strtolower', array_merge( array( 'example.com', 'example.org', 'example.net' ), $manifest->allow_email_domains, $this->site_hosts( 'siteurl' ) ) );
	}

	/**
	 * Get the emails and logins of the users with a staff role.
	 *
	 * @return array
	 */
	private function staff_emails() {
		$users = $this->schema->name( 'users' );
		$staff = $this->schema->staff_ids();
		if ( null === $users || ! $staff ) {
			return array();
		}
		$rows = $this->schema->conn->rows( "SELECT user_email, user_login FROM `{$users}` WHERE ID IN (" . implode( ',', $staff ) . ')' );
		return array_merge( array_column( $rows, 'user_email' ), array_column( $rows, 'user_login' ) );
	}

	/**
	 * Get the host of one URL option of every blog, without www.
	 *
	 * @param string $option Option name.
	 *
	 * @return array
	 */
	public function site_hosts( $option ) {
		$out = array();
		foreach ( $this->schema->blog_ids() as $blog ) {
			$options = $this->schema->name( 'options', $blog );
			$url     = null === $options ? '' : (string) $this->schema->conn->value( "SELECT option_value FROM `{$options}` WHERE option_name = " . $this->schema->conn->quote( $option ) );
			if ( preg_match( '#^[a-z][a-z0-9+.-]*://(?:www\.)?([^/:?\#]+)#i', $url, $m ) ) {
				$out[] = strtolower( $m[1] );
			}
		}
		return $out;
	}

	/**
	 * Check whether an email belongs to neither staff nor an allowed domain.
	 *
	 * @param string $email Email.
	 *
	 * @return bool
	 */
	public function is_customer_email( $email ) {
		$email = strtolower( $email );
		if ( in_array( $email, $this->allowed, true ) ) {
			return false;
		}
		$domain = substr( strrchr( $email, '@' ), 1 );
		foreach ( $this->domains as $allowed ) {
			if ( $domain === $allowed || substr( $domain, -strlen( $allowed ) - 1 ) === '.' . $allowed ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Get the lowercase domains of the customer emails in a value.
	 *
	 * @param string|null $value Value.
	 *
	 * @return array
	 */
	public function customer_domains( $value ) {
		$out   = array();
		$value = preg_replace( self::at(), '@', (string) $value );
		if ( false === strpos( $value, '@' ) || ! preg_match_all( self::EMAIL, $value, $m ) ) {
			return $out;
		}
		foreach ( $m[0] as $email ) {
			if ( $this->is_customer_email( $email ) ) {
				$out[] = strtolower( substr( strrchr( $email, '@' ), 1 ) );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Get the case-insensitive regex of the encoded @ forms.
	 *
	 * @return string
	 */
	private static function at() {
		static $regex = null;
		if ( null === $regex ) {
			$quoted = array();
			foreach ( self::AT_FORMS as $form ) {
				$quoted[] = preg_quote( $form, '/' );
			}
			$regex = '/' . implode( '|', $quoted ) . '/i';
		}
		return $regex;
	}

	/**
	 * Check whether a value holds an IPv4 or IPv6 address.
	 *
	 * @param string|null $value Value.
	 *
	 * @return bool
	 */
	public static function has_ip( $value ) {
		preg_match_all( '/[0-9a-f:.]+/i', (string) $value, $runs );
		foreach ( $runs[0] as $run ) {
			if ( false !== filter_var( $run, FILTER_VALIDATE_IP ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get where the public IPs of a value sit: parent key name, [array key], [whole value] or [list item].
	 *
	 * @param string|null $value Value.
	 *
	 * @return array
	 */
	public static function ip_contexts( $value ) {
		$value = trim( (string) $value );
		if ( ! preg_match( '/\d\.\d+\.\d+\.\d/', $value ) ) {
			return array();
		}
		if ( self::is_ip_list( $value ) ) {
			return array( preg_match( '/[\s,]/', $value ) ? '[list item]' : '[whole value]' );
		}
		$data = self::decode( $value );
		if ( is_string( $data ) ) {
			return self::ip_contexts( $data );
		}
		if ( is_array( $data ) ) {
			return array_map( 'strval', array_keys( self::walk( $data ) ) );
		}
		$out = array();
		preg_match_all( '/(?:^|[\[{:,]\s*)(\\\\*")([0-9a-f.:\/,\s]+)\\\\*"(?=(\s*:)?)/i', $value, $strings, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $strings as $string ) {
			$before = substr( $value, max( 0, $string[1][1] - 200 ), min( 200, $string[1][1] ) );
			$key    = preg_match( '/"([^"\\\\]*)\\\\*"\s*(?::\s*|;s:\d+:)$/', $before, $m ) ? $m[1] : '';
			$out   += array_flip( self::found( $key, $string[2][0], isset( $string[3] ) ) );
		}
		return array_map( 'strval', array_keys( $out ) );
	}

	/**
	 * Decode a serialized or JSON value to an array or a string, or get null.
	 *
	 * @param string $text Text.
	 *
	 * @return array|string|null
	 */
	private static function decode( $text ) {
		$data = preg_match( '/^(a:\d+:\{|O:\d+:"|s:\d+:")/', $text ) ? @unserialize( $text, array( 'allowed_classes' => false ) ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, PHPCompatibility.FunctionUse.NewFunctionParameters.unserialize_optionsFound
		if ( false === $data && preg_match( '/^[\[{"]/', $text ) ) {
			$data = json_decode( $text, true );
		}
		$data = is_object( $data ) ? (array) $data : $data;
		return is_array( $data ) || is_string( $data ) ? $data : null;
	}

	/**
	 * Get the contexts of the public IPs in a decoded array as keys, nested values included.
	 *
	 * @param array $data Decoded array.
	 *
	 * @return array
	 */
	private static function walk( array $data ) {
		$out = array();
		foreach ( $data as $key => $item ) {
			$out += array_flip( self::found( $key, (string) $key, true ) );
			if ( is_array( $item ) || is_object( $item ) ) {
				$out += self::walk( (array) $item );
			} elseif ( is_string( $item ) && self::is_ip_list( trim( $item ) ) ) {
				$out += array_flip( self::found( $key, trim( $item ), false ) );
			} elseif ( is_string( $item ) ) {
				$out += array_flip( self::ip_contexts( $item ) );
			}
		}
		return $out;
	}

	/**
	 * Get the context of a public IP list found as a key or under a key not starting a word with "ver".
	 *
	 * @param int|string $key    Parent key.
	 * @param string     $text   Key or value text.
	 * @param bool       $is_key Whether the text is the key itself.
	 *
	 * @return array
	 */
	private static function found( $key, $text, $is_key ) {
		if ( ! self::is_ip_list( $text ) ) {
			return array();
		}
		if ( $is_key ) {
			return array( '[array key]' );
		}
		return is_string( $key ) && preg_match( '/(^|[^a-z])ver/i', $key ) ? array() : array( self::key_context( $key ) );
	}

	/**
	 * Get a parent key as a context, or [list item] for a list index or a key that is not a plain name.
	 *
	 * @param int|string $key Key.
	 *
	 * @return string
	 */
	public static function key_context( $key ) {
		if ( is_int( $key ) || ctype_digit( (string) $key ) ) {
			return (int) $key >= 1000000000 ? (string) $key : '[list item]';
		}
		return preg_match( '#^[\w./-]+$#', $key ) && ! preg_match( '/\d+[._-]\d+[._-]\d/', $key ) ? $key : '[list item]';
	}

	/**
	 * Check whether a text is a comma, space or newline list of IPs and CIDRs with a public IPv4 address.
	 *
	 * @param string $text Text.
	 *
	 * @return bool
	 */
	private static function is_ip_list( $text ) {
		$public = false;
		foreach ( preg_split( '/[\s,]+/', $text, -1, PREG_SPLIT_NO_EMPTY ) as $item ) {
			$parts = explode( '/', $item, 2 );
			if ( false === filter_var( $parts[0], FILTER_VALIDATE_IP ) || ( isset( $parts[1] ) && ! ctype_digit( $parts[1] ) ) ) {
				return false;
			}
			$public = $public || false !== filter_var( $parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		return $public;
	}

	/**
	 * Get the column types of one table.
	 *
	 * @param string $table Real table name.
	 *
	 * @return array
	 */
	public function columns( $table ) {
		if ( null === $this->columns ) {
			$this->columns = array();
			foreach ( $this->schema->conn->rows( 'SELECT TABLE_NAME AS t, COLUMN_NAME AS c, DATA_TYPE AS d FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION' ) as $row ) {
				$this->columns[ $row['t'] ][ $row['c'] ] = strtolower( $row['d'] );
			}
		}
		return isset( $this->columns[ $table ] ) ? $this->columns[ $table ] : array();
	}

	/**
	 * Count the values holding a customer email or an IP by column, with email domains and group splits.
	 *
	 * @param string $table Real table name.
	 * @param int    $max   Matched values to examine per column at most, 0 for all.
	 * @param string $group Column whose values group the rows with a customer email.
	 * @param string $extra Condition on the rows to read.
	 *
	 * @return array
	 */
	public function scan( $table, $max = 0, $group = '', $extra = '' ) {
		$out  = array_fill_keys( self::PARTS, array() );
		$all  = $this->columns( $table );
		$cols = array_keys( array_intersect( $all, self::TEXT_TYPES ) );
		if ( ! $cols ) {
			return $out;
		}
		list( $tkey ) = $this->schema->info( $table );
		$no_ip        = $table === $this->schema->name( 'usermeta' );
		$allowed      = array();
		foreach ( $cols as $col ) {
			if ( in_array( $tkey . '.' . $col, $this->allow_ip, true ) ) {
				$allowed[] = $col;
			}
		}
		$ips    = $no_ip ? array() : array_values( array_diff( array_filter( $cols, array( 'WP_LMaker_Vanish_Rules', 'ip_column' ) ), $allowed ) );
		$dots   = $no_ip ? array() : array_values( array_diff( preg_grep( '/version/i', $cols, PREG_GREP_INVERT ), $ips, $allowed ) );
		$label  = (string) current( array_intersect( array( 'meta_key', 'option_name' ), array_keys( $all ) ) );
		$by_row = '' !== $label && ( in_array( $tkey, array( 'options', 'postmeta', 'termmeta', 'sitemeta' ), true ) || ! in_array( strtolower( $tkey ), WP_LMaker_Vanish_Schema_Keys::core(), true ) );
		$seen   = array_fill_keys( $cols, 0 );
		$conn   = $this->schema->conn;
		$pk     = $this->schema->pk( $table );
		$key    = 1 === count( $pk ) ? $pk[0] : null;
		$sel    = '`' . implode( '`,`', array_unique( array_merge( null === $key ? array() : array( $key ), $cols, array_filter( array( $group, $label ) ) ) ) ) . '`';
		$order  = $pk ? ' ORDER BY `' . implode( '`,`', $pk ) . '`' : '';
		$last   = null;
		$offset = 0;
		$dotted = "REGEXP '[0-9]{1,3}[.][0-9]{1,3}[.][0-9]{1,3}[.][0-9]{1,3}'";
		$likes  = array();
		foreach ( self::AT_FORMS as $form ) {
			$likes[] = $conn->quote( '%' . addcslashes( $form, '\\%_' ) . '%' );
		}
		do {
			$open = array();
			foreach ( $cols as $col ) {
				if ( ! $max || $seen[ $col ] < $max ) {
					$open[] = $col;
				}
			}
			if ( ! $open ) {
				break;
			}
			$cond = array();
			foreach ( null === $key ? $cols : $open as $col ) {
				$cond[] = "`{$col}` LIKE '%@%'";
			}
			foreach ( array_intersect( $ips, null === $key ? $cols : $open ) as $col ) {
				$cond[] = "`{$col}` <> ''";
			}
			foreach ( array_intersect( $dots, null === $key ? $cols : $open ) as $col ) {
				$cond[] = "`{$col}` {$dotted}";
			}
			foreach ( null === $key ? $cols : $open as $col ) {
				foreach ( $likes as $like ) {
					$cond[] = "`{$col}` LIKE {$like}";
				}
			}
			$where = ( '' === $extra ? '' : "{$extra} AND " ) . '(' . implode( ' OR ', $cond ) . ')';
			if ( null === $key ) {
				$sql = "SELECT {$sel} FROM `{$table}` WHERE {$where}{$order} LIMIT {$offset}," . self::BATCH;
			} else {
				$sql = "SELECT {$sel} FROM `{$table}` WHERE {$where}" . ( null === $last ? '' : " AND `{$key}` > " . $conn->quote( $last ) ) . " ORDER BY `{$key}` LIMIT " . self::BATCH;
			}
			try {
				$rows = $conn->rows( $sql );
			} catch ( RuntimeException $e ) {
				if ( ! preg_match( '/\[3699\]|regular expression match/i', $e->getMessage() ) ) {
					throw $e;
				}
				$like   = "LIKE '%.%.%.%'";
				$rows   = $conn->rows( str_replace( $dotted, $like, $sql ) );
				$dotted = $like;
			}
			foreach ( $rows as $row ) {
				$hit  = false;
				$mail = false;
				$name = '' === $group ? '' : (string) $row[ $group ];
				$skip = '' !== $label && false !== stripos( (string) $row[ $label ], 'version' );
				$free = $by_row && in_array( $tkey . ':' . $row[ $label ], $this->allow_ip, true );
				$kept = 'postmeta' === $tkey && in_array( $row[ $label ], WP_LMaker_Vanish_Rules::kept_postmeta(), true );
				foreach ( $kept ? array() : $open as $col ) {
					$value = (string) $row[ $col ];
					$ip    = ! $free && in_array( $col, $ips, true );
					$dot   = ! $skip && ! $free && in_array( $col, $dots, true ) ? self::ip_contexts( $value ) : array();
					if ( ( $max && $seen[ $col ] >= $max ) || ( false === strpos( preg_replace( self::at(), '@', $value ), '@' ) && ! ( $ip && '' !== $value ) && ! $dot ) ) {
						continue;
					}
					++$seen[ $col ];
					$domains = $this->customer_domains( $value );
					if ( $domains ) {
						$mail = true;
						self::bump( $out['emails'], $col );
						foreach ( $domains as $domain ) {
							self::bump( $out['domains'][ $col ], $domain );
						}
						if ( '' !== $group ) {
							self::bump( $out['by_group'][ $col ], $name );
						}
					}
					if ( $dot || ( $ip && self::has_ip( $value ) ) ) {
						$hit   = true;
						$where = '' === $label ? $col : self::key_context( (string) $row[ $label ] );
						self::bump( $out['ips'], $col );
						if ( '' !== $label ) {
							self::bump( $out['ip_rows'][ $col ], self::key_context( (string) $row[ $label ] ) );
						}
						foreach ( $dot ? $dot : array( false === filter_var( trim( $value ), FILTER_VALIDATE_IP ) ? '[list item]' : '[whole value]' ) as $context ) {
							self::bump( $out['ip_context'][ $where ], $context );
						}
					}
				}
				if ( ( $hit || $mail ) && '' !== $group ) {
					self::bump( $out['groups'], $name );
				}
				$last = null === $key ? null : $row[ $key ];
			}
			$n       = count( $rows );
			$offset += $n;
		} while ( self::BATCH === $n );
		return $out;
	}

	/**
	 * Add one to a count by name.
	 *
	 * @param array|null $counts Counts by name.
	 * @param string     $name   Name.
	 */
	private static function bump( &$counts, $name ) {
		$counts[ $name ] = 1 + ( isset( $counts[ $name ] ) ? $counts[ $name ] : 0 );
	}

	/**
	 * Format counts by name as "name n, name n", largest first.
	 *
	 * @param array $counts Counts by name.
	 *
	 * @return string
	 */
	private static function listing( array $counts ) {
		ksort( $counts );
		arsort( $counts );
		$out = array();
		foreach ( $counts as $name => $n ) {
			$out[] = $name . ' ' . $n;
		}
		return implode( ', ', $out );
	}

	/**
	 * Get one count line per column of every table that holds customer emails or IPs.
	 *
	 * @return array
	 */
	public function hits() {
		$out = array();
		foreach ( $this->schema->tables() as $table ) {
			list( $key, , $prefixed ) = $this->schema->info( $table );
			$found                    = $this->scan( $table, 0, $prefixed && 'posts' === $key ? 'post_type' : '' );
			foreach ( $found['emails'] as $col => $n ) {
				$types = 'post_content' === $col && isset( $found['by_group'][ $col ] ) ? ' by post type: ' . self::listing( $found['by_group'][ $col ] ) : '';
				$out[] = sprintf( '%s.%s: %d emails (%s)%s', $table, $col, $n, self::listing( $found['domains'][ $col ] ), $types );
			}
			foreach ( $found['ips'] as $col => $n ) {
				$rows  = isset( $found['ip_rows'][ $col ] ) ? ' (' . self::listing( $found['ip_rows'][ $col ] ) . ')' : '';
				$out[] = sprintf( '%s.%s: %d IPs%s', $table, $col, $n, $rows );
			}
		}
		return $out;
	}
}
