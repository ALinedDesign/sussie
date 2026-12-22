<?php
/**
 * Check: site settings an attacker would flip, and any option that controls access.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Check_Settings implements Sussie_Check {

	public function key(): string {
		return 'settings_flip';
	}

	public function label(): string {
		return __( 'Settings flipped', 'sussie' );
	}

	public function register(): void {
		add_action(
			'updated_option',
			static function ( $option, $old = null, $new = null ): void {
				Sussie_Guard::run( array( __CLASS__, 'on_change' ), $option, $old, $new );
			},
			10,
			3
		);
		add_action(
			'added_option',
			static function ( $option, $value = null ): void {
				Sussie_Guard::run( array( __CLASS__, 'on_change' ), $option, null, $value );
			},
			10,
			2
		);
	}

	/**
	 * Options Sussie never looks at: its own, transients and the cron array. Pure.
	 *
	 * @param string $option Option name.
	 */
	public static function ignored( string $option ): bool {
		return 0 === strpos( $option, 'sussie_' )
			|| 0 === strpos( $option, '_transient_' )
			|| 0 === strpos( $option, '_site_transient_' )
			|| 'cron' === $option;
	}

	/**
	 * Scalar option value as trimmed text. Never unserializes. Pure.
	 *
	 * @param mixed $value Value.
	 */
	private static function text( $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Did a text setting change? Trailing slashes, spaces and case don't count. Pure.
	 *
	 * @param mixed $old Old value.
	 * @param mixed $new New value.
	 */
	private static function text_changed( $old, $new ): bool {
		$norm = static function ( $v ): string {
			return strtolower( rtrim( self::text( $v ), '/' ) );
		};
		return $norm( $old ) !== $norm( $new );
	}

	/**
	 * Truthy the way WordPress treats a checkbox option. Pure.
	 *
	 * @param mixed $value Value.
	 */
	private static function on( $value ): bool {
		if ( is_string( $value ) ) {
			$value = trim( $value );
			return '' !== $value && '0' !== $value;
		}
		return (bool) $value;
	}

	/**
	 * Capabilities of a role entry in the user_roles option. Pure.
	 *
	 * @param mixed $entry Role entry.
	 * @return array
	 */
	private static function entry_caps( $entry ): array {
		return is_array( $entry ) && isset( $entry['capabilities'] ) && is_array( $entry['capabilities'] ) ? $entry['capabilities'] : array();
	}

	/**
	 * The role that gained a power cap, with what it gained. A role already in $old that gained power wins
	 * (first in new-array order); otherwise the first role that only appears in $new, which counts as going
	 * from no caps. Pure.
	 *
	 * @param mixed $old Old user_roles value.
	 * @param mixed $new New user_roles value.
	 * @return array{role:string,gained:string[],created:bool}|null created is true when the role is new.
	 */
	public static function roles_gain( $old, $new ): ?array {
		if ( ! is_array( $new ) ) {
			return null;
		}
		$old   = is_array( $old ) ? $old : array();
		$first = null;
		foreach ( $new as $role => $entry ) {
			$gained = Sussie_Check_Roles::gained_power( self::entry_caps( $old[ $role ] ?? null ), self::entry_caps( $entry ) );
			if ( empty( $gained ) ) {
				continue;
			}
			$found = array(
				'role'    => (string) $role,
				'gained'  => $gained,
				'created' => ! array_key_exists( $role, $old ),
			);
			if ( ! $found['created'] ) {
				return $found;
			}
			if ( null === $first ) {
				$first = $found;
			}
		}
		return $first;
	}

	/**
	 * Is this a name Sussie looks at all? Cheap and pure, so the hook can return before resolving the user. Pure.
	 *
	 * @param string $option Option name.
	 * @param string $prefix $wpdb->get_blog_prefix().
	 */
	public static function watched_name( string $option, string $prefix ): bool {
		$name = strtolower( $option );
		if ( in_array( $name, array( 'users_can_register', 'default_role', 'siteurl', 'home', 'admin_email', 'new_admin_email', strtolower( $prefix . 'user_roles' ) ), true ) ) {
			return true;
		}
		return false !== strpos( $name, 'capabilities' ) || false !== strpos( $name, 'role' );
	}

	/**
	 * Power caps a role holds. Pure, with the lookup injected.
	 *
	 * @param string   $role      Role key.
	 * @param callable $role_caps role key => cap map.
	 * @return string[]
	 */
	private static function role_power( string $role, callable $role_caps ): array {
		$caps = $role_caps( $role );
		return Sussie_Check_Roles::gained_power( array(), is_array( $caps ) ? $caps : array() );
	}

	/**
	 * Level for a setting that an admin may legitimately change. Pure.
	 *
	 * @param array $actor      Actor.
	 * @param bool  $background Cron, WP-CLI or Action Scheduler.
	 * @param bool  $created    The option was just created (plugin installs and upgrades do that with no one logged in).
	 */
	private static function soft_level( array $actor, bool $background, bool $created = false ): string {
		if ( self::quiet_actor( $actor, $background ) || ( empty( $actor['user_id'] ) && $created ) ) {
			return Sussie_Finding::WORTH_A_LOOK;
		}
		return Sussie_Finding::LOOK_NOW;
	}

	/**
	 * An admin, or no one in a background run: who normally writes these. Pure.
	 */
	private static function quiet_actor( array $actor, bool $background ): bool {
		return Sussie_Actor::is_admin( $actor ) || ( empty( $actor['user_id'] ) && $background );
	}

	/**
	 * Only on or off: a yes/no marker, which can't name a role, a permission or an account. Pure.
	 *
	 * @param mixed $value Option value.
	 */
	private static function is_on_off( $value ): bool {
		return is_bool( $value ) || in_array( $value, array( 0, 1, '0', '1', 'yes', 'no', 'on', 'off' ), true );
	}

	/**
	 * Is this change suss? Pure. First match wins.
	 *
	 * @param string   $option     Option name.
	 * @param mixed    $old        Old value (null when the option was just added).
	 * @param mixed    $new        New value.
	 * @param array    $actor      Output of Sussie_Actor::current().
	 * @param string   $prefix     $wpdb->get_blog_prefix().
	 * @param callable $role_caps  role key => cap map ([] when the role is missing).
	 * @param bool     $background True under cron or WP-CLI, where scheduled and maintainer writes happen.
	 * @return array{level:string,kind:string}|null
	 */
	public static function assess( string $option, $old, $new, array $actor, string $prefix, callable $role_caps, bool $background = false ): ?array {
		$name = strtolower( $option );
		switch ( $name ) {
			case 'users_can_register':
				if ( ! self::on( $old ) && self::on( $new ) ) {
					return array(
						'level' => self::soft_level( $actor, $background ),
						'kind'  => 'registration_on',
					);
				}
				return null;
			case 'default_role':
				if ( '' !== self::text( $new ) && ! empty( self::role_power( self::text( $new ), $role_caps ) ) ) {
					return array(
						'level' => Sussie_Finding::LOOK_NOW,
						'kind'  => 'default_role',
					);
				}
				if ( self::quiet_actor( $actor, $background ) ) {
					return null;
				}
				break; // Anyone else writing an access setting still reaches the watched-option rule below.
			case 'siteurl':
			case 'home':
				return self::text_changed( $old, $new ) ? array(
					'level' => Sussie_Finding::LOOK_NOW,
					'kind'  => 'site_address',
				) : null;
			case 'admin_email':
			case 'new_admin_email':
				return self::text_changed( $old, $new ) ? array(
					'level' => self::soft_level( $actor, $background ),
					'kind'  => 'admin_email',
				) : null;
		}
		if ( strtolower( $prefix . 'user_roles' ) === $name ) {
			$gain = self::roles_gain( $old, $new );
			if ( null !== $gain ) {
				// A role that only exists in the new value comes from a plugin or role manager being set up.
				$soft = $gain['created'] && self::quiet_actor( $actor, $background );
				return array(
					'level' => $soft ? Sussie_Finding::WORTH_A_LOOK : Sussie_Finding::LOOK_NOW,
					'kind'  => 'roles_gained',
				);
			}
			if ( self::quiet_actor( $actor, $background ) ) {
				return null;
			}
			if ( empty( $actor['user_id'] ) ) {
				// No power gained, with no one (or no one Sussie could see) logged in: plugin upgrade routines
				// (WooCommerce check_version on init) add caps like this on the first request after an update.
				return array(
					'level' => Sussie_Finding::WORTH_A_LOOK,
					'kind'  => 'capability_option',
				);
			}
		}
		if ( false !== strpos( $name, 'capabilities' ) || false !== strpos( $name, 'user_roles' ) || false !== strpos( $name, 'role' ) ) {
			if ( null === $old && self::is_on_off( $new ) && self::quiet_actor( $actor, $background ) ) {
				// A plugin's one-off "done" marker after an update (SEOPress Pro 10.5's redirections_roles_cleared).
				// Turning an existing setting on, or a new one holding anything more, still counts.
				return null;
			}
			return array(
				'level' => self::soft_level( $actor, $background, null === $old ),
				'kind'  => 'capability_option',
			);
		}
		return null;
	}

	/**
	 * Build the finding. Pure.
	 *
	 * @param array    $assessed   Output of assess().
	 * @param string   $option     Option name.
	 * @param mixed    $old        Old value.
	 * @param mixed    $new        New value.
	 * @param array    $actor      Output of Sussie_Actor::for_finding().
	 * @param string   $ip         IP address.
	 * @param array    $role_names role => Display Name.
	 * @param callable $role_caps  role key => cap map.
	 * @param string   $prefix     $wpdb->get_blog_prefix().
	 * @param bool     $background Under cron or WP-CLI.
	 */
	public static function finding( array $assessed, string $option, $old, $new, array $actor, string $ip, array $role_names, callable $role_caps, string $prefix, bool $background = false ): array {
		$kind     = $assessed['kind'];
		$parts    = array( 'setting', $kind );
		$details  = array(
			'option' => $option,
			'kind'   => $kind,
		);
		$new_text = self::text( $new );
		if ( in_array( $kind, array( 'site_address', 'admin_email', 'default_role' ), true ) ) {
			$details['from'] = self::text( $old );
			$details['to']   = $new_text;
		}

		switch ( $kind ) {
			case 'registration_on':
				$headline = __( 'Anyone can now make an account on this site.', 'sussie' );
				$why      = __( 'The "Anyone can register" setting was turned on. Sites that don\'t take sign-ups usually keep it off.', 'sussie' );
				$check    = __( 'Settings → General, and who changed it.', 'sussie' );
				break;
			case 'default_role':
				$headline = sprintf(
					/* translators: %s: role name. */
					__( 'New accounts will now be made as %s.', 'sussie' ),
					Sussie_Check_Roles::role_label( $new_text, $role_names )
				);
				$why      = sprintf(
					/* translators: %s: plain-words list of what the role can do. */
					__( 'That role can %s, so anyone who signs up would get it.', 'sussie' ),
					Sussie_Check_Roles::plain_caps( self::role_power( $new_text, $role_caps ) )
				);
				$check    = __( 'Settings → General → New User Default Role.', 'sussie' );
				break;
			case 'site_address':
				$headline = sprintf(
					/* translators: %s: new address. */
					__( "The site's address was changed to %s.", 'sussie' ),
					$new_text
				);
				$why      = __( 'Changing the site address can send visitors and logins somewhere else.', 'sussie' );
				$check    = __( 'Settings → General, and who changed it.', 'sussie' );
				break;
			case 'admin_email':
				$headline = sprintf(
					/* translators: %s: new email address. */
					__( "The site's admin email was changed to %s.", 'sussie' ),
					$new_text
				);
				$why      = __( 'Password resets and site notices go to this address.', 'sussie' );
				$check    = __( 'Settings → General, and who changed it.', 'sussie' );
				break;
			case 'roles_gained':
				$gain     = self::roles_gain( $old, $new ) ?? array(
					'role'   => '',
					'gained' => array(),
				);
				$label    = Sussie_Check_Roles::role_label( $gain['role'], $role_names );
				$parts    = array( 'roles', $gain['role'], implode( ',', $gain['gained'] ) );
				$details['role']   = $gain['role'];
				$details['gained'] = implode( ',', $gain['gained'] );
				$headline = sprintf(
					/* translators: 1: role name, 2: plain-words list of what it can now do. */
					__( 'The %1$s role was given more power: it can now %2$s.', 'sussie' ),
					$label,
					Sussie_Check_Roles::plain_caps( $gain['gained'] )
				);
				$why      = __( 'Every account with that role got the new access at once.', 'sussie' );
				$check    = sprintf(
					/* translators: %s: role name. */
					__( 'Who has the %s role under Users, and what changed the role.', 'sussie' ),
					$label
				);
				break;
			default: // capability_option.
				$headline = sprintf(
					/* translators: %s: option name. */
					__( 'A setting that controls access was saved: %s.', 'sussie' ),
					$option
				);
				if ( ! empty( $actor['admin'] ) ) {
					$why = __( 'Settings like this control who can do what.', 'sussie' );
				} elseif ( empty( $actor['user_id'] ) ) {
					if ( $background ) {
						$why = __( 'It was saved by a scheduled task or a command-line tool, not by a person in wp-admin.', 'sussie' );
					} elseif ( array_key_exists( 'known', $actor ) && ! $actor['known'] ) {
						$why = __( 'It happened early in the page load, before WordPress had worked out who was logged in.', 'sussie' );
					} else {
						$why = __( 'It was saved with no one logged in. A plugin may have let a visitor past its permission check.', 'sussie' );
					}
				} else {
					$why = sprintf(
						/* translators: %s: who was logged in, such as "pwn (Customer)". */
						__( "It was saved by %s, and accounts at that level normally can't save settings. A plugin may have let them past its permission check.", 'sussie' ),
						(string) ( $actor['label'] ?? '' )
					);
				}
				$check = sprintf(
					/* translators: %s: option name. */
					__( 'The setting %s and the account that saved it.', 'sussie' ),
					$option
				);
		}

		return Sussie_Finding::make(
			'settings_flip',
			$assessed['level'],
			array(
				'headline'          => $headline,
				'why'               => $why,
				'what_to_check'     => $check,
				'subject_type'      => 'option',
				'subject'           => $option,
				'ip'                => $ip,
				'actor'             => $actor,
				'fingerprint_parts' => $parts,
				'details'           => $details,
			)
		);
	}

	/**
	 * Hook body for updated_option and added_option.
	 *
	 * @param mixed $option Option name.
	 * @param mixed $old    Old value (null on add).
	 * @param mixed $new    New value.
	 */
	public static function on_change( $option, $old, $new ): void {
		$option = (string) $option;
		if ( self::ignored( $option ) ) {
			return;
		}
		global $wpdb;
		$prefix = (string) $wpdb->get_blog_prefix(); // String work only.
		if ( ! self::watched_name( $option, $prefix ) ) {
			return; // Before the current user or the request type is resolved.
		}
		$role_caps  = static function ( string $role ): array {
			$object = function_exists( 'wp_roles' ) ? wp_roles()->get_role( $role ) : null;
			return $object ? (array) $object->capabilities : array();
		};
		$background = wp_doing_cron()
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| did_action( 'action_scheduler_before_process_queue' ) > 0
			|| doing_action( 'action_scheduler_run_queue' );
		$current    = Sussie_Actor::current();
		$assessed   = self::assess( $option, $old, $new, $current, $prefix, $role_caps, $background );
		if ( null === $assessed ) {
			return;
		}
		$names = function_exists( 'wp_roles' ) ? (array) wp_roles()->role_names : array();
		Sussie_Store::record(
			self::finding( $assessed, $option, $old, $new, Sussie_Actor::for_finding( $current, $names ), Sussie_Request::ip(), $names, $role_caps, $prefix, $background )
		);
	}
}
