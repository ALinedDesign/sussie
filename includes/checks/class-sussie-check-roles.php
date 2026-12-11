<?php
/**
 * Check: a new administrator, or an account given more power than it had.
 *
 * A plugin flaw can grant power without anyone using the Users screen, so this
 * watches the role hooks and the capabilities meta write itself.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Check_Roles implements Sussie_Check {

	const POWER_CAPS = array( 'manage_options', 'edit_users', 'promote_users', 'install_plugins', 'edit_plugins', 'unfiltered_html' );

	public function key(): string {
		return 'role_change';
	}

	public function label(): string {
		return __( 'New administrator or role change', 'sussie' );
	}

	public function register(): void {
		// Power is detected on the capabilities meta write only: every core path writes it first.
		add_action(
			'set_user_role',
			static function ( $user_id, $role, $old_roles = array() ): void {
				Sussie_Guard::run( array( __CLASS__, 'on_role_set' ), $user_id, $role, $old_roles );
			},
			10,
			3
		);
		add_action(
			'add_user_meta',
			static function ( $user_id, $meta_key, $value ): void {
				Sussie_Guard::run( array( __CLASS__, 'on_meta_write' ), $user_id, $meta_key, $value );
			},
			10,
			3
		);
		add_action(
			'update_user_meta',
			static function ( $meta_id, $user_id, $meta_key, $value ): void {
				Sussie_Guard::run( array( __CLASS__, 'on_meta_write' ), $user_id, $meta_key, $value, $meta_id );
			},
			10,
			4
		);
	}

	/**
	 * The power caps true in $new_caps and not true in $old_caps, in POWER_CAPS order. Pure.
	 *
	 * @param array $old_caps cap => bool.
	 * @param array $new_caps cap => bool.
	 * @return string[]
	 */
	public static function gained_power( array $old_caps, array $new_caps ): array {
		$gained = array();
		foreach ( self::POWER_CAPS as $cap ) {
			if ( ! empty( $new_caps[ $cap ] ) && empty( $old_caps[ $cap ] ) ) {
				$gained[] = $cap;
			}
		}
		return $gained;
	}

	/**
	 * A capabilities meta value (role => true, cap => true) as a flat cap map. A key that isn't a role is a direct cap.
	 *
	 * @param array         $roles_or_meta Capabilities meta value, or a list of role keys.
	 * @param callable|null $role_caps     role key => cap map, or null when it isn't a role. Defaults to wp_roles().
	 * @return array cap => true.
	 */
	public static function caps_for( array $roles_or_meta, ?callable $role_caps = null ): array {
		if ( null === $role_caps ) {
			$role_caps = array( __CLASS__, 'wp_role_caps' );
		}
		$caps = array();
		foreach ( $roles_or_meta as $key => $value ) {
			if ( is_int( $key ) && is_string( $value ) ) { // A plain list of role keys.
				$key   = $value;
				$value = true;
			}
			if ( ! $value ) {
				continue;
			}
			$key        = (string) $key;
			$role_known = $role_caps( $key );
			if ( is_array( $role_known ) ) {
				foreach ( $role_known as $cap => $on ) {
					if ( $on ) {
						$caps[ (string) $cap ] = true;
					}
				}
			} else {
				$caps[ $key ] = true;
			}
		}
		return $caps;
	}

	/**
	 * Default role lookup. Null when WordPress has no such role.
	 *
	 * @param string $role Role key.
	 * @return array|null
	 */
	public static function wp_role_caps( string $role ): ?array {
		if ( ! function_exists( 'wp_roles' ) ) {
			return null;
		}
		$roles = wp_roles();
		if ( ! $roles ) {
			return null;
		}
		$object = $roles->get_role( $role );
		return $object ? (array) $object->capabilities : null;
	}

	/**
	 * Role display name, or the key with its first letter upper-cased. Pure.
	 *
	 * @param string $role       Role key.
	 * @param array  $role_names role => Display Name.
	 */
	public static function role_label( string $role, array $role_names ): string {
		return isset( $role_names[ $role ] ) ? (string) $role_names[ $role ] : ucfirst( $role );
	}

	/**
	 * "a, b and c". Pure.
	 *
	 * @param string[] $gained Power caps.
	 */
	public static function plain_caps( array $gained ): string {
		$plain = array(
			'manage_options'  => __( 'change site settings', 'sussie' ),
			'edit_users'      => __( 'edit other accounts', 'sussie' ),
			'promote_users'   => __( "change people's roles", 'sussie' ),
			'install_plugins' => __( 'install plugins', 'sussie' ),
			'edit_plugins'    => __( 'edit plugin code', 'sussie' ),
			'unfiltered_html' => __( 'add any code to pages', 'sussie' ),
		);
		$words = array();
		foreach ( $gained as $cap ) {
			if ( isset( $plain[ $cap ] ) ) {
				$words[] = $plain[ $cap ];
			}
		}
		if ( count( $words ) <= 1 ) {
			return implode( '', $words );
		}
		$last = array_pop( $words );
		return implode( ', ', $words ) . __( ' and ', 'sussie' ) . $last;
	}

	/**
	 * The "why" line, chosen by who made the change. Pure.
	 *
	 * @param array $actor Output of Sussie_Actor::for_finding().
	 */
	public static function why_for( array $actor ): string {
		if ( empty( $actor['user_id'] ) ) {
			if ( array_key_exists( 'known', $actor ) && ! $actor['known'] ) {
				return __( 'It happened early in the page load, before WordPress had worked out who was logged in. Role changes made in Users happen later than that.', 'sussie' );
			}
			return __( 'This happened with no one logged in, which normal role changes never do.', 'sussie' );
		}
		if ( ! empty( $actor['admin'] ) ) {
			return __( 'New administrators can change anything on the site. Make sure you know who added this one.', 'sussie' );
		}
		return sprintf(
			/* translators: %s: who was logged in, such as "pwn (Customer)". */
			__( "This was done by %s, who can't normally change roles. A plugin may have let them past its permission check.", 'sussie' ),
			(string) ( $actor['label'] ?? '' )
		);
	}

	/**
	 * Power gained. Every path that sees the same gain builds the same fingerprint. Pure.
	 *
	 * @param string   $login        User login.
	 * @param string[] $gained       Power caps gained (not empty).
	 * @param string   $role_label   Display name of the role that grants it, or '' when a direct capability does.
	 * @param bool     $became_admin Became an administrator.
	 * @param array    $actor        Output of Sussie_Actor::for_finding().
	 * @param string   $ip           IP address.
	 */
	public static function power_finding( string $login, array $gained, string $role_label, bool $became_admin, array $actor, string $ip ): array {
		if ( $became_admin ) {
			$headline = sprintf(
				/* translators: %s: username. */
				__( '%s became an administrator.', 'sussie' ),
				$login
			);
		} elseif ( '' === $role_label ) {
			// Granted by a direct capability, not by a role the user didn't have.
			$headline = sprintf(
				/* translators: 1: username, 2: plain-words list of what they can now do. */
				__( '%1$s can now %2$s.', 'sussie' ),
				$login,
				self::plain_caps( $gained )
			);
		} else {
			$headline = sprintf(
				/* translators: 1: username, 2: role name, 3: plain-words list of what it can do. */
				__( '%1$s was given the %2$s role, which can %3$s.', 'sussie' ),
				$login,
				$role_label,
				self::plain_caps( $gained )
			);
		}
		return Sussie_Finding::make(
			'role_change',
			Sussie_Finding::LOOK_NOW,
			array(
				'headline'          => $headline,
				'why'               => self::why_for( $actor ),
				'what_to_check'     => sprintf(
					/* translators: %s: username. */
					__( 'Check %s under Users, and who changed it.', 'sussie' ),
					$login
				),
				'subject_type'      => 'user',
				'subject'           => $login,
				'ip'                => $ip,
				'actor'             => $actor,
				'fingerprint_parts' => array( 'power', implode( ',', $gained ) ),
				'details'           => array(
					'gained' => implode( ',', $gained ),
					'role'   => $role_label,
				),
			)
		);
	}

	/**
	 * A role change that gave no power. Pure.
	 *
	 * @param string $login     User login.
	 * @param string $old_label Old role(s), as words.
	 * @param string $new_role  New role key.
	 * @param string $new_label New role display name.
	 * @param array  $actor     Output of Sussie_Actor::for_finding().
	 * @param string $ip        IP address.
	 */
	public static function role_finding( string $login, string $old_label, string $new_role, string $new_label, array $actor, string $ip ): array {
		return Sussie_Finding::make(
			'role_change',
			Sussie_Finding::WORTH_A_LOOK,
			array(
				'headline'          => sprintf(
					/* translators: 1: username, 2: old role, 3: new role. */
					__( "%1\$s's role changed from %2\$s to %3\$s.", 'sussie' ),
					$login,
					$old_label,
					$new_label
				),
				'why'               => __( 'Role changes are normally made by an administrator in Users.', 'sussie' ),
				'what_to_check'     => sprintf(
					/* translators: %s: username. */
					__( 'Check %s under Users.', 'sussie' ),
					$login
				),
				'subject_type'      => 'user',
				'subject'           => $login,
				'ip'                => $ip,
				'actor'             => $actor,
				'fingerprint_parts' => array( 'role', $new_role ),
				'details'           => array(
					'from' => $old_label,
					'to'   => $new_label,
				),
			)
		);
	}

	/**
	 * Does this meta key name the capabilities row? The meta_key column is case-insensitive in MySQL,
	 * so "WP_CAPABILITIES" or a trailing-space or accented variant writes the same row. Pure.
	 *
	 * @param string $key    Meta key being written.
	 * @param string $prefix $wpdb->prefix.
	 */
	public static function is_caps_key( string $key, string $prefix ): bool {
		$norm = static function ( string $k ): string {
			$k = strtolower( rtrim( $k ) ); // MySQL PAD SPACE ignores trailing spaces only.
			return function_exists( 'remove_accents' ) ? strtolower( remove_accents( $k ) ) : $k;
		};
		return $norm( $key ) === $norm( $prefix . 'capabilities' );
	}

	/**
	 * Could this key still be collation-equal to the caps key although is_caps_key() said no?
	 * Case and trailing spaces are already handled, so only a key with a byte outside printable ASCII can be. Pure.
	 *
	 * @param string $key Meta key being written.
	 */
	public static function needs_row_lookup( string $key ): bool {
		return 1 === preg_match( '/[^\x20-\x7E]/', $key );
	}

	/**
	 * What a capabilities meta write gains. Pure, with the role lookup injected.
	 *
	 * @param array    $old_meta  Capabilities meta before (role/cap => bool).
	 * @param array    $new_meta  Capabilities meta after.
	 * @param callable $role_caps role key => cap map, or null when it isn't a role.
	 * @return array{gained:string[],role:string,became_admin:bool} role is '' when no newly held role grants the gain.
	 */
	public static function meta_gain( array $old_meta, array $new_meta, callable $role_caps ): array {
		$keys     = static function ( array $meta ): array {
			$out = array();
			foreach ( $meta as $key => $on ) {
				if ( $on ) {
					$out[] = (string) $key;
				}
			}
			return $out;
		};
		$old_keys = $keys( $old_meta );
		$new_keys = $keys( $new_meta );
		$gained   = self::gained_power( self::caps_for( $old_keys, $role_caps ), self::caps_for( $new_keys, $role_caps ) );
		$role     = '';
		$admin    = false;
		if ( ! empty( $gained ) ) {
			foreach ( $new_keys as $key ) {
				if ( in_array( $key, $old_keys, true ) || ! is_array( $role_caps( $key ) ) ) {
					continue; // Already held, or a direct cap.
				}
				if ( array_intersect( $gained, array_keys( self::caps_for( array( $key ), $role_caps ) ) ) ) {
					$role = $key;
					break;
				}
			}
			$admin = in_array( 'administrator', $new_keys, true ) && ! in_array( 'administrator', $old_keys, true );
		}
		return array(
			'gained'       => $gained,
			'role'         => $role,
			'became_admin' => $admin,
		);
	}

	/**
	 * Users whose power change was already recorded in this request.
	 *
	 * @var array<int,bool>
	 */
	private static $power_seen = array();

	/**
	 * The per-user flag after a capabilities write: set when that write gained power, cleared when it didn't,
	 * so it means "the latest caps write for this user gained power". Pure.
	 *
	 * @param array $seen    user id => true.
	 * @param int   $user_id User id.
	 * @param bool  $gained  Whether this write gained power.
	 * @return array
	 */
	public static function flag_after_write( array $seen, int $user_id, bool $gained ): array {
		unset( $seen[ $user_id ] );
		if ( $gained ) {
			$seen[ $user_id ] = true;
		}
		return $seen;
	}

	private static function role_names(): array {
		return function_exists( 'wp_roles' ) ? (array) wp_roles()->role_names : array();
	}

	/**
	 * Role change with no power gained. The power case is handled once, on the meta write.
	 *
	 * @param int      $user_id   User id.
	 * @param string   $role      New role.
	 * @param string[] $old_roles Roles before.
	 */
	public static function on_role_set( int $user_id, string $role, array $old_roles ): void {
		if ( ! empty( self::$power_seen[ $user_id ] ) ) {
			return;
		}
		$old_roles = array_values( array_map( 'strval', $old_roles ) );
		// No old role means the account was just created, not changed.
		if ( empty( $old_roles ) || array( $role ) === $old_roles ) {
			return;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		$names = self::role_names();
		$old   = implode( ', ', array_map( static fn( $r ) => self::role_label( (string) $r, $names ), $old_roles ) );
		$actor = Sussie_Actor::for_finding( Sussie_Actor::current(), $names );
		Sussie_Store::record(
			self::role_finding( (string) $user->user_login, $old, $role, self::role_label( $role, $names ), $actor, Sussie_Request::ip() )
		);
	}

	/**
	 * Before-write hook for add_user_meta / update_user_meta.
	 *
	 * @param int    $user_id  User id.
	 * @param string $meta_key Meta key.
	 * @param mixed  $value    Value about to be written.
	 * @param int    $meta_id  Row id (update path only; 0 on add).
	 */
	public static function on_meta_write( int $user_id, string $meta_key, $value, $meta_id = 0 ): void {
		global $wpdb;
		$canonical = $wpdb->prefix . 'capabilities';
		$is_caps   = self::is_caps_key( $meta_key, $wpdb->prefix );
		if ( ! $is_caps && (int) $meta_id > 0 && self::needs_row_lookup( $meta_key ) ) {
			// MySQL collation can treat more keys as equal than we can normalise (fullwidth letters and the like):
			// ask the database whether this row is the capabilities row.
			$row     = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Must read the live row at the moment of the write; a cached answer would defeat the check.
				$wpdb->prepare( "SELECT umeta_id FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s LIMIT 1", $user_id, $canonical )
			);
			$is_caps = null !== $row && (int) $row === (int) $meta_id;
		}
		if ( ! $is_caps || ! is_array( $value ) ) {
			return;
		}
		$old = get_user_meta( $user_id, $canonical, true );
		$old = is_array( $old ) ? $old : array();
		$res = self::meta_gain( $old, $value, array( __CLASS__, 'wp_role_caps' ) );
		self::$power_seen = self::flag_after_write( self::$power_seen, $user_id, ! empty( $res['gained'] ) );
		if ( empty( $res['gained'] ) ) {
			return;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		$names = self::role_names();
		$label = '' === $res['role'] ? '' : self::role_label( $res['role'], $names );
		$actor = Sussie_Actor::for_finding( Sussie_Actor::current(), $names );
		Sussie_Store::record(
			self::power_finding( (string) $user->user_login, $res['gained'], $label, $res['became_admin'], $actor, Sussie_Request::ip() )
		);
	}
}
