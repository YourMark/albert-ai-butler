/**
 * Albert Admin Settings Scripts
 *
 * @package Albert
 * @since   1.0.0
 */

/**
 * Clipboard bindings for inline copy-text spans and explicit copy buttons.
 *
 * Both flows share `Albert.clipboard` (copy + flashButton). Inline text
 * uses a `data-copied` attribute (CSS renders a tooltip); buttons swap
 * their label for the duration of the feedback.
 */
const ClipboardModule = {
	init() {
		document.addEventListener( 'click', async ( e ) => {
			const copyText = e.target.closest( '.albert-copy-text' );
			if ( copyText ) {
				const ok = await Albert.clipboard.copy( copyText.textContent.trim() );
				if ( ok ) {
					Albert.clipboard.flashButton( copyText, { label: ClipboardModule.label() } );
				}
				return;
			}

			const button = e.target.closest( '.albert-copy-button' );
			if ( ! button ) {
				return;
			}

			// Either the text itself, or the element holding it.
			let text = button.dataset.copyText;
			if ( text === undefined ) {
				const target = document.getElementById( button.dataset.copyTarget );
				if ( ! target ) {
					return;
				}
				text = target.value !== undefined && null !== target.value
					? target.value
					: target.textContent.trim();
			}

			const ok = await Albert.clipboard.copy( text );
			if ( ok ) {
				Albert.clipboard.flashButton( button, { label: ClipboardModule.label(), swap: true } );
			}
		} );
	},

	label() {
		return window.albertAdmin?.i18n?.copied || 'Copied!';
	},
};

/**
 * Disconnect dialog: populates and shows a native dialog for disconnect actions.
 */
const DisconnectModule = {
	init() {
		this.dialog = document.getElementById( 'albert-disconnect-dialog' );
		if ( ! this.dialog ) {
			return;
		}

		this.title = document.getElementById( 'albert-disconnect-dialog-title' );
		this.connLink = document.getElementById( 'albert-disconnect-connection' );
		this.sessLink = document.getElementById( 'albert-disconnect-session' );

		document.addEventListener( 'click', ( e ) => {
			const trigger = e.target.closest( '.albert-disconnect-trigger' );
			if ( ! trigger ) {
				return;
			}

			e.preventDefault();

			// Remember who opened it: a native dialog traps focus while it is
			// open but does not put focus back when it closes.
			this.opener = trigger;

			const template =
				window.albertAdmin?.i18n?.disconnectTitle || 'Disconnect %s?';
			this.title.textContent = template.replace(
				'%s',
				trigger.dataset.clientName || ''
			);
			this.connLink.href = trigger.dataset.revokeUrl;
			this.sessLink.href = trigger.dataset.revokeFullUrl;

			this.dialog.showModal();
		} );

		this.dialog.addEventListener( 'close', () => {
			if ( this.opener && document.contains( this.opener ) ) {
				this.opener.focus();
			}
			this.opener = null;
		} );

		this.dialog.addEventListener( 'click', ( e ) => {
			if ( e.target.closest( '.albert-disconnect-dialog-close' ) || e.target.closest( '.albert-disconnect-cancel' ) ) {
				this.dialog.close();
			}
		} );

		this.dialog.addEventListener( 'click', ( e ) => {
			if ( e.target === this.dialog ) {
				this.dialog.close();
			}
		} );
	},
};

/**
 * Initialize all modules when DOM is ready.
 */
function init() {
	Albert.liveRegion.ensure();
	ClipboardModule.init();
	DisconnectModule.init();

	// A form that undoes something ("Revoke") asks first.
	document.addEventListener( 'submit', ( event ) => {
		const form = event.target.closest( 'form[data-albert-confirm]' );
		if ( form && ! window.confirm( form.dataset.albertConfirm ) ) {
			event.preventDefault();
		}
	} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}

/**
 * Keep a locked radio group readable without letting it be changed.
 *
 * HTML radios have no `readonly`, and `disabled` takes the whole group out of
 * the tab order — which loses the two things a locked field most needs to
 * convey: which value is in force, and what owns it. So the radios stay
 * focusable and carry `aria-disabled`, and this puts back any change.
 */
( function () {
	'use strict';

	document.addEventListener( 'change', ( event ) => {
		const input = event.target;

		if ( ! input || input.type !== 'radio' || ! input.dataset.albertLocked ) {
			return;
		}

		const group = document.querySelectorAll(
			'input[type="radio"][name="' + CSS.escape( input.name ) + '"]'
		);

		group.forEach( ( radio ) => {
			// defaultChecked is the value the server rendered, which is the one
			// actually in force — restoring from it means a second attempt
			// cannot drift further from the truth.
			radio.checked = radio.defaultChecked;
		} );
	} );
} )();
