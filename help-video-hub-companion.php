<?php
/**
 * Plugin Name:       Help Videos
 * Description:       Shows your training videos right inside your WordPress dashboard and keeps them up to date automatically.
 * Version:           0.6.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Patrick Boehner
 * License:           GPL-2.0-or-later
 * Text Domain:       help-video-hub-companion
 * Update URI:        https://github.com/patric-boehner/help-video-hub-companion
 *
 * @package HelpVideoHubCompanion
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HVH_COMPANION_VERSION', '0.6.0' );
define( 'HVH_COMPANION_PATH', plugin_dir_path( __FILE__ ) );
define( 'HVH_COMPANION_URL', plugin_dir_url( __FILE__ ) );

// The hub every install pulls from, so a site only needs its key. Set this to
// the production hub (https://…) before release. A site can point elsewhere —
// a local or staging hub — with define( 'HVH_COMPANION_HUB_URL', '…' ) in
// wp-config.php, which takes precedence.
define( 'HVH_COMPANION_DEFAULT_HUB_URL', '' );

require_once HVH_COMPANION_PATH . 'includes/connection.php';
require_once HVH_COMPANION_PATH . 'includes/settings.php';
require_once HVH_COMPANION_PATH . 'includes/videos-page.php';
require_once HVH_COMPANION_PATH . 'includes/updater.php';

/**
 * Load the plugin's text domain for private (non-wordpress.org) translations.
 *
 * Harmless when no /languages directory exists yet.
 */
add_action(
	'init',
	function () {
		load_plugin_textdomain( 'help-video-hub-companion', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
);

/**
 * Schedule the hourly background key-status probe.
 *
 * Runs on activation, and self-heals on init for installs that were active
 * before this event existed (so activation never re-ran the new code).
 */
function hvh_companion_schedule_key_status() {
	if ( ! wp_next_scheduled( 'hvh_companion_refresh_key_status' ) ) {
		wp_schedule_event( time(), 'hourly', 'hvh_companion_refresh_key_status' );
	}
}
register_activation_hook( __FILE__, 'hvh_companion_schedule_key_status' );
add_action( 'init', 'hvh_companion_schedule_key_status' );

/**
 * Clear the scheduled probe on deactivation.
 */
function hvh_companion_unschedule_key_status() {
	wp_clear_scheduled_hook( 'hvh_companion_refresh_key_status' );
}
register_deactivation_hook( __FILE__, 'hvh_companion_unschedule_key_status' );
