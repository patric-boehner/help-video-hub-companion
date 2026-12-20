<?php
/**
 * Talking to the hub: requests, caching, connection test, and the embed
 * domain allowlist.
 *
 * @package HelpVideoHubCompanion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The API key in effect: the HVH_COMPANION_API_KEY constant (set in
 * wp-config.php) when defined, otherwise the value saved on the settings page.
 *
 * @return string
 */
function hvh_companion_get_api_key() {
	if ( defined( 'HVH_COMPANION_API_KEY' ) && '' !== (string) HVH_COMPANION_API_KEY ) {
		return (string) HVH_COMPANION_API_KEY;
	}
	return (string) get_option( 'hvh_companion_api_key', '' );
}

/**
 * The hub this site pulls from: the HVH_COMPANION_HUB_URL constant from
 * wp-config.php when set, else the built-in HVH_COMPANION_DEFAULT_HUB_URL.
 *
 * Kept in code rather than a setting: there is one hub, so a site only needs
 * its key, and the key can't be redirected to another server from wp-admin.
 *
 * @return string Hub base URL without a trailing slash, or '' when none is set.
 */
function hvh_companion_hub_url() {
	$url = defined( 'HVH_COMPANION_HUB_URL' ) && '' !== (string) HVH_COMPANION_HUB_URL
		? (string) HVH_COMPANION_HUB_URL
		: (string) HVH_COMPANION_DEFAULT_HUB_URL;

	return untrailingslashit( esc_url_raw( trim( $url ) ) );
}

/**
 * Whether the API key is pinned by the wp-config.php constant, in which case the
 * settings field is shown read-only.
 *
 * @return bool
 */
function hvh_companion_api_key_is_constant() {
	return defined( 'HVH_COMPANION_API_KEY' ) && '' !== (string) HVH_COMPANION_API_KEY;
}

/**
 * Marks a stored password as encrypted, and leaves room to change scheme later.
 */
const HVH_COMPANION_CIPHER_PREFIX = 'hvh1:';

/**
 * The key used to encrypt the stored hub password, derived from this site's own
 * secret salts.
 *
 * Rotating the salts therefore makes a stored password unreadable, which the
 * settings page detects and asks the admin to enter it again.
 *
 * @return string 32 raw bytes.
 */
function hvh_companion_cipher_key() {
	return sodium_crypto_generichash( wp_salt( 'secure_auth' ), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
}

/**
 * Encrypt a password for storage.
 *
 * why: this is a password for a whole site, usually a bigger secret than the API
 * key it sits next to, and options land in every database dump and backup. The
 * salts it's keyed from live in wp-config.php, so this does nothing against
 * someone who has both the database and the filesystem — it covers the case that
 * actually happens, a database backup going astray on its own.
 *
 * WordPress guarantees these functions exist: core loads its bundled
 * sodium_compat when the PHP extension is missing (wp-includes/compat.php).
 *
 * @param string $plain Password in the clear.
 * @return string Prefixed, base64-encoded nonce + ciphertext, or '' for an empty password.
 */
function hvh_companion_encrypt( $plain ) {
	if ( '' === $plain ) {
		return '';
	}

	$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	$cipher = sodium_crypto_secretbox( $plain, $nonce, hvh_companion_cipher_key() );

	return HVH_COMPANION_CIPHER_PREFIX . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- transport encoding for binary ciphertext.
}

/**
 * Decrypt a stored password.
 *
 * A value without the prefix is read as-is: passwords saved before encryption
 * was added keep working, and get re-saved encrypted by the migration below.
 *
 * @param string $stored Stored value.
 * @return string|false Password, or false when it can't be read (salts changed).
 */
function hvh_companion_decrypt( $stored ) {
	if ( '' === $stored ) {
		return '';
	}

	if ( 0 !== strpos( $stored, HVH_COMPANION_CIPHER_PREFIX ) ) {
		return $stored; // Saved before encryption was added.
	}

	$raw = base64_decode( substr( $stored, strlen( HVH_COMPANION_CIPHER_PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- transport encoding for binary ciphertext.
	if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
		return false;
	}

	$plain = sodium_crypto_secretbox_open(
		substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
		substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
		hvh_companion_cipher_key()
	);

	return false === $plain ? false : $plain;
}

/**
 * The username and password for a hub that sits behind its own password prompt
 * (HTTP basic auth), or empty strings when none are stored.
 *
 * These are separate from the API key: the key proves which client this site is,
 * while these get past the password prompt in front of the hub so the request
 * reaches the hub at all.
 *
 * 'readable' is false when a password is stored but can't be decrypted, which
 * the settings page reports rather than letting it look like a wrong password.
 *
 * @return array{user:string, pass:string, readable:bool}
 */
function hvh_companion_get_basic_auth() {
	$stored = (string) get_option( 'hvh_companion_basic_auth_pass', '' );
	$plain  = hvh_companion_decrypt( $stored );

	return array(
		'user'     => (string) get_option( 'hvh_companion_basic_auth_user', '' ),
		'pass'     => false === $plain ? '' : $plain,
		'readable' => false !== $plain,
	);
}

/**
 * One-time migration: re-save a password that predates encryption.
 *
 * Runs in the admin only. A site whose admin is never visited keeps working —
 * hvh_companion_decrypt() reads unprefixed values as-is.
 */
function hvh_companion_maybe_encrypt_stored_password() {
	if ( get_option( 'hvh_companion_password_encrypted' ) ) {
		return;
	}

	$stored = (string) get_option( 'hvh_companion_basic_auth_pass', '' );
	if ( '' !== $stored && 0 !== strpos( $stored, HVH_COMPANION_CIPHER_PREFIX ) ) {
		update_option( 'hvh_companion_basic_auth_pass', hvh_companion_encrypt( $stored ), false );
	}

	update_option( 'hvh_companion_password_encrypted', 1, false );
}
add_action( 'admin_init', 'hvh_companion_maybe_encrypt_stored_password' );

/**
 * Whether the hub has been seen asking for a username and password.
 *
 * Set by hvh_companion_note_auth_challenge() from real responses, and used by
 * the settings page to decide whether to show the credential fields.
 *
 * @return bool
 */
function hvh_companion_hub_needs_basic_auth() {
	return (bool) get_option( 'hvh_companion_hub_needs_basic_auth' );
}

/**
 * Record whether the hub is behind a password prompt, based on a real response.
 *
 * Called on every hub request so the settings page can reveal the credential
 * fields on its own, without the admin having to know the hub is protected.
 *
 * A success only clears the flag when no credentials are stored: if we're
 * sending a username and password and the hub answers, the prompt is obviously
 * still there — we're just getting past it.
 *
 * @param array|WP_Error $response wp_remote_get result.
 */
function hvh_companion_note_auth_challenge( $response ) {
	if ( is_wp_error( $response ) ) {
		return;
	}

	$code = (int) wp_remote_retrieve_response_code( $response );

	if ( 401 === $code && hvh_companion_is_auth_challenge( $response ) ) {
		update_option( 'hvh_companion_hub_needs_basic_auth', 1, false );
		return;
	}

	$auth = hvh_companion_get_basic_auth();
	if ( 200 === $code && '' === $auth['user'] ) {
		delete_option( 'hvh_companion_hub_needs_basic_auth' );
	}
}

/**
 * Make an authenticated GET to a hub endpoint.
 *
 * Sends the client key and this site's URL (so the hub can record which
 * domains use the key). The hub must be https:// (the key travels in a
 * header), and SSL verification is relaxed, only on local environments, where
 * dev hubs commonly use plain http or self-signed certs.
 *
 * When credentials for a password-protected hub are stored, they ride along as
 * an Authorization header. Building them in here — rather than exposing a
 * filter — is what keeps them scoped: they can only ever be sent to the hub URL.
 *
 * @param string $path    Endpoint path under hvh/v1, e.g. 'videos' or 'status'.
 * @param int    $timeout Request timeout in seconds (interactive default 15).
 * @return array|WP_Error wp_remote_get result, or WP_Error if unconfigured/blocked.
 */
function hvh_companion_request( $path, $timeout = 15 ) {
	$hub_url = hvh_companion_hub_url();
	$api_key = hvh_companion_get_api_key();

	if ( '' === $hub_url ) {
		return new WP_Error( 'hvh_no_hub', __( 'No hub address is set for this plugin. Add HVH_COMPANION_HUB_URL to wp-config.php.', 'help-video-hub-companion' ) );
	}
	if ( '' === $api_key ) {
		return new WP_Error( 'hvh_not_configured', __( 'Add your API key on the settings page first.', 'help-video-hub-companion' ) );
	}

	$endpoint = trailingslashit( $hub_url ) . 'wp-json/hvh/v1/' . ltrim( $path, '/' );

	$is_local = ( 'local' === wp_get_environment_type() );

	// The key rides in a request header, so never send it over plain http.
	if ( ! $is_local && 'https' !== strtolower( (string) wp_parse_url( $hub_url, PHP_URL_SCHEME ) ) ) {
		return new WP_Error( 'hvh_insecure_hub', __( 'The hub address must start with https:// so the API key is never sent in the clear.', 'help-video-hub-companion' ) );
	}

	// SSRF defense-in-depth: outside local, refuse hubs whose host is a literal
	// private/reserved/loopback IP or localhost, so the key can't be pointed at
	// internal services. Normal hostname hubs are unaffected.
	if ( ! $is_local ) {
		$host = wp_parse_url( $endpoint, PHP_URL_HOST );
		if ( is_string( $host ) && '' !== $host ) {
			$lower = strtolower( $host );
			$ip    = trim( $lower, '[]' ); // Strip brackets from IPv6 literals.

			if ( 'localhost' === $lower ) {
				return new WP_Error( 'hvh_blocked_host', __( 'Refusing to reach a local/private address for the hub.', 'help-video-hub-companion' ) );
			}

			if ( filter_var( $ip, FILTER_VALIDATE_IP ) && ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return new WP_Error( 'hvh_blocked_host', __( 'Refusing to reach a local/private address for the hub.', 'help-video-hub-companion' ) );
			}
		}
	}

	// why: wp_safe_remote_get() runs core's wp_http_validate_url() SSRF checks and
	// re-validates on every redirect hop, so the literal-host guard above (which
	// only sees the configured host) can't be bypassed by a hub that either
	// resolves to a private/reserved IP (DNS rebinding) or 302-redirects to one
	// (e.g. the cloud metadata endpoint 169.254.169.254). redirection => 0 because
	// the hub answers directly at the wp-json URL we build — a redirect is never
	// legitimate here, and blocking it surfaces as a non-200 the callers already
	// handle. The literal-host guard is kept above as defense-in-depth.
	$headers = array(
		'X-HVH-Key'  => $api_key,
		'X-HVH-Site' => home_url(),
	);

	$auth = hvh_companion_get_basic_auth();
	if ( '' !== $auth['user'] ) {
		$headers['Authorization'] = 'Basic ' . base64_encode( $auth['user'] . ':' . $auth['pass'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP basic auth is defined in terms of base64.
	}

	$response = wp_safe_remote_get(
		$endpoint,
		array(
			'timeout'     => (int) $timeout,
			'redirection' => 0,
			// A video list is a few kilobytes. The cap keeps a misbehaving or
			// compromised hub from filling this site's options table; a cut-off
			// body fails to parse and is handled like any other failed fetch.
			'limit_response_size' => 2 * MB_IN_BYTES,
			'headers'     => $headers,
			'sslverify'   => ! $is_local,
		)
	);

	hvh_companion_note_auth_challenge( $response );

	return $response;
}

/**
 * Whether a 401/407 came from something sitting in front of the hub — server
 * HTTP auth (.htpasswd), an access gateway, an outbound proxy — rather than
 * from the hub itself rejecting this site's key.
 *
 * why: an auth challenge must carry WWW-Authenticate (RFC 7235), and the hub's
 * own 401 is a plain REST error that never does. Telling them apart matters
 * because the companion can't answer a challenge: the request dies before the
 * hub sees it, so the key was never checked. Reporting that as "your key was
 * rejected" sends the admin to rotate a key that was fine all along.
 *
 * @param array|WP_Error $response wp_remote_get result.
 * @return bool
 */
function hvh_companion_is_auth_challenge( $response ) {
	if ( ! is_array( $response ) ) {
		return false;
	}

	foreach ( array( 'www-authenticate', 'proxy-authenticate' ) as $header ) {
		$value = wp_remote_retrieve_header( $response, $header );
		if ( is_array( $value ) ) {
			$value = implode( ' ', $value ); // Servers may send several challenges.
		}
		if ( '' !== trim( (string) $value ) ) {
			return true;
		}
	}

	return false;
}

/**
 * A human explanation for a non-200 status from the hub, for admin messages.
 *
 * Distinguishes the cases an admin can actually act on, so nobody is sent to
 * fix the wrong thing: a rejected key (401), a domain the hub hasn't authorized
 * for this key (403), rate limiting (429), and a password prompt in front of
 * the hub (401/407 with a challenge) all need different fixes. Each message
 * carries its own next step, so callers append no further advice.
 *
 * @param int        $code     HTTP status code.
 * @param array|null $response Full wp_remote_get result, when available — lets
 *                             a 401 challenge be told apart from a rejected key.
 * @return string
 */
function hvh_companion_status_explainer( $code, $response = null ) {
	// 401-with-challenge only: a 407 is this site's own outbound proxy, a
	// different problem with a different owner, handled in the switch below.
	if ( 401 === $code && hvh_companion_is_auth_challenge( $response ) ) {
		$auth = hvh_companion_get_basic_auth();

		if ( '' !== $auth['user'] ) {
			return __( 'The hub didn’t accept the username and password saved on the settings page.', 'help-video-hub-companion' );
		}

		return __( 'The hub is password protected. Add the username and password on the settings page to connect.', 'help-video-hub-companion' );
	}

	switch ( $code ) {
		case 401:
			return __( 'The hub didn’t accept this site’s API key. It may have been regenerated on the hub.', 'help-video-hub-companion' );
		case 403:
			return __( 'The hub doesn’t recognize this site’s address for this key. Ask whoever manages the hub to add this site, or check that you’re using the right key.', 'help-video-hub-companion' );
		case 407:
			return __( 'This site reaches the internet through a proxy, and the proxy is asking for a password. Ask your web host about it.', 'help-video-hub-companion' );
		case 429:
			return __( 'The hub is busy and asked us to slow down. It will try again shortly.', 'help-video-hub-companion' );
		default:
			return sprintf(
				/* translators: %d: HTTP status code returned by the hub. */
				__( 'The hub gave an unexpected response (status %d). Check the API key on the settings page.', 'help-video-hub-companion' ),
				$code
			);
	}
}

/**
 * Serve the durable backup copy (or an empty error state) without touching the
 * network — used while a failure backoff is in effect.
 *
 * @return array{videos:array, status:string, message:string}
 */
function hvh_companion_videos_backup_result() {
	$backup = get_option( 'hvh_companion_videos_backup', array() );
	if ( is_array( $backup ) && ! empty( $backup ) ) {
		return array(
			'videos'  => $backup,
			'status'  => 'cached',
			'message' => sprintf(
				/* translators: %s: the reason a live copy is unavailable. */
				__( '%s Showing the most recently saved copy meanwhile.', 'help-video-hub-companion' ),
				__( 'Couldn’t reach the hub just now.', 'help-video-hub-companion' )
			),
		);
	}

	return array(
		'videos'  => array(),
		'status'  => 'error',
		'message' => __( 'Couldn’t reach the hub just now. Check the API key on the settings page.', 'help-video-hub-companion' ),
	);
}

/**
 * Get the client's videos.
 *
 * Strategy (keeps the client admin working even if the hub is down):
 *  1. If a fresh transient exists, use it without calling the hub.
 *  2. Otherwise pull live; on success refresh both the transient and a durable
 *     backup option.
 *  3. If the live pull fails, fall back to the durable backup.
 *
 * @return array{videos:array, status:string, message:string}
 */
function hvh_companion_get_videos() {
	// 1) Serve a fresh cache without touching the network.
	$cached = get_transient( 'hvh_companion_videos' );
	if ( is_array( $cached ) ) {
		return array(
			'videos'  => $cached,
			'status'  => 'fresh',
			'message' => '',
		);
	}

	// 1b) Recent failure backoff: skip the (slow) network call and serve the
	// durable backup directly, so every page load doesn't wait out the timeout.
	if ( get_transient( 'hvh_companion_videos_fail' ) ) {
		return hvh_companion_videos_backup_result();
	}

	$response = hvh_companion_request( 'videos' );

	if ( is_wp_error( $response ) && 'hvh_not_configured' === $response->get_error_code() ) {
		return array(
			'videos'  => array(),
			'status'  => 'error',
			'message' => $response->get_error_message(),
		);
	}

	$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

	// 2) Pull live from the hub.
	if ( 200 === $code ) {
		$videos = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( is_array( $videos ) ) {
			set_transient( 'hvh_companion_videos', $videos, HOUR_IN_SECONDS );
			update_option( 'hvh_companion_videos_backup', $videos, false );
			delete_option( 'hvh_companion_key_invalid' );
			delete_transient( 'hvh_companion_videos_fail' );
			return array(
				'videos'  => $videos,
				'status'  => 'fresh',
				'message' => '',
			);
		}
	} elseif ( 401 === $code && ! hvh_companion_is_auth_challenge( $response ) ) {
		// The key was rejected (likely regenerated on the hub). Flag it so the
		// admin is prompted to enter the new key. A 401 that is really a password
		// prompt in front of the hub is excluded — the key was never checked.
		update_option( 'hvh_companion_key_invalid', 1, false );
	}

	// The live pull failed (transport error, non-200, or unusable body). Back off
	// briefly so the next page loads don't re-hit the network and wait the full
	// timeout; the backoff is shorter than the success TTL so a recovered hub is
	// re-tried soon.
	set_transient( 'hvh_companion_videos_fail', 1, 5 * MINUTE_IN_SECONDS );

	// 3) Live pull failed — fall back to the most recent durable copy.
	$backup = get_option( 'hvh_companion_videos_backup', array() );
	if ( is_array( $backup ) && ! empty( $backup ) ) {
		$reason = ( $code > 0 )
			? hvh_companion_status_explainer( $code, $response )
			: __( 'Couldn’t reach the hub just now.', 'help-video-hub-companion' );
		return array(
			'videos'  => $backup,
			'status'  => 'cached',
			'message' => sprintf(
				/* translators: %s: the reason a live copy is unavailable. */
				__( '%s Showing the most recently saved copy meanwhile.', 'help-video-hub-companion' ),
				$reason
			),
		);
	}

	if ( is_wp_error( $response ) ) {
		return array(
			'videos'  => array(),
			'status'  => 'error',
			'message' => sprintf(
				/* translators: %s: transport error detail. */
				__( 'Couldn’t reach the hub (%s). Check the API key on the settings page.', 'help-video-hub-companion' ),
				$response->get_error_message()
			),
		);
	}

	return array(
		'videos'  => array(),
		'status'  => 'error',
		// The explainer already carries the right next step for this status —
		// appending generic "check the settings page" advice would misdirect the
		// admin when the problem is a password prompt in front of the hub.
		'message' => hvh_companion_status_explainer( $code, $response ),
	);
}

/**
 * Check the connection against the hub's status endpoint, and remember the
 * result so the settings page can always say whether this site is connected
 * without a request of its own (see hvh_companion_last_check()).
 *
 * A rejected key also sets the "invalid key" flag, and a success clears it. A
 * 401 that is really a password prompt in front of the hub is left alone: that
 * request never reached the key check, so it says nothing about the key.
 *
 * @param int $timeout Seconds to wait for the hub.
 * @return array{ok:bool, message:string, client?:string, key_hint?:string, video_count?:int}
 */
function hvh_companion_test_connection( $timeout = 15 ) {
	$response = hvh_companion_request( 'status', $timeout );
	$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

	if ( 200 === $code ) {
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		$result = array(
			'ok'          => true,
			'message'     => '',
			'client'      => isset( $data['client'] ) ? (string) $data['client'] : '',
			'key_hint'    => isset( $data['key_hint'] ) ? (string) $data['key_hint'] : '',
			'video_count' => isset( $data['video_count'] ) ? (int) $data['video_count'] : 0,
		);
		delete_option( 'hvh_companion_key_invalid' );
	} else {
		$result = array(
			'ok'      => false,
			'message' => is_wp_error( $response ) ? $response->get_error_message() : hvh_companion_status_explainer( $code, $response ),
		);
		if ( 401 === $code && ! hvh_companion_is_auth_challenge( $response ) ) {
			update_option( 'hvh_companion_key_invalid', 1, false );
		}
	}

	update_option( 'hvh_companion_last_check', $result + array( 'checked' => time() ), false );

	return $result;
}

/**
 * The most recent connection check, or null when there hasn't been one for the
 * current key.
 *
 * @return array{ok:bool, message:string, checked:int, client?:string, video_count?:int}|null
 */
function hvh_companion_last_check() {
	$check = get_option( 'hvh_companion_last_check' );
	return is_array( $check ) && isset( $check['ok'], $check['checked'] ) ? $check : null;
}

/**
 * Check in with the hub every hour, so a key rotated on the hub is noticed and
 * the settings page's connection status stays current.
 *
 * Runs on the hourly WP-Cron event (see the plugin bootstrap) rather than on the
 * blocking admin_init path. A shorter timeout than the interactive request keeps
 * the cron worker from hanging if the hub is slow.
 */
function hvh_companion_refresh_key_status() {
	if ( '' === hvh_companion_hub_url() || '' === hvh_companion_get_api_key() ) {
		delete_option( 'hvh_companion_key_invalid' );
		return;
	}

	hvh_companion_test_connection( 8 );
}
add_action( 'hvh_companion_refresh_key_status', 'hvh_companion_refresh_key_status' );

/**
 * Prompt to enter a new key when the hub has rejected the current one.
 *
 * Shown only on the companion's Help Videos page — a persistent,
 * non-dismissible error doesn't belong site-wide, and the settings page already
 * shows the same thing as the connection status under the key.
 */
function hvh_companion_key_invalid_notice() {
	if ( ! current_user_can( 'manage_options' ) || ! get_option( 'hvh_companion_key_invalid' ) ) {
		return;
	}

	$screen = get_current_screen();
	if ( ! $screen || 'toplevel_page_hvh-companion-videos' !== $screen->id ) {
		return;
	}

	printf(
		'<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
		esc_html__( 'Help Videos: the hub didn’t accept this site’s API key. It may have been changed. Videos won’t update until you enter the new key.', 'help-video-hub-companion' ),
		esc_url( admin_url( 'options-general.php?page=hvh-companion' ) ),
		esc_html__( 'Update the key', 'help-video-hub-companion' )
	);
}
add_action( 'admin_notices', 'hvh_companion_key_invalid_notice' );

/**
 * When the key or the hub's username/password changes, clear the "invalid" flag,
 * the last connection check (it was for the old credentials) and the cached
 * video list so the next load fetches fresh with the new
 * credentials — including the failure backoff, so a fix takes effect at once
 * instead of after a five-minute wait.
 */
function hvh_companion_key_changed() {
	delete_option( 'hvh_companion_key_invalid' );
	delete_option( 'hvh_companion_last_check' );
	delete_transient( 'hvh_companion_videos' );
	delete_transient( 'hvh_companion_videos_fail' );
}
add_action( 'add_option_hvh_companion_api_key', 'hvh_companion_key_changed' );
add_action( 'update_option_hvh_companion_api_key', 'hvh_companion_key_changed' );
add_action( 'add_option_hvh_companion_basic_auth_user', 'hvh_companion_key_changed' );
add_action( 'update_option_hvh_companion_basic_auth_user', 'hvh_companion_key_changed' );
add_action( 'add_option_hvh_companion_basic_auth_pass', 'hvh_companion_key_changed' );
add_action( 'update_option_hvh_companion_basic_auth_pass', 'hvh_companion_key_changed' );

/**
 * Host suffixes whose iframes the companion is willing to render.
 *
 * The single guardrail that keeps even a compromised hub from injecting an
 * arbitrary frame into the client admin. Extend via the filter as providers
 * are added.
 *
 * @return string[]
 */
function hvh_companion_allowed_embed_hosts() {
	$hosts = array(
		'loom.com',
		'youtube.com',
		'youtube-nocookie.com',
		'youtu.be',
		'vimeo.com',
		'player.vimeo.com',
		'wordpress.tv',
		'videopress.com',
		'iframe.mediadelivery.net', // Bunny Stream.
	);

	return (array) apply_filters( 'hvh_companion_allowed_embed_hosts', $hosts );
}

/**
 * Host suffixes whose images the companion is willing to show as thumbnails.
 *
 * Kept apart from the iframe list: an image CDN is fine to load a picture from,
 * but has no business being framed inside the client admin.
 *
 * @return string[]
 */
function hvh_companion_allowed_thumbnail_hosts() {
	$hosts = array(
		'loom.com', // cdn.loom.com.
		'ytimg.com', // YouTube (i.ytimg.com).
		'vimeocdn.com', // Vimeo (i.vimeocdn.com).
		'videopress.com',
		'wp.com', // WordPress.tv via the Photon CDN (i0.wp.com).
	);

	return (array) apply_filters( 'hvh_companion_allowed_thumbnail_hosts', $hosts );
}

/**
 * Is this embed URL safe to drop into an iframe?
 *
 * @param string $url Embed URL.
 * @return bool
 */
function hvh_companion_is_allowed_embed( $url ) {
	return hvh_companion_url_host_is_allowed( $url, hvh_companion_allowed_embed_hosts() );
}

/**
 * Is this thumbnail URL safe to load as an image?
 *
 * @param string $url Thumbnail URL.
 * @return bool
 */
function hvh_companion_is_allowed_thumbnail( $url ) {
	return hvh_companion_url_host_is_allowed( $url, hvh_companion_allowed_thumbnail_hosts() );
}

/**
 * Whether a URL is https and its host is on an allowlist.
 *
 * Requires an exact host or a subdomain of an allowed one (so
 * "loom.com.evil.test" fails).
 *
 * @param string   $url     URL to check.
 * @param string[] $allowed Allowed host suffixes.
 * @return bool
 */
function hvh_companion_url_host_is_allowed( $url, $allowed ) {
	if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
		return false;
	}

	$host = wp_parse_url( $url, PHP_URL_HOST );
	if ( empty( $host ) ) {
		return false;
	}
	$host = strtolower( $host );

	foreach ( $allowed as $suffix ) {
		$suffix = strtolower( (string) $suffix );
		if ( $host === $suffix || substr( $host, -strlen( '.' . $suffix ) ) === '.' . $suffix ) {
			return true;
		}
	}

	return false;
}
