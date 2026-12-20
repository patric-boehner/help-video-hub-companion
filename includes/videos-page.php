<?php
/**
 * "Help Videos" admin page: a collection-grouped card gallery. Clicking a card
 * opens a modal lightbox player — the native wp-admin pattern (the media library
 * is already a modal). A search box filters the gallery client-side.
 *
 * The gallery and search are progressive: without JavaScript every card and
 * section still renders; the modal player (like the media library) needs JS.
 *
 * @package HelpVideoHubCompanion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Add the top-level "Help Videos" menu and load assets only there.
 *
 * Positioned low in the menu order, just after Settings, rather than up near the
 * Dashboard. The decimal position keeps it after Settings (80) without colliding
 * with other plugins, and is filterable so a future setting can move it.
 */
function hvh_companion_add_videos_page() {
	/**
	 * Where "Help Videos" sits in the admin menu order (default just after Settings).
	 *
	 * @param int|float $position Menu position.
	 */
	$position = apply_filters( 'hvh_companion_menu_position', 80.7 );

	$hook = add_menu_page(
		__( 'Help Videos', 'help-video-hub-companion' ),
		__( 'Help Videos', 'help-video-hub-companion' ),
		'edit_posts',
		'hvh-companion-videos',
		'hvh_companion_render_videos_page',
		// WordPress 7.2 draws menu icons as SVGs from its icon library; client
		// sites on older versions would read the icon name as an image URL, so
		// keep the Dashicon there. dashicons-video-alt3 has no automatic mapping.
		function_exists( 'wp_is_valid_icon_name' ) ? 'core-admin/capture-video' : 'dashicons-video-alt3',
		$position
	);

	add_action( 'admin_print_styles-' . $hook, 'hvh_companion_enqueue_assets' );
}
add_action( 'admin_menu', 'hvh_companion_add_videos_page' );

/**
 * Enqueue the companion stylesheet and gallery script (this screen only).
 */
function hvh_companion_enqueue_assets() {
	wp_enqueue_style(
		'hvh-companion',
		HVH_COMPANION_URL . 'assets/companion.css',
		array(),
		HVH_COMPANION_VERSION
	);

	wp_enqueue_script(
		'hvh-companion-gallery',
		HVH_COMPANION_URL . 'assets/companion-gallery.js',
		array(),
		HVH_COMPANION_VERSION,
		true
	);
}

/**
 * Reduce a raw video row to the fields we render, or null if it can't be shown.
 *
 * Drops anything whose embed host isn't on the allowlist — the security
 * guardrail against a compromised hub injecting an arbitrary frame.
 *
 * @param array $video Raw video row from the hub.
 * @return array|null
 */
function hvh_companion_prepare_video( $video ) {
	$embed = isset( $video['embed_url'] ) ? (string) $video['embed_url'] : '';
	if ( '' === $embed || ! hvh_companion_is_allowed_embed( $embed ) ) {
		return null;
	}

	// The hub sends a `group` (the collection a video is shown under, or
	// "Additional Videos"). Fall back to the legacy `category` field for any stale cached feed.
	$group = isset( $video['group'] ) ? (string) $video['group'] : '';
	if ( '' === $group && isset( $video['category'] ) ) {
		$group = (string) $video['category'];
	}

	return array(
		'id'          => isset( $video['id'] ) ? (int) $video['id'] : 0,
		'title'       => isset( $video['title'] ) ? (string) $video['title'] : '',
		'description' => isset( $video['description'] ) ? (string) $video['description'] : '',
		'embed_url'   => $embed,
		'thumbnail'   => isset( $video['thumbnail'] ) ? (string) $video['thumbnail'] : '',
		'group'       => $group,
		'duration'    => isset( $video['duration'] ) ? (int) $video['duration'] : 0,
	);
}

/**
 * Render the "Help Videos" page.
 */
function hvh_companion_render_videos_page() {
	if ( ! current_user_can( 'edit_posts' ) ) {
		return;
	}

	$result = hvh_companion_get_videos();

	$videos = array();
	foreach ( $result['videos'] as $raw ) {
		$prepared = hvh_companion_prepare_video( $raw );
		if ( null !== $prepared ) {
			$videos[] = $prepared;
		}
	}
	?>
	<div class="wrap hvh-companion">
		<h1><?php esc_html_e( 'Help Videos', 'help-video-hub-companion' ); ?></h1>

		<?php if ( '' !== $result['message'] ) : ?>
			<div class="notice notice-<?php echo ( 'error' === $result['status'] ) ? 'error' : 'warning'; ?>">
				<p><?php echo esc_html( $result['message'] ); ?></p>
			</div>
		<?php endif; ?>

		<?php if ( empty( $videos ) ) : ?>
			<?php if ( 'error' !== $result['status'] ) : ?>
				<p><?php esc_html_e( 'No training videos have been assigned to this site yet.', 'help-video-hub-companion' ); ?></p>
			<?php endif; ?>
		<?php else : ?>
			<?php
			hvh_companion_render_intro();
			hvh_companion_render_search();
			hvh_companion_render_gallery( $videos );
			hvh_companion_render_modal();
			?>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * A short, reassuring welcome above the gallery.
 *
 * Uses core's dismissible-notice markup: wp-admin injects the "×" button and
 * animates removal, while the gallery script hooks that dismissal to persist it
 * per user over AJAX (nonce carried on the container).
 */
function hvh_companion_render_intro() {
	if ( get_user_meta( get_current_user_id(), 'hvh_companion_intro_dismissed', true ) ) {
		return;
	}
	?>
	<div class="notice notice-info is-dismissible hvh-intro" data-hvh-intro data-nonce="<?php echo esc_attr( wp_create_nonce( 'hvh_companion_dismiss_intro' ) ); ?>">
		<p>
			<strong><?php esc_html_e( 'New here? Start at the top.', 'help-video-hub-companion' ); ?></strong>
			<?php esc_html_e( 'These short videos cover the basics, plus a few made just for your site. Watch any time.', 'help-video-hub-companion' ); ?>
		</p>
	</div>
	<?php
}

/**
 * Persist dismissal of the welcome intro for the current user.
 */
function hvh_companion_dismiss_intro() {
	check_ajax_referer( 'hvh_companion_dismiss_intro', 'nonce' );
	if ( ! current_user_can( 'edit_posts' ) ) {
		wp_send_json_error( '', 403 );
	}
	update_user_meta( get_current_user_id(), 'hvh_companion_intro_dismissed', 1 );
	wp_send_json_success();
}
add_action( 'wp_ajax_hvh_companion_dismiss_intro', 'hvh_companion_dismiss_intro' );

/**
 * The client-side search field. Without JS it simply does nothing.
 */
function hvh_companion_render_search() {
	?>
	<p class="hvh-search">
		<label for="hvh-search-input" class="screen-reader-text"><?php esc_html_e( 'Search videos', 'help-video-hub-companion' ); ?></label>
		<input type="search" id="hvh-search-input" class="hvh-search__input" placeholder="<?php esc_attr_e( 'Search videos…', 'help-video-hub-companion' ); ?>" autocomplete="off" />
	</p>
	<p class="hvh-search__empty" data-hvh-no-results hidden role="status">
		<?php esc_html_e( 'No videos match your search.', 'help-video-hub-companion' ); ?>
	</p>
	<?php
}

/**
 * Render the gallery: a section of cards per collection (plus "Additional Videos"),
 * in the hub's order.
 *
 * @param array[] $videos Prepared, renderable videos (pre-ordered by the hub).
 */
function hvh_companion_render_gallery( $videos ) {
	$other_label     = __( 'Other', 'help-video-hub-companion' );
	$current_heading = null;
	$open            = false;

	// Positional-trust contract: the hub emits rows already ordered — collections
	// alphabetical, videos within a collection by menu_order+title, then the
	// client's CUSTOM post__in order for the "Additional Videos" group. The
	// companion MUST preserve this array order and MUST NOT re-sort. We only split
	// into sections on a change of the contiguous `group` label. Re-sorting by
	// menu_order would corrupt the custom extras order (that order is post__in,
	// not menu_order), so do not add a sort here.
	echo '<div class="hvh-gallery">';
	foreach ( $videos as $video ) {
		$heading = ( '' !== $video['group'] ) ? $video['group'] : $other_label;

		if ( $heading !== $current_heading ) {
			if ( $open ) {
				echo '</div></section>';
			}
			$current_heading = $heading;
			$open            = true;
			printf(
				'<section class="hvh-section" data-hvh-section><h2 class="hvh-section__heading">%s</h2><div class="hvh-section__grid">',
				esc_html( $heading )
			);
		}

		hvh_companion_render_card( $video );
	}
	if ( $open ) {
		echo '</div></section>';
	}
	echo '</div>';
}

/**
 * Render one gallery card. The whole card is a button that opens the modal; its
 * data-* attributes carry everything the modal needs.
 *
 * @param array $video Prepared video.
 */
function hvh_companion_render_card( $video ) {
	$runtime  = hvh_companion_format_runtime( $video['duration'] );
	$haystack = strtolower( $video['title'] . ' ' . $video['description'] );

	// Only show a thumbnail whose host is on the thumbnail allowlist.
	$thumb = ( '' !== $video['thumbnail'] && hvh_companion_is_allowed_thumbnail( $video['thumbnail'] ) )
		? $video['thumbnail']
		: '';
	?>
	<button
		type="button"
		class="hvh-card"
		data-hvh-card
		data-search="<?php echo esc_attr( $haystack ); ?>"
		data-embed="<?php echo esc_url( $video['embed_url'] ); ?>"
		data-title="<?php echo esc_attr( $video['title'] ); ?>"
		data-description="<?php echo esc_attr( $video['description'] ); ?>"
		data-runtime="<?php echo esc_attr( $runtime ); ?>"
		aria-label="<?php echo esc_attr( sprintf( /* translators: %s: video title. */ __( 'Play “%s”', 'help-video-hub-companion' ), $video['title'] ) ); ?>"
	>
		<span class="hvh-card__media">
			<?php if ( '' !== $thumb ) : ?>
				<img class="hvh-card__thumb" src="<?php echo esc_url( $thumb ); ?>" alt="" loading="lazy" />
			<?php else : ?>
				<span class="hvh-card__thumb hvh-card__thumb--placeholder" aria-hidden="true"></span>
			<?php endif; ?>
			<span class="hvh-card__play" aria-hidden="true"></span>
			<?php if ( '' !== $runtime ) : ?>
				<span class="hvh-card__runtime"><?php echo esc_html( $runtime ); ?></span>
			<?php endif; ?>
		</span>
		<span class="hvh-card__body">
			<span class="hvh-card__title"><?php echo esc_html( $video['title'] ); ?></span>
		</span>
	</button>
	<?php
}

/**
 * Render the single reusable modal lightbox. The iframe's src is set on open
 * and cleared on close (so playback stops and only one frame ever exists).
 */
function hvh_companion_render_modal() {
	// The host allowlist (hvh_companion_is_allowed_embed) is the real control on
	// what can load here; these attributes are defense-in-depth hardening.
	// `sandbox` is OPT-IN and OFF by default: over-restricting can break provider
	// playback and we can't browser-test each provider here, so enabling it is left
	// to a filter. A recommended value to test per provider:
	// `allow-scripts allow-same-origin allow-presentation allow-popups`.
	$sandbox = apply_filters( 'hvh_companion_iframe_sandbox', '' );
	?>
	<dialog class="hvh-modal" data-hvh-modal closedby="any" aria-labelledby="hvh-modal-title">
		<div class="hvh-modal__bar">
			<h2 id="hvh-modal-title" class="hvh-modal__title" data-hvh-modal-title></h2>
			<button type="button" class="hvh-modal__close" data-hvh-close aria-label="<?php esc_attr_e( 'Close video', 'help-video-hub-companion' ); ?>">
				<?php echo hvh_companion_admin_icon( 'close', 'no-alt', '', 24 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core SVG from wp_get_icon(), or a span escaped in hvh_companion_admin_icon(). ?>
			</button>
		</div>
		<div class="hvh-modal__embed">
			<iframe data-hvh-modal-frame title="" allow="fullscreen" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"<?php echo ( '' !== $sandbox ) ? ' sandbox="' . esc_attr( $sandbox ) . '"' : ''; ?>></iframe>
		</div>
		<p class="hvh-modal__desc" data-hvh-modal-desc></p>
	</dialog>
	<?php
}

/**
 * An admin icon: WordPress 7.2's SVG where available, else the matching Dashicon.
 *
 * Core swaps Dashicons for its new SVG icons only in the admin menu and admin
 * bar; icons inside our own screens have to opt in. wp_get_icon() exists from
 * 7.1 but the core-admin collection only from 7.2, so an empty result also
 * falls back. Both forms are decorative (aria-hidden): the surrounding control
 * keeps the accessible name.
 * Client sites can run any version from 6.0 up.
 *
 * @param string $icon     Icon name in core's core-admin collection, e.g. 'close'.
 * @param string $dashicon Fallback Dashicon slug, without the "dashicons-" prefix.
 * @param string $class    Optional extra class names for the icon element.
 * @param int    $size     SVG width/height in pixels. Default 20, the Dashicon size.
 * @return string Icon markup, safe to output as-is.
 */
function hvh_companion_admin_icon( $icon, $dashicon, $class = '', $size = 20 ) {
	if ( function_exists( 'wp_get_icon' ) ) {
		$svg = wp_get_icon(
			'core-admin/' . $icon,
			array(
				'size'  => $size,
				'class' => $class,
			)
		);
		if ( '' !== $svg ) {
			return $svg;
		}
	}

	return sprintf(
		'<span class="%s" aria-hidden="true"></span>',
		esc_attr( trim( 'dashicons dashicons-' . $dashicon . ' ' . $class ) )
	);
}

/**
 * Format a duration in seconds as a compact running time (e.g. "3:10").
 *
 * @param int $seconds Duration in seconds.
 * @return string
 */
function hvh_companion_format_runtime( $seconds ) {
	$seconds = (int) $seconds;
	if ( $seconds <= 0 ) {
		return '';
	}
	$hours   = (int) floor( $seconds / HOUR_IN_SECONDS );
	$minutes = (int) floor( ( $seconds % HOUR_IN_SECONDS ) / MINUTE_IN_SECONDS );
	$secs    = $seconds % MINUTE_IN_SECONDS;

	if ( $hours > 0 ) {
		return sprintf( '%d:%02d:%02d', $hours, $minutes, $secs );
	}
	return sprintf( '%d:%02d', $minutes, $secs );
}
