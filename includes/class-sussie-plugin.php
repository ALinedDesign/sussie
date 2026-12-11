<?php
/**
 * Sussie bootstrap: loads the checks and handles activation.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Plugin {

	/**
	 * Hooked on plugins_loaded.
	 */
	public static function boot(): void {
		if ( is_multisite() ) {
			add_action( 'admin_notices', array( __CLASS__, 'multisite_notice' ) );
			return;
		}
		Sussie_Guard::run( array( 'Sussie_Schema', 'maybe_upgrade' ) );
		Sussie_Guard::run( array( 'Sussie_Alerts', 'register' ) );
		Sussie_Guard::run( array( 'Sussie_Self_Watch', 'register' ) );
		Sussie_Guard::run( array( 'Sussie_Privacy', 'register' ) );
		Sussie_Guard::run( array( 'Sussie_Sweep', 'register' ) );
		Sussie_Guard::run( array( 'Sussie_Sweep', 'ensure_scheduled' ) ); // wp_next_scheduled() only: no query. An update doesn't run activation.
		if ( is_admin() ) {
			Sussie_Guard::run( array( 'Sussie_Admin', 'register' ) );
		}
		// Record sign-ups even when both sign-up checks are off (the daily summary lists them), but not
		// while Sussie itself is switched off.
		add_action( 'user_register', array( __CLASS__, 'record_signup' ), 5, 1 );
		self::register_checks( self::checks() );
	}

	/**
	 * Hooked on user_register: keep the sign-up (login, email, IP) only while Sussie is switched on.
	 *
	 * @param int $user_id New user id.
	 */
	public static function record_signup( $user_id ): void {
		$on = Sussie_Guard::run( array( 'Sussie_Switches', 'on' ), Sussie_Switches::PARENT );
		if ( ! $on ) {
			return;
		}
		Sussie_Signup_Log::on_register( $user_id );
	}

	/**
	 * Register each check whose switch is on. A check switched off adds no hooks at all.
	 *
	 * @param Sussie_Check[] $checks The checks.
	 */
	public static function register_checks( array $checks ): void {
		foreach ( $checks as $check ) {
			Sussie_Guard::run(
				static function () use ( $check ): void {
					if ( Sussie_Switches::on( $check->key() ) ) {
						$check->register();
					}
				}
			);
		}
	}

	/**
	 * All checks. Later tasks append to this list.
	 *
	 * @return Sussie_Check[]
	 */
	public static function checks(): array {
		return array(
			new Sussie_Check_Signup_Burst(),
			new Sussie_Check_Odd_Username(),
			new Sussie_Check_Roles(),
			new Sussie_Check_Settings(),
			new Sussie_Check_Low_Level(),
			new Sussie_Check_Packed_Code(),
		);
	}

	public static function multisite_notice(): void {
		if ( ! current_user_can( 'manage_network_options' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( "Sussie doesn't support multisite yet, so it isn't doing anything.", 'sussie' ) . '</p></div>';
	}

	public static function activate(): void {
		if ( is_multisite() ) {
			return; // Not supported yet: no tables, no cron. The admin notice says so.
		}
		Sussie_Schema::install();
		Sussie_Alerts::schedule( true );
		Sussie_Sweep::ensure_scheduled();
	}

	public static function deactivate(): void {
		Sussie_Guard::run( array( 'Sussie_Self_Watch', 'on_deactivate' ) );
		wp_clear_scheduled_hook( 'sussie_daily_summary' );
		wp_clear_scheduled_hook( 'sussie_mail_overflow' );
		wp_clear_scheduled_hook( 'sussie_purge' );
		Sussie_Sweep::unschedule();
	}
}
