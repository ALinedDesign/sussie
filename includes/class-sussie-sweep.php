<?php
/**
 * The hourly sweep: reads database rows added since its last run and looks for packed objects.
 *
 * It exists for writes that skip WordPress (a raw INSERT fires no hook, so the save-time listeners never see
 * it). It only reads: it never changes or deletes a row, never unpacks or runs anything it reads, and a
 * finding never holds the saved text.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Sweep {

	const HOOK         = 'sussie_sweep';
	const STATE_OPTION = 'sussie_sweep_state';
	const BATCH        = 500;
	const READ_CAP     = 262144;
	const TIME_BOX     = 10;

	/** Most bytes of saved text held in memory at once (the sum of the lengths read in one chunk). */
	const BYTE_BUDGET = 8388608;

	/**
	 * Tables read, without the prefix. An empty string means the table has no such column.
	 */
	const TABLES = array(
		'postmeta'    => array(
			'id'     => 'meta_id',
			'object' => 'post_id',
			'key'    => 'meta_key',
			'value'  => 'meta_value',
		),
		'usermeta'    => array(
			'id'     => 'umeta_id',
			'object' => 'user_id',
			'key'    => 'meta_key',
			'value'  => 'meta_value',
		),
		'commentmeta' => array(
			'id'     => 'meta_id',
			'object' => 'comment_id',
			'key'    => 'meta_key',
			'value'  => 'meta_value',
		),
		'termmeta'    => array(
			'id'     => 'meta_id',
			'object' => 'term_id',
			'key'    => 'meta_key',
			'value'  => 'meta_value',
		),
		'options'     => array(
			'id'     => 'option_id',
			'object' => '',
			'key'    => 'option_name',
			'value'  => 'option_value',
		),
		'comments'    => array(
			'id'     => 'comment_ID',
			'object' => 'comment_post_ID',
			'key'    => '',
			'value'  => 'comment_content',
		),
	);

	/**
	 * Hook the cron callback. Runs on every request, does nothing else.
	 */
	public static function register(): void {
		add_action(
			self::HOOK,
			static function (): void {
				Sussie_Guard::run( array( __CLASS__, 'run' ) );
			}
		);
	}

	/**
	 * Queue the hourly run if none is queued. Reads the cron list WordPress already loaded, so no extra query.
	 */
	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::HOOK );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Fill in any table missing from the state with its current highest ID. Pure.
	 *
	 * @param array $state   table => last ID read.
	 * @param array $max_ids table => highest ID now.
	 */
	public static function baseline( array $state, array $max_ids ): array {
		$filled = array();
		foreach ( $max_ids as $table => $max ) {
			$filled[ $table ] = array_key_exists( $table, $state ) ? (int) $state[ $table ] : (int) $max;
		}
		return $filled + $state;
	}

	/**
	 * Move a table's last ID up to the highest row just read. Pure.
	 *
	 * @param array  $state   table => last ID read.
	 * @param string $table   Table.
	 * @param array  $row_ids IDs just read.
	 */
	public static function next_state( array $state, string $table, array $row_ids ): array {
		if ( ! empty( $row_ids ) ) {
			$state[ $table ] = max( array_map( 'intval', $row_ids ) );
		}
		return $state;
	}

	/**
	 * Step 1 of reading a batch: the next rows by primary key, with how long each value is (in characters, capped at READ_CAP, so it measures what step 2 reads),
	 * but not the values. Pure: table names come from TABLES and the prefix only.
	 *
	 * @param string $table  A key of TABLES.
	 * @param int    $after  Last ID already read.
	 * @param string $prefix Table prefix.
	 * @return array{sql: string, args: array}
	 */
	public static function query_for( string $table, int $after, string $prefix = 'wp_' ): array {
		$cols    = self::columns( $table );
		$columns = array_values( array_filter( array( $cols['id'], $cols['object'], $cols['key'] ), 'strlen' ) );
		return array(
			'sql'  => 'SELECT ' . implode( ', ', $columns ) . ', LENGTH(LEFT(' . $cols['value'] . ', ' . self::READ_CAP . ')) AS len FROM ' . $prefix . $table
				. ' WHERE ' . $cols['id'] . ' > %d ORDER BY ' . $cols['id'] . ' ASC LIMIT ' . self::BATCH,
			'args' => array( $after ),
		);
	}

	/**
	 * Step 2: the values (cut at READ_CAP) of a chunk of rows chosen in step 1. Pure.
	 *
	 * @param string $table  A key of TABLES.
	 * @param int[]  $ids    Row IDs from step 1 (at most BATCH).
	 * @param string $prefix Table prefix.
	 * @return array{sql: string, args: array}
	 */
	public static function values_query_for( string $table, array $ids, string $prefix = 'wp_' ): array {
		$cols = self::columns( $table );
		$ids  = array_values( array_map( 'intval', $ids ) );
		return array(
			'sql'  => 'SELECT ' . $cols['id'] . ', LEFT(' . $cols['value'] . ', ' . self::READ_CAP . ') AS v FROM ' . $prefix . $table
				. ' WHERE ' . $cols['id'] . ' IN (' . implode( ', ', array_fill( 0, max( 1, count( $ids ) ), '%d' ) ) . ') ORDER BY ' . $cols['id'] . ' ASC LIMIT ' . self::BATCH,
			'args' => empty( $ids ) ? array( 0 ) : $ids,
		);
	}

	/**
	 * Split rows (in order) into chunks whose lengths add up to no more than the budget. Every chunk holds at
	 * least one row, so a single row bigger than the budget still gets a chunk to itself. Pure.
	 *
	 * @param array $lengths Row ID => length, in the order to be read.
	 * @param int   $budget  Most bytes per chunk.
	 * @return array<int, int[]> Lists of row IDs.
	 */
	public static function chunk_by_budget( array $lengths, int $budget ): array {
		$chunks = array();
		$chunk  = array();
		$sum    = 0;
		foreach ( $lengths as $id => $length ) {
			$length = max( 0, (int) $length );
			if ( ! empty( $chunk ) && $sum + $length > $budget ) {
				$chunks[] = $chunk;
				$chunk    = array();
				$sum      = 0;
			}
			$chunk[] = (int) $id;
			$sum    += $length;
		}
		if ( ! empty( $chunk ) ) {
			$chunks[] = $chunk;
		}
		return $chunks;
	}

	/**
	 * @param string $table A key of TABLES.
	 * @throws InvalidArgumentException For a table that is not in the list.
	 */
	private static function columns( string $table ): array {
		if ( ! isset( self::TABLES[ $table ] ) ) {
			throw new InvalidArgumentException( 'Unknown table: ' . esc_html( $table ) );
		}
		return self::TABLES[ $table ];
	}

	/**
	 * Where a row lives, in the same shape (and with the same table, object and key) the save-time listeners
	 * use, so the same row gives the same fingerprint from either. Only called after a hit.
	 *
	 * @param string $table A key of TABLES.
	 * @param array  $row   Row as read by query_for().
	 */
	public static function where_for( string $table, array $row ): array {
		$cols   = self::TABLES[ $table ];
		$row_id = (int) ( $row[ $cols['id'] ] ?? 0 );
		$length = isset( $row['v'] ) ? strlen( (string) $row['v'] ) : (int) ( $row['len'] ?? 0 );
		if ( 'options' === $table ) {
			$name = (string) ( $row['option_name'] ?? '' );
			return array(
				'table'        => 'options',
				'row_id'       => $row_id,
				'object_id'    => 0,
				'key'          => $name,
				'label'        => 'the setting ' . $name,
				'subject_type' => 'option',
				'subject'      => $name,
				'length'       => $length,
			);
		}
		if ( 'comments' === $table ) {
			// The save-time listener can't know the comment's ID, so it files it under 0 and comment_content.
			return array(
				'table'        => 'comments',
				'row_id'       => $row_id,
				'object_id'    => 0,
				'key'          => 'comment_content',
				'label'        => 'comment ' . $row_id,
				'subject_type' => 'code',
				'subject'      => 'comments:0',
				'length'       => $length,
			);
		}
		$meta_type       = substr( $table, 0, -4 );
		$where           = Sussie_Check_Packed_Code::meta_where( $meta_type, $row_id, (int) ( $row[ $cols['object'] ] ?? 0 ), (string) ( $row['meta_key'] ?? '' ) );
		$where['length'] = $length;
		return $where;
	}

	/**
	 * The cron callback. Reads new rows since the last run, per table, in batches by primary key. Each batch is
	 * read in two steps (lengths first, then the values in chunks under BYTE_BUDGET), and the position is saved
	 * after every chunk, so a crash on one chunk can only ever repeat that chunk.
	 *
	 * @param float $time_box Seconds this run may take.
	 */
	public static function run( float $time_box = self::TIME_BOX ): void {
		if ( ! Sussie_Switches::on( 'packed_code.sweep' ) ) {
			return;
		}
		global $wpdb;
		$state = get_option( self::STATE_OPTION, array() );
		$state = is_array( $state ) ? $state : array();

		// First run, or a table missing from the state: note where it is now and report nothing for it.
		$known   = array_keys( $state );
		$missing = array_diff( array_keys( self::TABLES ), $known );
		if ( ! empty( $missing ) ) {
			$maxes = array();
			foreach ( $missing as $table ) {
				$cols  = self::TABLES[ $table ];
				$id_col = esc_sql( $cols['id'] );
				$from   = esc_sql( $wpdb->prefix . $table );
				$value  = $wpdb->get_var( "SELECT MAX({$id_col}) FROM {$from}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Column and table names come from the fixed TABLES list and the prefix, escaped above; there are no values to prepare.
				if ( null === $value && '' !== (string) $wpdb->last_error ) {
					continue; // The read failed, so don't save a made-up 0 (that would sweep the whole table next time). Try again next run.
				}
				$maxes[ $table ] = (int) $value; // NULL with no error is an empty table.
			}
			if ( ! empty( $maxes ) ) {
				$state = self::baseline( $state, $maxes );
				update_option( self::STATE_OPTION, $state, false );
			}
		}

		$deadline = microtime( true ) + $time_box;
		$more     = false;
		foreach ( $known as $table ) {
			if ( ! isset( self::TABLES[ $table ] ) ) {
				continue;
			}
			$id_col = self::TABLES[ $table ]['id'];
			while ( true ) {
				if ( microtime( true ) >= $deadline ) {
					$more = true;
					break 2;
				}
				$query = self::query_for( $table, (int) $state[ $table ], $wpdb->prefix );
				$heads = $wpdb->get_results( $wpdb->prepare( $query['sql'], ...$query['args'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared here: query_for() builds the SQL with %d placeholders and fixed names from TABLES and the prefix (pure, so it is unit-tested).
				if ( ! is_array( $heads ) || empty( $heads ) ) {
					break;
				}
				$lengths = array();
				$by_id   = array();
				foreach ( $heads as $head ) {
					$id             = (int) ( $head[ $id_col ] ?? 0 );
					$lengths[ $id ] = (int) ( $head['len'] ?? 0 );
					$by_id[ $id ]   = $head;
				}
				$full = count( $heads ) >= self::BATCH;
				unset( $heads );

				foreach ( self::chunk_by_budget( $lengths, self::BYTE_BUDGET ) as $ids ) {
					if ( microtime( true ) >= $deadline ) {
						$more = true;
						break 3;
					}
					$values = self::values_query_for( $table, $ids, $wpdb->prefix );
					$rows   = $wpdb->get_results( $wpdb->prepare( $values['sql'], ...$values['args'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared here: values_query_for() builds the SQL with one %d placeholder per id and fixed names from TABLES and the prefix (pure, so it is unit-tested).
					if ( ! is_array( $rows ) ) {
						break 2; // A failed read: leave the position where it is and try again next run.
					}
					foreach ( $rows as $row ) {
						$id = (int) ( $row[ $id_col ] ?? 0 );
						Sussie_Guard::run( array( __CLASS__, 'inspect_row' ), $table, array_merge( $by_id[ $id ] ?? array(), $row ) );
					}
					unset( $rows );
					$state = self::next_state( $state, $table, $ids );
					update_option( self::STATE_OPTION, $state, false );
				}
				if ( ! $full ) {
					break;
				}
			}
		}

		if ( $more ) {
			wp_schedule_single_event( time() + 120, self::HOOK );
		}
	}

	/**
	 * Look at one row and record a finding if it holds a packed object. Never unpacks or runs the value.
	 *
	 * @param string $table A key of TABLES.
	 * @param array  $row   Row as read by query_for().
	 */
	public static function inspect_row( string $table, array $row ): void {
		if ( 'options' === $table && Sussie_Check_Packed_Code::ignored_option( (string) ( $row['option_name'] ?? '' ) ) ) {
			return;
		}
		$value = (string) ( $row['v'] ?? '' );
		if ( '' === $value ) {
			return;
		}
		// WordPress never packs comment text, so a packed object at the top level of one is suspect. Meta and
		// options hold WordPress's own packed values, so only a packed object nested in a string counts there.
		$hits = 'comments' === $table ? Sussie_Packed_Detector::scan( $value, true ) : Sussie_Packed_Detector::scan_raw( $value );
		if ( empty( $hits ) ) {
			return;
		}
		// The sweep can't tell who wrote a row, so it says so (the shape Sussie_Actor::current() gives when it didn't look).
		$actor = array(
			'user_id'            => 0,
			'login'              => '',
			'roles'              => array(),
			'can_edit_posts'     => false,
			'can_manage_options' => false,
			'known'              => false,
		);
		$level = Sussie_Check_Packed_Code::level( $hits, $actor, false, true );
		if ( null === $level ) {
			return;
		}
		$names   = function_exists( 'wp_roles' ) ? (array) wp_roles()->role_names : array();
		$finding = Sussie_Check_Packed_Code::finding( $hits, self::where_for( $table, $row ), Sussie_Actor::for_finding( $actor, $names ), '', true, $level );
		if ( Sussie_Store::seen_recently( (string) $finding['fingerprint'] ) ) {
			return; // The save-time listener already reported this one.
		}
		Sussie_Store::record( $finding );
	}
}
