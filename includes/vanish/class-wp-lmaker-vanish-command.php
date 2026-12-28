<?php
/**
 * Read-only PII-free exports.
 */
class WP_LMaker_Vanish_Command extends WP_LMaker_CLI_Command_Base {

	/**
	 * Export a PII-free copy of the database without writing to it.
	 *
	 * ## OPTIONS
	 *
	 * [<file>]
	 * : Only '-' (STDOUT) is accepted; none on VIP, which prints the URL of a file in uploads/wplm.
	 *
	 * [--manifest=<path>]
	 * : Site manifest file.
	 *
	 * [--manifest-json=<base64>]
	 * : Site manifest as base64 JSON, instead of --manifest.
	 *
	 * [--compat-mode]
	 * : Dump with the bundled mysqldump-php instead of the mysqldump binary; always on VIP.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function export( $args, $assoc_args ) {
		self::refuse_loaded_wordpress();
		$vip = defined( 'VIP_GO_ENV' );
		if ( $vip && $args ) {
			WP_CLI::error( 'On VIP, wp vanish export writes to uploads/wplm: pass no file.' );
		}
		if ( ! $vip && ( empty( $args[0] ) || '-' !== $args[0] ) ) {
			WP_CLI::error( "wp vanish export writes to STDOUT only: pass '-'." );
		}
		$violations = array();
		try {
			if ( $vip ) {
				self::delete_upload();
			}
			self::load();
			$manifest = self::manifest( $assoc_args );
			$conn     = WP_LMaker_Vanish_Connection::open();
			$schema   = new WP_LMaker_Vanish_Schema( $conn, self::table_prefix(), WP_LMaker_Vanish_Compats::global_keys() );
			$compats  = new WP_LMaker_Vanish_Compats( $schema );
			$rules    = new WP_LMaker_Vanish_Rules( $manifest->drop_post_types );
			$planner  = new WP_LMaker_Vanish_Planner( $schema, $rules, $compats, $manifest );
			$entries  = $planner->plan();
			foreach ( $planner->unlisted as $table ) {
				self::log( 'Not in the manifest, structure only: ' . $table );
			}
			self::log( sprintf( 'Planned %d tables.', count( $entries ) ) );
			$guard      = new WP_LMaker_Vanish_Guard( $schema );
			$violations = $guard->check_plan( $planner, $rules, $compats );
			if ( ! $violations && $vip ) {
				WP_CLI::line( self::upload( $schema, $entries ) );
			} elseif ( ! $violations ) {
				$stream = new WP_LMaker_Vanish_Stream( $schema, isset( $assoc_args['compat-mode'] ) );
				$stream->emit( $entries );
			}
		} catch ( Exception $e ) {
			WP_CLI::error( $e->getMessage() );
		} catch ( Throwable $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		if ( $violations ) {
			WP_CLI::error( 'Export blocked: ' . implode( '; ', $violations ) );
		}
	}

	/**
	 * Delete the file wp vanish export left in uploads/wplm on VIP.
	 */
	public function cleanup() {
		if ( ! defined( 'VIP_GO_ENV' ) ) {
			WP_CLI::error( 'wp vanish cleanup is for VIP: other hosts export to STDOUT.' );
		}
		try {
			self::delete_upload();
		} catch ( RuntimeException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		self::log( 'No export file left.' );
	}

	/**
	 * Check an imported vanish copy for customer data and scan its values.
	 *
	 * ## OPTIONS
	 *
	 * [--dbname=<db>]
	 * : Database to check; defaults to DB_NAME.
	 *
	 * [--manifest=<path>]
	 * : Same as on export.
	 *
	 * [--manifest-json=<base64>]
	 * : Same as on export.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function verify( $args, $assoc_args ) {
		self::refuse_loaded_wordpress();
		try {
			self::load();
			$manifest = self::manifest( $assoc_args );
			$conn     = WP_LMaker_Vanish_Connection::open( isset( $assoc_args['dbname'] ) ? $assoc_args['dbname'] : null );
			$schema   = new WP_LMaker_Vanish_Schema( $conn, self::table_prefix(), WP_LMaker_Vanish_Compats::global_keys() );
			$compats  = new WP_LMaker_Vanish_Compats( $schema );
			$rules    = new WP_LMaker_Vanish_Rules( $manifest->drop_post_types );
			$planner  = new WP_LMaker_Vanish_Planner( $schema, $rules, $compats, $manifest );
			$manifest->check( $schema, $planner->owned_keys() );
			$guard      = new WP_LMaker_Vanish_Guard( $schema );
			$violations = $guard->check_tables( $rules, $compats );
			$hits       = ( new WP_LMaker_Vanish_Values( $schema, $manifest ) )->hits();
			foreach ( $hits as $line ) {
				self::log( $line );
			}
			if ( $hits ) {
				$violations[] = sprintf( 'customer emails or IPs in %d columns', count( $hits ) );
			}
		} catch ( Exception $e ) {
			WP_CLI::error( 'Verify failed: ' . $e->getMessage() );
		} catch ( Throwable $e ) {
			WP_CLI::error( 'Verify failed: ' . $e->getMessage() );
		}
		if ( $violations ) {
			WP_CLI::error( 'Verify failed: ' . implode( '; ', $violations ) );
		}
		self::log( 'Verify passed.' );
	}

	/**
	 * Print a draft manifest and per-table evidence as JSON, without any value.
	 *
	 * ## OPTIONS
	 *
	 * [--manifest=<path>]
	 * : Site manifest the draft starts from.
	 *
	 * [--manifest-json=<base64>]
	 * : Site manifest as base64 JSON, instead of --manifest.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function scan( $args, $assoc_args ) {
		self::refuse_loaded_wordpress();
		try {
			self::load();
			$manifest = isset( $assoc_args['manifest'] ) || isset( $assoc_args['manifest-json'] ) ? self::manifest( $assoc_args ) : new WP_LMaker_Vanish_Manifest();
			$conn     = WP_LMaker_Vanish_Connection::open();
			$schema   = new WP_LMaker_Vanish_Schema( $conn, self::table_prefix(), WP_LMaker_Vanish_Compats::global_keys() );
			$planner  = new WP_LMaker_Vanish_Planner( $schema, new WP_LMaker_Vanish_Rules( $manifest->drop_post_types ), new WP_LMaker_Vanish_Compats( $schema ), $manifest );
			$planner->plan();
			$report = WP_LMaker_Vanish_Scan::report( $planner, new WP_LMaker_Vanish_Values( $schema, $manifest ), self::version(), array( __CLASS__, 'log' ) );
		} catch ( Exception $e ) {
			WP_CLI::error( $e->getMessage() );
		} catch ( Throwable $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		$json = json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		if ( false === $json ) {
			WP_CLI::error( 'Cannot encode the scan: ' . json_last_error_msg() );
		}
		WP_CLI::line( $json );
	}

	/**
	 * Get the path of the export file under uploads: one secret name per site, as VIP cannot list a folder.
	 *
	 * @return string
	 */
	private static function upload_name() {
		return 'wplm/vanish-' . wp_hash( 'wplm-vanish-export' ) . '.zip';
	}

	/**
	 * Delete the export file, if there is one.
	 *
	 * @throws RuntimeException When the file is still there.
	 */
	private static function delete_upload() {
		$dir  = wp_get_upload_dir();
		$path = $dir['basedir'] . '/' . self::upload_name();
		if ( file_exists( $path ) ) {
			wp_delete_file( $path );
			clearstatcache();
			if ( file_exists( $path ) ) {
				throw new RuntimeException( 'Cannot delete the export file in uploads/wplm.' );
			}
		}
	}

	/**
	 * Dump a plan to a zip file under uploads/wplm.
	 *
	 * @param WP_LMaker_Vanish_Schema $schema  Schema.
	 * @param array                   $entries Plan.
	 *
	 * @throws RuntimeException When the file cannot be written.
	 *
	 * @return string File URL.
	 */
	private static function upload( $schema, array $entries ) {
		$dir  = wp_get_upload_dir();
		$name = self::upload_name();
		$path = $dir['basedir'] . '/' . $name;
		if ( ! wp_mkdir_p( dirname( $path ) ) ) {
			throw new RuntimeException( 'Cannot create ' . dirname( $path ) . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		$tmp = get_temp_dir() . 'vanish-' . bin2hex( random_bytes( 16 ) ); // phpcs:ignore PHPCompatibility.FunctionUse.NewFunctions.random_bytesFound
		$sql = $tmp . '.sql';
		$zip = $tmp . '.zip';
		try {
			self::dump_to_file( $schema, $entries, $sql );
			$archive = new ZipArchive();
			if ( true !== $archive->open( $zip, ZipArchive::CREATE | ZipArchive::OVERWRITE ) || ! $archive->addFile( $sql, 'vanish.sql' ) || ! $archive->close() ) {
				throw new RuntimeException( 'Cannot zip ' . $sql . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
			if ( ! self::copy_file( $zip, $path ) ) {
				wp_delete_file( $path );
				throw new RuntimeException( 'Cannot write ' . $path . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		} finally {
			wp_delete_file( $sql );
			wp_delete_file( $zip );
		}
		return $dir['baseurl'] . '/' . $name;
	}

	/**
	 * Dump a plan to a local file.
	 *
	 * @param WP_LMaker_Vanish_Schema $schema  Schema.
	 * @param array                   $entries Plan.
	 * @param string                  $file    Target path.
	 *
	 * @throws RuntimeException When the file cannot be written.
	 */
	private static function dump_to_file( $schema, array $entries, $file ) {
		$out = fopen( $file, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $out ) {
			throw new RuntimeException( 'Cannot write ' . $file . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		try {
			( new WP_LMaker_Vanish_Stream( $schema, true, $out ) )->emit( $entries );
		} finally {
			$closed = fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		if ( ! $closed ) {
			throw new RuntimeException( 'Cannot write ' . $file . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Copy a local file to a path that may be a stream wrapper.
	 *
	 * @param string $from Source path.
	 * @param string $to   Target path.
	 *
	 * @return bool
	 */
	private static function copy_file( $from, $to ) {
		$in  = fopen( $from, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out = $in ? fopen( $to, 'w' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$ok  = $out && false !== stream_copy_to_stream( $in, $out );
		if ( $in ) {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		if ( $out ) {
			$ok = fclose( $out ) && $ok; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		return $ok;
	}

	/**
	 * Get the plugin version from its header.
	 *
	 * @return string
	 */
	private static function version() {
		$header = (string) @file_get_contents( dirname( dirname( __DIR__ ) ) . '/wp-local-maker.php' ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', $header, $m ) ? $m[1] : 'unknown';
	}

	/**
	 * Refuse a loaded WordPress outside VIP.
	 */
	private static function refuse_loaded_wordpress() {
		if ( function_exists( 'did_action' ) && did_action( 'plugins_loaded' ) && ! defined( 'VIP_GO_ENV' ) ) {
			WP_CLI::error( 'WordPress is loaded: run wp vanish with --skip-plugins=wp-local-maker --require=<path>/wp-local-maker.php.' );
		}
	}

	/**
	 * Get the base table prefix from wp-config.
	 *
	 * @throws RuntimeException When wp-config set no prefix.
	 *
	 * @return string
	 */
	private static function table_prefix() {
		global $table_prefix;
		if ( empty( $table_prefix ) ) {
			throw new RuntimeException( 'wp-config sets no $table_prefix.' );
		}
		return $table_prefix;
	}

	/**
	 * Load the vanish classes.
	 */
	private static function load() {
		foreach ( array( 'connection', 'wpdb-connection', 'schema', 'rules', 'planner', 'compats', 'guard', 'stream', 'manifest', 'values', 'scan' ) as $name ) {
			require_once __DIR__ . '/class-wp-lmaker-vanish-' . $name . '.php';
		}
	}

	/**
	 * Read the manifest from --manifest or --manifest-json.
	 *
	 * @param array $assoc_args Flags.
	 *
	 * @throws RuntimeException When the flags or the manifest are invalid.
	 *
	 * @return WP_LMaker_Vanish_Manifest
	 */
	private static function manifest( $assoc_args ) {
		$path = isset( $assoc_args['manifest'] ) ? $assoc_args['manifest'] : null;
		$b64  = isset( $assoc_args['manifest-json'] ) ? $assoc_args['manifest-json'] : null;
		if ( ( null === $path ) === ( null === $b64 ) || ! is_string( null === $path ? $b64 : $path ) ) {
			throw new RuntimeException( 'Pass exactly one of --manifest=<path> or --manifest-json=<base64>.' );
		}
		$json = null === $path ? base64_decode( $b64, true ) : @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $json ) {
			throw new RuntimeException( null === $path ? '--manifest-json is not valid base64.' : 'Cannot read the manifest ' . $path . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		return WP_LMaker_Vanish_Manifest::parse( $json );
	}

	/**
	 * Print a message to STDERR.
	 *
	 * @param string $message Message.
	 */
	public static function log( $message ) {
		fwrite( STDERR, $message . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite
	}
}
