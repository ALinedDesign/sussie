<?php
/**
 * Plugin Name: Sussie
 * Plugin URI:  https://tracksies.com/
 * Description: Tells you when something on your site looks suss. It only notices and tells you. It doesn't block or fix anything.
 * Version:     1.0.1
 * Author:      Tracksies
 * Author URI:  https://tracksies.com
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: sussie
 * Requires at least: 6.0
 * Requires PHP: 7.4
 *
 * Tracksies is a family of WordPress plugins built by A Lined Design, a
 * studio in Hobart, Tasmania. Each one started as something a client site
 * needed, and they all still run on the sites we build.
 *
 * The code is GPL v2 or later, so you are free to use it, change it and
 * share it. The Tracksies name, the characters and the artwork are not
 * covered by that licence.
 *
 * Docs: https://docs.tracksies.com/docs/sussie/
 * Missing something you need? Email hello@tracksies.com. A person reads every one.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SUSSIE_VERSION', '1.0.1' );
define( 'SUSSIE_FILE', __FILE__ );
define( 'SUSSIE_DIR', plugin_dir_path( __FILE__ ) );
define( 'SUSSIE_URL', plugin_dir_url( __FILE__ ) );

require_once SUSSIE_DIR . 'includes/class-sussie-guard.php';
require_once SUSSIE_DIR . 'includes/class-sussie-finding.php';
require_once SUSSIE_DIR . 'includes/class-sussie-schema.php';
require_once SUSSIE_DIR . 'includes/class-sussie-request.php';
require_once SUSSIE_DIR . 'includes/class-sussie-actor.php';
require_once SUSSIE_DIR . 'includes/class-sussie-settings.php';
require_once SUSSIE_DIR . 'includes/class-sussie-store.php';
require_once SUSSIE_DIR . 'includes/class-sussie-events.php';
require_once SUSSIE_DIR . 'includes/class-sussie-email-copy.php';
require_once SUSSIE_DIR . 'includes/class-sussie-rate-limit.php';
require_once SUSSIE_DIR . 'includes/class-sussie-schedule.php';
require_once SUSSIE_DIR . 'includes/class-sussie-alerts.php';
require_once SUSSIE_DIR . 'includes/class-sussie-self-watch.php';
require_once SUSSIE_DIR . 'includes/class-sussie-privacy.php';
require_once SUSSIE_DIR . 'includes/checks/interface-sussie-check.php';
require_once SUSSIE_DIR . 'includes/class-sussie-signup-log.php';
require_once SUSSIE_DIR . 'includes/checks/class-sussie-check-signup-burst.php';
require_once SUSSIE_DIR . 'includes/checks/class-sussie-username-score.php';
require_once SUSSIE_DIR . 'includes/checks/class-sussie-check-odd-username.php';
require_once SUSSIE_DIR . 'includes/checks/class-sussie-check-roles.php';
require_once SUSSIE_DIR . 'includes/checks/class-sussie-check-settings.php';
require_once SUSSIE_DIR . 'includes/checks/class-sussie-check-low-level.php';
require_once SUSSIE_DIR . 'includes/class-sussie-packed-detector.php';
require_once SUSSIE_DIR . 'includes/checks/class-sussie-check-packed-code.php';
require_once SUSSIE_DIR . 'includes/class-sussie-sweep.php';
require_once SUSSIE_DIR . 'includes/class-sussie-switches.php';
require_once SUSSIE_DIR . 'includes/class-sussie-plugin.php';
require_once SUSSIE_DIR . 'admin/class-sussie-admin.php';

add_action( 'plugins_loaded', array( 'Sussie_Plugin', 'boot' ) );
register_activation_hook( __FILE__, array( 'Sussie_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Sussie_Plugin', 'deactivate' ) );
