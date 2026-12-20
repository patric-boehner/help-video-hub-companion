<?php
/**
 * Uninstall cleanup for Help Videos (companion).
 *
 * Removes every option, transient, per-user meta, and scheduled event the plugin
 * creates. Runs only when WordPress deletes the plugin.
 *
 * @package HelpVideoHubCompanion
 */

// Exit if not called by WordPress during an uninstall.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Options the plugin creates.
delete_option( 'hvh_companion_api_key' );
delete_option( 'hvh_companion_videos_backup' );
delete_option( 'hvh_companion_key_invalid' );
delete_option( 'hvh_companion_last_check' );
delete_option( 'hvh_companion_autoload_migrated' );
delete_option( 'hvh_companion_basic_auth_user' );
delete_option( 'hvh_companion_basic_auth_pass' );
delete_option( 'hvh_companion_hub_needs_basic_auth' );
delete_option( 'hvh_companion_password_encrypted' );

// Transients the plugin sets.
delete_transient( 'hvh_companion_videos' );
delete_transient( 'hvh_companion_videos_fail' );
delete_transient( 'hvh_companion_auth_probed' );

// Scheduled background probe.
wp_clear_scheduled_hook( 'hvh_companion_refresh_key_status' );

// Per-user "intro dismissed" flag, for every user (delete_all = true).
delete_metadata( 'user', 0, 'hvh_companion_intro_dismissed', '', true );
