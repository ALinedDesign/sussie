<?php
/**
 * Who was logged in when something happened.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Actor {

	const UNKNOWN_LABEL = "Sussie couldn't tell who was logged in";

	/**
	 * The current user (all empty/false when no one is logged in). 'known' is false when Sussie declined to
	 * resolve the user (mid-authentication, re-entry, before init): then no one may well have been logged in.
	 */
	public static function current(): array {
		global $current_user;
		static $running = false;
		$none = array(
			'user_id'            => 0,
			'login'              => '',
			'roles'              => array(),
			'can_edit_posts'     => false,
			'can_manage_options' => false,
			'known'              => true,
		);
		$in_auth    = function_exists( 'doing_filter' ) && doing_filter( 'determine_current_user' );
		$init_done  = function_exists( 'did_action' ) && did_action( 'init' ) > 0;
		$user_ready = isset( $current_user ) && $current_user instanceof WP_User;
		if ( ! self::may_resolve( $in_auth, $running, $init_done, $user_ready ) ) {
			$none['known'] = false;
			return $none;
		}
		$running = true;
		try {
			$user = wp_get_current_user();
			if ( ! $user || empty( $user->ID ) ) {
				return $none;
			}
			return array(
				'user_id'            => (int) $user->ID,
				'login'              => (string) $user->user_login,
				'roles'              => array_values( array_map( 'strval', (array) $user->roles ) ),
				'can_edit_posts'     => (bool) current_user_can( 'edit_posts' ),
				'can_manage_options' => (bool) current_user_can( 'manage_options' ),
				'known'              => true,
			);
		} finally {
			$running = false;
		}
	}

	/**
	 * May the current user be resolved right now? Resolving during authentication re-enters it (a user-meta write
	 * made there would loop), and resolving before init can freeze the user at 0 for the request. Pure.
	 *
	 * @param bool $in_auth    Inside the determine_current_user filter.
	 * @param bool $reentrant  Already resolving.
	 * @param bool $init_done  The init action has run.
	 * @param bool $user_ready The global current user is already a WP_User.
	 */
	public static function may_resolve( bool $in_auth, bool $reentrant, bool $init_done, bool $user_ready ): bool {
		return ! $in_auth && ! $reentrant && ( $init_done || $user_ready );
	}

	/**
	 * Logged in, but can't edit posts (customer, subscriber and the like).
	 *
	 * @param array $actor Actor.
	 */
	public static function is_low_level( array $actor ): bool {
		return ! empty( $actor['user_id'] ) && empty( $actor['can_edit_posts'] );
	}

	/**
	 * @param array $actor Actor.
	 */
	public static function is_admin( array $actor ): bool {
		return ! empty( $actor['can_manage_options'] );
	}

	/**
	 * The shape Sussie_Finding::make() takes.
	 *
	 * @param array $actor      Actor.
	 * @param array $role_names role => Display Name.
	 */
	public static function for_finding( array $actor, array $role_names ): array {
		return array(
			'user_id' => (int) ( $actor['user_id'] ?? 0 ),
			'label'   => self::label( $actor, $role_names ),
			'admin'   => self::is_admin( $actor ),
			'known'   => self::is_known( $actor ),
		);
	}

	/**
	 * Did Sussie actually look? A shape without the key (older callers, tests) counts as looked.
	 *
	 * @param array $actor Actor.
	 */
	public static function is_known( array $actor ): bool {
		return ! array_key_exists( 'known', $actor ) || (bool) $actor['known'];
	}

	/**
	 * "pwnq7f3m2x (Customer)", "No one was logged in", or UNKNOWN_LABEL when Sussie didn't look.
	 *
	 * @param array $actor      Actor.
	 * @param array $role_names role => Display Name.
	 */
	public static function label( array $actor, array $role_names ): string {
		if ( empty( $actor['user_id'] ) ) {
			return self::is_known( $actor ) ? 'No one was logged in' : self::UNKNOWN_LABEL;
		}
		$login = (string) ( $actor['login'] ?? '' );
		$roles = isset( $actor['roles'] ) ? (array) $actor['roles'] : array();
		if ( empty( $roles ) ) {
			return $login;
		}
		$role = (string) reset( $roles );
		$name = isset( $role_names[ $role ] ) ? (string) $role_names[ $role ] : ucfirst( $role );
		return $login . ' (' . $name . ')';
	}
}
