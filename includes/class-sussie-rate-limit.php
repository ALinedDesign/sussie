<?php
/**
 * At most N alert emails an hour. Works on a list of send times.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Rate_Limit {

	/**
	 * Keep only the sends still inside the window.
	 *
	 * @param int[] $sent Unix times.
	 * @return int[]
	 */
	public static function prune( array $sent, int $now, int $window = 3600 ): array {
		$kept = array();
		foreach ( $sent as $ts ) {
			if ( (int) $ts > $now - $window ) {
				$kept[] = (int) $ts;
			}
		}
		return $kept;
	}

	public static function allow( array $sent, int $now, int $max = 5, int $window = 3600 ): bool {
		return count( self::prune( $sent, $now, $window ) ) < $max;
	}

	/**
	 * When the oldest send in the list leaves the window. 0 for an empty list.
	 */
	public static function window_ends( array $sent, int $window = 3600 ): int {
		if ( ! $sent ) {
			return 0;
		}
		return (int) min( $sent ) + $window;
	}
}
