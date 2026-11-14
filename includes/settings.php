<?php
/**
 * Settings page for the companion: hub URL + API key.
 *
 * Uses the Settings API, which handles the nonce and option saving for us. The
 * page itself is gated to manage_options.
 *
 * @package HelpVideoHubCompanion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Add the settings page under the Settings menu.
 */
function hvh_companion_add_settings_page() {
	$hook = add_options_page(
		__( 'Help Videos', 'help-video-hub-companion' ),
		__( 'Help Videos', 'help-video-hub-companion' ),
		'manage_options',
		'hvh-companion',
		'hvh_companion_render_settings_page'
	);
	add_action( 'admin_print_styles-' . $hook, 'hvh_companion_settings_assets' );
	add_action( 'load-' . $hook, 'hvh_companion_settings_maybe_refresh' );
	add_action( 'load-' . $hook, 'hvh_companion_settings_probe_hub_auth' );
	// Must run after the probe: admin_init (where the other fields are added)
	// fires before load-{$hook}, so registering these there would hide them
	// until a second page load — right when the admin has just been told the
	// address is password protected.
	add_action( 'load-' . $hook, 'hvh_companion_register_basic_auth_fields' );
}
add_action( 'admin_menu', 'hvh_companion_add_settings_page' );

/**
 * Handle the "Refresh videos" action: clear the cached video list so the next
 * gallery view pulls fresh from the hub. Runs on the settings page's load hook,
 * before output, so the redirect is safe.
 */
function hvh_companion_settings_maybe_refresh() {
	if ( ! isset( $_GET['hvh_refresh'] ) ) {
		return;
	}
	check_admin_referer( 'hvh_companion_refresh' );
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	delete_transient( 'hvh_companion_videos' );
	delete_transient( 'hvh_companion_videos_fail' );

	wp_safe_redirect( add_query_arg( 'hvh_refreshed', '1', remove_query_arg( array( 'hvh_refresh', '_wpnonce' ) ) ) );
	exit;
}

/**
 * Ask the hub whether it sits behind a password prompt, so the username and
 * password fields can appear on their own once the address is saved.
 *
 * The check runs on every save, because that's the moment the admin is waiting
 * to find out. At other times it runs at most once every few minutes, so simply
 * opening the settings page doesn't cost a network round trip. The flag itself
 * is updated inside hvh_companion_request().
 */
function hvh_companion_settings_probe_hub_auth() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( '' === (string) get_option( 'hvh_hub_url', '' ) ) {
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag, set by options.php after its own nonce check.
	$just_saved = isset( $_GET['settings-updated'] );
	if ( ! $just_saved && get_transient( 'hvh_companion_auth_probed' ) ) {
		return;
	}

	set_transient( 'hvh_companion_auth_probed', 1, 5 * MINUTE_IN_SECONDS );

	// A short timeout: an admin is watching this page load.
	hvh_companion_request( 'status', 8 );
}

/**
 * Enqueue the settings screen's key show/hide assets (this screen only).
 */
function hvh_companion_settings_assets() {
	wp_enqueue_style( 'hvh-companion-settings', HVH_COMPANION_URL . 'assets/companion-settings.css', array(), HVH_COMPANION_VERSION );
	wp_enqueue_script( 'hvh-companion-settings', HVH_COMPANION_URL . 'assets/companion-settings.js', array(), HVH_COMPANION_VERSION, true );
	wp_localize_script(
		'hvh-companion-settings',
		'hvhCompanionSettings',
		array(
			'showKey' => __( 'Show key', 'help-video-hub-companion' ),
			'hideKey' => __( 'Hide key', 'help-video-hub-companion' ),
		)
	);
}

/**
 * Register settings, the section, and the two fields.
 */
function hvh_companion_register_settings() {
	register_setting(
		'hvh_companion_settings',
		'hvh_hub_url',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'hvh_companion_sanitize_hub_url',
			'default'           => '',
			'autoload'          => false,
		)
	);
	register_setting(
		'hvh_companion_settings',
		'hvh_companion_api_key',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'hvh_companion_sanitize_api_key',
			'default'           => '',
			'autoload'          => false,
		)
	);

	register_setting(
		'hvh_companion_settings',
		'hvh_companion_basic_auth_user',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'hvh_companion_sanitize_basic_auth_user',
			'default'           => '',
			'autoload'          => false,
		)
	);
	register_setting(
		'hvh_companion_settings',
		'hvh_companion_basic_auth_pass',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'hvh_companion_sanitize_basic_auth_pass',
			'default'           => '',
			'autoload'          => false,
		)
	);

	add_settings_section(
		'hvh_companion_connection',
		__( 'Connection', 'help-video-hub-companion' ),
		'hvh_companion_connection_intro',
		'hvh-companion'
	);

	add_settings_field(
		'hvh_hub_url',
		__( 'Source URL', 'help-video-hub-companion' ),
		'hvh_companion_field_hub_url',
		'hvh-companion',
		'hvh_companion_connection',
		array( 'label_for' => 'hvh_hub_url' )
	);
	add_settings_field(
		'hvh_companion_api_key',
		__( 'API Key', 'help-video-hub-companion' ),
		'hvh_companion_field_api_key',
		'hvh-companion',
		'hvh_companion_connection',
		array( 'label_for' => 'hvh_companion_api_key' )
	);
}

/**
 * Add the username and password fields, but only once we've actually seen the
 * hub ask for a password.
 *
 * Most sites never need these, and two unexplained credential fields sitting on
 * the setup screen would only raise questions. Registered on the settings
 * page's load hook rather than admin_init so it runs after the probe — see
 * hvh_companion_add_settings_page().
 */
function hvh_companion_register_basic_auth_fields() {
	if ( ! hvh_companion_show_basic_auth_fields() ) {
		return;
	}

	add_settings_field(
		'hvh_companion_basic_auth_user',
		__( 'Username', 'help-video-hub-companion' ),
		'hvh_companion_field_basic_auth_user',
		'hvh-companion',
		'hvh_companion_connection',
		array( 'label_for' => 'hvh_companion_basic_auth_user' )
	);
	add_settings_field(
		'hvh_companion_basic_auth_pass',
		__( 'Password', 'help-video-hub-companion' ),
		'hvh_companion_field_basic_auth_pass',
		'hvh-companion',
		'hvh_companion_connection',
		array( 'label_for' => 'hvh_companion_basic_auth_pass' )
	);
}
add_action( 'admin_init', 'hvh_companion_register_settings' );

/**
 * Sanitize the hub URL and require HTTPS (except on local environments).
 *
 * A hub URL sent over http:// would carry the API key in the clear, so a non-
 * HTTPS scheme is rejected: the previously stored value is kept and an admin
 * notice explains why. An empty (unconfigured) value passes through.
 *
 * @param string $new Submitted hub URL.
 * @return string Sanitized URL to store.
 */
function hvh_companion_sanitize_hub_url( $new ) {
	$url = esc_url_raw( trim( (string) $new ) );

	if ( '' === $url ) {
		return '';
	}

	$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
	if ( 'https' !== $scheme && 'local' !== wp_get_environment_type() ) {
		add_settings_error(
			'hvh_hub_url',
			'hvh_hub_url_https',
			__( 'The hub URL must use https:// so the API key is never sent in the clear. Your previous URL was kept.', 'help-video-hub-companion' )
		);
		return (string) get_option( 'hvh_hub_url', '' );
	}

	return $url;
}

/**
 * Sanitize the submitted API key.
 *
 * The field renders empty (the stored key is never echoed back), so a blank
 * submission is the normal case and MUST keep the current key rather than wipe
 * it. Only a non-blank submission replaces the stored value.
 *
 * @param string $new Submitted key (blank to keep the current one).
 * @return string Key to store.
 */
function hvh_companion_sanitize_api_key( $new ) {
	$new = trim( (string) $new );
	if ( '' === $new ) {
		return (string) get_option( 'hvh_companion_api_key', '' );
	}
	return sanitize_text_field( $new );
}

/**
 * Whether to show the username and password fields.
 *
 * Shown once the hub has been seen asking for a password, and kept on screen
 * afterwards whenever a username is stored — otherwise the fields would vanish
 * as soon as the credentials started working, leaving no way to change them.
 *
 * @return bool
 */
function hvh_companion_show_basic_auth_fields() {
	return hvh_companion_hub_needs_basic_auth()
		|| '' !== (string) get_option( 'hvh_companion_basic_auth_user', '' );
}

/**
 * Sanitize the submitted username for a password-protected hub.
 *
 * null means the field wasn't on the page at all, so there is nothing to change.
 * An empty string means the admin cleared it on purpose, which also clears the
 * stored password (see hvh_companion_basic_auth_user_changed).
 *
 * @param string|null $new Submitted username.
 * @return string Username to store.
 */
function hvh_companion_sanitize_basic_auth_user( $new ) {
	if ( null === $new ) {
		return (string) get_option( 'hvh_companion_basic_auth_user', '' );
	}

	return sanitize_text_field( trim( (string) $new ) );
}

/**
 * Sanitize the submitted password for a password-protected hub.
 *
 * Like the API key, the stored password is never echoed back into the page, so
 * a blank submission is the normal case and keeps the current value. Only a
 * non-blank submission replaces it.
 *
 * Not run through sanitize_text_field(): passwords may legitimately contain
 * characters it would strip, and this value is only ever put into a request
 * header, never rendered.
 *
 * Stored encrypted — see hvh_companion_encrypt(). The keep-current branch
 * returns the stored value untouched, which is already ciphertext.
 *
 * @param string|null $new Submitted password (blank to keep the current one).
 * @return string Encrypted password to store.
 */
function hvh_companion_sanitize_basic_auth_pass( $new ) {
	if ( null === $new || '' === trim( (string) $new ) ) {
		return (string) get_option( 'hvh_companion_basic_auth_pass', '' );
	}

	return hvh_companion_encrypt( (string) $new );
}

/**
 * Clearing the username removes the password too, so there's one obvious way to
 * undo the whole thing rather than a stranded password with nothing to pair it
 * with.
 */
function hvh_companion_basic_auth_user_changed() {
	if ( '' === (string) get_option( 'hvh_companion_basic_auth_user', '' ) ) {
		delete_option( 'hvh_companion_basic_auth_pass' );
	}
}
add_action( 'add_option_hvh_companion_basic_auth_user', 'hvh_companion_basic_auth_user_changed' );
add_action( 'update_option_hvh_companion_basic_auth_user', 'hvh_companion_basic_auth_user_changed' );

/**
 * One-time migration: turn OFF autoload for the hub URL and API key on existing
 * installs, so these rarely-read options no longer load on every request.
 *
 * register_setting() only sets autoload at option creation, so this fixes sites
 * created before autoload was disabled. Gated behind a flag so it runs once.
 */
function hvh_companion_maybe_migrate_autoload() {
	if ( get_option( 'hvh_companion_autoload_migrated' ) ) {
		return;
	}

	foreach ( array( 'hvh_hub_url', 'hvh_companion_api_key' ) as $name ) {
		if ( function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( $name, false );
		} else {
			$value = get_option( $name, null );
			if ( null !== $value ) {
				update_option( $name, $value, false );
			}
		}
	}

	update_option( 'hvh_companion_autoload_migrated', 1, false );
}
add_action( 'admin_init', 'hvh_companion_maybe_migrate_autoload' );

/**
 * Intro copy for the connection section.
 */
function hvh_companion_connection_intro() {
	echo '<p>' . esc_html__( 'Enter the address and API key issued for this site.', 'help-video-hub-companion' ) . '</p>';
}

/**
 * Render the Hub URL field.
 */
function hvh_companion_field_hub_url() {
	$value = get_option( 'hvh_hub_url', '' );
	printf(
		'<input type="url" name="hvh_hub_url" id="hvh_hub_url" class="regular-text code" value="%s" placeholder="https://videos.example.com" aria-describedby="hvh_hub_url_hint" />',
		esc_url( $value )
	);
	echo '<p class="description" id="hvh_hub_url_hint">' . esc_html__( 'The address provided to you.', 'help-video-hub-companion' ) . '</p>';
}

/**
 * Render the API Key field.
 *
 * The stored key is NEVER echoed back into the page: when a key exists the field
 * renders empty with a masked placeholder, and leaving it blank on save keeps the
 * current key (see hvh_companion_sanitize_api_key). The fingerprint and Test
 * button below let an admin verify the stored key without revealing it.
 */
function hvh_companion_field_api_key() {
	if ( hvh_companion_api_key_is_constant() ) {
		?>
		<input type="text" class="regular-text code" value="<?php esc_attr_e( 'Set in wp-config.php', 'help-video-hub-companion' ); ?>" disabled />
		<p class="description"><?php esc_html_e( 'The key is defined in wp-config.php (the HVH_COMPANION_API_KEY constant). Remove it there to set the key here instead.', 'help-video-hub-companion' ); ?></p>
		<?php
		return;
	}

	$has_key     = '' !== (string) get_option( 'hvh_companion_api_key', '' );
	$placeholder = $has_key ? '••••••••' : '';
	$hint        = $has_key
		? __( 'A key is stored for this site. Leave blank to keep it, or paste a new key to replace it.', 'help-video-hub-companion' )
		: __( 'The key generated for this site.', 'help-video-hub-companion' );
	?>
	<span class="hvh-key-field">
		<input type="password" name="hvh_companion_api_key" id="hvh_companion_api_key" class="regular-text code" value="" placeholder="<?php echo esc_attr( $placeholder ); ?>" autocomplete="off" spellcheck="false" aria-describedby="hvh_companion_api_key_hint" data-hvh-key />
		<button type="button" class="button hvh-key-toggle wp-hide-pw hide-if-no-js" data-hvh-key-toggle aria-pressed="false" aria-label="<?php esc_attr_e( 'Show key', 'help-video-hub-companion' ); ?>">
			<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
		</button>
	</span>
	<p class="description" id="hvh_companion_api_key_hint"><?php echo esc_html( $hint ); ?></p>
	<?php
}

/**
 * Render the username field for a password-protected hub.
 */
function hvh_companion_field_basic_auth_user() {
	$value = (string) get_option( 'hvh_companion_basic_auth_user', '' );
	printf(
		'<input type="text" name="hvh_companion_basic_auth_user" id="hvh_companion_basic_auth_user" class="regular-text" value="%s" autocomplete="off" spellcheck="false" aria-describedby="hvh_companion_basic_auth_user_hint" />',
		esc_attr( $value )
	);
	echo '<p class="description" id="hvh_companion_basic_auth_user_hint">' . esc_html__( 'The username you would type if you opened that address in a browser. This is not your WordPress login.', 'help-video-hub-companion' ) . '</p>';
}

/**
 * Render the password field for a password-protected hub.
 *
 * The stored password is never echoed back: when one exists the field renders
 * empty with a masked placeholder, and leaving it blank on save keeps it.
 */
function hvh_companion_field_basic_auth_pass() {
	$has_pass    = '' !== (string) get_option( 'hvh_companion_basic_auth_pass', '' );
	$placeholder = $has_pass ? '••••••••' : '';
	$hint        = $has_pass
		? __( 'A password is saved. Leave this blank to keep it, or type a new one to replace it. To remove both, clear the username above.', 'help-video-hub-companion' )
		: __( 'The password that goes with the username above.', 'help-video-hub-companion' );
	printf(
		'<input type="password" name="hvh_companion_basic_auth_pass" id="hvh_companion_basic_auth_pass" class="regular-text" value="" placeholder="%s" autocomplete="new-password" spellcheck="false" aria-describedby="hvh_companion_basic_auth_pass_hint" />',
		esc_attr( $placeholder )
	);
	echo '<p class="description" id="hvh_companion_basic_auth_pass_hint">' . esc_html( $hint ) . '</p>';
}

/**
 * Tell the admin the address is password protected, once, when we've seen the
 * prompt but no username has been entered yet.
 *
 * Once credentials are saved the notice goes away: the fields stay on screen,
 * and if the credentials are wrong the connection message says so instead.
 */
function hvh_companion_maybe_show_basic_auth_notice() {
	$auth = hvh_companion_get_basic_auth();

	// A saved password we can no longer decrypt would otherwise look like a
	// wrong password, sending the admin off to check it with the hub owner.
	if ( ! $auth['readable'] ) {
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'The saved password can’t be read, which happens when a site’s security keys change. Enter it again below.', 'help-video-hub-companion' )
		);
		return;
	}

	if ( ! hvh_companion_hub_needs_basic_auth() || '' !== $auth['user'] ) {
		return;
	}

	printf(
		'<div class="notice notice-warning"><p>%s</p></div>',
		esc_html__( 'That address is password protected. Enter the username and password for it below, then save.', 'help-video-hub-companion' )
	);
}

/**
 * Render the settings page wrapper, form, and connection check.
 */
function hvh_companion_render_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$api_key = hvh_companion_get_api_key();
	?>
	<div class="wrap">
		<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

		<?php hvh_companion_maybe_show_test_result(); ?>

		<?php hvh_companion_maybe_show_basic_auth_notice(); ?>

		<?php if ( isset( $_GET['hvh_refreshed'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag after our own redirect. ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Video list refreshed from the hub.', 'help-video-hub-companion' ); ?></p></div>
		<?php endif; ?>

		<form action="options.php" method="post">
			<?php
			settings_fields( 'hvh_companion_settings' );
			do_settings_sections( 'hvh-companion' );
			submit_button();
			?>
		</form>

		<?php if ( '' !== $api_key ) : ?>
			<h2><?php esc_html_e( 'Connection', 'help-video-hub-companion' ); ?></h2>
			<p>
				<?php
				printf(
					/* translators: %s: last four characters of the stored key. */
					esc_html__( 'This site holds a key ending in %s.', 'help-video-hub-companion' ),
					'<code>&bull;&bull;&bull;&bull;' . esc_html( substr( $api_key, -4 ) ) . '</code>'
				);
				?>
				<?php esc_html_e( 'Confirm that matches the fingerprint shown for this site.', 'help-video-hub-companion' ); ?>
			</p>
			<p>
				<a class="button button-secondary" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'page' => 'hvh-companion', 'hvh_test' => '1' ), admin_url( 'options-general.php' ) ), 'hvh_companion_test' ) ); ?>">
					<?php esc_html_e( 'Test connection', 'help-video-hub-companion' ); ?>
				</a>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'page' => 'hvh-companion', 'hvh_refresh' => '1' ), admin_url( 'options-general.php' ) ), 'hvh_companion_refresh' ) ); ?>">
					<?php esc_html_e( 'Refresh videos', 'help-video-hub-companion' ); ?>
				</a>
			</p>
			<p class="description"><?php esc_html_e( 'The video list is cached for up to an hour. Refresh to pull the latest from the hub now.', 'help-video-hub-companion' ); ?></p>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Run and report a connection test when requested from the settings page.
 *
 * Gated by a nonce and capability; calls the hub's status endpoint so the admin
 * gets a live "Connected as <client>" confirmation without exposing the key.
 */
function hvh_companion_maybe_show_test_result() {
	if ( ! isset( $_GET['hvh_test'] ) ) {
		return;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'hvh_companion_test' ) ) {
		return;
	}

	$test = hvh_companion_test_connection();

	if ( $test['ok'] ) {
		printf(
			'<div class="notice notice-success"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: client name, 2: number of videos, 3: key fingerprint. */
					__( 'Connected as “%1$s” — %2$d video(s) assigned in your catalog. Key ending in ••••%3$s.', 'help-video-hub-companion' ),
					$test['client'],
					$test['video_count'],
					$test['key_hint']
				)
			)
		);
	} else {
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html( $test['message'] )
		);
	}
}
