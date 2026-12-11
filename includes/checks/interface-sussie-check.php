<?php
/**
 * A Sussie check: something that watches for one kind of suss activity.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface Sussie_Check {

	/** Stable machine key, e.g. 'signup_burst'. */
	public function key(): string;

	/** Plain-English name shown on the settings screen. */
	public function label(): string;

	/** Add this check's hooks. Every callback must run through Sussie_Guard::run(). */
	public function register(): void;
}
