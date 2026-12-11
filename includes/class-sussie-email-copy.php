<?php
/**
 * The words in Sussie's emails. Plain text only, and no WordPress calls, so it can be tested alone.
 *
 * Every function reads the finding shape (check, what, actor, time), so it works on a fresh
 * finding and on a stored row alike.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Email_Copy {

	const FOOTER = "Sussie only notices and tells you. It hasn't changed or blocked anything.";

	const MAX_ACCOUNT_LINES = 50;

	/**
	 * `Australia/Hobart` becomes `Hobart`; an offset zone becomes `UTC+11:00`.
	 */
	public static function tz_label( DateTimeZone $tz ): string {
		$name = $tz->getName();
		if ( preg_match( '/^[+-]\d{2}:\d{2}$/', $name ) ) {
			return 'UTC' . $name;
		}
		$slash = strrpos( $name, '/' );
		if ( false !== $slash ) {
			$name = substr( $name, $slash + 1 );
		}
		return str_replace( '_', ' ', $name );
	}

	public static function format_time( int $ts, DateTimeZone $tz, string $format ): string {
		return ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz )->format( $format );
	}

	/**
	 * @return string For example `Mon 30 Nov, 10:35 am (Hobart)`.
	 */
	public static function when( int $ts, DateTimeZone $tz ): string {
		return self::format_time( $ts, $tz, 'D j M, g:i a' ) . ' (' . self::tz_label( $tz ) . ')';
	}

	/**
	 * The time of a finding: a fresh one has `time`, a stored row has `last_seen_ts`.
	 */
	private static function time_of( array $finding ): int {
		foreach ( array( 'time', 'last_seen_ts', 'first_seen_ts' ) as $key ) {
			if ( ! empty( $finding[ $key ] ) ) {
				return (int) $finding[ $key ];
			}
		}
		return 0;
	}

	/**
	 * Only when there is an address and the person behind it isn't an admin.
	 */
	public static function firewall_line( array $finding ): string {
		$ip = isset( $finding['ip'] ) ? trim( (string) $finding['ip'] ) : '';
		if ( '' === $ip ) {
			return '';
		}
		$actor = isset( $finding['actor'] ) && is_array( $finding['actor'] ) ? $finding['actor'] : array();
		if ( ! empty( $actor['admin'] ) ) {
			return '';
		}
		return "If you don't recognise {$ip}, block it in your firewall, wherever that lives for this site (a security plugin, your host or Cloudflare). Sussie doesn't block anything itself.";
	}

	/**
	 * @return array{subject:string,body:string}
	 */
	public static function immediate( array $finding, string $site, DateTimeZone $tz, string $screen_url ): array {
		$ip    = isset( $finding['ip'] ) ? trim( (string) $finding['ip'] ) : '';
		$actor = isset( $finding['actor'] ) && is_array( $finding['actor'] ) ? $finding['actor'] : array();
		$label = isset( $actor['label'] ) ? trim( (string) $actor['label'] ) : '';
		$what  = isset( $finding['what'] ) ? (string) $finding['what'] : '';

		$who = '';
		if ( '' !== $label && '' !== $ip ) {
			$who = $label . ', from ' . $ip;
		} elseif ( '' !== $label ) {
			$who = $label;
		} elseif ( '' !== $ip ) {
			$looked = ! array_key_exists( 'known', $actor ) || (bool) $actor['known'];
			$who    = ( $looked ? 'No one was logged in' : "Sussie couldn't tell who was logged in" ) . ', from ' . $ip;
		}

		$lines   = array();
		$lines[] = (string) ( $finding['headline'] ?? '' );
		$lines[] = '';
		$lines[] = 'When:   ' . self::when( self::time_of( $finding ), $tz );
		if ( '' !== $who ) {
			$lines[] = 'Who:    ' . $who;
		}
		if ( '' !== $what ) {
			$lines[] = 'What:   ' . $what;
		}
		$lines[] = '';
		$lines[] = 'Why it looks odd:';
		$lines[] = (string) ( $finding['why'] ?? '' );
		$lines[] = '';
		$lines[] = 'What to check:';
		$lines[] = (string) ( $finding['what_to_check'] ?? '' );
		$firewall = self::firewall_line( $finding );
		if ( '' !== $firewall ) {
			$lines[] = $firewall;
		}
		$lines[] = '';
		$lines[] = self::FOOTER;
		$lines[] = 'See all findings: ' . $screen_url;

		return array(
			'subject' => 'Sussie: this looks suss on ' . $site,
			'body'    => implode( "\n", $lines ) . "\n",
		);
	}

	/**
	 * One line for the daily summary or an overflow email.
	 */
	public static function finding_line( array $row, DateTimeZone $tz ): string {
		$line = self::format_time( self::time_of( $row ), $tz, 'D j M, g:i a' ) . ': ' . (string) ( $row['headline'] ?? '' );
		if ( (int) ( $row['occurrences'] ?? 1 ) > 1 ) {
			$line .= ' (' . (int) $row['occurrences'] . ' times)';
		}
		if ( ! empty( $row['probably_fine'] ) ) {
			$line .= ' Probably fine: ' . (string) ( $row['why'] ?? '' );
		}
		return $line;
	}

	/**
	 * @param array $signup Keys: login, email, role, time (unix), ip, channel.
	 */
	public static function account_line( array $signup, DateTimeZone $tz, bool $flagged ): string {
		$channels = array(
			'form'     => 'sign-up form',
			'checkout' => 'checkout',
			'admin'    => 'added by an admin',
			'rest'     => 'REST',
		);
		$channel  = (string) ( $signup['channel'] ?? '' );
		$channel  = $channels[ $channel ] ?? $channel;
		$parts    = array(
			(string) ( $signup['login'] ?? '' ),
			(string) ( $signup['email'] ?? '' ),
			(string) ( $signup['role'] ?? '' ),
			self::format_time( (int) ( $signup['time'] ?? 0 ), $tz, 'g:i a' ),
			(string) ( $signup['ip'] ?? '' ),
			$channel,
		);
		return ( $flagged ? '[suss] ' : '' ) . implode( ' · ', $parts );
	}

	/**
	 * @param array[] $signups           See account_line().
	 * @param int[]   $flagged_user_ids  Users to mark and, over the cap, to keep.
	 * @return array{title:string,lines:string[]}|null
	 */
	public static function accounts_section( array $signups, array $flagged_user_ids, DateTimeZone $tz, string $users_url ): ?array {
		if ( ! $signups ) {
			return null;
		}
		$flagged_user_ids = array_map( 'intval', $flagged_user_ids );
		$total            = count( $signups );
		$over             = $total > self::MAX_ACCOUNT_LINES;
		$lines            = array();
		$shown            = 0;
		foreach ( $signups as $signup ) {
			$is_flagged = in_array( (int) ( $signup['user_id'] ?? 0 ), $flagged_user_ids, true );
			if ( $over && ! $is_flagged ) {
				continue;
			}
			$lines[] = self::account_line( $signup, $tz, $is_flagged );
			++$shown;
		}
		$more = $total - $shown;
		if ( $over && $more > 0 ) {
			$lines[] = 'And ' . $more . ( 1 === $more ? ' more account' : ' more accounts' ) . '. See them all under Users: ' . $users_url;
		}
		return array(
			'title' => 'New accounts today',
			'lines' => $lines,
		);
	}

	/**
	 * @param array[] $sections Each: title, lines.
	 * @return array{subject:string,body:string}|null Null when there is nothing to say.
	 */
	public static function daily( array $sections, string $site, string $screen_url ): ?array {
		$blocks = array();
		foreach ( $sections as $section ) {
			$lines = isset( $section['lines'] ) && is_array( $section['lines'] ) ? $section['lines'] : array();
			if ( ! $lines ) {
				continue;
			}
			$block = array( (string) ( $section['title'] ?? '' ) );
			foreach ( $lines as $line ) {
				$block[] = '- ' . $line;
			}
			$blocks[] = implode( "\n", $block );
		}
		if ( ! $blocks ) {
			return null;
		}
		return array(
			'subject' => 'Sussie: today on ' . $site,
			'body'    => implode( "\n\n", $blocks ) . "\n\n" . self::FOOTER . "\nSee all findings: " . $screen_url . "\n",
		);
	}

	/**
	 * @param array[] $rows Findings that didn't get their own email.
	 * @return array{subject:string,body:string}
	 */
	public static function overflow( array $rows, string $site, DateTimeZone $tz, string $screen_url ): array {
		$count = count( $rows );
		$lines = array();
		foreach ( $rows as $row ) {
			$lines[] = self::finding_line( $row, $tz );
		}
		return array(
			'subject' => 1 === $count
				? 'Sussie: 1 more thing looks suss on ' . $site
				: 'Sussie: ' . $count . ' more things look suss on ' . $site,
			'body'    => implode( "\n", $lines ) . "\n\n" . self::FOOTER . "\nSee all findings: " . $screen_url . "\n",
		);
	}
}
