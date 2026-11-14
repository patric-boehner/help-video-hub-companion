/**
 * Companion settings — show/hide toggle for the masked API key field.
 *
 * The key input renders as type="password"; this reveals it on demand so the
 * admin can verify what they pasted, then hide it again.
 */
( function () {
	'use strict';

	var field  = document.querySelector( '[data-hvh-key]' );
	var toggle = document.querySelector( '[data-hvh-key-toggle]' );
	if ( ! field || ! toggle ) {
		return;
	}

	var l10n     = window.hvhCompanionSettings || {};
	var showKey  = l10n.showKey || 'Show key';
	var hideKey  = l10n.hideKey || 'Hide key';

	toggle.addEventListener( 'click', function () {
		var reveal = 'password' === field.type;
		field.type = reveal ? 'text' : 'password';
		toggle.setAttribute( 'aria-pressed', reveal ? 'true' : 'false' );
		toggle.setAttribute( 'aria-label', reveal ? hideKey : showKey );
		var icon = toggle.querySelector( '.dashicons' );
		if ( icon ) {
			icon.classList.toggle( 'dashicons-visibility', ! reveal );
			icon.classList.toggle( 'dashicons-hidden', reveal );
		}
	} );
} )();
