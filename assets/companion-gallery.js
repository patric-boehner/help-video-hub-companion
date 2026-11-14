/**
 * Help Video Hub Companion — card gallery + modal lightbox + search.
 *
 * Progressive enhancement: the gallery and cards render server-side; this layer
 * opens a single reusable <dialog> player (like the media library) and filters
 * the gallery as you type. The iframe src is set on open and cleared on close,
 * so playback stops and only one frame ever exists.
 */
( function () {
	'use strict';

	var root = document.querySelector( '.hvh-companion' );
	if ( ! root ) {
		return;
	}

	// Dismissable welcome intro — a native .is-dismissible notice. Core injects
	// the "×" button and animates removal; we hook that click to persist the
	// dismissal per user. Delegated so it works whenever core injects the button.
	var intro = root.querySelector( '[data-hvh-intro]' );
	if ( intro ) {
		intro.addEventListener( 'click', function ( event ) {
			if ( ! event.target.closest || ! event.target.closest( '.notice-dismiss' ) ) {
				return;
			}
			var body = new URLSearchParams();
			body.set( 'action', 'hvh_companion_dismiss_intro' );
			body.set( 'nonce', intro.getAttribute( 'data-nonce' ) || '' );
			window.fetch( window.ajaxurl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: body.toString()
			} );
		} );
	}

	var modal = root.querySelector( '[data-hvh-modal]' );
	if ( ! modal || typeof modal.showModal !== 'function' ) {
		return; // No <dialog> support: cards stay as inert buttons, page still lists everything.
	}

	var frame = modal.querySelector( '[data-hvh-modal-frame]' );
	var titleEl = modal.querySelector( '[data-hvh-modal-title]' );
	var descEl = modal.querySelector( '[data-hvh-modal-desc]' );

	// --- Open: populate the modal from the clicked card and play. ---
	root.addEventListener( 'click', function ( event ) {
		var card = event.target.closest( '[data-hvh-card]' );
		if ( ! card || ! root.contains( card ) ) {
			return;
		}
		openCard( card );
	} );

	function openCard( card ) {
		var embed = card.getAttribute( 'data-embed' );
		var title = card.getAttribute( 'data-title' ) || '';
		var desc = card.getAttribute( 'data-description' ) || '';
		if ( ! embed ) {
			return;
		}

		titleEl.textContent = title;
		frame.title = title;

		if ( descEl ) {
			descEl.textContent = desc;
			descEl.hidden = desc === '';
		}

		frame.src = embed; // Set last so the load starts only once the rest is ready.
		modal.showModal();
	}

	// --- Close: stop playback and clear stale content however the dialog was dismissed. ---
	modal.addEventListener( 'close', function () {
		frame.src = '';
		frame.removeAttribute( 'title' );
		titleEl.textContent = '';
		if ( descEl ) {
			descEl.textContent = '';
			descEl.hidden = true;
		}
	} );

	var closeBtn = modal.querySelector( '[data-hvh-close]' );
	if ( closeBtn ) {
		closeBtn.addEventListener( 'click', function () {
			modal.close();
		} );
	}

	// Light-dismiss fallback for browsers without <dialog closedby> (e.g. Safari):
	// close when the click lands on the backdrop rather than the dialog content.
	if ( ! ( 'closedBy' in HTMLDialogElement.prototype ) ) {
		modal.addEventListener( 'click', function ( event ) {
			if ( event.target !== modal ) {
				return;
			}
			var rect = modal.getBoundingClientRect();
			var inside =
				rect.top <= event.clientY &&
				event.clientY <= rect.top + rect.height &&
				rect.left <= event.clientX &&
				event.clientX <= rect.left + rect.width;
			if ( ! inside ) {
				modal.close();
			}
		} );
	}

	// --- Search: filter cards and hide emptied sections. ---
	var input = root.querySelector( '#hvh-search-input' );
	var noResults = root.querySelector( '[data-hvh-no-results]' );
	if ( input ) {
		input.addEventListener( 'input', function () {
			filter( input.value.trim().toLowerCase() );
		} );
	}

	function filter( query ) {
		var anyVisible = false;

		root.querySelectorAll( '[data-hvh-section]' ).forEach( function ( section ) {
			var sectionVisible = false;

			section.querySelectorAll( '[data-hvh-card]' ).forEach( function ( card ) {
				var match = query === '' || ( card.getAttribute( 'data-search' ) || '' ).indexOf( query ) !== -1;
				card.hidden = ! match;
				if ( match ) {
					sectionVisible = true;
				}
			} );

			section.hidden = ! sectionVisible;
			if ( sectionVisible ) {
				anyVisible = true;
			}
		} );

		if ( noResults ) {
			noResults.hidden = anyVisible;
		}
	}
} )();
