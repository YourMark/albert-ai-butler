/**
 * The notification center and the "Needs your attention" card.
 *
 * The bell toggles the panel, a non-modal disclosure: no focus trap, focus
 * goes back to the bell, and it closes when focus leaves it so it never covers
 * what has focus (WCAG 2.4.11).
 *
 * The cross answers at once: the item gives way to a line with Undo in the
 * card and the panel, the counts drop, and the request follows. If it fails,
 * the item comes back with an error; if the item no longer applies, it goes.
 *
 * A screen that changes what the items depend on, such as an ability's
 * switch, fires `albert:notifications-changed` on the document. The panel then
 * asks the server for its items and redraws them, without a page load.
 *
 * A screen that resolves one item without a reload can instead fire an
 * `albert:notification` event on `document`, detail `{ id, resolved }`: the
 * item hides (or shows again, for `resolved: false`) and the counts follow.
 * An `id` also matches the items whose id starts with it and a colon, such as
 * `skill-updated:<slug>` for every version of that skill's update.
 *
 * @since 1.7.0
 */
( () => {
	'use strict';

	const settings = window.albertNotifications;

	if ( ! settings || ! window.wp?.i18n ) {
		return;
	}

	// Missing where the tab bar is left out, as on a screen with one tab; the
	// card's cross still works without it.
	const panel = document.getElementById( 'albert-notifications' );

	const { __, _n, _x, sprintf } = window.wp.i18n;
	const speak = ( message, politeness = 'polite' ) =>
		window.wp?.a11y?.speak?.( message, politeness );

	const card = document.querySelector( '[data-albert-attention-card]' );
	const bell = document.querySelector( '.albert-bell' );
	const panelTitle = panel?.querySelector( '.albert-notifications__title' );
	const panelList = panel?.querySelector( '.albert-notifications__list' );
	const dismissed = __(
		'Dismissed. Albert shows it again only if something changes.',
		'albert-ai-butler'
	);

	// The same check the empty state draws, for the line left by dismissing.
	const checkIcon =
		'<svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M3.5 8.5 6.5 11.5 12.5 5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>';

	// Items still standing; a dismissed one is a line with Undo now, and a
	// resolved one is hidden.
	const LIVE =
		'.albert-attention__item:not(.albert-attention__item--dismissed)';
	const ITEM = `${ LIVE }:not([hidden])`;
	const itemsIn = ( root ) =>
		root ? [ ...root.querySelectorAll( ITEM ) ] : [];
	const shownIn = ( list ) =>
		[ ...list.children ].filter( ( child ) => ! child.hidden ).length;
	const titleOf = ( row ) =>
		row
			.querySelector( '.albert-attention__heading' )
			?.lastChild?.textContent.trim() || '';
	const copiesOf = ( id ) =>
		[ ...document.querySelectorAll( ITEM ) ].filter(
			( row ) => row.dataset.albertItem === id
		);

	// The cross only works with this script; CSS shows it from here on.
	document.body.classList.add( 'albert-notifications-ready' );

	/* Requests. */

	const post = ( action, nonce, fields = {} ) => {
		const body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', nonce );
		Object.entries( fields ).forEach( ( [ key, value ] ) =>
			body.append( key, value )
		);

		return window
			.fetch( settings.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body,
			} )
			.then( ( response ) =>
				response
					.json()
					.catch( () => ( {} ) )
					.then( ( result ) => ( {
						ok: response.ok && result.success === true,
						code: result?.data?.code || '',
						data: result?.data || {},
					} ) )
			)
			.catch( () => ( { ok: false, code: 'network', data: {} } ) );
	};

	/* Counts, badge and empty states. */

	// Grouped as number_format_i18n() grouped the counts the page loaded with.
	const formatCount = ( count ) =>
		String( count ).replace(
			/\B(?=(\d{3})+(?!\d))/g,
			settings.thousandsSeparator ?? ','
		);

	const countLabel = ( count ) =>
		sprintf(
			/* translators: %s: how many things need attention */
			_n( '%s item', '%s items', count, 'albert-ai-butler' ),
			formatCount( count )
		);

	// "1 problem", "2 warnings", or both, as the bell's name and the refresh say them.
	const countParts = ( problems, warnings ) => {
		const parts = [];

		if ( problems > 0 ) {
			parts.push(
				sprintf(
					/* translators: %s: number of problems */
					_n(
						'%s problem',
						'%s problems',
						problems,
						'albert-ai-butler'
					),
					formatCount( problems )
				)
			);
		}

		if ( warnings > 0 ) {
			parts.push(
				sprintf(
					/* translators: %s: number of warnings */
					_n(
						'%s warning',
						'%s warnings',
						warnings,
						'albert-ai-butler'
					),
					formatCount( warnings )
				)
			);
		}

		return parts;
	};

	const joinParts = ( parts ) =>
		parts.reduce( ( name, part ) =>
			sprintf(
				/* translators: 1: the bell's name so far, 2: what to add, as in "Notifications, 1 problem" */
				_x( '%1$s, %2$s', 'bell label', 'albert-ai-butler' ),
				name,
				part
			)
		);

	const bellLabel = ( problems, warnings ) =>
		joinParts( [
			__( 'Notifications', 'albert-ai-butler' ),
			...countParts( problems, warnings ),
		] );

	const setPill = ( pill, count ) => {
		if ( ! pill ) {
			return;
		}

		pill.hidden = count === 0;
		pill.querySelector( '.albert-attention__count-number' ).textContent =
			formatCount( count );
		pill.querySelector( '.albert-attention__count-text' ).textContent =
			countLabel( count );
	};

	const syncCard = () => {
		const list = card?.querySelector( '.albert-attention__list' );

		if ( ! list ) {
			return;
		}

		// A dismissed line keeps the list, and its heading, until the next page load.
		const isEmpty = shownIn( list ) === 0;

		card.querySelector( '.albert-attention__header' ).hidden = isEmpty;
		card.querySelector( '.albert-attention__empty' ).hidden = ! isEmpty;
		list.hidden = isEmpty;
		card.classList.toggle( 'albert-attention--empty', isEmpty );
		card.setAttribute(
			'aria-labelledby',
			isEmpty ? 'albert-attention-empty-title' : 'albert-attention-title'
		);
		setPill(
			card.querySelector( '.albert-attention__count' ),
			itemsIn( list ).length
		);
	};

	const sync = () => {
		syncCard();

		if ( ! panel ) {
			return;
		}

		const items = itemsIn( panelList );
		const problems = items.filter( ( item ) =>
			item.classList.contains( 'albert-attention__item--urgent' )
		).length;
		const warnings = items.length - problems;

		const shown = shownIn( panelList );
		panelList.hidden = shown === 0;
		panel.querySelector( '.albert-notifications__none' ).hidden = shown > 0;
		setPill(
			panel.querySelector( '.albert-attention__count' ),
			items.length
		);

		let state = 'none';
		if ( problems > 0 ) {
			state = 'problem';
		} else if ( warnings > 0 ) {
			state = 'warning';
		}

		const badge = bell?.querySelector( '.albert-bell__badge' );
		if ( badge ) {
			badge.hidden = state === 'none';
			badge.className = `albert-bell__badge albert-bell__badge--${ state }`;
			badge.textContent = formatCount( items.length );
		}

		bell?.setAttribute( 'aria-label', bellLabel( problems, warnings ) );
	};

	/* Open and close. */

	if ( panel ) {
		const setExpanded = ( expanded ) =>
			bell?.setAttribute( 'aria-expanded', String( expanded ) );

		// The panel starts at the bell. Where that would pass the viewport's end,
		// its end goes 12px inside that edge instead, in either direction.
		const place = () => {
			const viewport = document.documentElement.clientWidth;

			// 100vw in the stylesheet counts a classic scrollbar; this does not.
			panel.style.maxInlineSize = `${ viewport - 24 }px`;
			panel.style.removeProperty( 'inset-inline-start' );

			const box = panel.getBoundingClientRect();
			const overflow =
				window.getComputedStyle( panel ).direction === 'rtl'
					? 12 - box.left
					: box.right - ( viewport - 12 );

			if ( overflow > 0 ) {
				panel.style.insetInlineStart = `${ -overflow }px`;
			}
		};

		window.addEventListener( 'resize', () => panel.hidden || place() );

		const open = () => {
			panel.hidden = false;
			place();
			setExpanded( true );
			panelTitle.focus();
		};

		const close = ( returnFocus = true ) => {
			if ( panel.hidden ) {
				return;
			}

			panel.hidden = true;
			setExpanded( false );

			if ( returnFocus ) {
				bell?.focus();
			}
		};

		if ( bell ) {
			bell.hidden = false;
			bell.addEventListener( 'click', () =>
				panel.hidden ? open() : close()
			);
		}

		panel
			.querySelector( '.albert-notifications__close' )
			?.addEventListener( 'click', () => close() );

		document.addEventListener( 'keydown', ( event ) => {
			if ( event.key === 'Escape' && ! panel.hidden ) {
				close();
			}
		} );

		document.addEventListener( 'click', ( event ) => {
			if (
				panel.hidden ||
				panel.contains( event.target ) ||
				bell?.contains( event.target )
			) {
				return;
			}

			// Clicking another control or field moves focus there; leave it be.
			close(
				! event.target.closest( 'a, button, input, select, textarea' )
			);
		} );

		// Tabbing out closes the panel, from the bell too. No relatedTarget means
		// focus went nowhere, as when the focused row is replaced, and that must
		// not close it.
		[ panel, bell ].forEach( ( element ) =>
			element?.addEventListener( 'focusout', ( event ) => {
				const to = event.relatedTarget;

				if ( to && ! panel.contains( to ) && ! bell?.contains( to ) ) {
					close( false );
				}
			} )
		);
	}

	/* Dismiss, and Undo. */

	const cardHeading = () =>
		card?.querySelector(
			card.querySelector( '.albert-attention__list' )?.children.length
				? '#albert-attention-title'
				: '#albert-attention-empty-title'
		);

	const showError = ( row, message ) => {
		let error = row.querySelector( '.albert-attention__error' );

		if ( ! error ) {
			error = document.createElement( 'p' );
			error.className = 'albert-attention__error';
			row.querySelector( '.albert-attention__body' ).append( error );
		}

		error.textContent = message;
		speak( message, 'assertive' );
	};

	/**
	 * The line that stands where a dismissed item stood: check, sentence, Undo.
	 *
	 * @param {string} id    Item id.
	 * @param {string} title Item title, for the Undo button's name.
	 * @return {HTMLLIElement} The row.
	 */
	const dismissedLine = ( id, title ) => {
		const row = document.createElement( 'li' );
		row.className =
			'albert-attention__item albert-attention__item--dismissed';
		row.dataset.albertItem = id;

		const icon = document.createElement( 'span' );
		icon.className = 'albert-attention__icon';
		icon.innerHTML = checkIcon;

		const line = document.createElement( 'div' );
		line.className = 'albert-attention__dismissed';

		const text = document.createElement( 'p' );
		text.textContent = dismissed;

		const button = document.createElement( 'button' );
		button.type = 'button';
		button.className =
			'button-link albert-attention__quiet albert-attention__undo';
		button.dataset.albertUndo = id;
		button.textContent = __( 'Undo', 'albert-ai-butler' );
		button.setAttribute(
			'aria-label',
			/* translators: %s: the title of the dismissed item */
			sprintf( __( 'Undo: %s', 'albert-ai-butler' ), title )
		);

		line.append( text, button );
		row.append( icon, line );
		return row;
	};

	// Per item id: its rows, the lines standing in for them, and the pending request.
	const pending = new Map();

	// What screens said with `albert:notification`, as `id => resolved`. A
	// dismissed row is out of the page then, so it learns it when put back.
	const resolvedIds = new Map();
	const isResolved = ( itemId ) =>
		[ ...resolvedIds ].some(
			( [ id, resolved ] ) =>
				resolved && ( itemId === id || itemId.startsWith( `${ id }:` ) )
		);

	// Rows and their lines pair up by index; a row put back stands where its line stood.
	const putBack = ( rows, lines ) =>
		lines.forEach( ( line, index ) => {
			if ( line.isConnected ) {
				rows[ index ].hidden = isResolved(
					rows[ index ].dataset.albertItem
				);
				line.replaceWith( rows[ index ] );
			}
		} );

	const dismiss = ( row, button ) => {
		const id = button.dataset.albertDismiss;
		const list = row.parentNode;
		const title = titleOf( row );
		const rows = copiesOf( id );
		const lines = rows.map( () => dismissedLine( id, title ) );

		row.querySelector( '.albert-attention__error' )?.remove();
		rows.forEach( ( copy, index ) => copy.replaceWith( lines[ index ] ) );
		sync();
		lines[ rows.indexOf( row ) ].querySelector( 'button' ).focus();
		speak( dismissed );

		const request = post( settings.dismissAction, settings.dismissNonce, {
			id,
		} ).then( ( result ) => {
			if ( result.ok ) {
				return true;
			}

			const hadFocus = lines.some( ( line ) =>
				line.contains( line.ownerDocument.activeElement )
			);
			pending.delete( id );

			if ( result.code === 'gone' ) {
				// Fixed or changed since the page loaded: nothing to take back.
				lines.forEach( ( line ) => line.remove() );
				sync();
				if ( hadFocus ) {
					( panel?.contains( list )
						? panelTitle
						: cardHeading()
					)?.focus();
				}
				speak( __( 'This no longer applies.', 'albert-ai-butler' ) );
				return false;
			}

			putBack( rows, lines );
			sync();
			button.focus();
			showError(
				row,
				__(
					'This could not be dismissed. Try again.',
					'albert-ai-butler'
				)
			);
			return false;
		} );

		pending.set( id, { rows, lines, request } );
	};

	const undo = async ( own, button ) => {
		const id = button.dataset.albertUndo;
		const entry = pending.get( id );

		if ( ! entry ) {
			return;
		}

		button.disabled = true;

		// Undo waits for the dismissal itself, so the two requests cannot cross.
		// A dismissal that failed has put the item back and said so already.
		if ( ! ( await entry.request ) ) {
			return;
		}

		const result = await post( settings.undoAction, settings.undoNonce, {
			id,
		} );

		if ( ! result.ok ) {
			button.disabled = false;
			button.focus();
			speak(
				__(
					'This could not be undone. Try again.',
					'albert-ai-butler'
				),
				'assertive'
			);
			return;
		}

		const list = own.parentNode;

		pending.delete( id );
		putBack( entry.rows, entry.lines );
		sync();

		const row =
			entry.rows.find( ( copy ) => copy.parentNode === list ) ||
			entry.rows[ 0 ];

		if ( row.hidden ) {
			// Resolved while it was dismissed: there is nothing to show again.
			( panel?.contains( list ) ? panelTitle : cardHeading() )?.focus();
		} else {
			row.querySelector( '[data-albert-dismiss]' )?.focus();
		}
		speak( __( 'Restored.', 'albert-ai-butler' ) );
	};

	document.addEventListener( 'click', ( event ) => {
		const cross = event.target.closest( '[data-albert-dismiss]' );
		const row = cross?.closest( '.albert-attention__item' );

		if ( row ) {
			dismiss( row, cross );
			return;
		}

		const undoButton = event.target.closest( '[data-albert-undo]' );

		if ( undoButton && ! undoButton.disabled ) {
			undo(
				undoButton.closest( '.albert-attention__item--dismissed' ),
				undoButton
			);
		}
	} );

	/* Refresh, after another screen changed what the items depend on. */

	const counted = () => {
		const items = itemsIn( panelList );
		const problems = items.filter( ( item ) =>
			item.classList.contains( 'albert-attention__item--urgent' )
		).length;

		return [ problems, items.length - problems ];
	};

	// What a reader would notice: which item, and what it says.
	const contentOfRow = ( row ) =>
		`${ row.dataset.albertItem }|${ titleOf( row ) }|${
			row.querySelector( '.albert-attention__detail' )?.textContent || ''
		}`;
	const contentOf = ( rows ) => rows.map( contentOfRow ).join( '\n' );

	/**
	 * Put the server's items in the panel, keeping focus and the lines with Undo.
	 *
	 * Focus on a row that stays goes to the same control in its new copy; on a
	 * row that went, to the row now in its place, else the panel's heading.
	 *
	 * @param {string} html The panel's items, as the server renders them.
	 */
	const redraw = ( html ) => {
		const template = document.createElement( 'template' );
		template.innerHTML = html;
		const fresh = [
			...template.content.querySelectorAll( '.albert-attention__item' ),
		];

		const before = itemsIn( panelList ).map( contentOfRow );

		if ( contentOf( fresh ) === before.join( '\n' ) ) {
			return;
		}

		// New or reworded items are read out; one that only went is in the counts.
		const news = fresh
			.filter( ( row ) => ! before.includes( contentOfRow( row ) ) )
			.map( titleOf );

		const active = panelList.ownerDocument.activeElement;
		const focusRow = panelList.contains( active )
			? active.closest( '.albert-attention__item' )
			: null;
		const focusIndex = focusRow
			? [ ...panelList.children ].indexOf( focusRow )
			: -1;
		const focusKind = active?.matches( '[data-albert-dismiss]' )
			? '[data-albert-dismiss]'
			: 'a, button';
		const ids = fresh.map( ( row ) => row.dataset.albertItem );
		const lines = [
			...panelList.querySelectorAll( '.albert-attention__item--ignored' ),
		].filter( ( row ) => ! ids.includes( row.dataset.albertItem ) );

		panelList.replaceChildren( ...fresh, ...lines );
		sync();

		if ( focusRow && ! focusRow.isConnected ) {
			const same = fresh.find(
				( row ) =>
					row.dataset.albertItem === focusRow.dataset.albertItem
			);
			const next = same
				? null
				: panelList.children[ focusIndex ] ||
				  panelList.children[ focusIndex - 1 ];
			(
				same?.querySelector( focusKind ) ||
				next?.querySelector( 'a, button' ) ||
				panelTitle
			).focus();
		}

		const [ problems, warnings ] = counted();
		speak(
			[
				problems + warnings > 0
					? sprintf(
							/* translators: %s: what the panel lists now, as in "1 problem, 2 warnings" */
							__(
								'Notifications updated: %s.',
								'albert-ai-butler'
							),
							joinParts( countParts( problems, warnings ) )
					  )
					: __(
							'Notifications updated: nothing needs your attention.',
							'albert-ai-butler'
					  ),
				...news.map( ( title ) => `${ title }.` ),
			].join( ' ' )
		);
	};

	// One request at a time; changes made meanwhile ask once more after it.
	let refreshing = null;
	let again = false;

	const refresh = () => {
		if ( refreshing ) {
			again = true;
			return refreshing;
		}

		refreshing = post( settings.refreshAction, settings.refreshNonce )
			.then( ( result ) => {
				if ( result.ok && typeof result.data.html === 'string' ) {
					redraw( result.data.html );
				}
			} )
			.finally( () => {
				refreshing = null;
				if ( again ) {
					again = false;
					refresh();
				}
			} );

		return refreshing;
	};

	document.addEventListener( 'albert:notifications-changed', refresh );

	document.addEventListener( 'albert:notification', ( event ) => {
		const { id, resolved = true } = event.detail || {};

		if ( ! id ) {
			return;
		}

		resolvedIds.set( id, !! resolved );

		const rows = [ ...document.querySelectorAll( LIVE ) ].filter(
			( row ) =>
				row.dataset.albertItem === id ||
				row.dataset.albertItem.startsWith( `${ id }:` )
		);

		if ( rows.length === 0 ) {
			return;
		}

		const hadFocus = rows.some( ( row ) =>
			row.contains( row.ownerDocument.activeElement )
		);
		rows.forEach( ( row ) => ( row.hidden = !! resolved ) );
		sync();

		if ( hadFocus && resolved && panel && ! panel.hidden ) {
			panelTitle.focus();
		}
	} );

	sync();
} )();
