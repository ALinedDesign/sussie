<?php
/**
 * Sussie_Events: the short-lived working record that checks count against.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Events {

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'sussie_events';
	}

	public static function log( string $type, array $data, string $ip = '', int $user_id = 0 ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'event_type' => substr( $type, 0, 30 ),
				'ip'         => substr( $ip, 0, 45 ),
				'user_id'    => $user_id,
				'data'       => wp_json_encode( $data ),
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%d', '%s', '%s' )
		);
	}

	/**
	 * Events of a type since a time, optionally for one ip and/or user.
	 *
	 * @param array $where Optional keys: ip, user_id.
	 */
	public static function recent( string $type, int $since_ts, array $where = array() ): array {
		global $wpdb;
		$table  = esc_sql( self::table() );
		$has_ip   = isset( $where['ip'] ) ? 1 : 0;
		$has_user = isset( $where['user_id'] ) ? 1 : 0;

		// One fixed query: an unused filter reads "( 0 = 0 OR ... )", which is always true, so MySQL drops it.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE event_type = %s AND created_at >= %s AND ( %d = 0 OR ip = %s ) AND ( %d = 0 OR user_id = %d ) ORDER BY created_at ASC, id ASC LIMIT 1000", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the site prefix plus a fixed name.
				$type,
				gmdate( 'Y-m-d H:i:s', $since_ts ),
				$has_ip,
				$has_ip ? (string) $where['ip'] : '',
				$has_user,
				$has_user ? (int) $where['user_id'] : 0
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$data               = json_decode( (string) $row['data'], true );
			$row['data']       = is_array( $data ) ? $data : array();
			$row['id']         = (int) $row['id'];
			$row['user_id']    = (int) $row['user_id'];
			$row['created_ts'] = (int) strtotime( (string) $row['created_at'] . ' UTC' );
			$out[]              = $row;
		}
		return $out;
	}

	/**
	 * @return int Rows deleted.
	 */
	public static function purge( int $days = 7 ): int {
		global $wpdb;
		$table  = esc_sql( self::table() );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 0, $days ) * 86400 );
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
