<?php
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Stream a plan to STDOUT as SQL.
 */
class WP_LMaker_Vanish_Stream {

	/**
	 * Schema.
	 *
	 * @var WP_LMaker_Vanish_Schema
	 */
	private $schema;

	/**
	 * Whether to use mysqldump-php.
	 *
	 * @var bool
	 */
	private $compat_mode;

	/**
	 * Output handle.
	 *
	 * @var resource
	 */
	private $out;

	/**
	 * Extra mysqldump flags supported by the local binary.
	 *
	 * @var array|null
	 */
	private $extra = null;

	/**
	 * Set the schema and engine.
	 *
	 * @param WP_LMaker_Vanish_Schema $schema      Schema.
	 * @param bool                    $compat_mode Use mysqldump-php.
	 * @param resource|null           $out         Output handle, STDOUT when null.
	 */
	public function __construct( $schema, $compat_mode, $out = null ) {
		$this->schema      = $schema;
		$this->compat_mode = $compat_mode;
		$this->out         = null === $out ? STDOUT : $out;
	}

	/**
	 * Dump every planned table to the output.
	 *
	 * @param array $entries Plan.
	 *
	 * @throws RuntimeException When a dump fails.
	 */
	public function emit( array $entries ) {
		fwrite( $this->out, "SET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite
		if ( $this->compat_mode ) {
			$this->emit_php( $entries );
		} else {
			foreach ( $entries as $table => $entry ) {
				foreach ( $this->conditions( $entry ) as $i => $where ) {
					$this->run( $table, $where, 0 < $i );
				}
			}
		}
		fwrite( $this->out, "SET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite
	}

	/**
	 * Get the WHERE conditions of an entry.
	 *
	 * @param array $entry Entry.
	 *
	 * @return array One condition per dump call; a null condition means structure only.
	 */
	private function conditions( array $entry ) {
		if ( 'keys' !== $entry['mode'] || empty( $entry['values'] ) ) {
			return array( WP_LMaker_Vanish_Planner::where( $entry, $this->schema->conn ) );
		}
		$out = array();
		foreach ( $this->schema->conn->chunks( $entry['values'], 30000 ) as $chunk ) {
			$out = array_merge( $out, $this->split( $entry['column'], $chunk, $entry['filter'] ) );
		}
		return $out;
	}

	/**
	 * Build IN conditions from literals, halving any that is too long for the shell.
	 *
	 * @param string $column Column.
	 * @param array  $chunk  SQL literals.
	 * @param string $filter Extra condition.
	 *
	 * @return array
	 */
	private function split( $column, array $chunk, $filter ) {
		$where = WP_LMaker_Vanish_Planner::in_where( $column, implode( ',', $chunk ), $filter );
		if ( strlen( escapeshellarg( $where ) ) <= 100000 || count( $chunk ) < 2 ) {
			return array( $where );
		}
		$half = (int) ceil( count( $chunk ) / 2 );
		return array_merge( $this->split( $column, array_slice( $chunk, 0, $half ), $filter ), $this->split( $column, array_slice( $chunk, $half ), $filter ) );
	}

	/**
	 * Run one mysqldump call into STDOUT.
	 *
	 * @param string      $table     Real table name.
	 * @param string|null $where     Condition, empty for all rows, null for structure only.
	 * @param bool        $no_create Skip the CREATE TABLE.
	 *
	 * @throws RuntimeException When mysqldump fails.
	 */
	private function run( $table, $where, $no_create ) {
		list( $host, $port, $socket ) = WP_LMaker_Vanish_Connection::parse_host( DB_HOST );
		$cmd                          = 'mysqldump --no-defaults --single-transaction --quick --skip-lock-tables --no-tablespaces --skip-triggers --default-character-set=utf8mb4';
		foreach ( $this->extra_flags() as $flag ) {
			$cmd .= ' ' . $flag;
		}
		$cmd .= ' --host=' . escapeshellarg( $host ) . ' --user=' . escapeshellarg( DB_USER );
		if ( $port ) {
			$cmd .= ' --port=' . (int) $port;
		}
		if ( $socket ) {
			$cmd .= ' --socket=' . escapeshellarg( $socket );
		}
		if ( null === $where ) {
			$cmd .= ' --no-data';
		} elseif ( '' !== $where ) {
			$cmd .= ' --where=' . escapeshellarg( $where );
		}
		if ( $no_create ) {
			$cmd .= ' --no-create-info';
		}
		$cmd .= ' ' . escapeshellarg( DB_NAME ) . ' ' . escapeshellarg( $table );
		if ( strlen( $cmd ) > 120000 ) {
			throw new RuntimeException( "mysqldump command for {$table} is too long" );
		}
		$env  = array_merge(
			$_ENV,
			array(
				'MYSQL_PWD' => DB_PASSWORD,
				'PATH'      => getenv( 'PATH' ) ? getenv( 'PATH' ) : '/usr/local/bin:/usr/bin:/bin',
			)
		);
		$proc = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open
			$cmd,
			array(
				1 => STDOUT,
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			null,
			$env
		);
		if ( ! is_resource( $proc ) ) {
			throw new RuntimeException( 'cannot start mysqldump' );
		}
		$err = stream_get_contents( $pipes[2] );
		fclose( $pipes[2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$rc = proc_close( $proc );
		if ( stream_get_meta_data( STDOUT )['seekable'] ) {
			fseek( STDOUT, 0, SEEK_END ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fseek
		}
		if ( 0 !== $rc ) {
			$line = trim( strtok( $err, "\n" ) );
			$cut  = strpos( $line, ' WHERE ' );
			if ( false !== $cut ) {
				$line = substr( $line, 0, $cut );
			}
			throw new RuntimeException( "mysqldump failed on {$table} (exit {$rc}): " . substr( $line, 0, 200 ) . ' - try --compat-mode if mysqldump is missing' );
		}
	}

	/**
	 * Get the optional mysqldump flags the local binary supports.
	 *
	 * @return array
	 */
	private function extra_flags() {
		if ( null === $this->extra ) {
			$help        = (string) shell_exec( 'mysqldump --help 2>/dev/null' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec
			$this->extra = array();
			if ( false !== strpos( $help, 'set-gtid-purged' ) ) {
				$this->extra[] = '--set-gtid-purged=OFF';
			}
			if ( false !== strpos( $help, 'column-statistics' ) ) {
				$this->extra[] = '--column-statistics=0';
			}
		}
		return $this->extra;
	}

	/**
	 * Dump every planned table with mysqldump-php over one connection, or over `$wpdb` on VIP.
	 *
	 * @param array $entries Plan.
	 */
	private function emit_php( array $entries ) {
		$wpdb = $this->schema->conn instanceof WP_LMaker_Vanish_Wpdb_Connection;
		if ( $wpdb ) {
			require_once dirname( __DIR__ ) . '/class-pdo-wp.php';
		} elseif ( ! extension_loaded( 'pdo_mysql' ) ) {
			throw new RuntimeException( 'pdo_mysql is not available; use the mysqldump binary instead of --compat-mode.' );
		} elseif ( ! class_exists( 'PDO_WP', false ) ) {
			require_once __DIR__ . '/class-wp-lmaker-vanish-pdo.php';
		}
		require_once dirname( __DIR__ ) . '/vendor/mysqldump-php/src/Ifsnop/Mysqldump/Mysqldump.php';
		list( $host, $port, $socket ) = WP_LMaker_Vanish_Connection::parse_host( DB_HOST );
		$dsn                          = 'mysql:' . ( $socket ? 'unix_socket=' . $socket : 'host=' . $host . ( $port ? ';port=' . $port : '' ) ) . ';dbname=' . ( $wpdb ? $this->schema->conn->value( 'SELECT DATABASE()' ) : DB_NAME );
		$wheres                       = array();
		$nodata                       = array();
		foreach ( $entries as $table => $entry ) {
			$where = WP_LMaker_Vanish_Planner::where( $entry, $this->schema->conn );
			if ( null === $where ) {
				$nodata[] = $table;
			} elseif ( '' !== $where ) {
				$wheres[ $table ] = $where;
			}
		}
		$dump = new Ifsnop\Mysqldump\Mysqldump(
			$dsn,
			DB_USER,
			DB_PASSWORD,
			array(
				'include-tables'        => array_keys( $entries ),
				'init_commands'         => array( 'SET SESSION TRANSACTION READ ONLY' ),
				'no-data'               => $nodata,
				'single-transaction'    => true,
				'lock-tables'           => false,
				'add-locks'             => true,
				'add-drop-table'        => true,
				'skip-triggers'         => true,
				'default-character-set' => 'utf8mb4',
			)
		);
		$dump->setTableWheres( $wheres );
		if ( STDOUT === $this->out ) {
			$dump->start( 'php://stdout' );
			return;
		}
		$tmp = tempnam( get_temp_dir(), 'wplm' ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_tempnam
		try {
			$dump->start( $tmp );
			$in     = fopen( $tmp, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$copied = stream_copy_to_stream( $in, $this->out );
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			if ( false === $copied ) {
				throw new RuntimeException( 'cannot copy the dump from the temp file' );
			}
		} finally {
			wp_delete_file( $tmp );
		}
	}
}

// phpcs:enable
