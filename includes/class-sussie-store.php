<?php
/**
 * Sussie_Store: the findings table, with merging of repeats.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Store {

	const MERGE_WINDOW = 86400;

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'sussie_findings';
	}

	/**
	 * Should a repeat of this finding fold into the existing row?
	 *
	 * @param array|null $existing       Row with status, level and last_seen_ts, or null.
	 * @param int        $now            Current time.
	 * @param string     $incoming_level Level of the new finding. A look_now never hides inside a worth_a_look row.
	 * @param int        $incoming_actor User id of whoever set off the new finding (0 for no one). Another account's
	 *                                   action never hides inside this one's row.
	 */
	public static function should_merge( ?array $existing, int $now, string $incoming_level = '', int $incoming_actor = 0 ): bool {
		if ( null === $existing ) {
			return false;
		}
		if ( ( $existing['status'] ?? '' ) !== 'new' ) {
			return false;
		}
		if ( (int) ( $existing['actor_user_id'] ?? 0 ) !== $incoming_actor ) {
			return false;
		}
		if ( 'look_now' === $incoming_level && 'worth_a_look' === ( $existing['level'] ?? '' ) ) {
			return false;
		}
		return ( $now - (int) ( $existing['last_seen_ts'] ?? 0 ) ) <= self::MERGE_WINDOW;
	}

	/**
	 * Is the newest finding with this fingerprint recent enough to count as already reported? Pure.
	 *
	 * @param array|null $latest Row with last_seen_ts, or null.
	 * @param int        $now    Current time.
	 */
	public static function is_recent( ?array $latest, int $now ): bool {
		return null !== $latest && ( $now - (int) ( $latest['last_seen_ts'] ?? 0 ) ) <= self::MERGE_WINDOW;
	}

	/**
	 * Has a finding with this fingerprint been recorded within MERGE_WINDOW?
	 *
	 * @param string $fingerprint Fingerprint.
	 */
	public static function seen_recently( string $fingerprint ): bool {
		return self::is_recent( self::latest_by_fingerprint( $fingerprint ), time() );
	}

	/**
	 * Record a finding: merge into a recent unchecked one, or insert.
	 *
	 * @param array $finding Output of Sussie_Finding::make().
	 * @return array{id:int,is_new:bool}
	 */
	public static function record( array $finding ): array {
		global $wpdb;
		$table = esc_sql( self::table() );
		$now   = time();

		$finding  = self::fit_columns( $finding );
		$existing = self::latest_by_fingerprint( (string) $finding['fingerprint'] );

		$incoming = is_array( $finding['actor'] ?? null ) ? (int) ( $finding['actor']['user_id'] ?? 0 ) : 0;
		if ( self::should_merge( $existing, $now, (string) $finding['level'], $incoming ) ) {
			$id = (int) $existing['id'];
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE {$table} SET occurrences = occurrences + 1, last_seen = %s, headline = %s, what_text = %s, details = %s WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					gmdate( 'Y-m-d H:i:s', $now ),
					(string) $finding['headline'],
					(string) ( $finding['what'] ?? '' ),
					(string) wp_json_encode( $finding['details'] ?? array() ),
					$id
				)
			);
			$is_new = false;
		} else {
			$actor = is_array( $finding['actor'] ?? null ) ? $finding['actor'] : array();
			$stamp = gmdate( 'Y-m-d H:i:s', $now );
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$table,
				array(
					'check_key'     => (string) $finding['check'],
					'level'         => (string) $finding['level'],
					'probably_fine' => empty( $finding['probably_fine'] ) ? 0 : 1,
					'headline'      => (string) $finding['headline'],
					'what_text'     => (string) ( $finding['what'] ?? '' ),
					'why'           => (string) $finding['why'],
					'what_to_check' => (string) $finding['what_to_check'],
					'subject_type'  => (string) $finding['subject_type'],
					'subject'       => (string) $finding['subject'],
					'actor_user_id' => (int) ( $actor['user_id'] ?? 0 ),
					'actor_admin'   => empty( $actor['admin'] ) ? 0 : 1,
					'actor_label'   => (string) ( $actor['label'] ?? '' ),
					'ip'            => (string) ( $finding['ip'] ?? '' ),
					'details'       => wp_json_encode( $finding['details'] ?? array() ),
					'fingerprint'   => (string) $finding['fingerprint'],
					'occurrences'   => 1,
					'first_seen'    => $stamp,
					'last_seen'     => $stamp,
					'status'        => 'new',
					'emailed'       => 0,
				),
				array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d' )
			);
			$id     = (int) $wpdb->insert_id;
			$is_new = true;
			if ( ! $id ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( 'Sussie: ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				}
				return array(
					'id'     => 0,
					'is_new' => false,
				);
			}
		}

		do_action( 'sussie_finding_recorded', $id, $finding, $is_new );

		return array(
			'id'     => $id,
			'is_new' => $is_new,
		);
	}

	/**
	 * Cut string fields to their column widths so an insert can't fail on length.
	 */
	public static function fit_columns( array $finding ): array {
		$limits = array(
			'check'        => 40,
			'headline'     => 255,
			'what'         => 255,
			'subject_type' => 20,
			'subject'      => 255,
			'ip'           => 45,
		);
		foreach ( $limits as $key => $max ) {
			if ( isset( $finding[ $key ] ) && is_string( $finding[ $key ] ) ) {
				$finding[ $key ] = mb_substr( $finding[ $key ], 0, $max );
			}
		}
		if ( isset( $finding['actor']['label'] ) && is_string( $finding['actor']['label'] ) ) {
			$finding['actor']['label'] = mb_substr( $finding['actor']['label'], 0, 120 );
		}
		return $finding;
	}

	private static function latest_by_fingerprint( string $fingerprint ): ?array {
		global $wpdb;
		$table = esc_sql( self::table() );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE fingerprint = %s ORDER BY id DESC LIMIT 1", $fingerprint ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? self::hydrate( $row ) : null;
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		$table = esc_sql( self::table() );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Findings with a given status, newest activity first.
	 */
	public static function rows( string $status = 'new', int $limit = 200 ): array {
		global $wpdb;
		$table = esc_sql( self::table() );
		$limit = max( 1, min( 1000, $limit ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s ORDER BY last_seen DESC, id DESC LIMIT %d", $status, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( array( __CLASS__, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Findings first seen at or after $ts at a given level.
	 */
	public static function since( int $ts, string $level ): array {
		global $wpdb;
		$table = esc_sql( self::table() );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE first_seen >= %s AND level = %s ORDER BY first_seen ASC, id ASC LIMIT 1000", gmdate( 'Y-m-d H:i:s', $ts ), $level ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( array( __CLASS__, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	public static function mark_checked( int $id ): void {
		global $wpdb;
		$wpdb->update( self::table(), array( 'status' => 'checked' ), array( 'id' => $id ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function mark_emailed( int $id ): void {
		global $wpdb;
		$wpdb->update( self::table(), array( 'emailed' => 1 ), array( 'id' => $id ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function count_unchecked_look_now(): int {
		return self::count_new( Sussie_Finding::LOOK_NOW );
	}

	/**
	 * Unchecked findings at one level.
	 */
	public static function count_new( string $level ): int {
		global $wpdb;
		$table = esc_sql( self::table() );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s AND level = %s", 'new', $level ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Newest unchecked findings at one level, for the dashboard panel.
	 */
	public static function latest_new( string $level, int $limit = 3 ): array {
		global $wpdb;
		$table = esc_sql( self::table() );
		$limit = max( 1, min( 20, $limit ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s AND level = %s ORDER BY last_seen DESC, id DESC LIMIT %d", 'new', $level, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( array( __CLASS__, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Delete findings last seen more than $days days ago.
	 *
	 * @return int Rows deleted.
	 */
	public static function purge( int $days ): int {
		global $wpdb;
		$table  = esc_sql( self::table() );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 0, $days ) * 86400 );
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE last_seen < %s", $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Decode details and add integer timestamps.
	 */
	private static function hydrate( array $row ): array {
		return self::shape_row( $row );
	}

	/**
	 * Pure mapping from a raw table row to the finding shape plus column keys.
	 */
	public static function shape_row( array $row ): array {
		$details        = json_decode( (string) ( $row['details'] ?? '' ), true );
		$row['details'] = is_array( $details ) ? $details : array();
		foreach ( array( 'id', 'probably_fine', 'actor_user_id', 'actor_admin', 'occurrences', 'emailed' ) as $key ) {
			if ( isset( $row[ $key ] ) ) {
				$row[ $key ] = (int) $row[ $key ];
			}
		}
		$row['check']         = (string) ( $row['check_key'] ?? '' );
		$row['what']          = (string) ( $row['what_text'] ?? '' );
		$row['actor']         = array(
			'user_id' => (int) ( $row['actor_user_id'] ?? 0 ),
			'label'   => (string) ( $row['actor_label'] ?? '' ),
			'admin'   => ! empty( $row['actor_admin'] ),
			'known'   => 'no' !== ( $row['details']['actor_known'] ?? '' ),
		);
		$row['first_seen_ts'] = (int) strtotime( (string) $row['first_seen'] . ' UTC' );
		$row['last_seen_ts']  = (int) strtotime( (string) $row['last_seen'] . ' UTC' );
		return $row;
	}
}
