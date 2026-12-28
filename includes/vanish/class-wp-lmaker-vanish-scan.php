<?php
/**
 * Evidence and draft manifest of wp vanish scan.
 */
class WP_LMaker_Vanish_Scan {

	const SAMPLE = 20000;

	/**
	 * Build the scan output from a built plan.
	 *
	 * @param WP_LMaker_Vanish_Planner $planner  Planner after plan().
	 * @param WP_LMaker_Vanish_Values  $values   Value scanner of the same schema.
	 * @param string                   $engine   Engine version.
	 * @param callable|null            $progress Progress line callback.
	 *
	 * @return array
	 */
	public static function report( $planner, $values, $engine, $progress = null ) {
		$schema   = $planner->schema;
		$manifest = $planner->manifest;
		$infos    = $schema->infos();
		$tables   = array();
		$drafts   = array();
		$meta     = array(
			'postmeta' => array(),
			'usermeta' => array(),
			'termmeta' => array(),
			'sitemeta' => array(),
		);
		$options  = array();
		$types    = array();
		foreach ( $infos as $i => $info ) {
			if ( $progress ) {
				call_user_func( $progress, sprintf( 'Scanning %s (%d/%d)', $info['table'], $i + 1, count( $infos ) ) );
			}
			$group = self::group( $info );
			$found = in_array( $info['table'], $planner->unlisted, true ) ? $values->scan( $info['table'], self::SAMPLE ) : self::exported( $planner, $values, $info['table'], $group );
			if ( 'option_name' === $group ) {
				$options = self::sum( $options, $found['groups'] );
			} elseif ( 'post_type' === $group ) {
				$types = self::sum( $types, isset( $found['by_group']['post_content'] ) ? $found['by_group']['post_content'] : array() );
			} elseif ( '' !== $group ) {
				$meta[ $info['key'] ] = self::sum( $meta[ $info['key'] ], $found['groups'] );
			}
			$row = self::evidence( $info, $planner, $values->columns( $info['table'] ), $found );
			if ( 'open' === $row['owner'] || ( ! empty( $row['conflict'] ) && 'none' === $row['draft'] ) ) {
				$drafts[ $info['key'] ][] = array( $row['draft'], $row['reason'] );
			}
			$row['emails']            = (object) $row['emails'];
			$row['email_domains']     = (object) $found['domains'];
			$row['ips']               = (object) $row['ips'];
			$row['ip_context']        = (object) $found['ip_context'];
			$tables[ $info['table'] ] = $row;
		}
		return array(
			'draft'      => self::draft( $manifest, $schema, $values, $engine, count( $infos ), $drafts, $meta, $options ),
			'tables'     => (object) $tables,
			'post_types' => (object) self::post_types( $planner, $types ),
			'meta_keys'  => array_map( array( __CLASS__, 'labels' ), $meta ),
			'options'    => self::labels( $options ),
			'drops'      => self::drops( $planner, $values ),
			'staff'      => (object) array_map( 'count', $schema->staff() ),
		);
	}

	/**
	 * Get the column that groups the rows of a table.
	 *
	 * @param array $info Table info row.
	 *
	 * @return string
	 */
	private static function group( array $info ) {
		$groups = array(
			'options'  => 'option_name',
			'postmeta' => 'meta_key',
			'usermeta' => 'meta_key',
			'termmeta' => 'meta_key',
			'sitemeta' => 'meta_key',
			'posts'    => 'post_type',
		);
		return $info['prefixed'] && isset( $groups[ $info['key'] ] ) ? $groups[ $info['key'] ] : '';
	}

	/**
	 * Scan the rows of a table the export includes, grouped by one column.
	 *
	 * @param WP_LMaker_Vanish_Planner $planner Planner after plan().
	 * @param WP_LMaker_Vanish_Values  $values  Value scanner.
	 * @param string                   $table   Real table name.
	 * @param string                   $group   Column whose values group the email rows.
	 *
	 * @return array
	 */
	private static function exported( $planner, $values, $table, $group ) {
		$found = array_fill_keys( WP_LMaker_Vanish_Values::PARTS, array() );
		foreach ( self::wheres( $planner, $planner->entries[ $table ] ) as $where ) {
			foreach ( $values->scan( $table, 0, $group, $where ) as $part => $counts ) {
				$found[ $part ] = self::sum( $found[ $part ], $counts );
			}
		}
		return $found;
	}

	/**
	 * Get the WHERE conditions that read the rows of a plan entry.
	 *
	 * @param WP_LMaker_Vanish_Planner $planner Planner after plan().
	 * @param array                    $entry   Plan entry.
	 *
	 * @return array
	 */
	private static function wheres( $planner, array $entry ) {
		$wheres = array( WP_LMaker_Vanish_Planner::where( $entry, $planner->conn ) );
		if ( 'keys' === $entry['mode'] && $entry['values'] ) {
			$wheres = array();
			foreach ( $planner->conn->chunks( $entry['values'] ) as $chunk ) {
				$wheres[] = WP_LMaker_Vanish_Planner::in_where( $entry['column'], implode( ',', $chunk ), $entry['filter'] );
			}
		}
		return array_filter( $wheres, 'is_string' );
	}

	/**
	 * Count the rows and hit rows each manifest drop removes.
	 *
	 * @param WP_LMaker_Vanish_Planner $planner Planner after plan().
	 * @param WP_LMaker_Vanish_Values  $values  Value scanner.
	 *
	 * @return array
	 *
	 * @throws RuntimeException When a table filter lacks a drop pattern.
	 */
	private static function drops( $planner, $values ) {
		$out = array();
		foreach ( $planner->manifest->drop_meta_keys + array( 'options' => $planner->manifest->drop_options ) as $key => $patterns ) {
			$out[ $key ] = array_fill_keys(
				$patterns,
				array(
					'rows' => 0,
					'hits' => 0,
				)
			);
		}
		foreach ( $planner->schema->infos() as $info ) {
			if ( ! $info['prefixed'] || ! isset( $out[ $info['key'] ], $planner->entries[ $info['table'] ]['filter'] ) ) {
				continue;
			}
			$column = self::group( $info );
			$entry  = $planner->entries[ $info['table'] ];
			$nots   = array();
			foreach ( array_keys( $out[ $info['key'] ] ) as $pattern ) {
				$nots[ $pattern ] = $planner->not_like( $column, array( (string) $pattern ) );
			}
			foreach ( $nots as $pattern => $not ) {
				$filter = str_replace( $not, "`{$column}` LIKE " . $planner->conn->quote( (string) $pattern ), $entry['filter'], $n );
				if ( ! $n ) {
					throw new RuntimeException( "drops.{$info['key']}: {$info['table']} has no filter for {$pattern}" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				}
				$filter = str_replace( array_diff( $nots, array( $not ) ), '1=1', $filter );
				$filter = str_replace( $planner->or_kept(), str_replace( ' OR ', ' AND NOT ', $planner->or_kept() ), $filter );
				foreach ( self::wheres( $planner, array_merge( $entry, array( 'filter' => $filter ) ) ) as $where ) {
					$out[ $info['key'] ][ $pattern ]['rows'] += (int) $planner->conn->value( "SELECT COUNT(*) FROM `{$info['table']}` WHERE {$where}" );
					$found                                    = $values->scan( $info['table'], 0, $column, $where );
					$out[ $info['key'] ][ $pattern ]['hits'] += array_sum( $found['groups'] );
				}
			}
		}
		return array_map(
			function ( $patterns ) {
				return (object) $patterns;
			},
			$out
		);
	}

	/**
	 * Build the evidence row of one table, with its draft rule.
	 *
	 * @param array                    $info    Table info row.
	 * @param WP_LMaker_Vanish_Planner $planner Planner after plan().
	 * @param array                    $types   Column types by name.
	 * @param array                    $found   Value scan counts.
	 *
	 * @return array
	 */
	private static function evidence( array $info, $planner, array $types, array $found ) {
		$cols = array_map( 'strval', array_keys( $types ) );
		$row  = array(
			'key'          => $info['key'],
			'blog'         => $info['blog'],
			'rows'         => (int) $planner->conn->value( "SELECT COUNT(*) FROM `{$info['table']}`" ),
			'owner'        => 'rule',
			'pii_columns'  => array_values( array_filter( $cols, array( 'WP_LMaker_Vanish_Rules', 'pii_column' ) ) ),
			'emails'       => $found['emails'],
			'ips'          => $found['ips'],
			'user_columns' => array_values( preg_grep( '/^(user_id|\w+_user_id|author)$/i', $cols ) ),
			'post_columns' => array_values( preg_grep( in_array( 'post_type', $cols, true ) ? '/^(post_id|object_id)$/i' : '/^post_id$/i', $cols ) ),
			'draft'        => '',
			'reason'       => 'general rule',
		);
		if ( isset( $planner->manifest->tables[ $info['key'] ] ) ) {
			$entry         = $planner->manifest->tables[ $info['key'] ];
			$row['owner']  = 'manifest';
			$row['draft']  = $entry['mode'] . ( isset( $entry['column'] ) ? ':' . $entry['column'] : '' );
			$row['reason'] = isset( $planner->manifest->notes[ $info['key'] ] ) ? $planner->manifest->notes[ $info['key'] ] : 'manifest entry';
			$hits          = array_keys( $found['emails'] + $found['ips'] );
			if ( $hits ) {
				$row['conflict'] = true;
				$row['reason']   = 'manifest ' . $entry['mode'] . ', but customer emails or IPs in ' . implode( ', ', $hits );
				$row['draft']    = 'full' === $entry['mode'] ? 'none' : $row['draft'];
			}
			return $row;
		}
		if ( ! in_array( $info['table'], $planner->unlisted, true ) ) {
			return $row;
		}
		$row['owner'] = 'open';
		$hits         = array_keys( $found['emails'] + $found['ips'] );
		if ( $row['pii_columns'] ) {
			list( $row['draft'], $row['reason'] ) = array( 'none', 'PII column ' . implode( ', ', $row['pii_columns'] ) );
		} elseif ( $hits ) {
			list( $row['draft'], $row['reason'] ) = array( 'none', 'customer emails or IPs in ' . implode( ', ', $hits ) );
		} elseif ( $row['user_columns'] ) {
			list( $row['draft'], $row['reason'] ) = array( 'users:' . $row['user_columns'][0], 'user column ' . $row['user_columns'][0] );
		} elseif ( $row['post_columns'] ) {
			list( $row['draft'], $row['reason'] ) = array( 'posts:' . $row['post_columns'][0], 'post column ' . $row['post_columns'][0] );
		} else {
			list( $row['draft'], $row['reason'] ) = array( 'full', 'no PII column, email or IP' );
		}
		return $row;
	}

	/**
	 * Build the draft manifest.
	 *
	 * @param WP_LMaker_Vanish_Manifest $manifest Manifest the draft starts from.
	 * @param WP_LMaker_Vanish_Schema   $schema   Schema.
	 * @param WP_LMaker_Vanish_Values   $values   Value scanner.
	 * @param string                    $engine   Engine version.
	 * @param int                       $count    Table count.
	 * @param array                     $drafts   Draft rule and reason lists by open key.
	 * @param array                     $meta     Customer email row counts by meta table and meta key.
	 * @param array                     $options  Customer email row counts by option name.
	 *
	 * @return array
	 */
	private static function draft( $manifest, $schema, $values, $engine, $count, array $drafts, array $meta, array $options ) {
		$tables = $manifest->tables;
		$notes  = $manifest->notes;
		foreach ( $drafts as $key => $list ) {
			$rules = array_values( array_unique( array_column( $list, 0 ) ) );
			$rule  = 1 === count( $rules ) ? $rules[0] : 'none';
			$parts = explode( ':', $rule, 2 );
			$entry = array( 'mode' => $parts[0] );
			if ( isset( $parts[1] ) ) {
				$entry['column'] = $parts[1];
			}
			$tables[ $key ] = $entry;
			$notes[ $key ]  = 1 === count( $rules ) ? $list[0][1] : 'blogs differ: ' . implode( ', ', $rules );
		}
		$host = $manifest->host;
		if ( '' === $host ) {
			$host = defined( 'VIP_GO_ENV' ) ? 'vip' : 'saucal';
			if ( 'saucal' === $host ) {
				$notes['host'] = 'Host not detected: set kinsta, pressable or saucal.';
			}
		}
		$project = $manifest->project;
		if ( '' === $project ) {
			$home    = $values->site_hosts( 'home' );
			$project = $home ? explode( '.', $home[0] )[0] : '';
			$project = '' === $project ? 'site' : $project;
		}
		$drop_meta = $manifest->drop_meta_keys;
		foreach ( $meta as $table => $counts ) {
			$drop_meta[ $table ] = self::merge( $drop_meta[ $table ], array_map( array( __CLASS__, 'like' ), array_keys( $counts ) ) );
		}
		return array(
			'version'             => 1,
			'project'             => $project,
			'host'                => $host,
			'scan'                => array(
				'at'     => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'engine' => $engine,
				'tables' => $count,
			),
			'tables'              => (object) $tables,
			'drop_post_types'     => $manifest->drop_post_types,
			'drop_options'        => self::merge( $manifest->drop_options, array_map( array( __CLASS__, 'like' ), array_keys( $options ) ) ),
			'drop_meta_keys'      => $drop_meta,
			'allow_emails'        => $manifest->allow_emails,
			'allow_email_domains' => $manifest->allow_email_domains,
			'allow_ip_keys'       => $manifest->allow_ip_keys,
			'notes'               => (object) $notes,
		);
	}

	/**
	 * Count the posts, by non-staff, role-less and deleted authors, and the exported posts with emails per post type.
	 *
	 * @param WP_LMaker_Vanish_Planner $planner Planner after plan().
	 * @param array                    $emails  Exported posts with a customer email by post type.
	 *
	 * @return array
	 */
	private static function post_types( $planner, array $emails ) {
		$out      = array();
		$roleless = $planner->roleless ? 'post_author IN (' . implode( ',', $planner->roleless ) . ')' : '0';
		foreach ( $planner->schema->blog_ids() as $blog ) {
			foreach ( $planner->conn->rows( 'SELECT post_type AS t, COUNT(*) AS n, SUM(post_author <> 0 AND post_author NOT IN (SELECT ID FROM `' . $planner->schema->name( 'users' ) . '`)) AS d, SUM(' . $roleless . ') AS r, SUM(' . $planner->not_staff_author() . ') AS s FROM `' . $planner->schema->name( 'posts', $blog ) . '` GROUP BY post_type' ) as $row ) {
				$type         = (string) $row['t'];
				$prev         = isset( $out[ $type ] ) ? $out[ $type ] : array(
					'posts'             => 0,
					'non_staff_authors' => 0,
					'deleted_authors'   => 0,
					'roleless_authors'  => 0,
				);
				$out[ $type ] = array(
					'posts'             => $prev['posts'] + (int) $row['n'],
					'non_staff_authors' => $prev['non_staff_authors'] + (int) $row['s'],
					'deleted_authors'   => $prev['deleted_authors'] + (int) $row['d'],
					'roleless_authors'  => $prev['roleless_authors'] + (int) $row['r'],
					'emails'            => isset( $emails[ $type ] ) ? $emails[ $type ] : 0,
				);
			}
		}
		return $out;
	}

	/**
	 * Add counts by name, nested counts included.
	 *
	 * @param array $sum    Counts so far.
	 * @param array $counts Counts to add.
	 *
	 * @return array
	 */
	private static function sum( array $sum, array $counts ) {
		foreach ( $counts as $name => $n ) {
			$prev         = isset( $sum[ $name ] ) ? $sum[ $name ] : ( is_array( $n ) ? array() : 0 );
			$sum[ $name ] = is_array( $n ) ? self::sum( $prev, $n ) : $n + $prev;
		}
		return $sum;
	}

	/**
	 * Add up counts by option name or meta key under their key_context() labels.
	 *
	 * @param array $counts Counts by name.
	 *
	 * @return object
	 */
	private static function labels( array $counts ) {
		$out = array();
		foreach ( $counts as $name => $n ) {
			$label         = WP_LMaker_Vanish_Values::key_context( (string) $name );
			$out[ $label ] = $n + ( isset( $out[ $label ] ) ? $out[ $label ] : 0 );
		}
		return (object) $out;
	}

	/**
	 * Merge two string lists without duplicates.
	 *
	 * @param array $items Strings.
	 * @param array $added Strings to add.
	 *
	 * @return array
	 */
	private static function merge( array $items, array $added ) {
		return array_values( array_unique( array_merge( $items, $added ) ) );
	}

	/**
	 * Escape a name as an exact SQL LIKE pattern.
	 *
	 * @param string $name Name.
	 *
	 * @return string
	 */
	public static function like( $name ) {
		return addcslashes( (string) $name, '\\%_' );
	}
}
