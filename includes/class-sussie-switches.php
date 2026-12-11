<?php
/**
 * Sussie's on/off switches, kept in Sussie's own settings (sussie_settings['switches']).
 *
 * Everything else in Sussie asks on(). A switch missing from storage means its default, and a switch under a
 * parent that is off reads off (its own saved value is kept, so turning the parent back on restores it).
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Switches {

	const PARENT = 'sussie';
	const COLOR  = '#D96C81';

	/**
	 * Every switch, keyed by short key, in display order.
	 *
	 * @param bool $with_labels Include translated label and description (init or later only).
	 * @return array<string,array<string,mixed>>
	 */
	public static function definitions( bool $with_labels ): array {
		$check_note = $with_labels ? __( "ON = Sussie watches for this. OFF = it doesn't.", 'sussie' ) : '';

		$rows = array(
			self::PARENT                  => array(
				'parent'      => null,
				'default'     => true,
				'label'       => $with_labels ? __( 'Sussie', 'sussie' ) : '',
				'description' => $with_labels ? __( 'Emails you when something on the site looks suss. It only reports: it never blocks or changes anything.', 'sussie' ) : '',
			),
			'signup_burst'    => array(
				'parent'      => self::PARENT,
				'default'     => true,
				'label'       => $with_labels ? __( 'Bursts of sign-ups', 'sussie' ) : '',
				'description' => $check_note,
			),
			'odd_username'    => array(
				'parent'      => self::PARENT,
				'default'     => true,
				'label'       => $with_labels ? __( 'Throwaway-looking usernames', 'sussie' ) : '',
				'description' => $check_note,
			),
			'role_change'     => array(
				'parent'      => self::PARENT,
				'default'     => true,
				'label'       => $with_labels ? __( 'New administrator or role change', 'sussie' ) : '',
				'description' => $check_note,
			),
			'settings_flip'   => array(
				'parent'      => self::PARENT,
				'default'     => true,
				'label'       => $with_labels ? __( 'Settings flipped', 'sussie' ) : '',
				'description' => $check_note,
			),
			'low_level'       => array(
				'parent'      => self::PARENT,
				'default'     => true,
				'label'       => $with_labels ? __( 'A low-level account doing admin-type things', 'sussie' ) : '',
				'description' => $check_note,
			),
			'packed_code'     => array(
				'parent'      => self::PARENT,
				'default'     => true,
				'label'       => $with_labels ? __( 'Code or packed objects in saved data', 'sussie' ) : '',
				'description' => $check_note,
			),
			'packed_code.sweep' => array(
				'parent'      => 'packed_code',
				'default'     => true,
				'label'       => $with_labels ? __( 'Hourly check of new database rows', 'sussie' ) : '',
				'description' => $with_labels ? __( "ON = once an hour Sussie looks at rows added to the database since the last check, to catch packed objects written straight in. OFF = it only looks at what's saved the usual way.", 'sussie' ) : '',
			),
			'daily_summary'   => array(
				'parent'      => self::PARENT,
				'default'     => true,
				'label'       => $with_labels ? __( 'Daily summary', 'sussie' ) : '',
				'description' => $with_labels ? __( "ON = one email a day with the Worth a look findings, and none on a quiet day. OFF = you'll find those at Tools > Sussie. Look now emails still go straight away.", 'sussie' ) : '',
			),
			'daily_accounts'  => array(
				'parent'      => 'daily_summary',
				'default'     => false,
				'label'       => $with_labels ? __( 'Daily list of new accounts', 'sussie' ) : '',
				'description' => $with_labels ? __( 'ON = the daily summary includes the new accounts made that day.', 'sussie' ) : '',
			),
			'dashboard_panel' => array(
				'parent'      => self::PARENT,
				'default'     => true,
				'label'       => $with_labels ? __( 'Dashboard panel', 'sussie' ) : '',
				'description' => $with_labels ? __( 'ON = a Sussie panel on the WordPress dashboard.', 'sussie' ) : '',
			),
		);

		$defs = array();
		foreach ( $rows as $key => $row ) {
			if ( ! $with_labels ) {
				unset( $row['label'], $row['description'] );
			}
			$defs[ $key ] = $row;
		}
		return $defs;
	}

	/**
	 * Is this switch on? Its own value and every parent's, so a child under a parent that is off reads off.
	 *
	 * @param string $key Short key, e.g. 'low_level', or self::PARENT.
	 */
	public static function on( string $key ): bool {
		$defs = self::definitions( false );
		while ( null !== $key ) {
			if ( ! isset( $defs[ $key ] ) || ! self::stored( $key ) ) {
				return false;
			}
			$key = $defs[ $key ]['parent'];
		}
		return true;
	}

	/**
	 * The switch's own saved value, or its default. Ignores parents, so the settings screen can show what
	 * will come back when a parent is turned on again.
	 *
	 * @param string $key Short key.
	 */
	public static function stored( string $key ): bool {
		$defs = self::definitions( false );
		if ( ! isset( $defs[ $key ] ) ) {
			return false;
		}
		$saved = Sussie_Settings::get()['switches'] ?? array();
		if ( is_array( $saved ) && array_key_exists( $key, $saved ) ) {
			return (bool) $saved[ $key ];
		}
		return (bool) $defs[ $key ]['default'];
	}
}
