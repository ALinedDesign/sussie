<?php
/**
 * Sussie_Schema: creates and drops Sussie's two tables.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Schema {

	const DB_VERSION = '1';
	const OPTION     = 'sussie_db_version';

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset  = $wpdb->get_charset_collate();
		$findings = $wpdb->prefix . 'sussie_findings';
		$events   = $wpdb->prefix . 'sussie_events';

		dbDelta(
			"CREATE TABLE {$findings} (
	id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	check_key VARCHAR(40) NOT NULL DEFAULT '',
	level VARCHAR(20) NOT NULL DEFAULT '',
	probably_fine TINYINT(1) NOT NULL DEFAULT 0,
	headline VARCHAR(255) NOT NULL DEFAULT '',
	what_text VARCHAR(255) NOT NULL DEFAULT '',
	why TEXT NULL,
	what_to_check TEXT NULL,
	subject_type VARCHAR(20) NOT NULL DEFAULT '',
	subject VARCHAR(255) NOT NULL DEFAULT '',
	actor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
	actor_admin TINYINT(1) NOT NULL DEFAULT 0,
	actor_label VARCHAR(120) NOT NULL DEFAULT '',
	ip VARCHAR(45) NOT NULL DEFAULT '',
	details LONGTEXT NULL,
	fingerprint CHAR(40) NOT NULL DEFAULT '',
	occurrences INT UNSIGNED NOT NULL DEFAULT 1,
	first_seen DATETIME NOT NULL,
	last_seen DATETIME NOT NULL,
	status VARCHAR(10) NOT NULL DEFAULT 'new',
	emailed TINYINT(1) NOT NULL DEFAULT 0,
	PRIMARY KEY  (id),
	KEY fingerprint_last_seen (fingerprint,last_seen),
	KEY status_level (status,level),
	KEY first_seen (first_seen)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$events} (
	id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	event_type VARCHAR(30) NOT NULL DEFAULT '',
	ip VARCHAR(45) NOT NULL DEFAULT '',
	user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
	data TEXT NULL,
	created_at DATETIME NOT NULL,
	PRIMARY KEY  (id),
	KEY type_created (event_type,created_at),
	KEY ip_type_created (ip,event_type,created_at)
) {$charset};"
		);

		update_option( self::OPTION, self::DB_VERSION );
	}

	public static function maybe_upgrade(): void {
		if ( get_option( self::OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Removes Sussie's tables and its db version option (used on uninstall).
	 */
	public static function drop(): void {
		global $wpdb;
		// Table names are built from the prefix and hardcoded names, never user input.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'sussie_findings' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'sussie_events' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		delete_option( self::OPTION );
	}
}
