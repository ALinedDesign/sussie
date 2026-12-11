<?php
/**
 * The shape of a finding: what every check hands back.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Finding {

	const LOOK_NOW     = 'look_now';
	const WORTH_A_LOOK = 'worth_a_look';

	const SUBJECT_TYPES = array( 'user', 'ip', 'file', 'option', 'post', 'site', 'code' );

	/**
	 * Build a normalised finding.
	 *
	 * @param string $check Check key.
	 * @param string $level LOOK_NOW or WORTH_A_LOOK.
	 * @param array  $f     Fields.
	 * @return array
	 * @throws InvalidArgumentException On a missing field or unknown level.
	 */
	public static function make( string $check, string $level, array $f ): array {
		if ( ! in_array( $level, array( self::LOOK_NOW, self::WORTH_A_LOOK ), true ) ) {
			throw new InvalidArgumentException( 'Unknown finding level: ' . esc_html( $level ) );
		}
		foreach ( array( 'headline', 'why', 'what_to_check', 'subject_type', 'subject' ) as $key ) {
			if ( ! array_key_exists( $key, $f ) ) {
				throw new InvalidArgumentException( 'Finding is missing: ' . esc_html( $key ) );
			}
		}
		if ( ! in_array( $f['subject_type'], self::SUBJECT_TYPES, true ) ) {
			throw new InvalidArgumentException( 'Unknown subject_type: ' . esc_html( (string) $f['subject_type'] ) );
		}

		$actor = array(
			'user_id' => 0,
			'label'   => '',
			'admin'   => false,
		);
		if ( isset( $f['actor'] ) && is_array( $f['actor'] ) ) {
			$actor = array_merge( $actor, $f['actor'] );
		}

		$details = isset( $f['details'] ) && is_array( $f['details'] ) ? $f['details'] : array();
		if ( array_key_exists( 'known', $actor ) && ! $actor['known'] ) {
			// The table has no column for it, so it rides in the details: the screen and stored rows keep it.
			$details['actor_known'] = 'no';
		}

		$parts       = isset( $f['fingerprint_parts'] ) && is_array( $f['fingerprint_parts'] ) ? $f['fingerprint_parts'] : array();
		$fingerprint = sha1( implode( '|', array_merge( array( $check, $f['subject_type'], $f['subject'] ), $parts ) ) );

		return array(
			'check'         => $check,
			'level'         => $level,
			'headline'      => $f['headline'],
			'why'           => $f['why'],
			'what_to_check' => $f['what_to_check'],
			'what'          => isset( $f['what'] ) ? $f['what'] : '',
			'subject_type'  => $f['subject_type'],
			'subject'       => $f['subject'],
			'ip'            => isset( $f['ip'] ) ? $f['ip'] : '',
			'actor'         => $actor,
			'details'       => self::trim_details( $details ),
			'probably_fine' => ! empty( $f['probably_fine'] ),
			'fingerprint'   => $fingerprint,
			'time'          => time(),
		);
	}

	/**
	 * Cut long strings, replace objects with their class name. Never unpacks anything.
	 *
	 * @param array $details Details.
	 * @param int   $max     Maximum string length.
	 * @return array
	 */
	public static function trim_details( array $details, int $max = 500 ): array {
		$out = array();
		foreach ( $details as $k => $v ) {
			if ( is_array( $v ) ) {
				$out[ $k ] = self::trim_details( $v, $max );
			} elseif ( is_object( $v ) ) {
				$out[ $k ] = 'object:' . get_class( $v );
			} elseif ( is_string( $v ) && mb_strlen( $v ) > $max ) {
				$out[ $k ] = mb_substr( $v, 0, $max ) . '…';
			} else {
				$out[ $k ] = $v;
			}
		}
		return $out;
	}
}
