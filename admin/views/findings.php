<?php
/**
 * Findings tab. Variables: $rows, $status, $tz.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sussie_groups = array(
	'look_now'     => array( 'title' => 'Look now', 'items' => array() ),
	'worth_a_look' => array( 'title' => 'Worth a look', 'items' => array() ),
);
foreach ( $rows as $sussie_row ) {
	$sussie_level = 'look_now' === ( $sussie_row['level'] ?? '' ) ? 'look_now' : 'worth_a_look';
	$sussie_groups[ $sussie_level ]['items'][] = $sussie_row;
}
$sussie_new_url     = Sussie_Admin::screen_url();
$sussie_checked_url = Sussie_Admin::screen_url( array( 'status' => 'checked' ) );
?>
<p class="sussie-line">Sussie notices and tells you. It doesn't block or fix anything.</p>
<?php if ( $rows ) : ?>
	<p class="sussie-ai-note"><?php echo esc_html( "\u{201C}Copy for an AI assistant\u{201D} copies a finding's details. They go to whichever AI you paste them into." ); ?></p>
<?php endif; ?>

<p class="sussie-filter">
	<a href="<?php echo esc_url( $sussie_new_url ); ?>"<?php echo 'new' === $status ? ' class="current"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Hardcoded class string. ?>>New</a> |
	<a href="<?php echo esc_url( $sussie_checked_url ); ?>"<?php echo 'checked' === $status ? ' class="current"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Hardcoded class string. ?>>Checked</a>
</p>

<?php if ( ! $rows ) : ?>
	<p><?php echo esc_html( 'checked' === $status ? 'Nothing has been marked as checked yet.' : 'Nothing to look at right now.' ); ?></p>
<?php endif; ?>

<?php foreach ( $sussie_groups as $sussie_group ) : ?>
	<?php if ( ! $sussie_group['items'] ) { continue; } ?>
	<h2><?php echo esc_html( $sussie_group['title'] . ' (' . count( $sussie_group['items'] ) . ')' ); ?></h2>
	<?php foreach ( $sussie_group['items'] as $sussie_row ) : ?>
		<?php
		$sussie_id      = (int) ( $sussie_row['id'] ?? 0 );
		$sussie_subject = trim( (string) ( $sussie_row['subject'] ?? '' ) );
		$sussie_ip      = trim( (string) ( $sussie_row['ip'] ?? '' ) );
		$sussie_who     = implode( ' · ', array_unique( array_filter( array( $sussie_subject, $sussie_ip ), 'strlen' ) ) );
		$sussie_level   = 'look_now' === ( $sussie_row['level'] ?? '' ) ? 'sussie-look-now' : 'sussie-worth-a-look';
		$sussie_fw      = Sussie_Email_Copy::firewall_line( $sussie_row );
		$sussie_what    = trim( (string) ( $sussie_row['what'] ?? '' ) );
		$sussie_details = (string) json_encode( $sussie_row['details'] ?? array(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Output is escaped at the echo.;
		$sussie_seen    = (int) ( $sussie_row['first_seen_ts'] ?? 0 );
		$sussie_times   = (int) ( $sussie_row['occurrences'] ?? 1 );
		?>
		<div class="sussie-card <?php echo esc_attr( $sussie_level ); ?>">
			<h3><?php echo esc_html( (string) ( $sussie_row['headline'] ?? '' ) ); ?></h3>
			<p class="sussie-meta">
				<?php echo esc_html( Sussie_Email_Copy::when( $sussie_seen, $tz ) ); ?>
				<?php if ( '' !== $sussie_who ) : ?> &middot; <?php echo esc_html( $sussie_who ); ?><?php endif; ?>
				<?php if ( $sussie_times > 1 ) : ?> &middot; <?php echo esc_html( 'seen ' . $sussie_times . ' times' ); ?><?php endif; ?>
			</p>
			<p><strong>Why:</strong> <?php echo esc_html( (string) ( $sussie_row['why'] ?? '' ) ); ?></p>
			<?php if ( '' !== $sussie_what ) : ?>
				<p><strong>What:</strong> <?php echo esc_html( $sussie_what ); ?></p>
			<?php endif; ?>
			<p><strong>Check:</strong> <?php echo esc_html( (string) ( $sussie_row['what_to_check'] ?? '' ) ); ?></p>
			<?php if ( '' !== $sussie_fw ) : ?>
				<p class="sussie-firewall"><?php echo esc_html( $sussie_fw ); ?></p>
			<?php endif; ?>
			<details>
				<summary>Show details</summary>
				<pre><?php echo esc_html( $sussie_details ); ?></pre>
			</details>
			<div class="sussie-ai">
				<div class="sussie-actions">
					<button type="button" class="button button-primary sussie-ai-copy">Copy for an AI assistant</button>
					<label class="sussie-ai-full-label"><input type="checkbox" class="sussie-ai-full-toggle" /> Include full email addresses</label>
					<?php if ( 'new' === ( $sussie_row['status'] ?? 'new' ) ) : ?>
						<form class="sussie-check-off" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="sussie_mark_checked" />
							<input type="hidden" name="finding_id" value="<?php echo (int) $sussie_id; ?>" />
							<?php wp_nonce_field( 'sussie_mark_checked_' . $sussie_id, 'sussie_nonce' ); ?>
							<button type="submit" class="button-link">Mark as checked</button>
						</form>
					<?php endif; ?>
				</div>
				<label class="sussie-ai-label" for="sussie-ai-<?php echo (int) $sussie_id; ?>">Copy this into an AI assistant:</label>
				<textarea id="sussie-ai-<?php echo (int) $sussie_id; ?>" class="sussie-ai-text" rows="8" readonly="readonly"><?php echo esc_textarea( Sussie_Admin::ai_text( $sussie_row, $tz ) ); ?></textarea>
				<textarea class="sussie-ai-full" readonly="readonly"><?php echo esc_textarea( Sussie_Admin::ai_text( $sussie_row, $tz, true ) ); ?></textarea>
			</div>
		</div>
	<?php endforeach; ?>
<?php endforeach; ?>
