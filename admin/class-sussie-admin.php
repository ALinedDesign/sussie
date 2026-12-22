<?php
/**
 * Sussie's admin screen (Tools > Sussie): findings, settings and the confirm step.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Admin {

	const SLUG = 'sussie';

	/**
	 * Menu icon: an alert "!" in a chat bubble, from Sussie's artwork.
	 * A plain SVG (one path, the "!" cut out), so WordPress paints it in the admin colour scheme.
	 */
	const MENU_ICON = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjQzLjEgMy44NSAyMCAyMCI+PHBhdGggZmlsbD0iYmxhY2siIGZpbGwtcnVsZT0iZXZlbm9kZCIgZD0iTTQ2LjAxLDQuNDNjLTEuMywwLTIuMzYsMS4wNi0yLjM2LDIuMzZ2MTAuNjNjMCwxLjMsMS4wNiwyLjM2LDIuMzYsMi4zNmgzLjU0djIuOTVjMCwuMjMuMTMuNDMuMzMuNTNzLjQ0LjA4LjYyLS4wNmw0LjU3LTMuNDNoNS4xMmMxLjMsMCwyLjM2LTEuMDYsMi4zNi0yLjM2VjYuNzljMC0xLjMtMS4wNi0yLjM2LTIuMzYtMi4zNmgtMTQuMTdaTTUzLjEsMTYuNDFjLjMsMCwuNTktLjE2Ljc0LS40M3MuMTUtLjU5LDAtLjg1LS40My0uNDMtLjc0LS40My0uNTkuMTYtLjc0LjQzLS4xNS41OSwwLC44NS40My40My43NC40M1pNNTMuNzgsNy41NWMwLS4zOC0uMy0uNjgtLjY4LS42OHMtLjY4LjMtLjY4LjY4djUuNDZjMCwuMzguMy42OC42OC42OHMuNjgtLjMuNjgtLjY4di01LjQ2WiIvPjwvc3ZnPg==';

	/** @var string Hook suffix of the Sussie screen. */
	private static $hook = '';

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'add_dashboard_panel' ) );
		add_action( 'admin_post_sussie_mark_checked', array( __CLASS__, 'handle_mark_checked' ) );
		add_action( 'admin_post_sussie_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'admin_post_sussie_confirm', array( __CLASS__, 'handle_confirm' ) );
		add_action( 'admin_notices', array( __CLASS__, 'confirm_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Menu label, with a count badge only when something needs a look.
	 *
	 * @param int $count Unchecked look-now findings.
	 */
	public static function menu_title( int $count ): string {
		return $count > 0 ? 'Sussie ' . self::menu_bubble( $count ) : 'Sussie';
	}

	/**
	 * WordPress's own counter bubble (the markup core uses for Site Health), or nothing.
	 *
	 * @param int $count Unchecked look-now findings.
	 */
	public static function menu_bubble( int $count ): string {
		if ( $count < 1 ) {
			return '';
		}
		return '<span class="menu-counter count-' . (int) $count . '"><span class="count">' . (int) $count . '</span></span>';
	}

	public static function add_menu(): void {
		$count = (int) Sussie_Guard::run( array( 'Sussie_Store', 'count_unchecked_look_now' ) );
		$title = self::menu_title( $count );
		if ( 'main' === self::menu_place() ) {
			self::$hook = (string) add_menu_page( 'Sussie', $title, 'manage_options', self::SLUG, array( __CLASS__, 'render_page' ), self::MENU_ICON );
		} else {
			self::$hook = (string) add_management_page( 'Sussie', $title, 'manage_options', self::SLUG, array( __CLASS__, 'render_page' ) );
			self::bubble_on_tools( $count );
		}
	}

	/**
	 * Put the count on Tools itself too, so it shows while the Tools menu is closed.
	 *
	 * @param int $count Unchecked look-now findings.
	 */
	private static function bubble_on_tools( int $count ): void {
		global $menu;
		if ( $count < 1 || ! current_user_can( 'manage_options' ) || ! is_array( $menu ) ) {
			return;
		}
		foreach ( $menu as $position => $item ) {
			if ( isset( $item[2] ) && 'tools.php' === $item[2] && false === strpos( (string) $item[0], 'menu-counter' ) ) {
				$menu[ $position ][0] .= ' ' . self::menu_bubble( $count ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Adding a count bubble, as core does.
				return;
			}
		}
	}

	private static function menu_place(): string {
		$settings = (array) Sussie_Guard::run( array( 'Sussie_Settings', 'get' ) );
		return (string) ( $settings['menu_place'] ?? 'tools' );
	}

	private static function panel_on(): bool {
		return (bool) Sussie_Guard::run( array( 'Sussie_Switches', 'on' ), 'dashboard_panel' );
	}

	public static function enqueue( $hook_suffix ): void {
		$on_screen    = '' !== self::$hook && self::$hook === $hook_suffix;
		$on_dashboard = 'index.php' === $hook_suffix && current_user_can( 'manage_options' ) && self::panel_on();
		if ( ! $on_screen && ! $on_dashboard ) {
			return;
		}
		wp_enqueue_style( 'sussie-admin', SUSSIE_URL . 'assets/css/sussie-admin.css', array(), self::asset_version( 'assets/css/sussie-admin.css' ) );
		if ( $on_screen ) {
			wp_enqueue_script( 'sussie-admin', SUSSIE_URL . 'assets/js/sussie-admin.js', array(), self::asset_version( 'assets/js/sussie-admin.js' ), true );
		}
	}

	/**
	 * Plugin version plus file time, so a changed file is never served from a stale cache.
	 *
	 * @param string $rel Path inside the plugin.
	 */
	private static function asset_version( string $rel ): string {
		$time = @filemtime( SUSSIE_DIR . $rel ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing file just falls back to the version.
		return SUSSIE_VERSION . ( $time ? '.' . $time : '' );
	}

	/**
	 * Which admin file the Sussie screen hangs off.
	 *
	 * @param string $place 'tools' or 'main'.
	 */
	public static function screen_base( string $place ): string {
		return 'main' === $place ? 'admin.php' : 'tools.php';
	}

	public static function screen_url( array $args = array() ): string {
		$url = admin_url( self::screen_base( self::menu_place() ) . '?page=' . self::SLUG );
		foreach ( $args as $key => $value ) {
			$url .= '&' . rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
		}
		return $url;
	}

	/**
	 * Returns the findings view as HTML.
	 *
	 * @param array  $rows   Rows from Sussie_Store::rows().
	 * @param string $status 'new' or 'checked'.
	 */
	public static function render_findings( array $rows, string $status ): string {
		$tz = wp_timezone();
		return self::capture( __DIR__ . '/views/findings.php', array( 'rows' => $rows, 'status' => $status, 'tz' => $tz ) );
	}

	public static function render_settings(): string {
		return self::capture(
			__DIR__ . '/views/settings.php',
			array(
				'settings' => Sussie_Settings::get(),
				'locked'   => Sussie_Settings::is_locked(),
				'shown_to' => Sussie_Settings::recipients(),
			)
		);
	}

	/**
	 * Include a view with the given variables and return what it printed.
	 *
	 * @param string $file Absolute view path.
	 * @param array  $vars Variables for the view.
	 */
	private static function capture( string $file, array $vars ): string {
		ob_start();
		( static function ( string $__file, array $__vars ) {
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Own views, own variables.
			extract( $__vars, EXTR_SKIP );
			include $__file;
		} )( $file, $vars );
		return (string) ob_get_clean();
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'findings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin page routing.
		$tab = 'settings' === $tab ? 'settings' : 'findings';

		echo '<div class="wrap sussie-wrap"><h1>Sussie</h1>';
		echo '<nav class="nav-tab-wrapper">';
		echo '<a class="nav-tab' . ( 'findings' === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::screen_url() ) . '">Findings</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Hardcoded class string.
		echo '<a class="nav-tab' . ( 'settings' === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::screen_url( array( 'tab' => 'settings' ) ) ) . '">Settings</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Hardcoded class string.
		echo '</nav>';

		if ( isset( $_GET['sussie_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin page routing.
			echo '<div class="notice notice-success is-dismissible"><p>Saved.</p></div>';
		}

		if ( 'settings' === $tab ) {
			// The panel's icon is an inline data: image, so that one protocol is allowed here too.
			echo wp_kses( self::render_settings(), self::allowed_html(), array_merge( wp_allowed_protocols(), array( 'data' ) ) );
		} else {
			$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'new'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin page routing.
			$status = 'checked' === $status ? 'checked' : 'new';
			$rows   = (array) Sussie_Guard::run( array( 'Sussie_Store', 'rows' ), $status );
			echo wp_kses( self::render_findings( $rows, $status ), self::allowed_html() );
		}
		echo '</div>';
	}

	/**
	 * Tags the views use, for the final wp_kses() pass at the echo point.
	 */
	public static function allowed_html(): array {
		$common = array( 'class' => true, 'id' => true );
		return array(
			'div'      => $common,
			'p'        => $common,
			'h2'       => $common,
			'h3'       => $common,
			'span'     => array( 'class' => true, 'id' => true, 'aria-hidden' => true ),
			'strong'   => $common,
			'code'     => $common,
			'em'       => $common,
			'table'    => array( 'class' => true, 'role' => true ),
			'tr'       => array( 'class' => true ),
			'th'       => array( 'class' => true, 'scope' => true ),
			'td'       => array( 'class' => true, 'colspan' => true ),
			'ul'       => $common,
			'li'       => $common,
			'details'  => $common,
			'summary'  => $common,
			'pre'      => $common,
			'a'        => array( 'class' => true, 'href' => true ),
			'label'    => array( 'class' => true, 'for' => true ),
			'form'     => array( 'class' => true, 'method' => true, 'action' => true ),
			'select'   => array( 'class' => true, 'name' => true, 'id' => true ),
			'option'   => array( 'value' => true, 'selected' => true ),
			'input'    => array(
				'class'    => true,
				'type'     => true,
				'name'     => true,
				'id'       => true,
				'value'    => true,
				'checked'  => true,
				'readonly' => true,
				'min'      => true,
				'max'      => true,
				'size'     => true,
				'role'     => true,
				'aria-describedby' => true,
				'data-sussie-key'    => true,
				'data-sussie-parent' => true,
			),
			'img'      => array( 'class' => true, 'src' => true, 'alt' => true, 'width' => true, 'height' => true ),
			'textarea' => array( 'class' => true, 'name' => true, 'id' => true, 'rows' => true, 'cols' => true, 'readonly' => true ),
			'button'   => array( 'class' => true, 'type' => true ),
		);
	}

	const AI_QUESTION = 'I look after a WordPress site. A security plugin called Sussie flagged this as possibly suspicious. Does it look suspicious to you? What would you check first, and what would a harmless explanation look like?';

	/**
	 * Plain text for "Copy for an AI assistant": the question, then the finding. The text goes to
	 * whichever AI service it is pasted into, so email addresses keep their domain but lose the
	 * name part unless the person asks for them whole.
	 *
	 * @param array        $row         Row from Sussie_Store::rows().
	 * @param DateTimeZone $tz          Site timezone.
	 * @param bool         $full_emails Keep email addresses whole.
	 */
	public static function ai_text( array $row, DateTimeZone $tz, bool $full_emails = false ): string {
		$actor   = isset( $row['actor'] ) && is_array( $row['actor'] ) ? (string) ( $row['actor']['label'] ?? '' ) : '';
		$seen    = (int) ( $row['first_seen_ts'] ?? 0 );
		$times   = (int) ( $row['occurrences'] ?? 1 );
		$details = isset( $row['details'] ) && is_array( $row['details'] ) && $row['details']
			? (string) json_encode( $row['details'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR ) // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Plain text, escaped at output.
			: '';

		$lines = array(
			'What it saw'                   => (string) ( $row['headline'] ?? '' ),
			'When'                          => $seen > 0 ? Sussie_Email_Copy::when( $seen, $tz ) : '',
			'Seen'                          => $times > 1 ? $times . ' times' : '',
			'About'                         => (string) ( $row['subject'] ?? '' ),
			'Account'                       => $actor,
			'IP address'                    => (string) ( $row['ip'] ?? '' ),
			'Why it flagged it'             => (string) ( $row['why'] ?? '' ),
			'Details'                       => (string) ( $row['what'] ?? '' ),
			'What Sussie suggests checking' => (string) ( $row['what_to_check'] ?? '' ),
			'More detail'                   => $details,
		);
		$out = array();
		foreach ( $lines as $label => $value ) {
			$value = trim( $value );
			if ( '' !== $value ) {
				$out[] = $label . ': ' . $value;
			}
		}
		$text = self::AI_QUESTION . "\n\n" . implode( "\n", $out );
		return $full_emails ? $text : self::hide_email_names( $text );
	}

	/**
	 * Hide the name part of anything shaped like an email address; keep the domain.
	 *
	 * @param string $text Text to clean.
	 */
	private static function hide_email_names( string $text ): string {
		return (string) preg_replace( '/[A-Z0-9._%+\-]+@([A-Z0-9.\-]+\.[A-Z]{2,})/i', '[name hidden]@$1', $text );
	}

	/**
	 * The confirm question and its button, shared by the notice and the dashboard panel.
	 *
	 * @param string[] $recipients   Where alerts would go.
	 * @param string   $settings_url The Settings tab.
	 */
	public static function confirm_form( array $recipients, string $settings_url ): string {
		$addresses = implode( ', ', $recipients );
		$html      = '<p>' . esc_html( "Send Sussie's alerts to {$addresses}?" ) . '</p>';
		$html     .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$html     .= '<input type="hidden" name="action" value="sussie_confirm" />';
		$html     .= (string) wp_nonce_field( 'sussie_confirm', 'sussie_nonce', true, false );
		$html     .= '<p><button type="submit" class="button button-primary">Yes, send them there</button> ';
		$html     .= '<a href="' . esc_url( $settings_url ) . '">Change</a></p></form>';
		return $html;
	}

	/**
	 * The "Send alerts there?" prompt, on the Plugins screen and Sussie's own screen until confirmed.
	 */
	public static function confirm_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( Sussie_Guard::run( array( 'Sussie_Settings', 'is_confirmed' ) ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! self::notice_wanted( $screen ? (string) $screen->id : '', self::$hook ) ) {
			return;
		}
		$form = self::confirm_form( (array) Sussie_Guard::run( array( 'Sussie_Settings', 'recipients' ) ), self::screen_url( array( 'tab' => 'settings' ) ) );
		echo '<div class="notice notice-warning sussie-confirm">' . wp_kses( $form, self::allowed_html() ) . '</div>';
	}

	/**
	 * Only where someone just activated Sussie, or is on its own screen (wordpress.org Guideline 11:
	 * notices stay limited in scope). On the dashboard the panel asks the same question.
	 *
	 * @param string $screen_id        Current admin screen.
	 * @param string $sussie_screen_id Sussie's own screen ('' before the menu is registered).
	 */
	public static function notice_wanted( string $screen_id, string $sussie_screen_id ): bool {
		if ( '' === $screen_id ) {
			return false;
		}
		return 'plugins' === $screen_id || $sussie_screen_id === $screen_id;
	}

	public static function add_dashboard_panel(): void {
		if ( ! current_user_can( 'manage_options' ) || ! self::panel_on() ) {
			return;
		}
		// WordPress's normal place for a new panel (Guideline 11: don't take over the dashboard); people can drag it up.
		wp_add_dashboard_widget( 'sussie_panel', 'Sussie', array( __CLASS__, 'show_dashboard_panel' ) );
	}

	public static function show_dashboard_panel(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$html = self::render_panel(
			(bool) Sussie_Guard::run( array( 'Sussie_Settings', 'is_confirmed' ) ),
			(array) Sussie_Guard::run( array( 'Sussie_Settings', 'recipients' ) ),
			(array) Sussie_Guard::run( array( 'Sussie_Store', 'latest_new' ), Sussie_Finding::LOOK_NOW, 3 ),
			(int) Sussie_Guard::run( array( 'Sussie_Store', 'count_new' ), Sussie_Finding::LOOK_NOW ),
			(int) Sussie_Guard::run( array( 'Sussie_Store', 'count_new' ), Sussie_Finding::WORTH_A_LOOK ),
			self::screen_url()
		);
		echo wp_kses( $html, self::allowed_html() );
	}

	/**
	 * The dashboard panel as HTML.
	 *
	 * @param bool     $confirmed      Has the alert address been confirmed.
	 * @param string[] $recipients     Where alerts would go.
	 * @param array    $look_now       Newest unchecked look-now rows (at most 3 are shown).
	 * @param int      $look_now_count All unchecked look-now findings.
	 * @param int      $worth_count    All unchecked worth-a-look findings.
	 * @param string   $screen_url     The Sussie screen.
	 */
	public static function render_panel( bool $confirmed, array $recipients, array $look_now, int $look_now_count, int $worth_count, string $screen_url ): string {
		$html = '<div class="sussie-panel">';
		if ( ! $confirmed ) {
			$sep  = false === strpos( $screen_url, '?' ) ? '?' : '&';
			$html .= self::confirm_form( $recipients, $screen_url . $sep . 'tab=settings' ) . '</div>';
			return $html;
		}
		if ( $look_now_count < 1 && $worth_count < 1 ) {
			$html .= '<p>Nothing to look at right now.</p>';
		}
		if ( $look_now_count > 0 ) {
			$html .= '<h3>' . esc_html( "Look now ({$look_now_count})" ) . '</h3><ul>';
			foreach ( array_slice( $look_now, 0, 3 ) as $row ) {
				$when  = (int) ( $row['last_seen_ts'] ?? $row['first_seen_ts'] ?? 0 );
				$html .= '<li><span class="sussie-headline">' . esc_html( (string) ( $row['headline'] ?? '' ) ) . '</span>';
				if ( $when > 0 ) {
					$html .= ' <span class="sussie-when">' . esc_html( (string) wp_date( 'j M g:i a', $when ) ) . '</span>';
				}
				$html .= '</li>';
			}
			$html .= '</ul>';
		}
		if ( $worth_count > 0 ) {
			$html .= '<h3>' . esc_html( "Worth a look ({$worth_count})" ) . '</h3>';
		}
		$html .= '<p class="sussie-open"><a href="' . esc_url( $screen_url ) . '">Open Sussie &rarr;</a></p></div>';
		return $html;
	}

	/**
	 * Capability gate for every admin-post handler. Each handler checks its own nonce first,
	 * with check_admin_referer(), so the check sits next to the form data it protects.
	 */
	private static function require_admin(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( "Sorry, you can't do that." ), '', array( 'response' => 403 ) );
		}
	}

	private static function back( array $args = array() ): void {
		wp_safe_redirect( self::screen_url( $args ) );
		exit;
	}

	public static function handle_mark_checked(): void {
		$id = isset( $_POST['finding_id'] ) ? absint( wp_unslash( $_POST['finding_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Each finding has its own nonce, so the id is read first; check_admin_referer() runs on the next line.
		check_admin_referer( 'sussie_mark_checked_' . $id, 'sussie_nonce' );
		self::require_admin();
		if ( $id > 0 ) {
			Sussie_Store::mark_checked( $id );
		}
		self::back();
	}

	public static function handle_confirm(): void {
		check_admin_referer( 'sussie_confirm', 'sussie_nonce' );
		self::require_admin();
		Sussie_Settings::confirm();
		self::back();
	}

	public static function handle_save_settings(): void {
		check_admin_referer( 'sussie_save_settings', 'sussie_nonce' );
		self::require_admin();

		$before = Sussie_Settings::get();
		$input  = array(
			'summary_time'    => isset( $_POST['summary_time'] ) ? sanitize_text_field( wp_unslash( $_POST['summary_time'] ) ) : '',
			'ip_source'       => isset( $_POST['ip_source'] ) ? sanitize_key( wp_unslash( $_POST['ip_source'] ) ) : '',
			'ip_header'       => isset( $_POST['ip_header'] ) ? sanitize_text_field( wp_unslash( $_POST['ip_header'] ) ) : '',
			'retention_days'  => isset( $_POST['retention_days'] ) ? absint( $_POST['retention_days'] ) : 90,
			'menu_place'      => isset( $_POST['menu_place'] ) ? sanitize_key( wp_unslash( $_POST['menu_place'] ) ) : 'tools',
			'recipients'      => (array) $before['recipients'],
		);
		// The switch panel says it was on the form with switches_shown. Without it save() keeps the switches.
		if ( isset( $_POST['switches_shown'] ) ) {
			$input['switches_shown'] = '1';
			$input['switches']       = array();
			if ( isset( $_POST['switches'] ) && is_array( $_POST['switches'] ) ) {
				foreach ( wp_unslash( $_POST['switches'] ) as $switch_key => $switch_value ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is sanitized on the next line; save() drops unknown keys.
					$switch_key                      = sanitize_text_field( (string) $switch_key );
					$input['switches'][ $switch_key ] = '' !== sanitize_text_field( is_scalar( $switch_value ) ? (string) $switch_value : '' );
				}
			}
		}
		if ( ! Sussie_Settings::is_locked() && isset( $_POST['recipients'] ) ) {
			$raw                 = sanitize_textarea_field( wp_unslash( $_POST['recipients'] ) );
			$input['recipients'] = preg_split( '/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
		}
		Sussie_Settings::save( $input );
		if ( ! Sussie_Settings::is_locked() && isset( $_POST['recipients'] ) && ! empty( Sussie_Settings::get()['recipients'] ) && ! Sussie_Settings::is_confirmed() ) {
			// Someone who saved an address here has said where alerts go. A blank or unusable one hasn't.
			Sussie_Settings::confirm();
		}

		if ( Sussie_Settings::get()['summary_time'] !== $before['summary_time'] ) {
			wp_clear_scheduled_hook( 'sussie_daily_summary' );
			Sussie_Alerts::schedule();
		}
		self::back( array( 'tab' => 'settings', 'sussie_saved' => '1' ) );
	}
}
