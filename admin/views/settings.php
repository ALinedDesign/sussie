<?php
/**
 * Settings tab. Variables: $settings, $locked, $shown_to.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sussie_ip_source = (string) $settings['ip_source'];
$sussie_sources   = array(
	'remote_addr' => 'Remote address',
	'cloudflare'  => 'Behind Cloudflare',
	'header'      => 'A header I name',
);

// The switch panel. Everything a switch needs to draw comes from Sussie_Switches.
$sussie_defs  = Sussie_Switches::definitions( true );
$sussie_sub   = array( 'packed_code.sweep', 'daily_accounts' );
$sussie_off_by = static function ( string $key ) use ( $sussie_defs ): string {
	// The highest ancestor that is switched off by its own value, so the note names the real cause.
	$cause  = '';
	$parent = $sussie_defs[ $key ]['parent'];
	while ( null !== $parent ) {
		if ( ! Sussie_Switches::stored( $parent ) ) {
			$cause = $parent;
		}
		$parent = $sussie_defs[ $parent ]['parent'];
	}
	return $cause;
};

/**
 * Print one switch row (the parent's header row, or a child's row).
 */
$sussie_switch_row = static function ( string $key, bool $header ) use ( $sussie_defs, $sussie_sub, $sussie_off_by ): void {
	$def     = $sussie_defs[ $key ];
	$id      = 'sussie-switch-' . str_replace( '.', '-', $key );
	$cause   = $header ? '' : $sussie_off_by( $key );
	$dimmed  = '' !== $cause;
	$classes = 'sussie-switch-row' . ( $header ? ' sussie-switch-head' : '' ) . ( in_array( $key, $sussie_sub, true ) ? ' sussie-switch-sub' : '' ) . ( $dimmed ? ' sussie-switch-dim' : '' );
	$describe = $id . '-desc' . ( $dimmed ? ' ' . $id . '-note' : '' );
	?>
	<div class="<?php echo esc_attr( $classes ); ?>">
		<?php if ( $header ) : ?>
			<span class="sussie-switch-icon"><img src="<?php echo esc_attr( Sussie_Admin::MENU_ICON ); ?>" alt="" width="20" height="20" /></span>
		<?php endif; ?>
		<div class="sussie-switch-text">
			<label class="sussie-switch-name" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $def['label'] ); ?></label>
			<span class="sussie-switch-desc" id="<?php echo esc_attr( $id . '-desc' ); ?>"><?php echo esc_html( $def['description'] ); ?></span>
			<?php if ( $dimmed ) : ?>
				<span class="sussie-switch-note" id="<?php echo esc_attr( $id . '-note' ); ?>"><?php echo esc_html( Sussie_Switches::PARENT === $cause ? 'Off while ' . $sussie_defs[ $cause ]['label'] . ' is off.' : 'Off while “' . $sussie_defs[ $cause ]['label'] . '” is off.' ); ?></span>
			<?php endif; ?>
		</div>
		<label class="sussie-switch" for="<?php echo esc_attr( $id ); ?>">
			<input type="checkbox" role="switch" class="sussie-switch-input" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( 'switches[' . $key . ']' ); ?>" value="1" aria-describedby="<?php echo esc_attr( $describe ); ?>"<?php echo Sussie_Switches::stored( $key ) ? ' checked="checked"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Hardcoded attribute string. ?> data-sussie-key="<?php echo esc_attr( $key ); ?>" data-sussie-parent="<?php echo esc_attr( (string) $def['parent'] ); ?>" />
			<span class="sussie-switch-track" aria-hidden="true"></span>
		</label>
	</div>
	<?php
};
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sussie-settings">
	<input type="hidden" name="action" value="sussie_save_settings" />
	<?php wp_nonce_field( 'sussie_save_settings', 'sussie_nonce' ); ?>
	<input type="hidden" name="switches_shown" value="1" />

	<div class="sussie-switch-panel">
		<?php
		foreach ( array_keys( $sussie_defs ) as $sussie_key ) {
			$sussie_switch_row( $sussie_key, Sussie_Switches::PARENT === $sussie_key );
		}
		?>
	</div>
	<p class="sussie-switch-footnote"><?php echo esc_html( "Switching anything off here emails your alert addresses, in case it wasn't you." ); ?></p>

	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><label for="sussie-recipients">Alert addresses</label></th>
			<td>
				<?php if ( $locked ) : ?>
					<input type="text" id="sussie-recipients" class="regular-text" value="<?php echo esc_attr( implode( ', ', $shown_to ) ); ?>" readonly="readonly" />
					<p class="description">Set in wp-config.php</p>
				<?php else : ?>
					<input type="text" id="sussie-recipients" name="recipients" class="regular-text" value="<?php echo esc_attr( implode( ', ', (array) $settings['recipients'] ) ); ?>" />
					<p class="description"><?php echo esc_html( 'Separate addresses with commas. Left empty, alerts go to ' . implode( ', ', $shown_to ) . '.' ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="sussie-summary-time">Daily summary time</label></th>
			<td>
				<input type="time" id="sussie-summary-time" name="summary_time" value="<?php echo esc_attr( (string) $settings['summary_time'] ); ?>" />
				<p class="description">In your site's timezone.</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="sussie-menu-place">Where Sussie sits in the menu</label></th>
			<td>
				<select id="sussie-menu-place" name="menu_place">
					<?php foreach ( array( 'tools' => 'Under Tools', 'main' => 'In the main menu' ) as $sussie_value => $sussie_label ) : ?>
						<option value="<?php echo esc_attr( $sussie_value ); ?>"<?php echo (string) $settings['menu_place'] === $sussie_value ? ' selected="selected"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Hardcoded attribute string. ?>><?php echo esc_html( $sussie_label ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="sussie-ip-source">Where visitors' IP addresses come from</label></th>
			<td>
				<select id="sussie-ip-source" name="ip_source">
					<?php foreach ( $sussie_sources as $sussie_value => $sussie_label ) : ?>
						<option value="<?php echo esc_attr( $sussie_value ); ?>"<?php echo $sussie_ip_source === $sussie_value ? ' selected="selected"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Hardcoded attribute string. ?>><?php echo esc_html( $sussie_label ); ?></option>
					<?php endforeach; ?>
				</select>
				<p><label for="sussie-ip-header">Header name</label>
					<input type="text" id="sussie-ip-header" name="ip_header" value="<?php echo esc_attr( (string) $settings['ip_header'] ); ?>" /></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="sussie-retention">Keep findings for</label></th>
			<td>
				<input type="number" id="sussie-retention" name="retention_days" min="7" max="3650" value="<?php echo (int) $settings['retention_days']; ?>" /> days
				<p class="description"><?php echo esc_html( "We don't know what your local laws and regulations require, but we hope to give you the tools to make it easier." ); ?></p>
			</td>
		</tr>
	</table>

	<p><button type="submit" class="button button-primary">Save settings</button></p>
</form>
