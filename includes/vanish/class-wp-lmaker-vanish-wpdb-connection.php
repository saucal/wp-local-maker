<?php
/**
 * Read-only session over the WordPress `$wpdb` on VIP.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
class WP_LMaker_Vanish_Wpdb_Connection extends WP_LMaker_Vanish_Connection {

	/**
	 * Use `$wpdb`, read from the primary and try a READ ONLY session.
	 *
	 * @param string|null $dbname Database name; must be null.
	 *
	 * @throws RuntimeException When a database name is given.
	 *
	 * @return WP_LMaker_Vanish_Wpdb_Connection
	 */
	public static function wpdb( $dbname = null ) {
		global $wpdb;
		if ( null !== $dbname ) {
			throw new RuntimeException( '--dbname is not supported on VIP.' );
		}
		$wpdb->suppress_errors( true );
		if ( is_a( $wpdb, 'hyperdb' ) ) {
			if ( is_callable( array( $wpdb, 'send_reads_to_masters' ) ) ) {
				$wpdb->send_reads_to_masters();
			} else {
				$wpdb->add_callback( array( __CLASS__, 'use_master' ) );
			}
		}
		$conn = new self( null );
		try {
			$conn->exec( 'SET SESSION TRANSACTION READ ONLY' );
		} catch ( RuntimeException $e ) {
			fwrite( STDERR, 'Warning: READ ONLY session refused: ' . $e->getMessage() . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite
		}
		return $conn;
	}

	/**
	 * Send every HyperDB query to the primary.
	 *
	 * @return array
	 */
	public static function use_master() {
		return array( 'use_master' => true );
	}

	/**
	 * Run a statement.
	 *
	 * @param string $sql SQL.
	 *
	 * @throws RuntimeException When the statement fails.
	 *
	 * @return int|bool
	 */
	public function exec( $sql ) {
		global $wpdb;
		$result = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( false === $result ) {
			throw self::failure( $wpdb->last_error, $sql );
		}
		return $result;
	}

	/**
	 * Get every row as an associative array.
	 *
	 * @param string $sql SQL.
	 *
	 * @throws RuntimeException When the query fails.
	 *
	 * @return array
	 */
	public function rows( $sql ) {
		global $wpdb;
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( '' !== (string) $wpdb->last_error ) {
			throw self::failure( $wpdb->last_error, $sql );
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Quote a string literal.
	 *
	 * @param string $value Value.
	 *
	 * @return string
	 */
	public function quote( $value ) {
		global $wpdb;
		return "'" . $wpdb->remove_placeholder_escape( $wpdb->_real_escape( (string) $value ) ) . "'";
	}
}
// phpcs:enable
