<?php
/**
 * Plugin updates from GitHub releases, through WordPress's own update screen.
 *
 * WordPress asks each plugin with an `Update URI` header for its latest version
 * via the `update_plugins_{hostname}` filter. We answer from the newest release
 * of the GitHub repository named in that header, so updates show up on the normal
 * Updates screen (and in tools like WP Umbrella) like any other plugin.
 *
 * The repository is the one named in the `Update URI` header of
 * help-video-hub-companion.php. Set that header to `false` and nothing is
 * checked anywhere.
 *
 * To publish an update: bump the version in help-video-hub-companion.php (the
 * header and HVH_COMPANION_VERSION), commit, then tag that commit to match
 * (v1.2.3) and push the tag. The Release workflow in .github/workflows builds
 * the zip and attaches it to a GitHub release, which is what sites pick up.
 *
 * @package HelpVideoHubCompanion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The release asset WordPress installs. Its name is fixed so a release with
 * other attachments can't be mistaken for the plugin.
 */
const HVH_COMPANION_RELEASE_ASSET = 'help-video-hub-companion.zip';

/**
 * Pull "owner/repo" out of a GitHub repository URL.
 *
 * @param string $update_uri The plugin's Update URI header.
 * @return string "owner/repo", or '' when the header isn't a GitHub repository.
 */
function hvh_companion_update_repo( $update_uri ) {
	if ( ! preg_match( '#^https://github\.com/([\w.-]+/[\w.-]+?)/?$#', (string) $update_uri, $matches ) ) {
		return '';
	}

	return $matches[1];
}

/**
 * Ask GitHub for the newest release of a repository.
 *
 * why: a fixed user-agent replaces WordPress's default, which would otherwise
 * send this site's address to GitHub on every check.
 *
 * @param string $repo "owner/repo".
 * @return array|null Decoded release, or null when it can't be fetched.
 */
function hvh_companion_fetch_latest_release( $repo ) {
	$response = wp_safe_remote_get(
		'https://api.github.com/repos/' . $repo . '/releases/latest',
		array(
			'timeout'    => 10,
			'user-agent' => 'help-videos-updater',
			'headers'    => array( 'Accept' => 'application/vnd.github+json' ),
		)
	);

	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		return null;
	}

	$release = json_decode( wp_remote_retrieve_body( $response ), true );

	return is_array( $release ) ? $release : null;
}

/**
 * Find the plugin zip attached to a release.
 *
 * Only a download from the same repository's releases is accepted, so a
 * tampered API answer can't point WordPress at a zip hosted somewhere else.
 *
 * @param array  $release Decoded release.
 * @param string $repo    "owner/repo".
 * @return string Download URL, or '' when the release has no plugin zip.
 */
function hvh_companion_release_package( $release, $repo ) {
	$assets = isset( $release['assets'] ) && is_array( $release['assets'] ) ? $release['assets'] : array();
	$prefix = 'https://github.com/' . $repo . '/releases/download/';

	foreach ( $assets as $asset ) {
		$name = isset( $asset['name'] ) ? (string) $asset['name'] : '';
		$url  = isset( $asset['browser_download_url'] ) ? (string) $asset['browser_download_url'] : '';

		if ( HVH_COMPANION_RELEASE_ASSET === $name && 0 === strpos( $url, $prefix ) ) {
			return $url;
		}
	}

	return '';
}

/**
 * Tell WordPress about the latest release of this plugin.
 *
 * Returns the incoming value untouched whenever there's nothing certain to say
 * (another plugin, no repository set, GitHub unreachable, a release without the
 * zip), so a failed check never offers a broken update. WordPress compares the
 * version itself and only offers the update when it is newer.
 *
 * @param array|false $update      Update data so far.
 * @param array       $plugin_data Plugin headers.
 * @param string      $plugin_file Plugin file, relative to the plugins directory.
 * @return array|false
 */
function hvh_companion_check_for_update( $update, $plugin_data, $plugin_file ) {
	if ( plugin_basename( HVH_COMPANION_PATH . 'help-video-hub-companion.php' ) !== $plugin_file ) {
		return $update;
	}

	$repo = hvh_companion_update_repo( isset( $plugin_data['UpdateURI'] ) ? $plugin_data['UpdateURI'] : '' );
	if ( '' === $repo ) {
		return $update;
	}

	$release = hvh_companion_fetch_latest_release( $repo );
	if ( null === $release || ! isset( $release['tag_name'] ) ) {
		return $update;
	}

	$version = ltrim( (string) $release['tag_name'], 'vV' );
	$package = hvh_companion_release_package( $release, $repo );
	if ( ! preg_match( '/^\d+(\.\d+)*$/', $version ) || '' === $package ) {
		return $update;
	}

	return array(
		'slug'    => 'help-video-hub-companion',
		'version' => $version,
		'url'     => 'https://github.com/' . $repo . '/releases/latest',
		'package' => $package,
	);
}
add_filter( 'update_plugins_github.com', 'hvh_companion_check_for_update', 10, 3 );
