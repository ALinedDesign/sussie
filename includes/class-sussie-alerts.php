<?php
/**
 * Turns stored findings into emails: the immediate alert, the overflow note and the daily summary.
 *
 * decide(), after_send() and flagged_user_ids() are pure. The rest is thin WordPress wiring.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Alerts {

	const SENT_LOG_OPTION = 'sussie_sent_log';
	const OVERFLOW_OPTION = 'sussie_overflow';
	const OVERFLOW_BATCH  = 200;
	const LAST_SUMMARY    = 'sussie_last_summary';

	/**
	 * True only while Sussie itself calls wp_mail, so a mail check can tell its own mail apart.
	 *
	 * @var bool
	 */
	public static $sending = false;

	public static function register(): void {
		add_action(
			'sussie_finding_recorded',
			static function ( $id, $finding, $is_new ): void {
				Sussie_Guard::run( array( __CLASS__, 'on_recorded' ), (int) $id, (array) $finding, (bool) $is_new );
			},
			10,
			3
		);
		add_action(
			'sussie_daily_summary',
			static function (): void {
				Sussie_Guard::run( array( __CLASS__, 'send_daily' ) );
			}
		);
		add_action(
			'sussie_mail_overflow',
			static function (): void {
				Sussie_Guard::run( array( __CLASS__, 'send_overflow' ) );
			}
		);
		add_action(
			'sussie_purge',
			static function (): void {
				Sussie_Guard::run( array( __CLASS__, 'purge' ) );
			}
		);
		Sussie_Guard::run( array( __CLASS__, 'schedule' ) );
	}

	/**
	 * Should this request check for a leftover overflow queue? The option isn't autoloaded, so reading it costs
	 * a query: never on ordinary page views, only in wp-admin, WP-Cron, WP-CLI or on activation. Pure.
	 *
	 * @param bool $is_admin   is_admin().
	 * @param bool $cron       wp_doing_cron().
	 * @param bool $cli        WP-CLI.
	 * @param bool $activating Called from activation.
	 */
	public static function repairs_overflow( bool $is_admin, bool $cron, bool $cli, bool $activating ): bool {
		return $is_admin || $cron || $cli || $activating;
	}

	/**
	 * Make sure the daily summary and the purge are scheduled. Safe to call again.
	 *
	 * @param bool $activating Called from activation.
	 */
	public static function schedule( bool $activating = false ): void {
		if ( ! wp_next_scheduled( 'sussie_daily_summary' ) ) {
			wp_schedule_single_event( self::next_summary_time(), 'sussie_daily_summary' );
		}
		if ( ! wp_next_scheduled( 'sussie_purge' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'sussie_purge' );
		}
		// A queue left over (for example across deactivate and reactivate) still needs its email.
		if ( ! self::repairs_overflow( is_admin(), wp_doing_cron(), defined( 'WP_CLI' ) && WP_CLI, $activating ) ) {
			return;
		}
		if ( get_option( self::OVERFLOW_OPTION ) && ! wp_next_scheduled( 'sussie_mail_overflow' ) ) {
			self::schedule_overflow( time() );
		}
	}

	/**
	 * 'skip', 'send' or 'overflow'.
	 */
	public static function decide( bool $is_new, string $level, bool $confirmed, array $sent_log, int $now ): string {
		if ( ! $is_new || Sussie_Finding::LOOK_NOW !== $level || ! $confirmed ) {
			return 'skip';
		}
		return Sussie_Rate_Limit::allow( $sent_log, $now ) ? 'send' : 'overflow';
	}

	/**
	 * A send that failed must not use up a slot.
	 *
	 * @return int[]
	 */
	public static function after_send( bool $ok, array $sent_log, int $now ): array {
		$log = Sussie_Rate_Limit::prune( $sent_log, $now );
		if ( $ok ) {
			$log[] = $now;
		}
		return $log;
	}

	/**
	 * The ids still waiting after one overflow email has covered the first $sent.
	 *
	 * @param int[] $ids  Queued finding ids.
	 * @param int   $sent How many the email covered.
	 * @return int[]
	 */
	public static function overflow_remainder( array $ids, int $sent ): array {
		return array_values( array_slice( $ids, max( 0, $sent ) ) );
	}

	/**
	 * When to try the overflow email next: when the hourly window frees a slot, or an hour
	 * from now if that time has already gone.
	 */
	public static function overflow_retry_at( array $sent_log, int $now ): int {
		$at = Sussie_Rate_Limit::window_ends( Sussie_Rate_Limit::prune( $sent_log, $now ) );
		return $at > $now ? $at : $now + 3600;
	}

	/**
	 * Where the daily summary's window starts: the last summary that went (so a late or missed WP-Cron run
	 * loses nothing), never more than a week back, and the last day when there has been no summary yet. Pure.
	 *
	 * @param int $last Time of the last summary, 0 when none.
	 * @param int $now  Current time.
	 */
	public static function summary_since( int $last, int $now ): int {
		if ( $last <= 0 ) {
			return $now - 86400;
		}
		return max( $last, $now - 7 * 86400 );
	}

	/**
	 * Has this summary run covered its window, so the next one can start from now? Pure.
	 *
	 * @param bool $had_mail There was something to send.
	 * @param bool $sent     wp_mail said it went.
	 */
	public static function summary_done( bool $had_mail, bool $sent ): bool {
		return ! $had_mail || $sent;
	}

	/**
	 * Accounts whose login is the subject of a finding, that set off a finding themselves (the actor), or whose
	 * address is the subject of a sign-up burst.
	 *
	 * @param array[] $signups  Each: user_id, login, ip.
	 * @param array[] $findings Each: check (or check_key), subject, actor_user_id (or actor.user_id).
	 * @return int[]
	 */
	public static function flagged_user_ids( array $signups, array $findings ): array {
		$subjects = array();
		$burst_ip = array();
		$actors   = array();
		foreach ( $findings as $finding ) {
			$actor = (int) ( $finding['actor_user_id'] ?? ( is_array( $finding['actor'] ?? null ) ? ( $finding['actor']['user_id'] ?? 0 ) : 0 ) );
			if ( $actor > 0 ) {
				$actors[ $actor ] = true;
			}
			$subject = (string) ( $finding['subject'] ?? '' );
			if ( '' === $subject ) {
				continue;
			}
			$subjects[ $subject ] = true;
			if ( isset( $finding['details']['logins'] ) && is_array( $finding['details']['logins'] ) ) {
				foreach ( $finding['details']['logins'] as $group_login ) {
					if ( is_string( $group_login ) && '' !== $group_login ) {
						$subjects[ $group_login ] = true;
					}
				}
			}
			$check = (string) ( $finding['check_key'] ?? $finding['check'] ?? '' );
			if ( 'signup_burst' === $check ) {
				$burst_ip[ $subject ] = true;
			}
		}
		$ids = array();
		foreach ( $signups as $signup ) {
			$login = (string) ( $signup['login'] ?? '' );
			$ip    = (string) ( $signup['ip'] ?? '' );
			$id    = (int) ( $signup['user_id'] ?? 0 );
			if ( ( '' !== $login && isset( $subjects[ $login ] ) ) || ( '' !== $ip && isset( $burst_ip[ $ip ] ) ) || ( $id > 0 && isset( $actors[ $id ] ) ) ) {
				$ids[] = $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Findings about Sussie itself are emailed by Sussie_Self_Watch (to the old address too, past the rate limit).
	 */
	public static function sent_elsewhere( array $finding ): bool {
		return 'self' === ( $finding['check'] ?? '' );
	}

	/**
	 * Hooked on sussie_finding_recorded.
	 */
	public static function on_recorded( int $id, array $finding, bool $is_new ): void {
		if ( self::sent_elsewhere( $finding ) ) {
			return;
		}
		$now      = time();
		$sent_log = (array) get_option( self::SENT_LOG_OPTION, array() );
		$decision = self::decide( $is_new, (string) ( $finding['level'] ?? '' ), Sussie_Settings::is_confirmed(), $sent_log, $now );

		if ( 'send' === $decision ) {
			$ok = self::send_now( $finding );
			update_option( self::SENT_LOG_OPTION, self::after_send( $ok, $sent_log, $now ), false );
			if ( $ok ) {
				Sussie_Store::mark_emailed( $id );
			}
			return;
		}

		if ( 'overflow' === $decision ) {
			$queued   = (array) get_option( self::OVERFLOW_OPTION, array() );
			$queued[] = $id;
			update_option( self::OVERFLOW_OPTION, array_values( array_unique( array_map( 'intval', $queued ) ) ), false );
			if ( ! wp_next_scheduled( 'sussie_mail_overflow' ) ) {
				wp_schedule_single_event( max( Sussie_Rate_Limit::window_ends( Sussie_Rate_Limit::prune( $sent_log, $now ) ), $now + 60 ), 'sussie_mail_overflow' );
			}
		}
	}

	/**
	 * Email one finding now, past the rate limit. Never before the person has confirmed.
	 *
	 * @param string[] $extra_recipients Added to the usual recipients.
	 * @return bool Whatever wp_mail returned.
	 */
	public static function send_now( array $finding, array $extra_recipients = array() ): bool {
		if ( ! Sussie_Settings::is_confirmed() ) {
			return false;
		}
		$mail = Sussie_Email_Copy::immediate( $finding, self::site(), wp_timezone(), self::screen_url() );
		return self::mail( array_merge( Sussie_Settings::recipients(), $extra_recipients ), $mail );
	}

	/**
	 * Email one finding to exactly these people, now, past the rate limit. Only for Sussie_Self_Watch, which has
	 * already decided who should hear from the settings as they were before the change.
	 *
	 * @param string[] $recipients Who to tell.
	 * @return bool Whatever wp_mail returned.
	 */
	public static function send_to( array $finding, array $recipients ): bool {
		$mail = Sussie_Email_Copy::immediate( $finding, self::site(), wp_timezone(), self::screen_url() );
		return self::mail( $recipients, $mail );
	}

	public static function send_daily(): void {
		try {
			if ( ! Sussie_Switches::on( 'daily_summary' ) || ! Sussie_Settings::is_confirmed() ) {
				return; // Urgent emails are never behind a switch; only this daily one is.
			}
			$now   = time();
			$since = self::summary_since( (int) get_option( self::LAST_SUMMARY, 0 ), $now );
			$mail  = Sussie_Email_Copy::daily( self::daily_sections( $since ), self::site(), self::screen_url() );
			$sent  = null !== $mail && self::mail( Sussie_Settings::recipients(), $mail );
			if ( self::summary_done( null !== $mail, $sent ) ) {
				update_option( self::LAST_SUMMARY, $now, false );
			}
		} finally {
			// Line up tomorrow's even if today's failed, so one bad day can't end the summaries.
			wp_schedule_single_event( self::next_summary_time(), 'sussie_daily_summary' );
		}
	}

	/**
	 * One note for the alerts held back by the hourly limit.
	 */
	public static function send_overflow(): void {
		$ids = array_map( 'intval', (array) get_option( self::OVERFLOW_OPTION, array() ) );
		if ( ! $ids ) {
			return;
		}
		if ( ! Sussie_Settings::is_confirmed() ) {
			delete_option( self::OVERFLOW_OPTION );
			return;
		}
		$batch = array_slice( $ids, 0, self::OVERFLOW_BATCH );
		$rows  = array();
		foreach ( $batch as $id ) {
			$row = Sussie_Store::get( $id );
			if ( $row ) {
				$rows[] = $row;
			}
		}
		$remaining = self::overflow_remainder( $ids, self::OVERFLOW_BATCH );
		$now       = time();
		$log       = (array) get_option( self::SENT_LOG_OPTION, array() );
		$ok        = true;
		if ( $rows ) {
			$mail = Sussie_Email_Copy::overflow( $rows, self::site(), wp_timezone(), self::screen_url() );
			$ok   = self::mail( Sussie_Settings::recipients(), $mail );
			$log  = self::after_send( $ok, $log, $now );
			update_option( self::SENT_LOG_OPTION, $log, false );
			if ( $ok ) {
				foreach ( $rows as $row ) {
					Sussie_Store::mark_emailed( (int) $row['id'] );
				}
			}
		}
		if ( ! $ok ) {
			// Keep the whole queue and try again later.
			if ( ! wp_next_scheduled( 'sussie_mail_overflow' ) ) {
				wp_schedule_single_event( self::overflow_retry_at( $log, $now ), 'sussie_mail_overflow' );
			}
			return;
		}
		if ( $remaining ) {
			update_option( self::OVERFLOW_OPTION, $remaining, false );
			if ( ! wp_next_scheduled( 'sussie_mail_overflow' ) ) {
				wp_schedule_single_event( self::overflow_retry_at( $log, $now ), 'sussie_mail_overflow' );
			}
		} else {
			delete_option( self::OVERFLOW_OPTION );
		}
	}

	/**
	 * @param int|null $since Start of the window (default: the last day).
	 * @return array[] Sections for Sussie_Email_Copy::daily().
	 */
	public static function daily_sections( ?int $since = null ): array {
		$tz       = wp_timezone();
		$since = null === $since ? time() - DAY_IN_SECONDS : $since;

		$worth = Sussie_Store::since( $since, Sussie_Finding::WORTH_A_LOOK );
		$sure  = array();
		$fine  = array();
		foreach ( $worth as $row ) {
			if ( ! empty( $row['probably_fine'] ) ) {
				$fine[] = $row;
			} else {
				$sure[] = $row;
			}
		}
		$lines = array();
		foreach ( array_merge( $sure, $fine ) as $row ) {
			$lines[] = Sussie_Email_Copy::finding_line( $row, $tz );
		}
		$sections = array(
			array(
				'title' => 'Worth a look',
				'lines' => $lines,
			),
		);

		if ( Sussie_Switches::on( 'daily_accounts' ) ) {
			$signups = array();
			foreach ( Sussie_Events::recent( 'signup', $since ) as $event ) {
				$data      = (array) $event['data'];
				$signups[] = array(
					'user_id' => (int) ( $data['user_id'] ?? $event['user_id'] ),
					'login'   => (string) ( $data['login'] ?? '' ),
					'email'   => (string) ( $data['email'] ?? '' ),
					'role'    => (string) ( $data['role'] ?? '' ),
					'channel' => (string) ( $data['channel'] ?? '' ),
					'ip'      => (string) $event['ip'],
					'time'    => (int) $event['created_ts'],
				);
			}
			$findings = array_merge(
				Sussie_Store::since( $since, Sussie_Finding::LOOK_NOW ),
				$worth
			);
			$section  = Sussie_Email_Copy::accounts_section( $signups, self::flagged_user_ids( $signups, $findings ), $tz, admin_url( 'users.php' ) );
			if ( null !== $section ) {
				$sections[] = $section;
			}
		}

		return (array) apply_filters( 'sussie_daily_sections', $sections );
	}

	/**
	 * Findings by retention_days, events by 7 days.
	 */
	public static function purge(): void {
		Sussie_Store::purge( (int) Sussie_Settings::get()['retention_days'] );
		Sussie_Events::purge( 7 );
	}

	private static function next_summary_time(): int {
		return Sussie_Schedule::next_run( (string) Sussie_Settings::get()['summary_time'], wp_timezone(), time() );
	}

	private static function site(): string {
		return (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	private static function screen_url(): string {
		return Sussie_Admin::screen_url();
	}

	private static function schedule_overflow( int $now ): void {
		$log = (array) get_option( self::SENT_LOG_OPTION, array() );
		wp_schedule_single_event( self::overflow_retry_at( $log, $now ), 'sussie_mail_overflow' );
	}

	/**
	 * Used by the wp_mail_content_type filter so Sussie's mail is plain text whatever other plugins say.
	 */
	public static function plain_text_type(): string {
		return 'text/plain';
	}

	/**
	 * The one place Sussie calls wp_mail.
	 *
	 * @param string[] $to   Recipients.
	 * @param array    $mail subject and body.
	 */
	private static function mail( array $to, array $mail ): bool {
		$to = array_values( array_unique( array_filter( array_map( 'trim', array_map( 'strval', $to ) ) ) ) );
		if ( ! $to ) {
			return false;
		}
		$previous      = self::$sending;
		self::$sending = true;
		// Core applies this filter after reading headers, so a header alone can be overridden.
		add_filter( 'wp_mail_content_type', array( __CLASS__, 'plain_text_type' ), PHP_INT_MAX );
		try {
			return (bool) wp_mail( $to, $mail['subject'], $mail['body'], array( 'Content-Type: text/plain; charset=UTF-8' ) );
		} finally {
			remove_filter( 'wp_mail_content_type', array( __CLASS__, 'plain_text_type' ), PHP_INT_MAX );
			self::$sending = $previous;
		}
	}
}
