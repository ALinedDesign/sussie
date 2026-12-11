<?php
/**
 * WordPress personal data export and erase for what Sussie keeps.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Privacy {

	const PER_PAGE = 100;

	public static function register(): void {
		add_filter(
			'wp_privacy_personal_data_exporters',
			static function ( $exporters ) {
				$exporters             = is_array( $exporters ) ? $exporters : array();
				$exporters['sussie'] = array(
					'exporter_friendly_name' => 'Sussie findings',
					'callback'               => array( __CLASS__, 'export' ),
				);
				return $exporters;
			}
		);
		add_filter(
			'wp_privacy_personal_data_erasers',
			static function ( $erasers ) {
				$erasers           = is_array( $erasers ) ? $erasers : array();
				$erasers['sussie'] = array(
					'eraser_friendly_name' => 'Sussie findings',
					'callback'             => array( __CLASS__, 'erase' ),
				);
				return $erasers;
			}
		);
	}

	/**
	 * WHERE for the findings table: actor id, or a subject equal to the login or email.
	 *
	 * @param int      $user_id  0 when the email has no account.
	 * @param string[] $subjects Login and/or email.
	 * @return array{sql:string,args:array}
	 */
	public static function finding_where( int $user_id, array $subjects ): array {
		$subjects = array_values( array_unique( array_filter( array_map( 'strval', $subjects ), 'strlen' ) ) );
		$parts    = array();
		$args     = array();
		if ( $user_id > 0 ) {
			$parts[] = 'actor_user_id = %d';
			$args[]  = $user_id;
		}
		if ( $subjects ) {
			$parts[] = 'subject IN (' . implode( ',', array_fill( 0, count( $subjects ), '%s' ) ) . ')';
			$args    = array_merge( $args, $subjects );
		}
		return array(
			'sql'  => '(' . implode( ' OR ', $parts ) . ')',
			'args' => $args,
		);
	}

	/**
	 * The JSON fragment an event row holds for this email, as written by wp_json_encode().
	 */
	public static function email_fragment( string $email ): string {
		return '"email":' . json_encode( $email ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Must match the stored bytes; no WP escaping wanted.
	}

	/**
	 * One finding as a WordPress export item.
	 */
	public static function finding_item( array $row ): array {
		$actor = isset( $row['actor'] ) && is_array( $row['actor'] ) ? $row['actor'] : array();
		$pairs = array(
			'Headline'    => (string) ( $row['headline'] ?? '' ),
			'Check'       => (string) ( $row['check'] ?? '' ),
			'Level'       => (string) ( $row['level'] ?? '' ),
			'Subject'     => (string) ( $row['subject'] ?? '' ),
			'IP address'  => (string) ( $row['ip'] ?? '' ),
			'Who'         => (string) ( $actor['label'] ?? '' ),
			'First seen'  => (string) ( $row['first_seen'] ?? '' ),
			'Details'     => (string) wp_json_encode( $row['details'] ?? array() ),
		);
		return self::item( 'sussie-finding-' . (int) ( $row['id'] ?? 0 ), $pairs );
	}

	/**
	 * One event as a WordPress export item.
	 */
	public static function event_item( array $row ): array {
		$pairs = array(
			'Event'      => (string) ( $row['event_type'] ?? '' ),
			'IP address' => (string) ( $row['ip'] ?? '' ),
			'User ID'    => (string) (int) ( $row['user_id'] ?? 0 ),
			'When'       => (string) ( $row['created_at'] ?? '' ),
			'Data'       => (string) ( $row['data'] ?? '' ),
		);
		return self::item( 'sussie-event-' . (int) ( $row['id'] ?? 0 ), $pairs );
	}

	private static function item( string $item_id, array $pairs ): array {
		$data = array();
		foreach ( $pairs as $name => $value ) {
			if ( '' !== $value ) {
				$data[] = array(
					'name'  => $name,
					'value' => $value,
				);
			}
		}
		return array(
			'group_id'    => 'sussie',
			'group_label' => 'Sussie findings',
			'item_id'     => $item_id,
			'data'        => $data,
		);
	}

	/**
	 * @return array{user_id:int,subjects:string[],email:string}
	 */
	private static function subject( string $email ): array {
		$email    = trim( $email );
		$user     = get_user_by( 'email', $email );
		$subjects = array( $email );
		$user_id  = 0;
		if ( $user && ! empty( $user->ID ) ) {
			$user_id    = (int) $user->ID;
			$subjects[] = (string) $user->user_login;
		}
		return array(
			'user_id'  => $user_id,
			'subjects' => $subjects,
			'email'    => $email,
		);
	}

	/**
	 * WHERE clauses (already prepared) for findings and events.
	 *
	 * @return array{0:string,1:string} Prepared findings WHERE, prepared events WHERE.
	 */
	private static function wheres( array $who ): array {
		global $wpdb;
		$f = self::finding_where( $who['user_id'], $who['subjects'] );

		$parts = array( 'data LIKE %s' );
		$args  = array( '%' . $wpdb->esc_like( self::email_fragment( $who['email'] ) ) . '%' );
		if ( $who['user_id'] > 0 ) {
			array_unshift( $parts, 'user_id = %d' );
			array_unshift( $args, $who['user_id'] );
		}

		return array(
			$wpdb->prepare( $f['sql'], $f['args'] ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders built from a fixed list.
			$wpdb->prepare( '(' . implode( ' OR ', $parts ) . ')', $args ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Fixed fragments.
		);
	}

	public static function export( string $email, int $page = 1 ): array {
		global $wpdb;
		$page             = max( 1, $page );
		$offset           = ( $page - 1 ) * self::PER_PAGE;
		list( $fw, $ew )  = self::wheres( self::subject( $email ) );
		$findings         = esc_sql( $wpdb->prefix . 'sussie_findings' );
		$events           = esc_sql( $wpdb->prefix . 'sussie_events' );

		$frows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$findings} WHERE {$fw} ORDER BY id ASC LIMIT %d OFFSET %d", self::PER_PAGE, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $fw is the output of $wpdb->prepare() in wheres().
		$erows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$events} WHERE {$ew} ORDER BY id ASC LIMIT %d OFFSET %d", self::PER_PAGE, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $ew is the output of $wpdb->prepare() in wheres().
		$frows = is_array( $frows ) ? $frows : array();
		$erows = is_array( $erows ) ? $erows : array();

		$items = array();
		foreach ( $frows as $row ) {
			$items[] = self::finding_item( Sussie_Store::shape_row( $row ) );
		}
		foreach ( $erows as $row ) {
			$items[] = self::event_item( $row );
		}

		return array(
			'data' => $items,
			'done' => count( $frows ) < self::PER_PAGE && count( $erows ) < self::PER_PAGE,
		);
	}

	/**
	 * Deletes the first page of matches each call (deleting shifts the rows, so the page number is not used).
	 */
	public static function erase( string $email, int $page = 1 ): array {
		global $wpdb;
		list( $fw, $ew ) = self::wheres( self::subject( $email ) );
		$findings        = esc_sql( $wpdb->prefix . 'sussie_findings' );
		$events          = esc_sql( $wpdb->prefix . 'sussie_events' );

		$selected = array( 0, 0 );
		$deleted  = array( 0, 0 );
		foreach ( array( array( $findings, $fw ), array( $events, $ew ) ) as $i => $pair ) {
			$table = esc_sql( (string) $pair[0] );
			$where = (string) $pair[1];
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE {$where} ORDER BY id ASC LIMIT %d OFFSET %d", self::PER_PAGE, 0 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();
			if ( ! $ids ) {
				continue;
			}
			$selected[ $i ] = count( $ids );
			$marks          = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$result         = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$marks}) LIMIT %d", array_merge( $ids, array( self::PER_PAGE ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			$deleted[ $i ]  = is_int( $result ) ? $result : 0;
		}

		return self::erase_result( $selected[0], $deleted[0], $selected[1], $deleted[1] );
	}

	/**
	 * The eraser answer. Keeps going only while full pages are really being deleted, so a failing DELETE can't loop forever.
	 */
	public static function erase_result( int $selected_findings, int $deleted_findings, int $selected_events, int $deleted_events ): array {
		$retained = $deleted_findings < $selected_findings || $deleted_events < $selected_events;
		$more     = $deleted_findings >= self::PER_PAGE || $deleted_events >= self::PER_PAGE;
		return array(
			'items_removed'  => ( $deleted_findings + $deleted_events ) > 0,
			'items_retained' => $retained,
			'messages'       => $retained ? array( "Some Sussie records couldn't be removed." ) : array(),
			'done'           => ! $more,
		);
	}
}
