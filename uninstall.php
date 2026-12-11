<?php
/**
 * Runs when Sussie is deleted from the Plugins screen: says so, then removes everything it kept.
 *
 * @package Sussie
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$sussie_dir = plugin_dir_path( __FILE__ );
require_once $sussie_dir . 'includes/class-sussie-guard.php';
require_once $sussie_dir . 'includes/class-sussie-finding.php';
require_once $sussie_dir . 'includes/class-sussie-schema.php';
require_once $sussie_dir . 'includes/class-sussie-request.php';
require_once $sussie_dir . 'includes/class-sussie-actor.php';
require_once $sussie_dir . 'includes/class-sussie-settings.php';
require_once $sussie_dir . 'includes/class-sussie-store.php';
require_once $sussie_dir . 'includes/class-sussie-email-copy.php';
require_once $sussie_dir . 'includes/class-sussie-rate-limit.php';
require_once $sussie_dir . 'includes/class-sussie-schedule.php';
require_once $sussie_dir . 'includes/class-sussie-alerts.php';
require_once $sussie_dir . 'includes/class-sussie-self-watch.php';

// Tell the person first, and never let a mail failure stop the cleanup.
Sussie_Guard::run(
	static function (): void {
		if ( Sussie_Settings::is_confirmed() ) {
			Sussie_Alerts::send_now( Sussie_Self_Watch::deleted_finding() );
		}
	}
);

Sussie_Guard::run( array( 'Sussie_Schema', 'drop' ) );

// Every option Sussie keeps is named sussie_*.
foreach ( array( 'sussie_settings', 'sussie_sent_log', 'sussie_overflow', 'sussie_last_summary', 'sussie_db_version', 'sussie_sweep_state' ) as $sussie_option ) {
	delete_option( $sussie_option );
}
Sussie_Guard::run(
	static function (): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 200", $wpdb->esc_like( 'sussie_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
);

wp_clear_scheduled_hook( 'sussie_daily_summary' );
wp_clear_scheduled_hook( 'sussie_mail_overflow' );
wp_clear_scheduled_hook( 'sussie_purge' );
wp_clear_scheduled_hook( 'sussie_sweep' );
