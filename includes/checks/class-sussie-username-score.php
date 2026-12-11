<?php
/**
 * Scores how throwaway a username looks, and groups look-alike names made on the same day.
 *
 * All pure: no WordPress calls.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Username_Score {

	const PROBE_WORDS = 'test|pwn|probe|hack|admin|root|xss|poc|exploit|payload';

	/**
	 * @param string $login Username.
	 * @param string $email Email address (its local part is scored too).
	 * @return array{points:int,odd:bool,reasons:string[]}
	 */
	public static function score( string $login, string $email ): array {
		$best  = self::score_one( $login );
		$parts = explode( '@', $email );
		$local = count( $parts ) > 1 ? $parts[0] : '';
		if ( '' !== $local ) {
			$other = self::score_one( $local );
			if ( $other['points'] > $best['points'] ) {
				$best = $other;
			}
		}
		return array(
			'points'  => $best['points'],
			'odd'     => $best['points'] >= 2,
			'reasons' => $best['reasons'],
		);
	}

	/**
	 * First three letters, lowercased, non-letters removed.
	 *
	 * @param string $login Username.
	 */
	public static function stem( string $login ): string {
		return substr( preg_replace( '/[^a-z]/', '', strtolower( $login ) ), 0, 3 );
	}

	/**
	 * Today's logins that share the new login's stem, when they make a suspicious group.
	 *
	 * @param array  $today     login => points, for today's sign-ups including the new one.
	 * @param string $new_login The account just made.
	 * @return string[] Logins in the group (new one included), or an empty array.
	 */
	public static function group( array $today, string $new_login ): array {
		$stem = self::stem( $new_login );
		if ( '' === $stem ) {
			return array();
		}
		$logins = array();
		$any_odd = false;
		foreach ( $today as $login => $points ) {
			$login  = (string) $login;
			$points = (int) $points;
			if ( $points < 1 || self::stem( $login ) !== $stem ) {
				continue;
			}
			$logins[] = $login;
			if ( $points >= 2 ) {
				$any_odd = true;
			}
		}
		if ( count( $logins ) < 2 || ! $any_odd || ! in_array( $new_login, $logins, true ) ) {
			return array();
		}
		return $logins;
	}

	/**
	 * @param string $name One name.
	 * @return array{points:int,reasons:string[]}
	 */
	private static function score_one( string $name ): array {
		$name    = strtolower( $name );
		$points  = 0;
		$reasons = array();

		if ( preg_match( '/' . self::PROBE_WORDS . '/', $name ) ) {
			$points   += 2;
			$reasons[] = 'probe_word';
		}

		if ( preg_match_all( '/[0-9a-f]{6,}/', $name, $m ) ) {
			foreach ( $m[0] as $run ) {
				if ( preg_match( '/[0-9]/', $run ) && preg_match( '/[a-f]/', $run ) ) {
					$points   += 2;
					$reasons[] = 'hex';
					break;
				}
			}
		}

		if ( preg_match( '/[0-9]{4,}/', $name ) ) {
			++$points;
			$reasons[] = 'digits';
		}

		if ( preg_match( '/[b-df-hj-np-tv-xz]{5,}/', $name ) ) {
			++$points;
			$reasons[] = 'consonants';
		}

		$alnum = preg_replace( '/[^a-z0-9]/', '', $name );
		if ( preg_match_all( '/(?<=[a-z])(?=[0-9])|(?<=[0-9])(?=[a-z])/', $alnum ) >= 3 ) {
			++$points;
			$reasons[] = 'mixed';
		}

		return array(
			'points'  => $points,
			'reasons' => $reasons,
		);
	}
}
