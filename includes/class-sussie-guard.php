<?php
/**
 * Runs a callback so that nothing it throws can reach the visitor's request.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Guard {

	/**
	 * Call $fn with $args. Returns its result, or null if it threw anything.
	 *
	 * @param callable $fn   Callback.
	 * @param mixed    ...$args Arguments.
	 * @return mixed
	 */
	public static function run( callable $fn, ...$args ) {
		try {
			return $fn( ...$args );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'Sussie: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only.
			}
			return null;
		}
	}
}
