<?php
/**
 * Check: several accounts made from one address in a short time.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Check_Signup_Burst implements Sussie_Check {

	public function key(): string {
		return 'signup_burst';
	}

	public function label(): string {
		return __( 'Bursts of sign-ups', 'sussie' );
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
	 * Pure: decide from the times of non-admin sign-ups from one address.
	 *
	 * @param int[] $times Unix times in the last 24 hours, including the new one.
	 * @param int   $now   Unix time now.
	 * @return array|null level, window, count (and minutes for 10m); null for nothing.
	 */
	public static function assess( array $times, int $now ): ?array {
		$ten = array_values(
			array_filter(
				array_map( 'intval', $times ),
				static function ( int $t ) use ( $now ): bool {
					return $t >= $now - 600 && $t <= $now;
				}
			)
		);
		if ( count( $ten ) >= 3 ) {
			return array(
				'level'   => Sussie_Finding::LOOK_NOW,
				'window'  => '10m',
				'count'   => count( $ten ),
				'minutes' => max( 1, (int) ceil( ( $now - min( $ten ) ) / 60 ) ),
			);
		}
		$day = array_filter(
			array_map( 'intval', $times ),
			static function ( int $t ) use ( $now ): bool {
				return $t >= $now - 86400 && $t <= $now;
			}
		);
		if ( count( $day ) >= 5 ) {
			return array(
				'level'  => Sussie_Finding::WORTH_A_LOOK,
				'window' => '24h',
				'count'  => count( $day ),
			);
		}
		return null;
	}

	/**
	 * @param int $user_id New user id.
	 */
	public static function on_register( int $user_id ): void {
		if ( Sussie_Signup_Log::is_admin_made( Sussie_Signup_Log::logged_channel( $user_id ) ) ) {
			return;
		}
		$ip = Sussie_Request::ip();
		if ( '' === $ip ) {
			return;
		}
		$now    = time();
		$events = Sussie_Events::recent( 'signup', $now - 86400, array( 'ip' => $ip ) );
		$times  = array();
		$logins = array();
		foreach ( $events as $event ) {
			if ( 'admin' === ( $event['data']['channel'] ?? '' ) ) {
				continue;
			}
			$times[]  = (int) $event['created_ts'];
			$logins[] = (string) ( $event['data']['login'] ?? '' );
		}
		$result = self::assess( $times, $now );
		if ( null === $result ) {
			return;
		}

		if ( '10m' === $result['window'] ) {
			$headline = sprintf(
				/* translators: 1: number of accounts, 2: IP address, 3: minutes. */
				__( '%1$d accounts were made from %2$s in %3$d minutes.', 'sussie' ),
				$result['count'],
				$ip,
				$result['minutes']
			);
			$why = __( 'Real sign-ups rarely come in bursts from one address.', 'sussie' );
		} else {
			$headline = sprintf(
				/* translators: 1: number of accounts, 2: IP address. */
				__( '%1$d accounts were made from %2$s today.', 'sussie' ),
				$result['count'],
				$ip
			);
			$why = __( 'Real sign-ups rarely come from one address this often. These came slowly, which is one way to get past quick-burst alarms.', 'sussie' );
		}

		$role_names = function_exists( 'wp_roles' ) ? (array) wp_roles()->get_names() : array();
		$finding    = Sussie_Finding::make(
			'signup_burst',
			$result['level'],
			array(
				'headline'          => $headline,
				'why'               => $why,
				'what_to_check'     => __( 'Check the accounts under Users.', 'sussie' ),
				'subject_type'      => 'ip',
				'subject'           => $ip,
				'ip'                => $ip,
				'actor'             => Sussie_Actor::for_finding( Sussie_Actor::current(), $role_names ),
				'fingerprint_parts' => array( 'burst' . $result['window'] ),
				'details'           => array(
					'count'  => $result['count'],
					'window' => $result['window'],
					'logins' => array_slice( array_values( array_filter( $logins ) ), 0, 20 ),
				),
			)
		);
		Sussie_Store::record( $finding );
	}
}
