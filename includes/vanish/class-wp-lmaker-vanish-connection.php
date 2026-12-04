<?php
/**
 * Read-only MySQL session built from the wp-config constants.
 */
// phpcs:disable WordPress.DB.RestrictedFunctions, WordPress.Security.EscapeOutput.ExceptionNotEscaped
class WP_LMaker_Vanish_Connection {

	/**
	 * Open mysqli link.
	 *
	 * @var mysqli
	 */
	private $link;

	/**
	 * Wrap an open link.
	 *
	 * @param mysqli $link Open link.
	 */
	public function __construct( $link ) {
		$this->link = $link;
	}

	/**
	 * Open a READ ONLY session: mysqli with one snapshot, or `$wpdb` on VIP.
	 *
	 * @param string|null $dbname Database name, DB_NAME when null.
	 *
	 * @throws RuntimeException When the connection or the read-only mode fails.
	 *
	 * @return WP_LMaker_Vanish_Connection
	 */
	public static function open( $dbname = null ) {
		if ( defined( 'VIP_GO_ENV' ) ) {
			return WP_LMaker_Vanish_Wpdb_Connection::wpdb( $dbname );
		}
		mysqli_report( MYSQLI_REPORT_OFF );
		list( $host, $port, $socket ) = self::parse_host( DB_HOST );
		$link                         = mysqli_init();
		if ( ! @mysqli_real_connect( $link, $host, DB_USER, DB_PASSWORD, null === $dbname ? DB_NAME : $dbname, (int) $port, $socket ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			throw new RuntimeException( 'connect: ' . mysqli_connect_error() );
		}
		mysqli_set_charset( $link, 'utf8mb4' );
		$conn = new self( $link );
		$conn->exec( 'SET SESSION TRANSACTION READ ONLY' );
		$conn->exec( 'START TRANSACTION WITH CONSISTENT SNAPSHOT' );
		return $conn;
	}

	/**
	 * Split DB_HOST into host, port and socket.
	 *
	 * @param string $host DB_HOST value.
	 *
	 * @return array
	 */
	public static function parse_host( $host ) {
		$port   = null;
		$socket = null;
		if ( preg_match( '/^(.*):(\d+)$/', $host, $m ) ) {
			$host = $m[1];
			$port = (int) $m[2];
		} elseif ( preg_match( '/^(.*?):(\/.+)$/', $host, $m ) ) {
			$host   = $m[1];
			$socket = $m[2];
		}
		return array( '' === $host ? 'localhost' : $host, $port, $socket );
	}

	/**
	 * Run a statement.
	 *
	 * @param string $sql SQL.
	 *
	 * @throws RuntimeException When the statement fails.
	 *
	 * @return mysqli_result|bool
	 */
	public function exec( $sql ) {
		$result = mysqli_query( $this->link, $sql );
		if ( false === $result ) {
			throw self::failure( '[' . mysqli_errno( $this->link ) . '] ' . mysqli_error( $this->link ), $sql );
		}
		return $result;
	}

	/**
	 * Build a query error without the SQL text near the error.
	 *
	 * @param string $error Database error.
	 * @param string $sql   SQL.
	 *
	 * @return RuntimeException
	 */
	protected static function failure( $error, $sql ) {
		$near = strpos( $error, " near '" );
		return new RuntimeException( ( false === $near ? $error : substr( $error, 0, $near ) ) . ' [' . strtok( ltrim( $sql ), ' ' ) . ']' );
	}

	/**
	 * Get every row as an associative array.
	 *
	 * @param string $sql SQL.
	 *
	 * @return array
	 */
	public function rows( $sql ) {
		$result = $this->exec( $sql );
		$out    = array();
		while ( true ) {
			$row = mysqli_fetch_assoc( $result );
			if ( ! $row ) {
				break;
			}
			$out[] = $row;
		}
		mysqli_free_result( $result );
		return $out;
	}

	/**
	 * Get the first column of every row.
	 *
	 * @param string $sql SQL.
	 *
	 * @return array
	 */
	public function col( $sql ) {
		$out = array();
		foreach ( $this->rows( $sql ) as $row ) {
			$out[] = reset( $row );
		}
		return $out;
	}

	/**
	 * Get the first column of the first row.
	 *
	 * @param string $sql SQL.
	 *
	 * @return string|null
	 */
	public function value( $sql ) {
		$col = $this->col( $sql );
		return $col ? $col[0] : null;
	}

	/**
	 * Quote a string literal.
	 *
	 * @param string $value Value.
	 *
	 * @return string
	 */
	public function quote( $value ) {
		return "'" . mysqli_real_escape_string( $this->link, (string) $value ) . "'";
	}

	/**
	 * Get a value as an SQL literal.
	 *
	 * @param mixed $value Value.
	 *
	 * @return string
	 */
	public function literal( $value ) {
		return ( is_int( $value ) || (string) (int) $value === (string) $value ) ? (string) $value : $this->quote( $value );
	}

	/**
	 * Get a comma-separated list of literals.
	 *
	 * @param array $values Values.
	 *
	 * @return string
	 */
	public function in_list( array $values ) {
		return implode( ',', array_map( array( $this, 'literal' ), $values ) );
	}

	/**
	 * Split values into literal lists no longer than a byte budget.
	 *
	 * @param array $values Values.
	 * @param int   $max    Maximum bytes per chunk.
	 *
	 * @return array
	 */
	public function chunks( array $values, $max = 60000 ) {
		$out = array();
		$cur = array();
		$len = 0;
		foreach ( $values as $value ) {
			$item = $this->literal( $value );
			if ( $cur && $len + strlen( $item ) + 1 > $max ) {
				$out[] = $cur;
				$cur   = array();
				$len   = 0;
			}
			$cur[] = $item;
			$len  += strlen( $item ) + 1;
		}
		if ( $cur ) {
			$out[] = $cur;
		}
		return $out;
	}
}
// phpcs:enable
