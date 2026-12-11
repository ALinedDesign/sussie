<?php
/**
 * Sussie watching itself: changed settings and being switched off.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Self_Watch {

	const OFF_WHY = "If you didn't do this, someone else with admin access did, and Sussie can't tell you anything while it's off.";

	public static function register(): void {
		add_action(
			'update_option_' . Sussie_Settings::OPTION,
			static function ( $old, $new ): void {
				Sussie_Guard::run( array( __CLASS__, 'on_settings_update' ), $old, $new );
			},
			10,
			2
		);
		// The generic delete_option action fires BEFORE the row is deleted, so the old settings (and who they
		// sent to) can still be read. delete_option_sussie_settings fires after, when they are already gone.
		add_action(
			'delete_option',
			static function ( $option ): void {
				Sussie_Guard::run( array( __CLASS__, 'on_settings_delete' ), $option );
			}
		);
	}

	/**
	 * Is this delete_option call the one Sussie warns about? It fires for every option delete on the site,
	 * so this is the first thing checked. Never during uninstall, which sends its own email. Pure.
	 *
	 * @param string $option       Option being deleted.
	 * @param bool   $uninstalling WP_UNINSTALL_PLUGIN is defined.
	 */
	public static function handles_delete( string $option, bool $uninstalling ): bool {
		return Sussie_Settings::OPTION === $option && ! $uninstalling;
	}

	/**
	 * Who hears about a change to Sussie's own settings. Decided from the settings as they were BEFORE the
	 * write, so the same write that redirects alerts or unconfirms them can't also silence the warning. Pure.
	 *
	 * @param array    $old            Old settings.
	 * @param array    $new            New settings ([] when they were deleted).
	 * @param string[] $old_recipients Resolved recipients before.
	 * @param string[] $new_recipients Resolved recipients after.
	 * @return string[] Empty when the old settings weren't confirmed (nothing is emailed before confirmation).
	 */
	public static function warn_recipients( array $old, array $new, array $old_recipients, array $new_recipients ): array {
		if ( empty( $old['confirmed'] ) ) {
			return array();
		}
		$to = $old_recipients;
		if ( ! empty( $new['confirmed'] ) ) {
			$to = array_merge( $to, $new_recipients );
		}
		return array_values( array_unique( array_map( 'strval', $to ) ) );
	}

	/**
	 * Plain sentences for the two changes worth a warning: where alerts go, and Sussie set back to waiting for confirmation.
	 *
	 * @param array    $old            Old settings.
	 * @param array    $new            New settings.
	 * @param string[] $old_recipients Resolved recipients before.
	 * @param string[] $new_recipients Resolved recipients after.
	 * @return string[]
	 */
	public static function describe_changes( array $old, array $new, array $old_recipients, array $new_recipients ): array {
		$out = array();

		if ( array_values( $old_recipients ) !== array_values( $new_recipients ) ) {
			$out[] = sprintf(
				'Alerts now go to %s (they went to %s).',
				implode( ', ', $new_recipients ),
				implode( ', ', $old_recipients )
			);
		}

		if ( ! empty( $old['confirmed'] ) && empty( $new['confirmed'] ) ) {
			$out[] = "Sussie was set back to waiting for someone to confirm who gets alerts, so it won't email anyone until that's done.";
		}

		return $out;
	}

	/**
	 * Hooked on update_option_sussie_settings.
	 *
	 * @param mixed $old Old value (false or '' when the option is new).
	 * @param mixed $new New value.
	 */
	public static function on_settings_update( $old, $new ): void {
		$old = is_array( $old ) ? $old : array();
		$new = is_array( $new ) ? $new : array();

		$constant       = defined( 'SUSSIE_ALERT_EMAIL' ) && is_string( SUSSIE_ALERT_EMAIL ) ? SUSSIE_ALERT_EMAIL : '';
		$admin_email    = (string) get_option( 'admin_email', '' );
		$old_recipients = Sussie_Settings::resolve_recipients( $constant, (array) ( $old['recipients'] ?? array() ), $admin_email );
		$new_recipients = Sussie_Settings::resolve_recipients( $constant, (array) ( $new['recipients'] ?? array() ), $admin_email );

		$changes        = self::describe_changes( $old, $new, $old_recipients, $new_recipients );
		$switch_changes = self::switch_changes( self::switches_of( $old ), self::switches_of( $new ), Sussie_Switches::definitions( true ) );
		if ( ! $changes && ! $switch_changes ) {
			return;
		}
		$other      = (bool) $changes;
		$any_off    = false;
		$parent_off = false;
		foreach ( $switch_changes as $change ) {
			$changes[]  = $change['sentence'];
			$any_off    = $any_off || ! $change['on'];
			$parent_off = $parent_off || ( Sussie_Switches::PARENT === $change['key'] && ! $change['on'] );
		}

		// Only switches turned on, and nothing else changed: worth a look, nobody emailed.
		if ( ! $any_off && ! $other ) {
			self::record_settings_change( $changes, Sussie_Finding::WORTH_A_LOOK, array(), false );
			return;
		}

		// The old address hears about it too, so a changed address can't silence the warning.
		self::record_settings_change( $changes, Sussie_Finding::LOOK_NOW, self::warn_recipients( $old, $new, $old_recipients, $new_recipients ), $parent_off );
	}

	/**
	 * The switches array out of a settings array ([] when missing or not an array).
	 *
	 * @param array $settings Sussie settings.
	 */
	private static function switches_of( array $settings ): array {
		return isset( $settings['switches'] ) && is_array( $settings['switches'] ) ? $settings['switches'] : array();
	}

	/**
	 * Sentences for the switches that differ between two saved `switches` arrays. A switch missing from either side counts as its default. Pure.
	 *
	 * @param array $old         Old switches (short key => bool).
	 * @param array $new         New switches.
	 * @param array $definitions Sussie_Switches::definitions( true ).
	 * @return string[] One sentence per changed switch, in definitions order.
	 */
	public static function describe_switch_changes( array $old, array $new, array $definitions ): array {
		return array_column( self::switch_changes( $old, $new, $definitions ), 'sentence' );
	}

	/**
	 * The switches that changed, in definitions order.
	 *
	 * @param array $old         Old switches (short key => bool).
	 * @param array $new         New switches.
	 * @param array $definitions Sussie_Switches::definitions( true ).
	 * @return array<int,array{key:string,sentence:string,on:bool}>
	 */
	private static function switch_changes( array $old, array $new, array $definitions ): array {
		$out = array();
		foreach ( $definitions as $key => $def ) {
			$default = ! empty( $def['default'] );
			$was     = array_key_exists( $key, $old ) ? (bool) $old[ $key ] : $default;
			$is      = array_key_exists( $key, $new ) ? (bool) $new[ $key ] : $default;
			if ( $was === $is ) {
				continue;
			}
			$out[] = array(
				'key'      => (string) $key,
				'sentence' => ( Sussie_Switches::PARENT === $key ? 'Sussie' : 'Sussie setting “' . (string) ( $def['label'] ?? $key ) . '”' ) . ( $is ? ' was switched on.' : ' was switched off.' ),
				'on'       => $is,
			);
		}
		return $out;
	}

	/**
	 * Record a change to Sussie's own settings or switches and tell these people straight away.
	 *
	 * @param string[] $changes Plain sentences.
	 * @param string   $level   Finding level.
	 * @param string[] $to      Who to email. Empty records it quietly.
	 * @param bool     $off     The change includes the main switch going off, so Sussie can't see anything now.
	 */
	private static function record_settings_change( array $changes, string $level, array $to, bool $off = false ): void {
		$finding  = Sussie_Finding::make(
			'self',
			$level,
			array(
				'headline'          => "Sussie's settings were changed.",
				'what'              => implode( ' ', $changes ),
				'why'               => $off ? self::OFF_WHY : "If you didn't do this, someone else with admin access did.",
				'what_to_check'     => $off ? 'Who has administrator access under Users. Then switch Sussie back on.' : 'Who has administrator access under Users. Then check Sussie\'s settings.',
				'subject_type'      => 'site',
				'subject'           => 'sussie',
				'fingerprint_parts' => array( 'settings', sha1( implode( '|', $changes ) ) ),
				'ip'                => Sussie_Request::ip(),
				'actor'             => self::actor(),
			)
		);
		$recorded = Sussie_Store::record( $finding );
		if ( $to && Sussie_Alerts::send_to( $finding, $to ) && (int) $recorded['id'] > 0 ) {
			Sussie_Store::mark_emailed( (int) $recorded['id'] );
		}
	}

	/**
	 * Hooked on the generic delete_option action, which runs before any row is deleted (the option-specific
	 * delete_option_sussie_settings runs after, when get_option() would already return the default).
	 *
	 * @param mixed $option Option being deleted.
	 */
	public static function on_settings_delete( $option ): void {
		if ( ! self::handles_delete( (string) $option, defined( 'WP_UNINSTALL_PLUGIN' ) ) ) {
			return; // Any other option, or uninstall (which sends its own "Sussie was deleted" email).
		}
		$old = get_option( Sussie_Settings::OPTION, array() );
		$old = is_array( $old ) ? $old : array();

		$constant       = defined( 'SUSSIE_ALERT_EMAIL' ) && is_string( SUSSIE_ALERT_EMAIL ) ? SUSSIE_ALERT_EMAIL : '';
		$old_recipients = Sussie_Settings::resolve_recipients( $constant, (array) ( $old['recipients'] ?? array() ), (string) get_option( 'admin_email', '' ) );

		$finding  = Sussie_Finding::make(
			'self',
			Sussie_Finding::LOOK_NOW,
			array(
				'headline'          => "Sussie's settings were deleted.",
				'what'              => "Sussie is back to how it was when first switched on, so it won't email anyone until someone confirms who gets alerts.",
				'why'               => "If you didn't do this, someone else with admin access did.",
				'what_to_check'     => 'Who has administrator access under Users. Then check Sussie\'s settings.',
				'subject_type'      => 'site',
				'subject'           => 'sussie',
				'fingerprint_parts' => array( 'settings_deleted', (string) time() ),
				'ip'                => Sussie_Request::ip(),
				'actor'             => self::actor(),
			)
		);
		$recorded = Sussie_Store::record( $finding );
		$to       = self::warn_recipients( $old, array(), $old_recipients, array() );
		if ( $to && Sussie_Alerts::send_to( $finding, $to ) && (int) $recorded['id'] > 0 ) {
			Sussie_Store::mark_emailed( (int) $recorded['id'] );
		}
	}

	public static function on_deactivate(): void {
		$finding = Sussie_Finding::make(
			'self',
			Sussie_Finding::LOOK_NOW,
			array(
				'headline'          => 'Sussie was switched off.',
				'why'               => self::OFF_WHY,
				'what_to_check'     => 'Who has administrator access under Users. Then switch Sussie back on.',
				'subject_type'      => 'site',
				'subject'           => 'sussie',
				'fingerprint_parts' => array( 'deactivated', (string) time() ),
				'ip'                => Sussie_Request::ip(),
				'actor'             => self::actor(),
			)
		);
		$recorded = Sussie_Store::record( $finding );
		if ( Sussie_Alerts::send_now( $finding ) && (int) $recorded['id'] > 0 ) {
			Sussie_Store::mark_emailed( (int) $recorded['id'] );
		}
	}

	/**
	 * Finding for uninstall (not recorded: the tables are about to be dropped).
	 */
	public static function deleted_finding(): array {
		return Sussie_Finding::make(
			'self',
			Sussie_Finding::LOOK_NOW,
			array(
				'headline'      => 'Sussie was deleted.',
				'why'           => self::OFF_WHY,
				'what_to_check' => 'Who has administrator access under Users.',
				'subject_type'  => 'site',
				'subject'       => 'sussie',
				'ip'            => Sussie_Request::ip(),
				'actor'         => self::actor(),
			)
		);
	}

	private static function actor(): array {
		$names = function_exists( 'wp_roles' ) ? (array) wp_roles()->get_names() : array();
		return Sussie_Actor::for_finding( Sussie_Actor::current(), $names );
	}
}
