<?php
/**
 * Check: a low-level account (customer, subscriber) doing admin-type things.
 *
 * Catches a plugin flaw that lets such an account save someone else's post, change another
 * account's details, or change plugins and themes. Report-only; never blocks the action.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Check_Low_Level implements Sussie_Check {

	/**
	 * Post types customers legitimately update although the order or subscription isn't "theirs" by author.
	 */
	const SKIPPED_POST_TYPES = array( 'shop_order', 'shop_order_refund', 'shop_order_placehold', 'shop_subscription' );

	public function key(): string {
		return 'low_level';
	}

	public function label(): string {
		return __( 'A low-level account doing admin-type things', 'sussie' );
	}

	public function register(): void {
		add_action(
			'save_post',
			static function ( $post_id, $post = null, $update = false ): void {
				Sussie_Guard::run( array( __CLASS__, 'on_save_post' ), $post_id, $post, $update );
			},
			10,
			3
		);
		add_action(
			'add_user_meta',
			static function ( $user_id, $meta_key = '' ): void {
				Sussie_Guard::run( array( __CLASS__, 'on_user_meta' ), $user_id, $meta_key );
			},
			10,
			2
		);
		add_action(
			'update_user_meta',
			static function ( $meta_id, $user_id = 0, $meta_key = '' ): void {
				Sussie_Guard::run( array( __CLASS__, 'on_user_meta' ), $user_id, $meta_key );
			},
			10,
			3
		);
		add_action(
			'activated_plugin',
			static function ( $plugin = '' ): void {
				Sussie_Guard::run( array( __CLASS__, 'on_plugin' ), 'activated_plugin', 'activated', $plugin );
			},
			10,
			1
		);
		add_action(
			'deactivated_plugin',
			static function ( $plugin = '' ): void {
				Sussie_Guard::run( array( __CLASS__, 'on_plugin' ), 'deactivated_plugin', 'deactivated', $plugin );
			},
			10,
			1
		);
		add_action(
			'deleted_plugin',
			static function ( $plugin = '', $deleted = false ): void {
				if ( true === $deleted ) {
					Sussie_Guard::run( array( __CLASS__, 'on_plugin' ), 'deleted_plugin', 'deleted', $plugin );
				}
			},
			10,
			2
		);
		add_action(
			'switch_theme',
			static function ( $new_name = '' ): void {
				Sussie_Guard::run( array( __CLASS__, 'on_code' ), 'switch_theme', 'activated', array( (string) $new_name ) );
			},
			10,
			1
		);
		add_action(
			'upgrader_process_complete',
			static function ( $upgrader = null, $hook_extra = array() ): void {
				Sussie_Guard::run( array( __CLASS__, 'on_upgrade' ), $upgrader, $hook_extra );
			},
			10,
			2
		);
	}

	/**
	 * Should a save to this post type be looked at? Needs an admin screen, and isn't an order or subscription. Pure.
	 *
	 * @param string $type    Post type.
	 * @param bool   $show_ui The post type object's show_ui.
	 */
	public static function watched_post_type( string $type, bool $show_ui ): bool {
		return $show_ui && ! in_array( $type, self::SKIPPED_POST_TYPES, true );
	}

	/**
	 * Is this post save suss? Pure.
	 *
	 * @param array $actor               Output of Sussie_Actor::current().
	 * @param int   $target_author       Author of the post being changed (the parent, for a revision).
	 * @param bool  $can_edit_target     Whether the current user can edit it.
	 * @param bool  $is_new_non_revision A brand-new post that isn't a revision.
	 */
	public static function assess_post( array $actor, int $target_author, bool $can_edit_target, bool $is_new_non_revision ): bool {
		if ( ! Sussie_Actor::is_low_level( $actor ) || $is_new_non_revision || $can_edit_target ) {
			return false;
		}
		return $target_author !== (int) $actor['user_id'];
	}

	/**
	 * Is this user meta write suss? Pure.
	 *
	 * @param array $actor        Output of Sussie_Actor::current().
	 * @param int   $meta_user_id The user whose meta is written.
	 */
	public static function assess_user_meta( array $actor, int $meta_user_id ): bool {
		return Sussie_Actor::is_low_level( $actor ) && $meta_user_id !== (int) $actor['user_id'];
	}

	/**
	 * Role display name plus "s" ("Customers"). Pure.
	 *
	 * @param string $role_name Role display name.
	 */
	private static function role_plural( string $role_name ): string {
		return '' === $role_name ? __( 'Accounts at that level', 'sussie' ) : $role_name . 's';
	}

	/**
	 * Role display name for the headline, lower-cased. Pure.
	 *
	 * @param string $role_name Role display name.
	 */
	private static function role_lower( string $role_name ): string {
		return '' === $role_name ? __( 'low-level', 'sussie' ) : strtolower( $role_name );
	}

	/**
	 * Finding for a post saved by a low-level account. Pure.
	 *
	 * @param string $login      Their login.
	 * @param string $role_name  Their role's display name.
	 * @param string $type_label Post type singular name.
	 * @param string $title      Post title.
	 * @param int    $target     Post id (the parent, for a revision).
	 * @param bool   $is_revision The saved post is a revision.
	 * @param string $post_type  Post type key.
	 * @param array  $actor      Output of Sussie_Actor::for_finding().
	 * @param string $ip         IP address.
	 */
	public static function post_finding( string $login, string $role_name, string $type_label, string $title, int $target, bool $is_revision, string $post_type, array $actor, string $ip ): array {
		$type_lower = strtolower( $type_label );
		return Sussie_Finding::make(
			'low_level',
			Sussie_Finding::LOOK_NOW,
			array(
				'headline'          => sprintf(
					/* translators: 1: role name, 2: username, 3: post title. */
					__( 'A %1$s account (%2$s) saved a change to "%3$s".', 'sussie' ),
					self::role_lower( $role_name ),
					$login,
					$title
				),
				'what'              => $is_revision
					? sprintf(
						/* translators: 1: post type, 2: post title. */
						__( 'Saved a revision of the %1$s "%2$s"', 'sussie' ),
						$type_lower,
						$title
					)
					: sprintf(
						/* translators: 1: post type, 2: post title. */
						__( 'Saved a change to the %1$s "%2$s"', 'sussie' ),
						$type_lower,
						$title
					),
				'why'               => sprintf(
					/* translators: %s: plural role name, such as "Customers". */
					__( "%s can't normally edit this, so a plugin may have let them past its permission check.", 'sussie' ),
					self::role_plural( $role_name )
				),
				'what_to_check'     => sprintf(
					/* translators: %s: post type. */
					__( "The %s's revisions, and the account under Users.", 'sussie' ),
					$type_lower
				),
				'subject_type'      => 'post',
				'subject'           => (string) $target,
				'ip'                => $ip,
				'actor'             => $actor,
				'fingerprint_parts' => array( 'post', $target ),
				'details'           => array(
					'post_type' => $post_type,
					'target'    => $target,
				),
			)
		);
	}

	/**
	 * Finding for another account's meta written by a low-level account. Never carries the value. Pure.
	 *
	 * @param string $login        Their login.
	 * @param string $role_name    Their role's display name.
	 * @param string $other_login  Login of the account whose meta was written.
	 * @param int    $meta_user_id Id of that account.
	 * @param string $meta_key     Meta key.
	 * @param array  $actor        Output of Sussie_Actor::for_finding().
	 * @param string $ip           IP address.
	 */
	public static function meta_finding( string $login, string $role_name, string $other_login, int $meta_user_id, string $meta_key, array $actor, string $ip ): array {
		return Sussie_Finding::make(
			'low_level',
			Sussie_Finding::LOOK_NOW,
			array(
				'headline'          => sprintf(
					/* translators: 1: role name, 2: username. */
					__( "A %1\$s account (%2\$s) changed another account's details.", 'sussie' ),
					self::role_lower( $role_name ),
					$login
				),
				'why'               => __( 'Accounts at that level can normally only change their own details.', 'sussie' ),
				'what_to_check'     => sprintf(
					/* translators: 1: the other account's username, 2: the low-level account's username. */
					__( 'The account %1$s under Users, and %2$s.', 'sussie' ),
					$other_login,
					$login
				),
				'subject_type'      => 'user',
				'subject'           => (string) $meta_user_id,
				'ip'                => $ip,
				'actor'             => $actor,
				'fingerprint_parts' => array( 'user_meta', $meta_user_id ),
				'details'           => array(
					'meta_key'    => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A label in the finding's details, not a query.
					'other_login' => $other_login,
				),
			)
		);
	}

	/**
	 * Finding for a plugin or theme change by a low-level account. Pure.
	 *
	 * @param string $login     Their login.
	 * @param string $role_name Their role's display name.
	 * @param string $verb      activated, deactivated, deleted, updated or installed.
	 * @param string $name      Plugin, theme or "WordPress".
	 * @param string $hook      Hook that fired.
	 * @param array  $actor     Output of Sussie_Actor::for_finding().
	 * @param string $ip        IP address.
	 */
	public static function code_finding( string $login, string $role_name, string $verb, string $name, string $hook, array $actor, string $ip ): array {
		return Sussie_Finding::make(
			'low_level',
			Sussie_Finding::LOOK_NOW,
			array(
				'headline'          => sprintf(
					/* translators: 1: role name, 2: username, 3: verb such as "activated", 4: plugin or theme name. */
					__( 'A %1$s account (%2$s) %3$s %4$s.', 'sussie' ),
					self::role_lower( $role_name ),
					$login,
					$verb,
					$name
				),
				'why'               => __( 'Only administrators can normally change plugins and themes.', 'sussie' ),
				'what_to_check'     => __( 'Plugins and Themes, and the account under Users.', 'sussie' ),
				'subject_type'      => 'code',
				'subject'           => $name,
				'ip'                => $ip,
				'actor'             => $actor,
				'fingerprint_parts' => array( 'code', $hook, $name ),
				'details'           => array(
					'hook' => $hook,
				),
			)
		);
	}

	/**
	 * A plugin's display name, or its file when it has none. Pure.
	 *
	 * @param string $file      Plugin file, such as "akismet/akismet.php".
	 * @param string $data_name Name from the plugin header, or ''.
	 */
	public static function plugin_name( string $file, string $data_name ): string {
		return '' !== $data_name ? $data_name : $file;
	}

	/**
	 * What an upgrader run touched. Null for actions other than update and install. Pure, with name lookups injected.
	 *
	 * @param array    $extra       upgrader_process_complete $hook_extra.
	 * @param callable $plugin_name Plugin file => name.
	 * @param callable $theme_name  Theme slug => name.
	 * @param string   $fallback    Name to use when a plugin or theme run names nothing (installs don't).
	 * @return array{verb:string,names:string[]}|null
	 */
	public static function upgrade_names( array $extra, callable $plugin_name, callable $theme_name, string $fallback = '' ): ?array {
		$action = (string) ( $extra['action'] ?? '' );
		if ( ! in_array( $action, array( 'update', 'install' ), true ) ) {
			return null;
		}
		$verb  = 'update' === $action ? 'updated' : 'installed';
		$type  = (string) ( $extra['type'] ?? '' );
		$names = array();
		if ( 'core' === $type ) {
			$names[] = 'WordPress';
		} elseif ( 'plugin' === $type || 'theme' === $type ) {
			$many   = (array) ( $extra[ $type . 's' ] ?? array() );
			$single = isset( $extra[ $type ] ) ? array( $extra[ $type ] ) : array();
			$lookup = 'plugin' === $type ? $plugin_name : $theme_name;
			foreach ( array_merge( $many, $single ) as $item ) {
				if ( is_string( $item ) && '' !== $item ) {
					$names[] = (string) $lookup( $item );
				}
			}
		}
		$names = array_values( array_unique( $names ) );
		if ( empty( $names ) && '' !== $fallback && in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			$names[] = $fallback;
		}
		return empty( $names ) ? null : array(
			'verb'  => $verb,
			'names' => $names,
		);
	}

	/**
	 * Name for an install whose hook_extra names nothing. Pure.
	 *
	 * @param string $type      plugin or theme.
	 * @param string $new_name  Name from the upgrader's new_plugin_data / new_theme_data.
	 * @param string $dest_name The upgrader result's destination_name.
	 */
	public static function install_fallback( string $type, string $new_name, string $dest_name ): string {
		if ( '' !== $new_name ) {
			return $new_name;
		}
		if ( '' !== $dest_name ) {
			return $dest_name;
		}
		return 'theme' === $type ? __( 'a theme', 'sussie' ) : __( 'a plugin', 'sussie' );
	}

	/**
	 * Is this user meta key one worth watching? Ordinary profile and plugin counters are not. Pure.
	 *
	 * @param string $key    Meta key.
	 * @param string $prefix $wpdb->prefix.
	 */
	public static function watched_meta_key( string $key, string $prefix ): bool {
		if ( Sussie_Check_Roles::is_caps_key( $key, $prefix ) ) {
			return true;
		}
		$norm = strtolower( rtrim( $key ) );
		if ( strtolower( $prefix . 'user_level' ) === $norm
			|| in_array( $norm, array( '_application_passwords', 'session_tokens', 'nickname', 'first_name', 'last_name', 'description', 'billing_email', 'billing_phone' ), true ) ) {
			return true;
		}
		foreach ( array( 'capabilit', 'role', 'user_level', 'two_factor', '2fa', 'totp', 'password', 'token', 'secret' ) as $needle ) {
			if ( false !== strpos( $norm, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Was this account made in the last minute? Its meta is written before user_register. Pure.
	 *
	 * @param string $registered user_registered (UTC, 'Y-m-d H:i:s').
	 * @param int    $now        Current Unix time.
	 */
	public static function just_registered( string $registered, int $now ): bool {
		$time = strtotime( $registered . ' UTC' );
		return false !== $time && abs( $now - $time ) <= 60;
	}

	/**
	 * Post ids that arrived as brand-new posts in this request.
	 *
	 * @var array<int,bool>
	 */
	private static $created = array();

	private static function role_names(): array {
		return function_exists( 'wp_roles' ) ? (array) wp_roles()->role_names : array();
	}

	/**
	 * The actor's first role as a display name, or ''.
	 *
	 * @param array $actor Output of Sussie_Actor::current().
	 * @param array $names role => Display Name.
	 */
	private static function actor_role( array $actor, array $names ): string {
		$roles = isset( $actor['roles'] ) ? (array) $actor['roles'] : array();
		return empty( $roles ) ? '' : Sussie_Check_Roles::role_label( (string) reset( $roles ), $names );
	}

	/**
	 * Hook body for save_post.
	 *
	 * @param mixed $post_id Post id.
	 * @param mixed $post    Post object.
	 * @param mixed $update  Whether this updates an existing post.
	 */
	public static function on_save_post( $post_id, $post, $update ): void {
		if ( ! is_object( $post ) ) {
			return;
		}
		$is_revision = 'revision' === $post->post_type;
		if ( ! $update && ! $is_revision ) {
			self::$created[ (int) $post_id ] = true; // Later saves in this request are the same flow finishing the post.
		}
		$actor = Sussie_Actor::current();
		if ( ! Sussie_Actor::is_low_level( $actor ) ) {
			return; // Cheap exit for everyone who isn't a low-level account.
		}
		$target      = $is_revision ? (int) $post->post_parent : (int) $post_id;
		if ( $target <= 0 || ( ! empty( self::$created[ $target ] ) && ( $is_revision || $update ) ) ) {
			return;
		}
		$target_post = $is_revision ? get_post( $target ) : $post;
		if ( ! is_object( $target_post ) ) {
			return;
		}
		$type   = (string) $target_post->post_type;
		$object = get_post_type_object( $type );
		if ( ! $object || ! self::watched_post_type( $type, ! empty( $object->show_ui ) ) ) {
			return;
		}
		$is_new = ! $is_revision && ! $update;
		$author = (int) $target_post->post_author;
		$can    = false;
		if ( ! $is_new && $author !== (int) $actor['user_id'] ) {
			$can = (bool) current_user_can( 'edit_post', $target );
		}
		if ( ! self::assess_post( $actor, $author, $can, $is_new ) ) {
			return;
		}
		$names = self::role_names();
		$label = isset( $object->labels->singular_name ) ? (string) $object->labels->singular_name : $type;
		Sussie_Store::record(
			self::post_finding(
				$actor['login'],
				self::actor_role( $actor, $names ),
				$label,
				'' !== trim( (string) $target_post->post_title ) ? (string) $target_post->post_title : '#' . $target,
				$target,
				$is_revision,
				$type,
				Sussie_Actor::for_finding( $actor, $names ),
				Sussie_Request::ip()
			)
		);
	}

	/**
	 * Before-write hook for add_user_meta / update_user_meta.
	 *
	 * @param mixed $user_id  User whose meta is written.
	 * @param mixed $meta_key Meta key.
	 */
	public static function on_user_meta( $user_id, $meta_key ): void {
		global $wpdb;
		$user_id  = (int) $user_id;
		$meta_key = (string) $meta_key;
		if ( ! self::watched_meta_key( $meta_key, (string) $wpdb->prefix ) ) {
			return; // Before the current user is resolved.
		}
		$actor = Sussie_Actor::current();
		if ( ! self::assess_user_meta( $actor, $user_id ) ) {
			return;
		}
		$other = get_userdata( $user_id );
		if ( $other && self::just_registered( (string) $other->user_registered, time() ) ) {
			return; // Account creation writes its meta before user_register.
		}
		$names = self::role_names();
		Sussie_Store::record(
			self::meta_finding(
				$actor['login'],
				self::actor_role( $actor, $names ),
				$other && '' !== (string) $other->user_login ? (string) $other->user_login : '#' . $user_id,
				$user_id,
				(string) $meta_key,
				Sussie_Actor::for_finding( $actor, $names ),
				Sussie_Request::ip()
			)
		);
	}

	/**
	 * A plugin was activated, deactivated or deleted.
	 *
	 * @param string $hook   Hook name.
	 * @param string $verb   Verb for the headline.
	 * @param mixed  $plugin Plugin file.
	 */
	public static function on_plugin( string $hook, string $verb, $plugin ): void {
		if ( ! Sussie_Actor::is_low_level( Sussie_Actor::current() ) ) {
			return;
		}
		self::on_code( $hook, $verb, array( self::lookup_plugin_name( (string) $plugin ) ) );
	}

	/**
	 * An upgrader run finished.
	 *
	 * @param mixed $hook_extra Upgrader context.
	 */
	public static function on_upgrade( $upgrader, $hook_extra ): void {
		if ( ! is_array( $hook_extra ) || ! Sussie_Actor::is_low_level( Sussie_Actor::current() ) ) {
			return;
		}
		$found = self::upgrade_names(
			$hook_extra,
			array( __CLASS__, 'lookup_plugin_name' ),
			static function ( string $slug ): string {
				$theme = function_exists( 'wp_get_theme' ) ? wp_get_theme( $slug ) : null;
				$name  = $theme ? (string) $theme->get( 'Name' ) : '';
				return '' !== $name ? $name : $slug;
			},
			self::install_fallback_for( $upgrader, $hook_extra )
		);
		if ( null !== $found ) {
			self::on_code( 'upgrader_process_complete', $found['verb'], $found['names'] );
		}
	}

	/**
	 * Fallback name for an install, from the upgrader.
	 *
	 * @param mixed $upgrader   Upgrader object.
	 * @param array $hook_extra Upgrader context.
	 */
	private static function install_fallback_for( $upgrader, array $hook_extra ): string {
		$type = (string) ( $hook_extra['type'] ?? '' );
		if ( ! is_object( $upgrader ) ) {
			return self::install_fallback( $type, '', '' );
		}
		$data = 'theme' === $type ? ( $upgrader->new_theme_data ?? null ) : ( $upgrader->new_plugin_data ?? null );
		$new  = is_array( $data ) ? (string) ( $data['Name'] ?? '' ) : '';
		$res  = isset( $upgrader->result ) && is_array( $upgrader->result ) ? $upgrader->result : array();
		return self::install_fallback( $type, $new, (string) ( $res['destination_name'] ?? '' ) );
	}

	/**
	 * Plugin header name when readable, else the plugin file.
	 *
	 * @param string $file Plugin file.
	 */
	public static function lookup_plugin_name( string $file ): string {
		$path = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR . '/' . $file : '';
		if ( '' === $path || ! is_readable( $path ) ) {
			return $file; // For example a plugin that was just deleted.
		}
		if ( ! function_exists( 'get_plugin_data' ) && defined( 'ABSPATH' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$data = function_exists( 'get_plugin_data' ) ? get_plugin_data( $path, false, false ) : array();
		return self::plugin_name( $file, (string) ( $data['Name'] ?? '' ) );
	}

	/**
	 * Record one finding per name, for the current (low-level) account.
	 *
	 * @param string   $hook  Hook name.
	 * @param string   $verb  Verb.
	 * @param string[] $names Plugin, theme or "WordPress" names.
	 */
	public static function on_code( string $hook, string $verb, array $names ): void {
		$actor = Sussie_Actor::current();
		if ( ! Sussie_Actor::is_low_level( $actor ) ) {
			return;
		}
		$names = array_filter( array_map( 'strval', $names ), static fn( $n ) => '' !== $n );
		$roles = self::role_names();
		$role  = self::actor_role( $actor, $roles );
		$who   = Sussie_Actor::for_finding( $actor, $roles );
		$ip    = Sussie_Request::ip();
		foreach ( $names as $name ) {
			Sussie_Store::record( self::code_finding( $actor['login'], $role, $verb, $name, $hook, $who, $ip ) );
		}
	}
}
