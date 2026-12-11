<?php
/**
 * Check: new accounts with random-looking, throwaway-style usernames.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Check_Odd_Username implements Sussie_Check {

	public function key(): string {
		return 'odd_username';
	}

	public function label(): string {
		return __( 'Throwaway-looking usernames', 'sussie' );
	}

	public function register(): void {
		add_action(
			'user_register',
			static function ( $user_id ): void {
				Sussie_Guard::run( array( __CLASS__, 'on_register' ), (int) $user_id );
			},
			10,
			1
		);
	}

	/**
	 * Logins joined by ", "; past six, the first six then "and N more". Pure.
	 *
	 * @param string[] $logins Logins.
	 */
	public static function list_text( array $logins ): string {
		$logins = array_values( $logins );
		if ( count( $logins ) <= 6 ) {
			return implode( ', ', $logins );
		}
		return implode( ', ', array_slice( $logins, 0, 6 ) ) . sprintf(
			/* translators: %d: number of further usernames. */
			__( ', and %d more', 'sussie' ),
			count( $logins ) - 6
		);
	}

	/**
	 * The one finding for a stem on a day: the same fingerprint however many names join, so it merges. Pure.
	 *
	 * @param string   $stem   Shared stem.
	 * @param string[] $logins Every login in the group.
	 * @param string   $date   Site date, Y-m-d.
	 * @param array    $actor  Output of Sussie_Actor::for_finding().
	 * @param string   $ip     IP address.
	 */
	public static function group_finding( string $stem, array $logins, string $date, array $actor, string $ip ): array {
		$logins = array_values( $logins );
		return Sussie_Finding::make(
			'odd_username',
			Sussie_Finding::LOOK_NOW,
			array(
				'headline'          => sprintf(
					/* translators: 1: number of accounts, 2: list of usernames. */
					__( '%1$d new accounts today have similar random-looking names: %2$s.', 'sussie' ),
					count( $logins ),
					self::list_text( $logins )
				),
				'why'               => __( 'People testing a site for weaknesses often make accounts like this.', 'sussie' ),
				'what_to_check'     => __( 'Check who they are under Users.', 'sussie' ),
				'subject_type'      => 'user',
				'subject'           => $stem,
				'ip'                => $ip,
				'actor'             => $actor,
				'fingerprint_parts' => array( 'stem', $stem, $date ),
				'details'           => array( 'logins' => array_slice( $logins, 0, 50 ) ),
			)
		);
	}

	/**
	 * @param int $user_id New user id.
	 */
	public static function on_register( int $user_id ): void {
		if ( Sussie_Signup_Log::is_admin_made( Sussie_Signup_Log::logged_channel( $user_id ) ) ) {
			return;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		$login = (string) $user->user_login;
		$score = Sussie_Username_Score::score( $login, (string) $user->user_email );

		$midnight = ( new DateTimeImmutable( 'today', wp_timezone() ) )->getTimestamp();
		$today    = array();
		foreach ( Sussie_Events::recent( 'signup', $midnight ) as $event ) {
			$name = (string) ( $event['data']['login'] ?? '' );
			if ( '' === $name ) {
				continue;
			}
			$today[ $name ] = Sussie_Username_Score::score( $name, (string) ( $event['data']['email'] ?? '' ) )['points'];
		}
		$today[ $login ] = $score['points'];

		$group      = Sussie_Username_Score::group( $today, $login );
		$role_names = function_exists( 'wp_roles' ) ? (array) wp_roles()->get_names() : array();
		$actor      = Sussie_Actor::for_finding( Sussie_Actor::current(), $role_names );
		$ip         = Sussie_Request::ip();
		$why        = __( 'People testing a site for weaknesses often make accounts like this.', 'sussie' );

		if ( ! empty( $group ) ) {
			$finding = self::group_finding( Sussie_Username_Score::stem( $login ), $group, wp_date( 'Y-m-d' ), $actor, $ip );
			Sussie_Store::record( $finding );
			return;
		}

		if ( $score['odd'] ) {
			$finding = Sussie_Finding::make(
				'odd_username',
				Sussie_Finding::WORTH_A_LOOK,
				array(
					'headline'          => sprintf(
						/* translators: %s: username. */
						__( 'A new account has a random-looking name: %s.', 'sussie' ),
						$login
					),
					'why'               => $why,
					'what_to_check'     => __( 'Check who it is under Users.', 'sussie' ),
					'subject_type'      => 'user',
					'subject'           => $login,
					'ip'                => $ip,
					'actor'             => $actor,
					'fingerprint_parts' => array( 'odd', $user_id ),
					'details'           => array( 'reasons' => $score['reasons'] ),
				)
			);
			Sussie_Store::record( $finding );
		}
	}
}
