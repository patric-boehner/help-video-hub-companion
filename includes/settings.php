<?php
/**
 * Settings page for the companion: the site's API key (the hub address is
 * built in; see hvh_companion_hub_url()).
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
 * Check the connection when the admin wants to know: right after saving, on
 * "Test connection", or when there's no earlier result to show (a new key).
 * Otherwise the page shows the last check, which the hourly check-in keeps
 * current, so opening it doesn't wait on the hub.
 *
 * The same request also tells us whether the hub sits behind a password prompt,
 * so the username and password fields can appear on their own (the flag is
 * updated inside hvh_companion_request()). Simply opening the page checks for
 * that at most once every few minutes, so it doesn't cost a round trip each time.
 */
function hvh_companion_settings_probe_hub_auth() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( '' === hvh_companion_hub_url() ) {
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag, set by options.php after its own nonce check.
	$just_saved = isset( $_GET['settings-updated'] );
	$test_asked = isset( $_GET['hvh_test'], $_GET['_wpnonce'] )
		&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'hvh_companion_test' );

	$unchecked = null === hvh_companion_last_check();

	if ( ( $just_saved || $test_asked || $unchecked ) && '' !== hvh_companion_get_api_key() ) {
		set_transient( 'hvh_companion_auth_probed', 1, 5 * MINUTE_IN_SECONDS );
		hvh_companion_test_connection( 8 );
		return;
	}

	if ( get_transient( 'hvh_companion_auth_probed' ) ) {
		return;
	}
	set_transient( 'hvh_companion_auth_probed', 1, 5 * MINUTE_IN_SECONDS );

	// A short timeout: an admin is watching this page load.
	hvh_companion_request( 'status', 8 );
}

/**
 * Drop the "refreshed" flag from the address bar once its notice has shown,
 * so a reload doesn't announce it again.
 *
 * @param string[] $args Query args core removes from admin URLs.
 * @return string[]
 */
function hvh_companion_removable_query_args( $args ) {
	$args[] = 'hvh_refreshed';
	return $args;
}
add_filter( 'removable_query_args', 'hvh_companion_removable_query_args' );

/**
 * Enqueue the settings screen's stylesheet (the connection status line).
 */
function hvh_companion_settings_assets() {
	wp_enqueue_style( 'hvh-companion-settings', HVH_COMPANION_URL . 'assets/companion-settings.css', array(), HVH_COMPANION_VERSION );
}

/**
 * Register settings, the section, and its fields.
 */
function hvh_companion_register_settings() {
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

	// One field, so no section heading or intro: the page title says enough.
	add_settings_section( 'hvh_companion_connection', '', '', 'hvh-companion' );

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

	// why: the first time an option is saved WordPress runs this callback twice
	// (update_option() hands off to add_option(), and both sanitize). Without
	// this, a first-time password was encrypted twice and never worked.
	$new = (string) $new;
	if ( 0 === strpos( $new, HVH_COMPANION_CIPHER_PREFIX ) && false !== hvh_companion_decrypt( $new ) ) {
		return $new;
	}

	return hvh_companion_encrypt( $new );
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
 * One-time migration: turn OFF autoload for the API key on existing installs,
 * so this rarely-read option no longer loads on every request.
 *
 * register_setting() only sets autoload at option creation, so this fixes sites
 * created before autoload was disabled. Gated behind a flag so it runs once.
 */
function hvh_companion_maybe_migrate_autoload() {
	if ( get_option( 'hvh_companion_autoload_migrated' ) ) {
		return;
	}

	foreach ( array( 'hvh_companion_api_key' ) as $name ) {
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
 * Without a hub address nothing can connect, so say how to set one. Only seen
 * in development: release builds carry HVH_COMPANION_DEFAULT_HUB_URL.
 */
function hvh_companion_maybe_show_no_hub_notice() {
	if ( '' !== hvh_companion_hub_url() ) {
		return;
	}
	printf(
		'<div class="notice notice-error"><p>%1$s <code>%2$s</code></p></div>',
		esc_html__( 'No hub address is set. Add this to wp-config.php:', 'help-video-hub-companion' ),
		esc_html( "define( 'HVH_COMPANION_HUB_URL', 'https://…' );" )
	);
}

/**
 * Render the API Key field, with the connection check's result under it.
 *
 * The stored key is NEVER echoed back into the page: the field renders empty
 * with only the key's last four characters as a placeholder, and leaving it
 * blank on save keeps the current key (see hvh_companion_sanitize_api_key).
 * A plain text field, so a pasted key can be checked by eye and browsers don't
 * offer to save it as a password.
 */
function hvh_companion_field_api_key() {
	if ( hvh_companion_api_key_is_constant() ) {
		?>
		<input type="text" class="regular-text code" value="<?php esc_attr_e( 'Set in wp-config.php', 'help-video-hub-companion' ); ?>" disabled />
		<p class="description"><?php esc_html_e( 'The key is defined in wp-config.php (the HVH_COMPANION_API_KEY constant). Remove it there to set the key here instead.', 'help-video-hub-companion' ); ?></p>
		<?php
		hvh_companion_render_connection_status();
		return;
	}

	// The placeholder shows the stored key's ending, so the hint needn't repeat it.
	$stored = (string) get_option( 'hvh_companion_api_key', '' );
	$ending = '' !== $stored ? substr( $stored, -4 ) : '';
	$hint   = '' !== $ending
		? __( 'Paste a new key to replace it.', 'help-video-hub-companion' )
		: __( 'Paste the key generated for this site in the hub.', 'help-video-hub-companion' );
	?>
	<input type="text" name="hvh_companion_api_key" id="hvh_companion_api_key" class="regular-text code" value="" placeholder="<?php echo esc_attr( '' !== $ending ? '••••••••' . $ending : '' ); ?>" autocomplete="off" spellcheck="false" aria-describedby="hvh_companion_api_key_hint" />
	<p class="description" id="hvh_companion_api_key_hint"><?php echo esc_html( $hint ); ?></p>
	<?php
	hvh_companion_render_connection_status();
}

/**
 * Under the key field, always: whether the hub accepted the key at the last
 * check, when that was, and the two connection actions (check again, and pull
 * the latest videos now rather than within the hour).
 */
function hvh_companion_render_connection_status() {
	$result = '' !== hvh_companion_get_api_key() ? hvh_companion_last_check() : null;
	if ( null === $result ) {
		return;
	}

	if ( $result['ok'] ) {
		$icon    = hvh_companion_admin_icon( 'published', 'yes-alt', 'hvh-connection__icon' );
		$message = sprintf(
			/* translators: 1: client name, 2: number of videos. */
			_n( 'Connected as “%1$s” · %2$s video', 'Connected as “%1$s” · %2$s videos', $result['video_count'], 'help-video-hub-companion' ),
			$result['client'],
			number_format_i18n( $result['video_count'] )
		);
	} else {
		$icon    = hvh_companion_admin_icon( 'caution', 'warning', 'hvh-connection__icon' );
		$message = $result['message'];
	}

	/* translators: %s: how long ago, e.g. "5 mins". */
	$checked = sprintf( __( 'Checked %s ago', 'help-video-hub-companion' ), human_time_diff( $result['checked'] ) );
	$test    = wp_nonce_url( add_query_arg( array( 'page' => 'hvh-companion', 'hvh_test' => '1' ), admin_url( 'options-general.php' ) ), 'hvh_companion_test' );
	$refresh = wp_nonce_url( add_query_arg( array( 'page' => 'hvh-companion', 'hvh_refresh' => '1' ), admin_url( 'options-general.php' ) ), 'hvh_companion_refresh' );
	?>
	<p class="hvh-connection hvh-connection--<?php echo $result['ok'] ? 'ok' : 'error'; ?>">
		<?php echo $icon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core SVG from wp_get_icon(), or a span escaped in hvh_companion_admin_icon(). ?>
		<span>
			<?php echo esc_html( $message ); ?>
			<span class="hvh-connection__meta">
				&middot; <?php echo esc_html( $checked ); ?> &middot;
				<a href="<?php echo esc_url( $test ); ?>"><?php esc_html_e( 'Test connection', 'help-video-hub-companion' ); ?></a> &middot;
				<a href="<?php echo esc_url( $refresh ); ?>"><?php esc_html_e( 'Refresh videos', 'help-video-hub-companion' ); ?></a>
			</span>
		</span>
	</p>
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
	echo '<p class="description" id="hvh_companion_basic_auth_user_hint">' . esc_html__( 'The username you would type if you opened the hub in a browser. This is not your WordPress login.', 'help-video-hub-companion' ) . '</p>';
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
 * Tell the admin the hub is password protected, once, when we've seen the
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
		esc_html__( 'The hub is password protected. Enter the username and password for it below, then save.', 'help-video-hub-companion' )
	);
}

/**
 * Render the settings page wrapper, form, and connection check.
 */
function hvh_companion_render_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	?>
	<div class="wrap">
		<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

		<?php hvh_companion_maybe_show_no_hub_notice(); ?>

		<?php hvh_companion_maybe_show_basic_auth_notice(); ?>

		<?php
		// Saving returns to the page's own URL, which may still carry the flag
		// from an earlier refresh: don't repeat that notice after a save.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flags after redirects.
		if ( isset( $_GET['hvh_refreshed'] ) && ! isset( $_GET['settings-updated'] ) ) :
			?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Video list refreshed from the hub.', 'help-video-hub-companion' ); ?></p></div>
		<?php endif; ?>

		<form action="options.php" method="post">
			<?php
			settings_fields( 'hvh_companion_settings' );
			do_settings_sections( 'hvh-companion' );
			submit_button();
			?>
		</form>
	</div>
	<?php
}
