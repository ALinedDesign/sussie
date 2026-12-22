<?php
/**
 * Check: packed PHP objects or code saved into the database.
 *
 * This class holds the pure rules and copy. It never unpacks or runs anything it is shown, and a finding
 * never holds the saved text, only where it was found and the names of what was spotted.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Check_Packed_Code implements Sussie_Check {

	const KNOWN_KEYS = array(
		'_bricks_page_content_2',
		'_bricks_page_header_2',
		'_bricks_page_footer_2',
		'_bricks_page_settings',
		'_elementor_data',
		'_ct_builder_shortcodes',
		'_ct_builder_shortcodes_revisions',
		'_ct_builder_json',
		'_fl_builder_data',
		'_fl_builder_draft',
	);

	const KNOWN_OPTION_PREFIXES = array( 'bricks_', 'wpcode_', 'ihaf_', 'elementor_', 'oxygen_vsb_' );

	const KNOWN_POST_TYPES = array( 'wpcode', 'custom_css', 'custom-css-js', 'bricks_template' );

	/**
	 * What the Who line says for a finding from the hourly check, which runs on its own: no visit, so no one to
	 * be logged in. Separate from Sussie_Actor::UNKNOWN_LABEL, which the at-save checks use.
	 */
	const SWEEP_WHO_LABEL = 'Not known';

	/**
	 * Plain names for the code markers the detector reports. Display only: the keys stay in details and the
	 * fingerprint. Names not listed here (packed class names) are shown as they are.
	 */
	const MARKER_NAMES = array(
		'php_open'      => '<?php',
		'eval'          => 'eval(',
		'assert'        => 'assert(',
		'base64_decode' => 'base64_decode(',
		'gzinflate'     => 'gzinflate(',
		'str_rot13'     => 'str_rot13(',
		'shell'         => 'a shell command',
		'backtick_cmd'  => 'a command in backticks',
		'base64_blob'   => 'a long block of encoded text',
	);

	public function key(): string {
		return 'packed_code';
	}

	public function label(): string {
		return __( 'Code or packed objects in saved data', 'sussie' );
	}

	/** Most old values held between "about to update" and "updated" in one request. */
	const MAX_HELD = 50;

	/** Rows of a post's other fields read as "before" for a new meta row. */
	const SIBLING_ROWS = 20;

	/**
	 * Old values of meta rows about to be updated, read only when the new value has a hit.
	 *
	 * @var array<string, mixed> "type:meta_id" => old value.
	 */
	private static $held = array();

	public function register(): void {
		foreach ( array( 'post', 'user', 'comment', 'term' ) as $meta_type ) {
			add_action(
				'update_' . $meta_type . '_meta',
				static function ( $meta_id = 0, $object_id = 0, $meta_key = '', $value = null ) use ( $meta_type ): void {
					self::before_meta_update( $meta_type, (int) $meta_id, (string) $meta_key, $value );
				},
				10,
				4
			);
			add_action(
				'added_' . $meta_type . '_meta',
				static function ( $meta_id = 0, $object_id = 0, $meta_key = '', $value = null ) use ( $meta_type ): void {
					self::on_meta(
						$meta_type,
						(int) $meta_id,
						(int) $object_id,
						(string) $meta_key,
						$value,
						static function () use ( $meta_type, $meta_id, $object_id ) {
							return self::sibling_values( $meta_type, (int) $meta_id, (int) $object_id );
						}
					);
				},
				10,
				4
			);
			add_action(
				'updated_' . $meta_type . '_meta',
				static function ( $meta_id = 0, $object_id = 0, $meta_key = '', $value = null ) use ( $meta_type ): void {
					self::on_meta(
						$meta_type,
						(int) $meta_id,
						(int) $object_id,
						(string) $meta_key,
						$value,
						static function () use ( $meta_type, $meta_id ) {
							return self::take_held( $meta_type, (int) $meta_id );
						}
					);
				},
				10,
				4
			);
		}
		add_action(
			'added_option',
			static function ( $option = '', $value = null ): void {
				self::on_option( (string) $option, $value );
			},
			10,
			2
		);
		add_action(
			'updated_option',
			static function ( $option = '', $old_value = null, $value = null ): void {
				self::on_option(
					(string) $option,
					$value,
					static function () use ( $old_value ) {
						return $old_value;
					}
				);
			},
			10,
			3
		);
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'on_post_data' ), 10, 2 );
		add_filter( 'preprocess_comment', array( __CLASS__, 'on_comment' ), 10, 1 );
		add_action(
			'trustie_pro_review_created',
			static function ( $review_id = 0 ): void {
				self::on_trustie_review( (int) $review_id );
			},
			10,
			2
		);
	}

	/**
	 * Decide whether a saved value is worth a finding. Pure apart from the callables it is given.
	 *
	 * Scans first and returns null straight away when nothing is found, without calling any callable. Only on a
	 * hit does it ask for what the field held before and drop the code that was already there (see
	 * only_new_code()), then resolve the actor, the location and the known-writer answer (all lazily), then the
	 * level, and only when the level is not null builds the finding. It never unpacks or runs the value, and
	 * the finding never holds it.
	 *
	 * @param mixed    $value            The value saved (string, array or object).
	 * @param bool     $short_field      True for fields people type into.
	 * @param callable $where_fn         Returns table, row_id, object_id, key, label, subject_type, subject.
	 * @param callable $actor_fn         Returns the Sussie_Actor::current() shape.
	 * @param callable $known_writer_fn  Returns true when a builder or snippet plugin normally writes this.
	 * @param bool     $from_sweep       Found by the hourly sweep rather than at save time.
	 * @param callable $ip_fn            Returns the IP address. Defaults to Sussie_Request::ip().
	 * @param callable $old_fn           Returns what the field held before the save, or null for nothing before.
	 * @return array|null A finding ready for Sussie_Store::record(), or null for nothing to say.
	 */
	public static function inspect( $value, bool $short_field, callable $where_fn, callable $actor_fn, callable $known_writer_fn, bool $from_sweep = false, ?callable $ip_fn = null, ?callable $old_fn = null ): ?array {
		$hits = Sussie_Packed_Detector::scan( $value, $short_field );
		if ( empty( $hits ) ) {
			return null;
		}
		if ( null !== $old_fn && self::has_code( $hits ) ) {
			$hits = self::only_new_code( $hits, $value, $old_fn(), $short_field );
			if ( empty( $hits ) ) {
				return null;
			}
		}
		$actor = (array) $actor_fn();
		$known = (bool) $known_writer_fn();
		$level = self::level( $hits, $actor, $known, $from_sweep );
		if ( null === $level ) {
			return null;
		}
		$where                  = (array) $where_fn();
		$where['length']        = self::value_length( $value );
		$where['builder_field'] = $known;
		$names           = function_exists( 'wp_roles' ) ? (array) wp_roles()->role_names : array();
		return self::finding(
			$hits,
			$where,
			Sussie_Actor::for_finding( $actor, $names ),
			null === $ip_fn ? Sussie_Request::ip() : (string) $ip_fn(),
			$from_sweep,
			$level
		);
	}

	/**
	 * Size of a value, for the finding. Walks it the way the detector does (same depth and item limits) and
	 * only counts: string lengths, and the length of an object's class name without descending into it. Never
	 * calls anything on an object.
	 *
	 * @param mixed $value Value.
	 */
	private static function value_length( $value ): int {
		$items = 0;
		return self::measure( $value, 0, $items );
	}

	/**
	 * @param mixed $value Value.
	 * @param int   $depth Current depth.
	 * @param int   $items Items counted so far.
	 */
	private static function measure( $value, int $depth, int &$items ): int {
		if ( $depth > Sussie_Packed_Detector::MAX_DEPTH || $items >= Sussie_Packed_Detector::MAX_ITEMS ) {
			return 0;
		}
		++$items;
		if ( is_string( $value ) ) {
			return strlen( $value );
		}
		if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) ) {
			return strlen( (string) $value );
		}
		if ( is_object( $value ) ) {
			return strlen( get_class( $value ) );
		}
		$total = 0;
		if ( is_array( $value ) ) {
			foreach ( $value as $child ) {
				if ( $items >= Sussie_Packed_Detector::MAX_ITEMS ) {
					break;
				}
				$total += self::measure( $child, $depth + 1, $items );
			}
		}
		return $total;
	}

	/**
	 * Hook: a meta row was added or updated.
	 *
	 * @param string $meta_type post, user, comment or term.
	 * @param int    $meta_id   Meta row ID.
	 * @param int    $object_id Owning object ID.
	 * @param string        $meta_key  Meta key.
	 * @param mixed         $value     Saved value.
	 * @param callable|null $old_fn    Returns what the field held before, or null for nothing before.
	 */
	public static function on_meta( string $meta_type, int $meta_id, int $object_id, string $meta_key, $value, ?callable $old_fn = null ): void {
		Sussie_Guard::run(
			static function () use ( $meta_type, $meta_id, $object_id, $meta_key, $value, $old_fn ): void {
				$short   = self::short_field_for_meta( $meta_type, $meta_key );
				$finding = self::inspect(
					$value,
					$short,
					static function () use ( $meta_type, $meta_id, $object_id, $meta_key ): array {
						return self::meta_where( $meta_type, $meta_id, $object_id, $meta_key );
					},
					array( 'Sussie_Actor', 'current' ),
					static function () use ( $meta_type, $object_id, $meta_key ): bool {
						$type = 'post' === $meta_type ? (string) get_post_type( $object_id ) : '';
						return self::known_writer( $meta_type . 'meta', $meta_key, $type );
					},
					false,
					null,
					$old_fn
				);
				if ( null !== $finding ) {
					Sussie_Store::record( $finding );
				}
			}
		);
	}

	/**
	 * Hook: a meta row is about to be updated. Only when the new value has code in it does it read the row's
	 * current value, so the "updated" hook can tell new code from code that was already there.
	 *
	 * @param string $meta_type post, user, comment or term.
	 * @param int    $meta_id   Meta row ID.
	 * @param string $meta_key  Meta key.
	 * @param mixed  $value     Value about to be saved.
	 */
	public static function before_meta_update( string $meta_type, int $meta_id, string $meta_key, $value ): void {
		if ( $meta_id <= 0 ) {
			return;
		}
		Sussie_Guard::run(
			static function () use ( $meta_type, $meta_id, $meta_key, $value ): void {
				if ( ! self::has_code( Sussie_Packed_Detector::scan( $value, self::short_field_for_meta( $meta_type, $meta_key ) ) ) ) {
					return;
				}
				$cols = self::meta_columns( $meta_type );
				if ( null === $cols ) {
					return;
				}
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One row by its ID, read once just before WordPress overwrites it; nothing to cache.
				$old = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT LEFT(meta_value, %d) FROM {$cols['table']} WHERE {$cols['id']} = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core meta table and column names from a fixed list.
						Sussie_Packed_Detector::SCAN_CAP,
						$meta_id
					)
				);
				if ( count( self::$held ) >= self::MAX_HELD ) {
					array_shift( self::$held );
				}
				self::$held[ $meta_type . ':' . $meta_id ] = null === $old ? null : (string) $old;
			}
		);
	}

	/**
	 * The value held for a row by before_meta_update(), once. Null when none was held.
	 *
	 * @param string $meta_type post, user, comment or term.
	 * @param int    $meta_id   Meta row ID.
	 * @return mixed
	 */
	public static function take_held( string $meta_type, int $meta_id ) {
		$key = $meta_type . ':' . $meta_id;
		if ( ! array_key_exists( $key, self::$held ) ) {
			return null;
		}
		$old = self::$held[ $key ];
		unset( self::$held[ $key ] );
		return $old;
	}

	/**
	 * What a new meta row is compared with: the newest other fields of the same object that hold PHP. A
	 * builder's version copy repeats code the page already has. Only called on a hit.
	 *
	 * @param string $meta_type post, user, comment or term.
	 * @param int    $meta_id   The new row's ID.
	 * @param int    $object_id Owning object ID.
	 * @return string[]|null
	 */
	public static function sibling_values( string $meta_type, int $meta_id, int $object_id ): ?array {
		$cols = self::meta_columns( $meta_type );
		if ( null === $cols || $object_id <= 0 ) {
			return null;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A few rows of one object, read once when a new row with code is saved; nothing to cache.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT LEFT(meta_value, %d) FROM {$cols['table']} WHERE {$cols['object']} = %d AND {$cols['id']} <> %d AND meta_value LIKE %s ORDER BY {$cols['id']} DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core meta table and column names from a fixed list.
				Sussie_Packed_Detector::SCAN_CAP,
				$object_id,
				$meta_id,
				'%' . $wpdb->esc_like( '<?php' ) . '%',
				self::SIBLING_ROWS
			)
		);
		return is_array( $rows ) ? array_map( 'strval', $rows ) : null;
	}

	/**
	 * Table and column names for a core meta type, or null for anything else.
	 *
	 * @param string $meta_type post, user, comment or term.
	 * @return array{table:string,id:string,object:string}|null
	 */
	private static function meta_columns( string $meta_type ): ?array {
		if ( ! in_array( $meta_type, array( 'post', 'user', 'comment', 'term' ), true ) ) {
			return null;
		}
		global $wpdb;
		return array(
			'table'  => $wpdb->prefix . $meta_type . 'meta',
			'id'     => 'user' === $meta_type ? 'umeta_id' : 'meta_id',
			'object' => $meta_type . '_id',
		);
	}

	/**
	 * Is this meta value something a person types into (so long base64 in it is suspect)? Only a few profile
	 * and billing fields are; plugins write long encoded values everywhere else. Pure.
	 *
	 * @param string $meta_type post, user, comment or term.
	 * @param string $meta_key  Meta key.
	 */
	public static function short_field_for_meta( string $meta_type, string $meta_key ): bool {
		if ( 'user' !== $meta_type ) {
			return false;
		}
		if ( in_array( $meta_key, array( 'first_name', 'last_name', 'nickname', 'description' ), true ) ) {
			return true;
		}
		return 0 === strpos( $meta_key, 'billing_' ) || 0 === strpos( $meta_key, 'shipping_' );
	}

	/**
	 * Where a meta row lives, in words. Only called after a hit.
	 *
	 * @param string $meta_type post, user, comment or term.
	 * @param int    $meta_id   Meta row ID.
	 * @param int    $object_id Owning object ID.
	 * @param string $meta_key  Meta key.
	 */
	public static function meta_where( string $meta_type, int $meta_id, int $object_id, string $meta_key ): array {
		$table = $meta_type . 'meta';
		$where = array(
			'table'        => $table,
			'row_id'       => $meta_id,
			'object_id'    => $object_id,
			'key'          => $meta_key,
			'subject_type' => 'code',
			'subject'      => $table . ':' . $object_id,
		);
		if ( 'post' === $meta_type ) {
			$where['label']        = sprintf( 'the details of %s %d', self::post_type_name( (string) get_post_type( $object_id ) ), $object_id );
			$where['subject_type'] = 'post';
			$where['subject']      = (string) $object_id;
		} elseif ( 'user' === $meta_type ) {
			$user                  = get_userdata( $object_id );
			$login                 = $user && ! empty( $user->user_login ) ? (string) $user->user_login : 'user ' . $object_id;
			$where['label']        = 'the profile of ' . $login;
			$where['subject_type'] = 'user';
			$where['subject']      = $login;
		} elseif ( 'comment' === $meta_type ) {
			$comment        = get_comment( $object_id );
			$kind           = $comment && 'review' === ( $comment->comment_type ?? '' ) ? 'review' : 'comment';
			$where['label'] = $kind . ' ' . $object_id;
		} else {
			$where['label'] = 'term ' . $object_id;
		}
		return $where;
	}

	/**
	 * Singular name of a post type, such as "Employee". Falls back to the type itself.
	 *
	 * @param string $type Post type.
	 */
	private static function post_type_name( string $type ): string {
		if ( '' === $type ) {
			return 'post';
		}
		$object = get_post_type_object( $type );
		return $object && ! empty( $object->labels->singular_name ) ? (string) $object->labels->singular_name : $type;
	}

	/**
	 * Hook: an option was added or updated.
	 *
	 * @param string        $option Option name.
	 * @param mixed         $value  New value.
	 * @param callable|null $old_fn Returns the old value, for an update.
	 */
	public static function on_option( string $option, $value, ?callable $old_fn = null ): void {
		if ( self::ignored_option( $option ) ) {
			return;
		}
		Sussie_Guard::run(
			static function () use ( $option, $value, $old_fn ): void {
				$finding = self::inspect(
					$value,
					false,
					static function () use ( $option ): array {
						return array(
							'table'        => 'options',
							'row_id'       => 0,
							'object_id'    => 0,
							'key'          => $option,
							'label'        => 'the setting ' . $option,
							'subject_type' => 'option',
							'subject'      => $option,
						);
					},
					array( 'Sussie_Actor', 'current' ),
					static function () use ( $option ): bool {
						return self::known_writer( 'option', $option, '' );
					},
					false,
					null,
					$old_fn
				);
				if ( null !== $finding ) {
					Sussie_Store::record( $finding );
				}
			}
		);
	}

	/**
	 * Filter: a post is about to be saved. Returns the data unchanged, always.
	 *
	 * @param array $data    Slashed post data.
	 * @param array $postarr Raw post array.
	 */
	public static function on_post_data( $data, $postarr = array() ) {
		Sussie_Guard::run(
			static function () use ( $data, $postarr ): void {
				$type = (string) ( $data['post_type'] ?? '' );
				if ( 'revision' === $type ) {
					return; // The post it copies is looked at when it is saved.
				}
				$id = (int) ( $postarr['ID'] ?? 0 );
				foreach ( array( 'post_content', 'post_excerpt' ) as $field ) {
					if ( ! isset( $data[ $field ] ) ) {
						continue;
					}
					$finding = self::inspect(
						wp_unslash( $data[ $field ] ), // The filter gets slashed data.
						false,
						static function () use ( $id, $type, $field ): array {
							$name = self::post_type_name( $type );
							return array(
								'table'        => 'posts',
								'row_id'       => $id,
								'object_id'    => $id,
								'key'          => $field,
								'label'        => $id > 0 ? $name . ' ' . $id : 'a new ' . $name,
								'subject_type' => $id > 0 ? 'post' : 'code',
								'subject'      => $id > 0 ? (string) $id : 'posts:0',
							);
						},
						array( 'Sussie_Actor', 'current' ),
						static function () use ( $field, $type ): bool {
							return self::known_writer( 'post', $field, $type );
						},
						false,
						null,
						static function () use ( $id, $field ) {
							return $id > 0 ? get_post_field( $field, $id, 'raw' ) : null;
						}
					);
					if ( null !== $finding ) {
						Sussie_Store::record( $finding );
					}
				}
			}
		);
		return $data;
	}

	/**
	 * Filter: a comment is about to be saved. Returns the data unchanged, always.
	 *
	 * @param array $commentdata Comment data.
	 */
	public static function on_comment( $commentdata ) {
		Sussie_Guard::run(
			static function () use ( $commentdata ): void {
				$kind = 'review' === ( $commentdata['comment_type'] ?? '' ) ? 'review' : 'comment';
				foreach ( array( 'comment_content', 'comment_author', 'comment_author_url' ) as $field ) {
					if ( ! isset( $commentdata[ $field ] ) ) {
						continue;
					}
					$finding = self::inspect(
						wp_unslash( $commentdata[ $field ] ), // The filter gets slashed data.
						true,
						static function () use ( $kind, $field ): array {
							return array(
								'table'        => 'comments',
								'row_id'       => 0,
								'object_id'    => 0,
								'key'          => $field,
								'label'        => 'a new ' . $kind,
								'subject_type' => 'code',
								'subject'      => 'comments:0',
							);
						},
						array( 'Sussie_Actor', 'current' ),
						static function (): bool {
							return false;
						}
					);
					if ( null !== $finding ) {
						Sussie_Store::record( $finding );
					}
				}
			}
		);
		return $commentdata;
	}

	/**
	 * Hook: Trustie Pro saved a new review. Reads its text with one prepared query; skips quietly if the
	 * reviews table is not there.
	 *
	 * @param int $review_id Review ID.
	 */
	public static function on_trustie_review( int $review_id ): void {
		if ( $review_id <= 0 ) {
			return;
		}
		Sussie_Guard::run(
			static function () use ( $review_id ): void {
				global $wpdb;
				$table  = esc_sql( $wpdb->prefix . 'tracksies_reviews' );
				$quiet  = $wpdb->suppress_errors( true );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One row of Trustie's own table, read once when a review is saved; the table name is the prefix plus a fixed name, escaped above; nothing to cache.
				$row    = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT author_name, title, content, custom_fields, response FROM {$table} WHERE id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is the prefix plus a fixed name.
						$review_id
					),
					ARRAY_A
				);
				$wpdb->suppress_errors( $quiet );
				if ( ! is_array( $row ) ) {
					return;
				}
				// Trustie stores custom fields as JSON, which backslashes every quote, so read them decoded.
				if ( isset( $row['custom_fields'] ) && is_string( $row['custom_fields'] ) && strlen( $row['custom_fields'] ) <= 1048576 ) {
					$decoded = json_decode( $row['custom_fields'], true, 16 );
					if ( is_array( $decoded ) ) {
						$row['custom_fields'] = $decoded;
					}
				}
				$finding = self::inspect(
					$row,
					true,
					static function () use ( $review_id ): array {
						return array(
							'table'        => 'tracksies_reviews',
							'row_id'       => $review_id,
							'object_id'    => $review_id,
							'key'          => 'review',
							'label'        => 'review ' . $review_id,
							'subject_type' => 'code',
							'subject'      => 'tracksies_reviews:' . $review_id,
						);
					},
					array( 'Sussie_Actor', 'current' ),
					static function (): bool {
						return false;
					}
				);
				if ( null !== $finding ) {
					Sussie_Store::record( $finding );
				}
			}
		);
	}

	/**
	 * Options Sussie never looks at. Same list as the settings check. Pure.
	 *
	 * @param string $option Option name.
	 */
	public static function ignored_option( string $option ): bool {
		return Sussie_Check_Settings::ignored( $option );
	}

	/**
	 * Does this key or post type belong to a builder or snippet plugin, which saves code on purpose? Pure.
	 *
	 * @param string $where_type Kind of row: 'option', 'postmeta', 'post' and so on.
	 * @param string $key        Meta key or option name.
	 * @param string $post_type  Post type of the owning post, or ''.
	 */
	public static function known_writer( string $where_type, string $key, string $post_type ): bool {
		if ( '' !== $post_type && in_array( $post_type, self::KNOWN_POST_TYPES, true ) ) {
			return true;
		}
		if ( in_array( $key, self::KNOWN_KEYS, true ) ) {
			return true;
		}
		if ( 'option' === $where_type ) {
			foreach ( self::KNOWN_OPTION_PREFIXES as $prefix ) {
				if ( 0 === strpos( $key, $prefix ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Is any hit a code marker? Pure.
	 *
	 * @param array $hits Detector hits.
	 */
	private static function has_code( array $hits ): bool {
		foreach ( $hits as $hit ) {
			if ( 'code' === ( $hit['kind'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Drops the code hits that were already in the field before the save. Pure.
	 *
	 * "<?php" stays only when a PHP piece is new or changed (compared by Sussie_Packed_Detector::code_pieces(),
	 * so a hijacked line in an existing block counts). Any other marker stays only when the old value didn't
	 * have it. Packed objects and dangerous classes always stay: they keep their own rules. Nothing before
	 * (null, '' or an empty list) means all of it counts.
	 *
	 * @param array $hits        Detector hits for the new value.
	 * @param mixed $value       The new value.
	 * @param mixed $old         What the field held before.
	 * @param bool  $short_field True for fields people type into.
	 */
	public static function only_new_code( array $hits, $value, $old, bool $short_field ): array {
		if ( null === $old || '' === $old || array() === $old ) {
			return $hits;
		}
		$old_markers = Sussie_Packed_Detector::code_markers( $old, $short_field );
		$kept        = array();
		foreach ( $hits as $hit ) {
			if ( 'code' !== ( $hit['kind'] ?? '' ) ) {
				$kept[] = $hit;
			} elseif ( 'php_open' === $hit['name'] ) {
				if ( array() !== array_diff_key( Sussie_Packed_Detector::code_pieces( $value ), Sussie_Packed_Detector::code_pieces( $old ) ) ) {
					$kept[] = $hit;
				}
			} elseif ( ! in_array( $hit['name'], $old_markers, true ) ) {
				$kept[] = $hit;
			}
		}
		return $kept;
	}

	/**
	 * Is any hit a packed object or a dangerous class? Pure.
	 *
	 * @param array $hits Detector hits.
	 */
	private static function has_packed( array $hits ): bool {
		foreach ( $hits as $hit ) {
			if ( in_array( $hit['kind'] ?? '', array( 'packed', 'dangerous_class' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * How loud is this? Null means say nothing. Pure.
	 *
	 * Code hits reach here only when they are new or changed (inspect() drops the rest), so code is never
	 * quiet because of who saved it or which plugin writes the field: a hijacked builder block must show
	 * (Sarah, 15 Dec 2026). New "<?php" → Worth a look; any other new marker → Look now.
	 *
	 * @param array $hits         Detector hits.
	 * @param array $actor        Output of Sussie_Actor::current().
	 * @param bool  $known_writer A builder or snippet plugin normally writes this. No longer changes the level;
	 *                            the finding's details record it instead.
	 * @param bool  $from_sweep   Found by the hourly sweep rather than at save time.
	 */
	public static function level( array $hits, array $actor, bool $known_writer, bool $from_sweep ): ?string {
		if ( empty( $hits ) ) {
			return null;
		}
		if ( self::has_packed( $hits ) ) {
			if ( $from_sweep || empty( $actor['user_id'] ) || ! Sussie_Actor::is_known( $actor ) || Sussie_Actor::is_low_level( $actor ) ) {
				return Sussie_Finding::LOOK_NOW;
			}
			return Sussie_Finding::WORTH_A_LOOK;
		}
		if ( $from_sweep ) {
			return null;
		}
		foreach ( $hits as $hit ) {
			if ( 'code' === ( $hit['kind'] ?? '' ) && 'php_open' !== ( $hit['name'] ?? '' ) ) {
				return Sussie_Finding::LOOK_NOW;
			}
		}
		return Sussie_Finding::WORTH_A_LOOK;
	}

	/**
	 * Build the finding. Holds names and places only, never the saved text. Pure.
	 *
	 * @param array  $hits       Detector hits.
	 * @param array  $where      table, row_id, object_id, key, label, subject_type, subject, length.
	 * @param array  $actor      Output of Sussie_Actor::for_finding().
	 * @param string $ip         IP address.
	 * @param bool   $from_sweep Found by the hourly sweep.
	 * @param string $level      Result of level(), which the caller has already checked is not null.
	 */
	public static function finding( array $hits, array $where, array $actor, string $ip, bool $from_sweep, string $level ): array {
		$names  = array_values( array_map( 'strval', array_column( $hits, 'name' ) ) );
		$packed = self::has_packed( $hits );
		$label  = (string) $where['label'];
		$shown  = array_map(
			static function ( string $name ): string {
				return self::MARKER_NAMES[ $name ] ?? $name;
			},
			$names
		);

		if ( $from_sweep && empty( $actor['user_id'] ) ) {
			$actor['label'] = self::SWEEP_WHO_LABEL;
		}

		if ( $packed ) {
			if ( $from_sweep ) {
				$headline = sprintf(
					/* translators: %s: where it was found, such as "the details of Employee 12". */
					__( "A packed PHP object turned up in %s, and Sussie didn't see it being saved the usual way.", 'sussie' ),
					$label
				);
			} else {
				$headline = sprintf(
					/* translators: %s: where it was saved. */
					__( 'A packed PHP object was saved into %s.', 'sussie' ),
					$label
				);
			}
			$why = __( "Packed objects can make a site run code when they're unpacked.", 'sussie' );
		} else {
			$headline = sprintf(
				/* translators: %s: where it was saved. */
				__( 'Something that looks like code was saved into %s.', 'sussie' ),
				$label
			);
			$why = __( 'Code in saved data can be a way back in, or a sign a plugin let something through.', 'sussie' );
		}

		if ( $from_sweep ) {
			$who = __( 'Sussie found it in its hourly check of new database rows.', 'sussie' );
		} elseif ( ! empty( $actor['user_id'] ) ) {
			$who = sprintf(
				/* translators: %s: who was logged in, such as "pwn (Customer)". */
				__( 'It was saved by %s.', 'sussie' ),
				(string) ( $actor['label'] ?? '' )
			);
		} elseif ( ! Sussie_Actor::is_known( $actor ) ) {
			$who = __( "Sussie couldn't tell who was logged in when it was saved.", 'sussie' );
		} else {
			$who = __( 'No one was logged in when it was saved.', 'sussie' );
		}

		if ( $from_sweep ) {
			$check = sprintf(
				/* translators: %s: where it was found. */
				__( '%s, and which plugin writes to it.', 'sussie' ),
				$label
			);
		} else {
			$check = sprintf(
				/* translators: %s: where it was saved. */
				__( '%s and who saved it.', 'sussie' ),
				$label
			);
		}

		$details = array(
			'table'     => (string) $where['table'],
			'row_id'    => (int) $where['row_id'],
			'object_id' => (int) $where['object_id'],
			'key'       => (string) $where['key'],
			'markers'   => $names,
			'length'    => (int) $where['length'],
			'source'    => $from_sweep ? 'sweep' : 'saved',
		);
		if ( isset( $where['builder_field'] ) ) {
			$details['builder_field'] = (bool) $where['builder_field'];
		}

		return Sussie_Finding::make(
			'packed_code',
			$level,
			array(
				'headline'          => ucfirst( $headline ),
				'what'              => sprintf(
					/* translators: %s: names of what was spotted, comma separated. */
					__( 'Found: %s.', 'sussie' ),
					implode( ', ', $shown )
				),
				'why'               => $why . ' ' . $who,
				'what_to_check'     => ucfirst( $check ),
				'subject_type'      => (string) $where['subject_type'],
				'subject'           => (string) $where['subject'],
				'ip'                => $ip,
				'actor'             => $actor,
				'fingerprint_parts' => array( $where['table'], $where['object_id'], $where['key'], implode( ',', $names ) ),
				'details'           => $details,
			)
		);
	}
}
