<?php
/**
 * Records every new account as a `signup` event, so the sign-up checks and the daily summary can count them.
 *
 * Runs at priority 5 on user_register, before the checks at priority 10, so the checks see the new account.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Signup_Log {

	/**
	 * Where the account came from. Pure.
	 *
	 * @param bool $added_by_other_user Someone else (with create_users) made the account.
	 * @param bool $is_checkout         The WooCommerce checkout was running.
	 * @param bool $is_rest             A REST request.
	 * @return string admin, checkout, rest or form.
	 */
	public static function channel( bool $added_by_other_user, bool $is_checkout, bool $is_rest ): string {
		if ( $added_by_other_user ) {
			return 'admin';
		}
		if ( $is_checkout ) {
			return 'checkout';
		}
		if ( $is_rest ) {
			return 'rest';
		}
		return 'form';
	}

	/**
	 * Accounts an admin added by hand are not suss. Pure.
	 *
	 * @param string $channel Channel from channel().
	 */
	public static function is_admin_made( string $channel ): bool {
		return 'admin' === $channel;
	}

	/**
	 * The channel of the sign-up just logged for a user (priority 5 logs before the checks run), or '' if none.
	 *
	 * @param int $user_id User id.
	 */
	public static function logged_channel( int $user_id ): string {
		$events = Sussie_Events::recent( 'signup', time() - 3600, array( 'user_id' => $user_id ) );
		$last   = end( $events );
		return is_array( $last ) ? (string) ( $last['data']['channel'] ?? '' ) : '';
	}

	/**
	 * Hooked on user_register, priority 5.
	 *
	 * @param int $user_id New user id.
	 */
	public static function on_register( $user_id ): void {
		Sussie_Guard::run( array( __CLASS__, 'log_signup' ), (int) $user_id );
	}

	/**
	 * @param int $user_id New user id.
	 */
	public static function log_signup( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		// Only through Sussie_Actor, which won't resolve the user mid-authentication or before init.
		// current_user_can() is asked only once a user has been resolved.
		$a       = Sussie_Actor::current();
		$other   = $a['user_id'] > 0 && $a['user_id'] !== $user_id && current_user_can( 'create_users' );
		$channel = self::channel(
			$other,
			(bool) did_action( 'woocommerce_checkout_process' ),
			defined( 'REST_REQUEST' ) && REST_REQUEST
		);
		$roles   = (array) $user->roles;

		Sussie_Events::log(
			'signup',
			array(
				'user_id' => $user_id,
				'login'   => (string) $user->user_login,
				'email'   => (string) $user->user_email,
				'role'    => (string) reset( $roles ),
				'channel' => $channel,
			),
			Sussie_Request::ip(),
			$user_id
		);
	}
}
