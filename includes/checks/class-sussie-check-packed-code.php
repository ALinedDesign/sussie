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
		'ct_builder_shortcodes',
		'ct_builder_json',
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

	public function register(): void {
		foreach ( array( 'post', 'user', 'comment', 'term' ) as $meta_type ) {
			$callback = static function ( $meta_id = 0, $object_id = 0, $meta_key = '', $value = null ) use ( $meta_type ): void {
				self::on_meta( $meta_type, (int) $meta_id, (int) $object_id, (string) $meta_key, $value );
			};
			add_action( 'added_' . $meta_type . '_meta', $callback, 10, 4 );
			add_action( 'updated_' . $meta_type . '_meta', $callback, 10, 4 );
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
				self::on_option( (string) $option, $value );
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
	 * hit does it resolve the actor, the location and the known-writer answer (all lazily), then the level, and
	 * only when the level is not null builds the finding. It never unpacks or runs the value, and the finding
	 * never holds it.
	 *
	 * @param mixed    $value            The value saved (string, array or object).
	 * @param bool     $short_field      True for fields people type into.
	 * @param callable $where_fn         Returns table, row_id, object_id, key, label, subject_type, subject.
	 * @param callable $actor_fn         Returns the Sussie_Actor::current() shape.
	 * @param callable $known_writer_fn  Returns true when a builder or snippet plugin normally writes this.
	 * @param bool     $from_sweep       Found by the hourly sweep rather than at save time.
	 * @param callable $ip_fn            Returns the IP address. Defaults to Sussie_Request::ip().
	 * @return array|null A finding ready for Sussie_Store::record(), or null for nothing to say.
	 */
	public static function inspect( $value, bool $short_field, callable $where_fn, callable $actor_fn, callable $known_writer_fn, bool $from_sweep = false, ?callable $ip_fn = null ): ?array {
		$hits = Sussie_Packed_Detector::scan( $value, $short_field );
		if ( empty( $hits ) ) {
			return null;
		}
		$actor = (array) $actor_fn();
		$level = self::level( $hits, $actor, (bool) $known_writer_fn(), $from_sweep );
		if ( null === $level ) {
			return null;
		}
		$where           = (array) $where_fn();
		$where['length'] = self::value_length( $value );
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
	 * @param string $meta_key  Meta key.
	 * @param mixed  $value     Saved value.
	 */
	public static function on_meta( string $meta_type, int $meta_id, int $object_id, string $meta_key, $value ): void {
		Sussie_Guard::run(
			static function () use ( $meta_type, $meta_id, $object_id, $meta_key, $value ): void {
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
					}
				);
				if ( null !== $finding ) {
					Sussie_Store::record( $finding );
				}
			}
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
	 * Hook: an option was added or updated. Only the new value is looked at.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  New value.
	 */
	public static function on_option( string $option, $value ): void {
		if ( self::ignored_option( $option ) ) {
			return;
		}
		Sussie_Guard::run(
			static function () use ( $option, $value ): void {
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
					}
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
	 * @param array $hits         Detector hits.
	 * @param array $actor        Output of Sussie_Actor::current().
	 * @param bool  $known_writer A builder or snippet plugin normally writes this.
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
		if ( $known_writer && Sussie_Actor::is_admin( $actor ) ) {
			return null;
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
