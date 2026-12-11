<?php
/**
 * When the daily summary goes out.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Schedule {

	/**
	 * The next UTC time, strictly after $now, that it is $hhmm on the wall clock in $tz.
	 *
	 * @param string       $hhmm `HH:MM`. Anything else counts as 08:00.
	 * @param DateTimeZone $tz   The site's timezone.
	 * @param int          $now  Unix time.
	 */
	public static function next_run( string $hhmm, DateTimeZone $tz, int $now ): int {
		if ( ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $hhmm, $m ) ) {
			$m = array( '08:00', '08', '00' );
		}
		$hour      = (int) $m[1];
		$minute    = (int) $m[2];
		$local     = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $tz );
		$candidate = $local->setTime( $hour, $minute, 0 );
		if ( $candidate->getTimestamp() <= $now ) {
			$candidate = $local->modify( '+1 day' )->setTime( $hour, $minute, 0 );
		}
		return $candidate->getTimestamp();
	}
}
