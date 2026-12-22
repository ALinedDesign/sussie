<?php
/**
 * Sussie's settings: one option, sanitised on the way in.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Settings {

	const OPTION = 'sussie_settings';

	const IP_SOURCES = array( 'remote_addr', 'cloudflare', 'header' );

	const MENU_PLACES = array( 'tools', 'main' );

	public static function defaults(): array {
		return array(
			'recipients'      => array(),
			'confirmed'       => false,
			'summary_time'    => '08:00',
			'ip_source'       => 'remote_addr',
			'ip_header'       => '',
			'retention_days'  => 90,
			'menu_place'      => 'tools',
			'switches'        => array(),
		);
	}

	public static function get(): array {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::defaults(), $saved );
	}

	/**
	 * Sanitise and store. Unknown keys are dropped. "confirmed" is only changed by confirm(), which the settings form also calls when an address is saved.
	 *
	 * @param array $input Raw (already unslashed) input.
	 */
	public static function save( array $input ): void {
		$current = self::get();
		$clean   = self::defaults();

		$recipients = array();
		$raw        = $input['recipients'] ?? array();
		if ( is_string( $raw ) ) {
			$raw = explode( ',', $raw );
		}
		foreach ( (array) $raw as $email ) {
			if ( ! is_scalar( $email ) ) {
				continue;
			}
			$email = sanitize_email( (string) $email );
			if ( '' !== $email && is_email( $email ) ) {
				$recipients[] = $email;
			}
		}
		$clean['recipients'] = array_values( array_unique( $recipients ) );

		$time                 = isset( $input['summary_time'] ) && is_scalar( $input['summary_time'] ) ? trim( (string) $input['summary_time'] ) : '';
		$clean['summary_time'] = preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) ? $time : '08:00';

		$source             = isset( $input['ip_source'] ) && is_scalar( $input['ip_source'] ) ? (string) $input['ip_source'] : '';
		$clean['ip_source'] = in_array( $source, self::IP_SOURCES, true ) ? $source : 'remote_addr';

		$header             = isset( $input['ip_header'] ) && is_scalar( $input['ip_header'] ) ? (string) $input['ip_header'] : '';
		$clean['ip_header'] = substr( preg_replace( '/[^A-Za-z0-9-]/', '', $header ), 0, 100 );

		$days                    = isset( $input['retention_days'] ) && is_numeric( $input['retention_days'] ) ? (int) $input['retention_days'] : 90;
		$clean['retention_days'] = max( 7, min( 3650, $days ) );

		// Missing from the input means "not on this form": keep what was there.
		$place               = array_key_exists( 'menu_place', $input ) && is_scalar( $input['menu_place'] ) ? (string) $input['menu_place'] : (string) $current['menu_place'];
		$clean['menu_place'] = in_array( $place, self::MENU_PLACES, true ) ? $place : 'tools';

		// Switches change only when the form that posted them says it showed the panel (switches_shown). Any other
		// save keeps them as they were, so a save from somewhere else can never switch everything off.
		$known    = array_keys( Sussie_Switches::definitions( false ) );
		$existing = is_array( $current['switches'] ) ? $current['switches'] : array();
		$switches = array();
		if ( array_key_exists( 'switches_shown', $input ) ) {
			$posted = isset( $input['switches'] ) && is_array( $input['switches'] ) ? $input['switches'] : array();
			foreach ( $known as $key ) {
				$switches[ $key ] = ! empty( $posted[ $key ] );
			}
		} else {
			foreach ( $known as $key ) {
				if ( array_key_exists( $key, $existing ) ) {
					$switches[ $key ] = (bool) $existing[ $key ];
				}
			}
		}
		$clean['switches'] = $switches;

		$clean['confirmed'] = (bool) $current['confirmed'];

		update_option( self::OPTION, $clean );
	}

	/**
	 * First non-empty source wins: constant (comma-separated), saved, admin email.
	 *
	 * @param string $constant    Value of SUSSIE_ALERT_EMAIL ('' when undefined).
	 * @param array  $saved       Saved recipients.
	 * @param string $admin_email Site admin email.
	 * @return string[]
	 */
	public static function resolve_recipients( string $constant, array $saved, string $admin_email ): array {
		$sources = array( explode( ',', $constant ), $saved, array( $admin_email ) );
		foreach ( $sources as $source ) {
			$valid = array();
			foreach ( $source as $email ) {
				$email = trim( (string) $email );
				if ( '' !== $email && is_email( $email ) ) {
					$valid[] = $email;
				}
			}
			if ( $valid ) {
				return $valid;
			}
		}
		return array();
	}

	public static function recipients(): array {
		$settings = self::get();
		return self::resolve_recipients( self::constant_value(), (array) $settings['recipients'], (string) get_option( 'admin_email', '' ) );
	}

	public static function is_locked(): bool {
		return '' !== trim( self::constant_value() );
	}

	public static function is_confirmed(): bool {
		return (bool) self::get()['confirmed'];
	}

	public static function confirm(): void {
		$settings              = self::get();
		$settings['confirmed'] = true;
		update_option( self::OPTION, $settings );
	}

	private static function constant_value(): string {
		return defined( 'SUSSIE_ALERT_EMAIL' ) && is_string( SUSSIE_ALERT_EMAIL ) ? SUSSIE_ALERT_EMAIL : '';
	}
}
