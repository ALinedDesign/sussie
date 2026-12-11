<?php
/**
 * Works out the visitor's IP address, trusting only what the settings say to trust.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Request {

	/**
	 * Pick an IP from a server array. Pure: no WordPress calls.
	 *
	 * @param array  $server SERVER-style array.
	 * @param string $source remote_addr, cloudflare or header.
	 * @param string $header Header name when $source is header (e.g. X-Forwarded-For).
	 */
	public static function ip_from( array $server, string $source, string $header ): string {
		$candidate = '';
		if ( 'cloudflare' === $source ) {
			$candidate = self::string_value( $server, 'HTTP_CF_CONNECTING_IP' );
		} elseif ( 'header' === $source && '' !== trim( $header ) ) {
			$key   = 'HTTP_' . strtoupper( str_replace( '-', '_', trim( $header ) ) );
			$parts = explode( ',', self::string_value( $server, $key ) );
			$candidate = trim( $parts[0] );
		}

		if ( '' !== $candidate && false !== filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
			return $candidate;
		}

		$remote = trim( self::string_value( $server, 'REMOTE_ADDR' ) );
		if ( '' !== $remote && false !== filter_var( $remote, FILTER_VALIDATE_IP ) ) {
			return $remote;
		}
		return '';
	}

	/**
	 * The current request's IP, using the saved settings.
	 */
	public static function ip(): string {
		$settings = Sussie_Settings::get();
		return self::ip_from( $_SERVER, (string) $settings['ip_source'], (string) $settings['ip_header'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each candidate is validated with filter_var().
	}

	/**
	 * @param array  $server Array.
	 * @param string $key    Key.
	 */
	private static function string_value( array $server, string $key ): string {
		return isset( $server[ $key ] ) && is_string( $server[ $key ] ) ? $server[ $key ] : '';
	}
}
