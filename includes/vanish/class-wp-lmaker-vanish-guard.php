<?php
/**
 * Violation checks of the vanish export.
 */
class WP_LMaker_Vanish_Guard {

	/**
	 * Schema.
	 *
	 * @var WP_LMaker_Vanish_Schema
	 */
	private $schema;

	/**
	 * Set the schema.
	 *
	 * @param WP_LMaker_Vanish_Schema $schema Schema.
	 */
	public function __construct( $schema ) {
		$this->schema = $schema;
	}

	/**
	 * Check the emitted entries of a plan before any output.
	 *
	 * @param WP_LMaker_Vanish_Planner $planner Built planner.
	 * @param WP_LMaker_Vanish_Rules   $rules   Rules.
	 * @param WP_LMaker_Vanish_Compats $compats Compats.
	 *
	 * @return array
	 */
	public function check_plan( $planner, $rules, $compats ) {
		$out = array();
		$in  = $this->blocked_in( $rules );
		foreach ( $this->schema->blog_ids() as $blog ) {
			$posts = $this->schema->name( 'posts', $blog );
			$ids   = array_map( 'intval', $planner->values_of( $posts, 'ID' ) );
			$found = array_count_values( $planner->select_in( "SELECT post_type FROM `{$posts}` WHERE post_type IN ({$in}) AND ID IN ({IN})", $ids ) );
			if ( $found ) {
				$out[] = sprintf( '%s: %d rows of post types %s', $posts, array_sum( $found ), implode( ', ', array_keys( $found ) ) );
			}
			$n = count( $planner->select_in( "SELECT ID FROM `{$posts}` WHERE ID IN ({IN}) AND " . $planner->not_staff_author(), $ids ) );
			if ( $n ) {
				$out[] = sprintf( '%s: %d rows written by users without a staff role', $posts, $n );
			}
		}
		$users = array_map( 'intval', $planner->values_of( $this->required( 'users' ), 'ID' ) );
		$out   = array_merge( $out, $this->users_check( $users ) );
		$keys  = $this->excluded_keys( $rules, $compats );
		foreach ( $this->schema->infos() as $info ) {
			$entry = isset( $planner->entries[ $info['table'] ] ) ? $planner->entries[ $info['table'] ] : WP_LMaker_Vanish_Planner::full();
			if ( in_array( $info['key'], $keys, true ) && 'none' !== $entry['mode'] ) {
				$out[] = sprintf( '%s: excluded table is not structure only', $info['table'] );
			}
		}
		$pii = $planner->unlisted ? $this->schema->pii_columns() : array();
		foreach ( $planner->unlisted as $table ) {
			if ( isset( $pii[ $table ] ) ) {
				$out[] = sprintf( '%s: not in the manifest and has PII column %s', $table, $pii[ $table ] );
			}
		}
		return $out;
	}

	/**
	 * Check the tables of an imported copy.
	 *
	 * @param WP_LMaker_Vanish_Rules   $rules   Rules.
	 * @param WP_LMaker_Vanish_Compats $compats Compats.
	 *
	 * @return array
	 */
	public function check_tables( $rules, $compats ) {
		$out  = array();
		$conn = $this->schema->conn;
		$in   = $this->blocked_in( $rules );
		foreach ( $this->schema->blog_ids() as $blog ) {
			$posts = $this->schema->name( 'posts', $blog );
			$n     = (int) $conn->value( "SELECT COUNT(*) FROM `{$posts}` WHERE post_type IN ({$in})" );
			if ( $n ) {
				$out[] = sprintf( '%s: %d rows of blocked post types', $posts, $n );
			}
		}
		$users = $conn->col( 'SELECT ID FROM `' . $this->required( 'users' ) . '`' );
		$out   = array_merge( $out, $this->users_check( array_map( 'intval', $users ) ) );
		$keys  = $this->excluded_keys( $rules, $compats );
		foreach ( $this->schema->infos() as $info ) {
			if ( in_array( $info['key'], $keys, true ) ) {
				$n = (int) $conn->value( "SELECT COUNT(*) FROM `{$info['table']}`" );
				if ( $n ) {
					$out[] = sprintf( '%s: %d rows', $info['table'], $n );
				}
			}
		}
		return $out;
	}

	/**
	 * Get the blocked post types of every blog as an SQL list.
	 *
	 * @param WP_LMaker_Vanish_Rules $rules Rules.
	 *
	 * @return string
	 */
	private function blocked_in( $rules ) {
		return $this->schema->conn->in_list( $rules->blocked_post_types( $this->schema->post_types() ) );
	}

	/**
	 * Get the table keys exported as structure only.
	 *
	 * @param WP_LMaker_Vanish_Rules   $rules   Rules.
	 * @param WP_LMaker_Vanish_Compats $compats Compats.
	 *
	 * @return array
	 */
	private function excluded_keys( $rules, $compats ) {
		return array_merge( $rules->excluded_keys( $this->schema->infos() ), $compats->excluded_keys() );
	}

	/**
	 * Get the real name of a network table that must exist.
	 *
	 * @param string $key Internal key.
	 *
	 * @throws RuntimeException When the table does not exist.
	 *
	 * @return string
	 */
	private function required( $key ) {
		$name = $this->schema->name( $key );
		if ( null === $name ) {
			throw new RuntimeException( $key . ' table not found' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		return $name;
	}

	/**
	 * Report users without a staff role on any blog.
	 *
	 * @param array $users Exported user IDs.
	 *
	 * @return array
	 */
	private function users_check( array $users ) {
		$left = array_diff( $users, $this->schema->staff_ids() );
		return $left ? array( sprintf( 'users: %d users have no staff role', count( $left ) ) ) : array();
	}
}
