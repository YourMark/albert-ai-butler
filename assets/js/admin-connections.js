/**
 * Albert → Connections.
 *
 * Five modules, all of which no-op when their markup is absent, because this
 * file also loads on the Dashboard for the shared allowed-users picker:
 *
 *   - ConnectionList: filter and selection mode.
 *   - ConnectionNaming: the inline "+ Name this connection" / "Edit" editor.
 *   - AllowedUserFilter: filter the allowed-users list already on screen.
 *   - AllowedUserRemoval: removing an allowed user in the background.
 *   - UserPicker: the "who may approve an assistant" modal, opened from the
 *     Connections screen and from the Dashboard onboarding checklist.
 *
 * Everything else on the screen is server-rendered HTML plus the shared
 * clipboard helpers in admin-settings.js, and the setup accordion is a native
 * <details> so it needs no script at all.
 *
 * @package Albert
 * @since   1.4.0
 */

( function () {
	'use strict';

	const config = window.albertConnections || {};
	const i18n = config.i18n || {};
	const DEBOUNCE_MS = 250;
	// "5 or 10" was the ask; 10 gives a fuller list without turning the dialog
	// into a second Users screen.
	const DEFAULT_SUGGESTION_COUNT = 10;

	/**
	 * Fill %s / %d / %1$s style placeholders, in order.
	 *
	 * @param {string} template The translated string.
	 * @param {...*}   values   The values to substitute.
	 * @return {string} The filled string.
	 */
	function format( template, ...values ) {
		let index = 0;

		return String( template || '' ).replace(
			/%(\d+\$)?[sd]/g,
			( match, position ) => {
				if ( position ) {
					return String( values[ parseInt( position, 10 ) - 1 ] );
				}

				return String( values[ index++ ] );
			}
		);
	}

	/**
	 * The connected-assistants list: filtering and selection mode.
	 *
	 * Selection is kept as a set of client ids rather than as checkbox state,
	 * since a row leaving the current filter must also leave the selection:
	 * tracking a Set makes that a lookup rather than a re-scan of the DOM.
	 */
	const ConnectionList = {
		init() {
			this.root = document.querySelector( '[data-albert-connections]' );

			if ( ! this.root ) {
				return;
			}

			this.filter = this.root.querySelector( '[data-albert-filter]' );
			this.selectToggle = this.root.querySelector(
				'[data-albert-select-toggle]'
			);
			this.bulkBar = this.root.querySelector( '[data-albert-bulkbar]' );
			this.bulkAll = this.root.querySelector( '[data-albert-bulk-all]' );
			this.bulkCount = this.root.querySelector(
				'[data-albert-bulk-count]'
			);
			this.selectFiltered = this.root.querySelector(
				'[data-albert-select-filtered]'
			);
			this.bulkRevoke = this.root.querySelector(
				'[data-albert-bulk-revoke]'
			);
			this.done = this.root.querySelector( '[data-albert-select-done]' );
			this.status = this.root.querySelector(
				'[data-albert-selection-status]'
			);
			this.bulkForm = this.root.querySelector(
				'[data-albert-bulk-form]'
			);

			this.selected = new Set();
			this.selectMode = false;

			this.bind();
			this.update();
		},

		bind() {
			if ( this.filter ) {
				this.filter.addEventListener( 'input', () =>
					this.applyFilter()
				);
			}

			if ( this.selectToggle ) {
				this.selectToggle.addEventListener( 'click', () =>
					this.setSelectMode( ! this.selectMode )
				);
			}

			if ( this.done ) {
				this.done.addEventListener( 'click', () =>
					this.setSelectMode( false )
				);
			}

			if ( this.bulkAll ) {
				this.bulkAll.addEventListener( 'change', () => {
					const rows = this.filteredRows();
					const shouldSelect = this.bulkAll.checked;

					rows.forEach( ( row ) => {
						this.setRowSelected(
							row.dataset.clientId,
							shouldSelect
						);
					} );

					this.update();
				} );
			}

			if ( this.selectFiltered ) {
				this.selectFiltered.addEventListener( 'click', () => {
					this.filteredRows().forEach( ( row ) => {
						this.setRowSelected( row.dataset.clientId, true );
					} );

					this.update();
				} );
			}

			this.root.addEventListener( 'change', ( e ) => {
				const check = e.target.closest( '[data-albert-row-check]' );

				if ( ! check ) {
					return;
				}

				this.setRowSelected( check.value, check.checked );
				this.update();
			} );

			if ( this.bulkForm && this.bulkRevoke ) {
				this.bulkForm.addEventListener( 'submit', ( e ) => {
					const message =
						this.bulkRevoke.dataset.albertConfirm || '';

					if ( message && ! window.confirm( message ) ) {
						e.preventDefault();
					}
				} );
			}
		},

		/** Every row element on the list. */
		allRows() {
			return Array.from(
				this.root.querySelectorAll( '[data-albert-row]' )
			);
		},

		/** The rows currently on screen that match the filter. */
		filteredRows() {
			return this.allRows().filter( ( row ) => ! row.hidden );
		},

		/**
		 * Narrow the rows to the typed term.
		 *
		 * A row that leaves the filter also leaves the selection. Otherwise
		 * "Revoke selected" would act on connections nobody can see, which is
		 * the one thing a destructive bulk action must never do.
		 */
		applyFilter() {
			const term = ( this.filter.value || '' ).trim().toLowerCase();

			this.allRows().forEach( ( row ) => {
				const haystack = row.dataset.search || '';
				const matches = term === '' || haystack.indexOf( term ) !== -1;

				row.hidden = ! matches;

				if ( ! matches && this.selected.has( row.dataset.clientId ) ) {
					this.setRowSelected( row.dataset.clientId, false );
				}
			} );

			this.update();
		},

		setRowSelected( clientId, selected ) {
			if ( ! clientId ) {
				return;
			}

			if ( selected ) {
				this.selected.add( clientId );
			} else {
				this.selected.delete( clientId );
			}
		},

		setSelectMode( on ) {
			this.selectMode = on;

			if ( ! on ) {
				this.selected.clear();
			}

			this.allRows().forEach( ( row ) => {
				const check = row.querySelector( '[data-albert-row-check]' );

				if ( check ) {
					check.disabled = ! on;
				}
			} );

			if ( this.bulkBar ) {
				this.bulkBar.hidden = ! on;
			}

			if ( this.selectToggle ) {
				this.selectToggle.setAttribute(
					'aria-pressed',
					on ? 'true' : 'false'
				);
			}

			this.say(
				on
					? i18n.selectModeOn || 'Selection mode on, nothing selected'
					: i18n.selectModeOff || 'Selection mode off'
			);

			this.update( true );
		},

		/**
		 * Push the selection back onto the checkboxes and the bulk bar.
		 *
		 * @param {boolean} [quiet] Skip the live-region announcement.
		 */
		update( quiet ) {
			const rows = this.filteredRows();
			const count = this.selected.size;

			this.allRows().forEach( ( row ) => {
				const check = row.querySelector( '[data-albert-row-check]' );

				if ( check ) {
					check.checked = this.selected.has( row.dataset.clientId );
				}
			} );

			const visibleIds = new Set(
				rows.map( ( row ) => row.dataset.clientId )
			);
			let selectedVisible = 0;

			visibleIds.forEach( ( id ) => {
				if ( this.selected.has( id ) ) {
					selectedVisible += 1;
				}
			} );

			if ( this.bulkAll ) {
				const all =
					visibleIds.size > 0 && selectedVisible === visibleIds.size;

				this.bulkAll.checked = all;
				// `indeterminate` is a property with no HTML attribute behind
				// it, so it can only be set here.
				this.bulkAll.indeterminate =
					! all && selectedVisible > 0;
			}

			if ( this.bulkCount ) {
				this.bulkCount.textContent =
					count === 0
						? i18n.selectedNone || 'Nothing selected'
						: format( i18n.selectedCount || '%d selected', count );
			}

			if ( this.selectFiltered ) {
				this.selectFiltered.textContent = format(
					i18n.selectAllFiltered ||
						'Select all %d that match this filter',
					visibleIds.size
				);
			}

			if ( this.bulkRevoke ) {
				this.bulkRevoke.disabled = count === 0;
			}

			if ( ! quiet && this.selectMode ) {
				this.say(
					format(
						i18n.selectionStatus || '%1$d of %2$d selected',
						count,
						visibleIds.size
					)
				);
			}
		},

		say( message ) {
			if ( this.status ) {
				this.status.textContent = message;
			}
		},
	};

	/**
	 * The inline "+ Name this connection" / "Edit" editor.
	 *
	 * The trigger and the form occupy the same slots in the row's flex layout,
	 * so opening the editor swaps the title text for an input in place rather
	 * than unfolding a block underneath it. Delegated on `document` rather than
	 * scoped to a root element: every row carries its own trigger, form and
	 * cancel button, and there is nothing else to look up once first.
	 */
	const ConnectionNaming = {
		init() {
			document.addEventListener( 'click', ( e ) => {
				const trigger = e.target.closest(
					'[data-albert-naming-trigger]'
				);

				if ( trigger ) {
					this.open( trigger.closest( '[data-albert-row]' ) );
					return;
				}

				const cancel = e.target.closest(
					'[data-albert-naming-cancel]'
				);

				if ( cancel ) {
					e.preventDefault();
					this.close( cancel.closest( '[data-albert-row]' ) );
				}
			} );

			document.addEventListener( 'keydown', ( e ) => {
				if ( e.key !== 'Escape' ) {
					return;
				}

				const form = e.target.closest(
					'[data-albert-naming-form]'
				);

				if ( form ) {
					this.close( form.closest( '[data-albert-row]' ) );
				}
			} );
		},

		open( row ) {
			if ( ! row ) {
				return;
			}

			const form = row.querySelector( '[data-albert-naming-form]' );
			const input = row.querySelector( '[data-albert-naming-input]' );

			row.querySelectorAll( '[data-albert-naming-display]' ).forEach(
				( el ) => {
					el.hidden = true;
				}
			);

			if ( form ) {
				form.hidden = false;
			}

			if ( input ) {
				input.focus();
				input.select();
			}
		},

		close( row ) {
			if ( ! row ) {
				return;
			}

			const form = row.querySelector( '[data-albert-naming-form]' );
			const input = row.querySelector( '[data-albert-naming-input]' );
			const trigger = row.querySelector(
				'[data-albert-naming-trigger]'
			);

			if ( input ) {
				input.value = input.defaultValue;
			}

			if ( form ) {
				form.hidden = true;
			}

			row.querySelectorAll( '[data-albert-naming-display]' ).forEach(
				( el ) => {
					el.hidden = false;
				}
			);

			if ( trigger ) {
				trigger.focus();
			}
		},
	};

	/**
	 * The filter over the allowed-users list.
	 *
	 * It narrows what is already on the screen. Finding somebody who is *not*
	 * on it is the picker's job, and the two are deliberately different
	 * controls in different places.
	 */
	const AllowedUserFilter = {
		init() {
			this.input = document.querySelector( '[data-albert-user-filter]' );

			if ( ! this.input ) {
				return;
			}

			this.refresh();

			this.input.addEventListener( 'input', () => this.apply() );
		},

		/**
		 * Re-read the row list from the DOM. Needed after the picker inserts
		 * new rows: the set captured at `init()` would otherwise not include
		 * them, and they'd never be hidden by a later filter term.
		 */
		refresh() {
			if ( ! this.input ) {
				return;
			}

			this.rows = Array.from(
				document.querySelectorAll( '[data-albert-user-row]' )
			);

			this.apply();
		},

		apply() {
			if ( ! this.input ) {
				return;
			}

			const term = ( this.input.value || '' ).trim().toLowerCase();

			this.rows.forEach( ( row ) => {
				const haystack = row.dataset.search || '';
				row.hidden = term !== '' && haystack.indexOf( term ) === -1;
			} );
		},
	};

	/**
	 * Removing an allowed user, without leaving the page.
	 *
	 * Unlike naming a connection or adding a user, this can change the
	 * Connected assistants card too: removing someone revokes every token
	 * they hold, on every client, so the response carries a fresh copy of
	 * both cards rather than just the one the "Remove" link lives on.
	 */
	const AllowedUserRemoval = {
		init() {
			document.addEventListener( 'click', ( e ) => {
				const link = e.target.closest( '[data-albert-remove-user]' );

				if ( link ) {
					e.preventDefault();
					this.remove( link );
				}
			} );
		},

		async remove( link ) {
			const message = link.dataset.albertConfirm || '';

			if ( message && ! window.confirm( message ) ) {
				return;
			}

			let payload;

			try {
				const response = await fetch( link.href, {
					credentials: 'same-origin',
					headers: { 'X-Requested-With': 'XMLHttpRequest' },
				} );

				payload = await response.json();
			} catch ( error ) {
				// The confirm already happened; finish the same way this
				// link always worked rather than leaving the click stuck.
				window.location.href = link.href;
				return;
			}

			if ( ! payload || ! payload.success ) {
				window.location.href = link.href;
				return;
			}

			this.apply( payload.data || {} );
		},

		apply( data ) {
			const usersTarget = document.querySelector(
				'[data-albert-userlist-body]'
			);

			if ( usersTarget && typeof data.usersBodyHtml === 'string' ) {
				usersTarget.innerHTML = data.usersBodyHtml;
			}

			// Keep the picker's "already allowed" set in sync: without this, a
			// user removed here still shows as already-allowed if the picker is
			// reopened in the same page load, since that set is otherwise only
			// ever added to (see UserPicker.applyAdd()).
			if ( UserPicker.allowed && data.removedId !== undefined ) {
				UserPicker.allowed.delete( Number( data.removedId ) );
			}

			AllowedUserFilter.refresh();

			const connectionsTarget = document.querySelector(
				'[data-albert-connections-body]'
			);

			if (
				connectionsTarget &&
				typeof data.connectionsHtml === 'string'
			) {
				connectionsTarget.innerHTML = data.connectionsHtml;
			}

			const countTarget = document.querySelector(
				'[data-albert-connections-count]'
			);

			if ( countTarget && typeof data.connectionsCountHtml === 'string' ) {
				countTarget.innerHTML = data.connectionsCountHtml;
			}

			const disconnectAll = document.querySelector(
				'[data-albert-disconnect-all]'
			);

			if ( disconnectAll ) {
				disconnectAll.hidden = ! data.hasConnections;
			}

			// A revoked connection's row, and any selection it was part of,
			// no longer exists; recompute rather than leave the bulk bar
			// showing a stale count.
			ConnectionList.update( true );

			if ( window.Albert && window.Albert.liveRegion ) {
				window.Albert.liveRegion.announce( data.message || '' );
			}
		},
	};

	/**
	 * The allowed-users picker.
	 *
	 * Queries core's own /wp/v2/users route rather than one of Albert's,
	 * because core already has one and a second endpoint answering the same
	 * question is a second thing to keep permission-correct.
	 */
	const UserPicker = {
		init() {
			this.dialog = document.querySelector( '[data-albert-userpicker]' );

			if ( ! this.dialog ) {
				return;
			}

			this.form = this.dialog.querySelector( 'form' );
			this.search = this.dialog.querySelector(
				'[data-albert-picker-search]'
			);
			this.chips = this.dialog.querySelector(
				'[data-albert-picker-chips]'
			);
			this.count = this.dialog.querySelector(
				'[data-albert-picker-count]'
			);
			this.selectedCount = this.dialog.querySelector(
				'[data-albert-picker-selected-count]'
			);
			this.results = this.dialog.querySelector(
				'[data-albert-picker-results]'
			);
			this.ids = this.dialog.querySelector( '[data-albert-picker-ids]' );
			this.confirm = this.dialog.querySelector(
				'[data-albert-picker-confirm]'
			);

			this.chosen = new Map();
			this.allowed = new Set(
				( config.allowed || [] ).map( ( id ) => Number( id ) )
			);
			this.timer = null;
			this.requestId = 0;
			this.opener = null;

			document.addEventListener( 'click', ( e ) => {
				const opener = e.target.closest(
					'[data-albert-open-userpicker]'
				);

				if ( opener ) {
					e.preventDefault();
					this.open( opener );
					return;
				}

				if ( e.target.closest( '[data-albert-picker-close]' ) ) {
					e.preventDefault();
					this.dialog.close();
				}
			} );

			this.dialog.addEventListener( 'click', ( e ) => {
				if ( e.target === this.dialog ) {
					this.dialog.close();
				}
			} );

			// A native dialog traps focus while it is open but does not put
			// focus back when it closes.
			this.dialog.addEventListener( 'close', () => {
				if ( this.opener && document.contains( this.opener ) ) {
					this.opener.focus();
				}

				this.opener = null;
			} );

			if ( this.search ) {
				this.search.addEventListener( 'input', () => this.onInput() );
			}

			if ( this.results ) {
				this.results.addEventListener( 'change', ( e ) => {
					const check = e.target.closest(
						'[data-albert-picker-check]'
					);

					if ( check ) {
						this.toggle( check );
					}
				} );
			}

			if ( this.chips ) {
				this.chips.addEventListener( 'click', ( e ) => {
					const remove = e.target.closest( '.albert-chip__remove' );

					if ( remove ) {
						e.preventDefault();
						this.deselect( remove.dataset.userId );
					}
				} );
			}

			if ( this.form ) {
				this.form.addEventListener( 'submit', ( e ) =>
					this.onSubmit( e )
				);
			}
		},

		/**
		 * Open the dialog already showing its default suggestions, rather
		 * than opening empty and popping them in a moment later: the second
		 * render was a visible reflow every single time, not just on a slow
		 * connection. `this.opening` guards against a second click landing
		 * mid-fetch and calling `showModal()` on a dialog that is already
		 * open (which throws).
		 *
		 * @param {HTMLElement} opener The button that opened the dialog.
		 */
		async open( opener ) {
			if ( this.opening ) {
				return;
			}

			this.opening = true;
			this.opener = opener;

			if ( opener ) {
				opener.disabled = true;
			}

			this.chosen.clear();
			this.renderChips();

			if ( this.search ) {
				this.search.value = '';
			}

			await this.loadDefaults();

			this.opening = false;

			if ( opener ) {
				opener.disabled = false;
			}

			this.dialog.showModal();

			if ( this.search ) {
				this.search.focus();
			}
		},

		onInput() {
			const term = ( this.search.value || '' ).trim();

			window.clearTimeout( this.timer );

			if ( term === '' ) {
				this.loadDefaults();
				return;
			}

			// Two characters before searching, except for a user ID: ids start
			// at 1, and refusing to look up "1" would break searching by id on
			// every site with fewer than ten users.
			const isId = /^\d+$/.test( term );

			if ( term.length < 2 && ! isId ) {
				this.renderResults( [] );
				this.setCount( i18n.prompt || '' );
				return;
			}

			this.setCount( i18n.searching || '' );
			this.timer = window.setTimeout( () => this.query( term ), DEBOUNCE_MS );
		},

		/**
		 * Fetch a page of users from core's own route.
		 *
		 * `search_columns[]` is passed explicitly whenever `params.search` is
		 * set. Left to itself WP_User_Query picks columns from what the term
		 * *looks like* (a term with an "@" searches email only, a numeric term
		 * searches login and ID only), so the same person is found or not found
		 * depending on how you typed their name.
		 *
		 * @param {Object} params search/include/orderby/order/roles/capability/per_page.
		 * @return {Promise<{users: Array, total: number}>} One page of users, and how many match in all.
		 */
		async fetchUsers( params ) {
			const query = new URLSearchParams();

			query.set( 'per_page', String( params.per_page || 20 ) );
			query.set( 'context', config.context || 'edit' );
			query.set( '_fields', 'id,name,email,roles' );

			if ( params.search ) {
				query.set( 'search', params.search );

				[ 'name', 'username', 'email', 'id' ].forEach( ( column ) => {
					query.append( 'search_columns[]', column );
				} );
			}

			if ( params.include ) {
				query.append( 'include[]', params.include );
			}

			if ( params.orderby ) {
				query.set( 'orderby', params.orderby );
			}

			if ( params.order ) {
				query.set( 'order', params.order );
			}

			( params.roles || [] ).forEach( ( role ) => {
				query.append( 'roles[]', role );
			} );

			const capability = params.capability || config.capability;

			if ( capability ) {
				query.append( 'capabilities[]', capability );
			}

			const response = await fetch(
				config.usersUrl + '?' + query.toString(),
				{
					credentials: 'same-origin',
					headers: { 'X-WP-Nonce': config.nonce },
				}
			);

			if ( ! response.ok ) {
				const error = new Error( 'HTTP ' + response.status );
				error.status = response.status;
				error.code = (
					await response.json().catch( () => ( {} ) )
				).code;
				throw error;
			}

			const body = await response.json();
			const users = Array.isArray( body ) ? body : [];

			return {
				users,
				total: Math.max(
					Number( response.headers.get( 'X-WP-Total' ) ) || 0,
					users.length
				),
			};
		},

		/**
		 * The message for a failed fetch.
		 *
		 * A 401, 403 or 404 does not go away on reload: something on the site
		 * (often a security plugin hiding users from the REST API) blocks or
		 * removes the route for administrators too. An expired nonce or session
		 * does, so those keep the reload message. A role without list_users
		 * gets its own message, since no plugin is involved there.
		 *
		 * @param {Error} error The error fetchUsers() threw.
		 * @return {string} The message to show.
		 */
		failureMessage( error ) {
			const roleCannotList = [
				'rest_user_cannot_view',
				'rest_forbidden_context',
			];
			const reloadFixes = [
				'rest_cookie_invalid_nonce',
				'rest_not_logged_in',
			];

			if ( roleCannotList.includes( error.code ) ) {
				return i18n.roleCannotList || '';
			}

			if (
				[ 401, 403, 404 ].includes( error.status ) &&
				! reloadFixes.includes( error.code )
			) {
				return i18n.blocked || '';
			}

			return i18n.failed || '';
		},

		/**
		 * Search core's users route for the typed term.
		 *
		 * @param {string} term The search term.
		 */
		async query( term ) {
			const id = ++this.requestId;
			let users;
			let total;

			try {
				const searches = [
					this.fetchUsers( { search: term, per_page: 20 } ),
				];

				// A short number also matches many names and addresses, so the
				// person with that ID could fall outside the page.
				if ( /^[1-9]\d*$/.test( term ) ) {
					searches.push(
						// Without it the search still stands.
						this.fetchUsers( { include: term, per_page: 1 } ).catch(
							() => null
						)
					);
				}

				const [ matches, byId ] = await Promise.all( searches );

				total = matches.total;
				users = matches.users;

				if ( byId && byId.users.length ) {
					const found = byId.users[ 0 ];

					users = [
						found,
						...users.filter( ( user ) => user.id !== found.id ),
					].slice( 0, 20 );
				}
			} catch ( error ) {
				if ( id === this.requestId ) {
					this.renderResults( [] );
					this.setCount( this.failureMessage( error ) );
				}

				return;
			}

			// A slower earlier request must not overwrite a faster later one.
			if ( id !== this.requestId ) {
				return;
			}

			this.renderResults( users );

			if ( ! users.length ) {
				this.setCount( i18n.noResults || '' );
			} else if ( users.length === 1 ) {
				this.setCount( format( i18n.matchesOne || '', term ) );
			} else if ( total > users.length ) {
				this.setCount(
					format(
						i18n.matchesFirst || '',
						users.length,
						total,
						term
					)
				);
			} else {
				this.setCount( format( i18n.matchesMany || '', users.length, term ) );
			}
		},

		/**
		 * Suggest some people before anybody has typed anything.
		 *
		 * Administrators first (the likeliest people to approve an assistant),
		 * then alphabetically among people who can edit content, so a shop does
		 * not suggest its customers. Anyone already allowed is left out: showing
		 * them here would just be "Already allowed" badges crowding out the
		 * people actually worth suggesting.
		 */
		async loadDefaults() {
			const id = ++this.requestId;

			this.renderResults( [] );
			this.setCount( i18n.loadingDefaults || '' );

			let admins;
			let rest;

			try {
				// In parallel, not admins-then-rest: since open() now awaits
				// this before showing the dialog at all, two sequential
				// round trips would mean twice the delay before anything
				// appears. The REST route's `orderby` enum has no
				// `display_name`; its `name` value is what maps to that
				// column server-side.
				[ admins, rest ] = await Promise.all( [
					this.fetchUsers( {
						roles: [ 'administrator' ],
						per_page: DEFAULT_SUGGESTION_COUNT,
						orderby: 'name',
						order: 'asc',
					} ),
					this.fetchUsers( {
						capability: config.suggestCapability,
						per_page: DEFAULT_SUGGESTION_COUNT,
						orderby: 'name',
						order: 'asc',
					} ),
				] );
			} catch ( error ) {
				if ( id === this.requestId ) {
					this.renderResults( [] );
					this.setCount( this.failureMessage( error ) );
				}

				return;
			}

			if ( id !== this.requestId ) {
				return;
			}

			const seenIds = new Set(
				admins.users.map( ( user ) => Number( user.id ) )
			);
			const suggestions = admins.users
				.concat(
					rest.users.filter( ( user ) => ! seenIds.has( Number( user.id ) ) )
				)
				.filter( ( user ) => ! this.allowed.has( Number( user.id ) ) )
				.slice( 0, DEFAULT_SUGGESTION_COUNT );

			this.renderResults( suggestions );

			if ( ! suggestions.length ) {
				this.setCount( i18n.defaultSuggestionsEmpty || '' );
			} else if ( suggestions.length === 1 ) {
				this.setCount( i18n.defaultSuggestionOne || '' );
			} else {
				this.setCount(
					format( i18n.defaultSuggestionsMany || '', suggestions.length )
				);
			}
		},

		/**
		 * The one string a result row shows: everything searchable, in order.
		 *
		 * @param {Object} user A user object from /wp/v2/users.
		 * @return {string} The label.
		 */
		labelFor( user ) {
			const role = ( user.roles && user.roles[ 0 ] ) || '';
			const parts = [ user.name || '' ];

			if ( user.email ) {
				parts.push( user.email );
			}

			// REST leaves the roles out for someone the viewer may not edit.
			if ( user.roles ) {
				parts.push(
					( config.roles && config.roles[ role ] ) ||
						i18n.noRole ||
						''
				);
			}

			// The id rides along so somebody who searched by it can see which
			// row answered, and so two people sharing a display name stay
			// distinguishable in the list.
			parts.push( '#' + user.id );

			return parts.filter( Boolean ).join( ' · ' );
		},

		/**
		 * Render a set of result rows. Counts and messaging are the caller's
		 * job: a search and the default suggestions mean different things by
		 * an empty or a full list, and only the caller knows which this is.
		 *
		 * @param {Array} users The users to render.
		 */
		renderResults( users ) {
			if ( ! this.results ) {
				return;
			}

			this.results.innerHTML = '';

			users.forEach( ( user ) => {
				this.results.appendChild( this.resultRow( user ) );
			} );
		},

		resultRow( user ) {
			const item = document.createElement( 'li' );
			const label = this.labelFor( user );

			item.className = 'albert-picker__result';

			// Somebody already on the list is shown, not hidden, and cannot be
			// added twice: hiding them reads as "not found" for a person who
			// is plainly there.
			if ( this.allowed.has( Number( user.id ) ) ) {
				item.classList.add( 'albert-picker__result--allowed' );

				const name = document.createElement( 'span' );
				name.className = 'albert-picker__name';
				name.textContent = label;

				const badge = document.createElement( 'span' );
				badge.className = 'albert-badge';
				badge.textContent = i18n.alreadyAllowed || '';

				item.appendChild( name );
				item.appendChild( badge );

				return item;
			}

			const check = document.createElement( 'input' );
			check.type = 'checkbox';
			check.id = 'albert-picker-user-' + user.id;
			check.value = String( user.id );
			check.checked = this.chosen.has( String( user.id ) );
			check.dataset.albertPickerCheck = '';
			check.dataset.userName = user.name || '';

			const name = document.createElement( 'label' );
			name.className = 'albert-picker__name';
			name.setAttribute( 'for', check.id );
			name.textContent = label;

			item.appendChild( check );
			item.appendChild( name );

			return item;
		},

		toggle( check ) {
			const id = String( check.value );

			if ( check.checked ) {
				this.chosen.set( id, check.dataset.userName || id );
				this.announce( format( i18n.chosen || '', this.chosen.get( id ) ) );
			} else {
				const name = this.chosen.get( id ) || id;
				this.chosen.delete( id );
				this.announce( format( i18n.unchosen || '', name ) );
			}

			this.renderChips();
		},

		deselect( id ) {
			const name = this.chosen.get( String( id ) ) || String( id );

			this.chosen.delete( String( id ) );

			const check = this.results
				? this.results.querySelector(
						'[data-albert-picker-check][value="' + id + '"]'
				  )
				: null;

			if ( check ) {
				check.checked = false;
			}

			this.announce( format( i18n.unchosen || '', name ) );
			this.renderChips();

			if ( this.search ) {
				this.search.focus();
			}
		},

		renderChips() {
			if ( this.chips ) {
				this.chips.innerHTML = '';

				this.chosen.forEach( ( name, id ) => {
					const chip = document.createElement( 'li' );
					chip.className = 'albert-chip';

					const text = document.createElement( 'span' );
					text.textContent = name;

					const remove = document.createElement( 'button' );
					remove.type = 'button';
					remove.className = 'albert-chip__remove';
					remove.dataset.userId = id;
					remove.setAttribute(
						'aria-label',
						format( i18n.removeChip || '', name )
					);

					const icon = document.createElement( 'span' );
					icon.className = 'dashicons dashicons-no-alt';
					icon.setAttribute( 'aria-hidden', 'true' );

					remove.appendChild( icon );
					chip.appendChild( text );
					chip.appendChild( remove );
					this.chips.appendChild( chip );
				} );
			}

			const ids = Array.from( this.chosen.keys() );

			if ( this.ids ) {
				this.ids.value = ids.join( ',' );
			}

			if ( this.selectedCount ) {
				this.selectedCount.hidden = ids.length === 0;
				this.selectedCount.textContent = format(
					i18n.selectedCount || '',
					ids.length
				);
			}

			if ( this.confirm ) {
				this.confirm.disabled = ids.length === 0;

				if ( ids.length === 0 ) {
					this.confirm.textContent = i18n.addNone || 'Add user';
				} else if ( ids.length === 1 ) {
					this.confirm.textContent = i18n.addOne || 'Add 1 user';
				} else {
					this.confirm.textContent = format(
						i18n.addMany || '',
						ids.length
					);
				}
			}
		},

		/**
		 * Whether there is an allowed-users list on this page to update in
		 * place. True on the Connections screen, false on the Dashboard,
		 * which opens the same dialog but has nowhere to insert a new row.
		 *
		 * @return {boolean}
		 */
		canInsertInline() {
			return !! document.querySelector( '[data-albert-userlist-body]' );
		},

		/**
		 * Submit the chosen ids. On the Connections screen this posts in the
		 * background and updates the list without leaving the page; anywhere
		 * else (the Dashboard checklist) it falls through to a normal form
		 * submission, since there is no list on that page to update.
		 *
		 * @param {SubmitEvent} e The form's submit event.
		 */
		async onSubmit( e ) {
			if ( ! this.form || ! this.canInsertInline() ) {
				return;
			}

			e.preventDefault();

			if ( this.confirm ) {
				this.confirm.disabled = true;
			}

			let payload;

			try {
				// Not `this.form.action`: a form has a hidden field named
				// "action" (WordPress's own admin-post.php routing convention),
				// and HTMLFormElement's [OverrideBuiltins] means that field
				// shadows the built-in `.action` property, silently turning it
				// into the input element itself rather than the submit URL.
				// The attribute is unaffected and is already an absolute URL.
				const response = await fetch( this.form.getAttribute( 'action' ), {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'X-Requested-With': 'XMLHttpRequest' },
					body: new FormData( this.form ),
				} );

				payload = await response.json();
			} catch ( error ) {
				this.setCount( i18n.addFailed || '' );

				if ( this.confirm ) {
					this.confirm.disabled = this.chosen.size === 0;
				}

				return;
			}

			if ( ! payload || ! payload.success ) {
				this.setCount(
					( payload && payload.data && payload.data.message ) ||
						i18n.addFailed ||
						''
				);

				if ( this.confirm ) {
					this.confirm.disabled = this.chosen.size === 0;
				}

				return;
			}

			this.applyAdd( payload.data || {} );
			this.dialog.close();
		},

		/**
		 * Apply a successful add: swap in the freshly rendered list body (the
		 * exact markup the page itself would render, from the server, not a
		 * second copy of it built here), mark the new rows so they can be
		 * un-hidden by a stale filter and briefly highlighted, and keep this
		 * session's "already allowed" set in sync so a dialog reopened later
		 * does not offer the same person again.
		 *
		 * @param {Object} data `{ message, addedIds, bodyHtml }` from the server.
		 */
		applyAdd( data ) {
			const target = document.querySelector(
				'[data-albert-userlist-body]'
			);

			if ( target && typeof data.bodyHtml === 'string' ) {
				target.innerHTML = data.bodyHtml;
			}

			( data.addedIds || [] ).forEach( ( id ) => {
				this.allowed.add( Number( id ) );

				const row = target
					? target.querySelector(
							'[data-albert-user-row][data-user-id="' +
								Number( id ) +
								'"]'
					  )
					: null;

				if ( row ) {
					row.classList.add( 'albert-user-item--new' );
				}
			} );

			// Cleared before refreshing, not after: a leftover filter term
			// could otherwise hide the very person who was just added.
			if ( AllowedUserFilter.input ) {
				AllowedUserFilter.input.value = '';
			}

			AllowedUserFilter.refresh();

			this.announce( data.message || '' );
		},

		setCount( message ) {
			if ( this.count ) {
				this.count.textContent = message;
			}
		},

		announce( message ) {
			if ( window.Albert && window.Albert.liveRegion ) {
				window.Albert.liveRegion.announce( message );
			}
		},
	};

	/**
	 * "Send setup link" in Who may connect: an APG menu button on a native
	 * popover. The browser opens and closes it, light-dismisses it, closes it
	 * on Escape, keeps one open at a time and returns focus to the button.
	 * This adds what it cannot: focus into the menu, arrow keys, Tab out, the
	 * two actions, and placement where CSS anchor positioning is missing.
	 */
	const SetupMenu = {
		anchored: window.CSS && CSS.supports( 'position-area', 'block-end' ),

		init() {
			// `toggle` does not bubble; capture catches it for every menu.
			document.addEventListener( 'toggle', ( event ) => {
				if ( event.target.matches( '.albert-setup-menu__popover' ) ) {
					this.toggled( event.target, event.newState === 'open' );
				}
			}, true );

			document.addEventListener( 'click', ( event ) => {
				const item = event.target.closest( '.albert-setup-menu__item' );
				if ( item?.hasAttribute( 'data-albert-setup-email' ) ) {
					this.email( item );
				} else if ( item?.hasAttribute( 'data-albert-setup-copy' ) ) {
					this.copy( item );
				}
			} );

			document.addEventListener( 'keydown', ( event ) => this.keydown( event ) );

			if ( ! this.anchored ) {
				const follow = () => {
					const popover = document.querySelector( '.albert-setup-menu__popover:popover-open' );
					if ( popover ) {
						this.place( popover );
					}
				};
				window.addEventListener( 'resize', follow );
				document.addEventListener( 'scroll', follow, true );
			}
		},

		toggled( popover, open ) {
			const menu = popover.closest( '[data-albert-setup-menu]' );
			menu.querySelector( '.albert-setup-menu__toggle' ).setAttribute( 'aria-expanded', String( open ) );

			if ( ! open ) {
				window.clearTimeout( menu.albertCloseTimer );
				this.items( menu ).filter( ( item ) => item.dataset.state !== 'busy' ).forEach( ( item ) => this.result( item, null ) );
				return;
			}

			if ( ! this.anchored ) {
				this.place( popover );
			}
			this.items( menu )[ 0 ].focus();
			this.renew( menu );
		},

		items( menu ) {
			return [ ...menu.querySelectorAll( '[role="menuitem"]' ) ];
		},

		keydown( event ) {
			const list = event.target.closest( '.albert-setup-menu [role="menu"]' );
			if ( ! list ) {
				return;
			}

			// Tab leaves the menu: close it after the browser has moved focus, so
			// focus lands where Tab was going. Not on focusout, which Safari also
			// fires when a click lands on a button it does not focus.
			if ( event.key === 'Tab' ) {
				const popover = list.closest( '.albert-setup-menu__popover' );
				window.setTimeout( () => {
					if ( ! popover.contains( document.activeElement ) ) {
						popover.hidePopover();
					}
				} );
				return;
			}

			const items = this.items( list );
			const index = items.indexOf( event.target );
			const next = {
				ArrowDown: ( index + 1 ) % items.length,
				ArrowUp: ( index - 1 + items.length ) % items.length,
				Home: 0,
				End: items.length - 1,
			}[ event.key ];

			if ( next !== undefined ) {
				event.preventDefault();
				items[ next ].focus();
			}
		},

		// Fallback for browsers without CSS anchor positioning, same rule as the
		// stylesheet: below the button, above it only when it does not fit.
		place( popover ) {
			const button = popover.closest( '[data-albert-setup-menu]' ).querySelector( '.albert-setup-menu__toggle' ).getBoundingClientRect();
			const { width, height } = popover.getBoundingClientRect();
			const below = button.bottom + 4;
			const above = button.top - 4 - height;

			popover.style.top = ( below + height <= window.innerHeight || above < 0 ? below : above ) + 'px';
			popover.style.left = Math.max( 8, Math.min( button.left, window.innerWidth - 8 - width ) ) + 'px';
		},

		// A pending invitation restarts as the menu opens, so whichever way the
		// link goes, it still works when the person opens it.
		renew( menu ) {
			const nonce = menu.dataset.renewNonce;
			if ( ! nonce ) {
				return;
			}

			const row = menu.closest( '[data-albert-user-row]' );
			const body = new FormData();
			body.append( 'action', 'albert_renew_setup_link' );
			body.append( 'user_id', row.dataset.userId );
			body.append( '_wpnonce', nonce );

			fetch( menu.dataset.actionUrl, { method: 'POST', credentials: 'same-origin', body } )
				.then( ( response ) => ( response.ok ? response.json() : null ) )
				.then( ( payload ) => this.showExpiry( row, payload?.success ? payload.data?.expiry : '' ) )
				.catch( () => {} );
		},

		async copy( item ) {
			const menu = item.closest( '[data-albert-setup-menu]' );
			const copied = await window.Albert?.clipboard?.copy( menu.dataset.url );

			this.finish( item, !! copied, copied ? config.i18n.copied : config.i18n.copyFailed, copied ? config.i18n.copiedAnnounce : config.i18n.copyFailed );
		},

		async email( item ) {
			if ( item.dataset.state === 'busy' ) {
				return;
			}

			const menu = item.closest( '[data-albert-setup-menu]' );
			const row = menu.closest( '[data-albert-user-row]' );
			const body = new FormData();
			body.append( 'action', 'albert_email_setup_link' );
			body.append( 'user_id', row.dataset.userId );
			body.append( '_wpnonce', item.dataset.nonce );

			// Busy survives a close and reopen, so the item never looks ready
			// while the request is still out.
			this.result( item, 'busy', config.i18n.emailSending );

			let success = false;
			let message = config.i18n.emailFailed;
			try {
				const response = await fetch( menu.dataset.actionUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'X-Requested-With': 'XMLHttpRequest' },
					body,
				} );
				const payload = await response.json();
				success = !! payload.success;
				message = payload.data?.message || message;
				this.showExpiry( row, payload.data?.expiry );
			} catch {
				// Keeps the generic failure message.
			}

			this.finish( item, success, success ? config.i18n.emailSent : config.i18n.emailFailedShort, message );
		},

		// Shows the outcome on the item and closes the menu a moment later. A
		// menu already closed only hears the announcement.
		finish( item, success, label, announcement ) {
			const popover = item.closest( '.albert-setup-menu__popover' );
			this.announce( announcement );

			if ( ! popover.matches( ':popover-open' ) ) {
				this.result( item, null );
				return;
			}

			this.result( item, success ? 'success' : 'error', label );
			const menu = popover.closest( '[data-albert-setup-menu]' );
			window.clearTimeout( menu.albertCloseTimer );
			menu.albertCloseTimer = window.setTimeout( () => popover.matches( ':popover-open' ) && popover.hidePopover(), success ? 2000 : 4000 );
		},

		// The state drives the icon and colour in CSS; only the words change here.
		result( item, state, text ) {
			const label = item.querySelector( '[data-albert-setup-label]' );
			label.dataset.label ??= label.textContent.trim();
			label.textContent = state ? text : label.dataset.label;

			if ( state ) {
				item.dataset.state = state;
			} else {
				delete item.dataset.state;
			}
		},

		announce( message ) {
			if ( message ) {
				window.Albert?.liveRegion?.announce( message );
			}
		},

		showExpiry( row, text ) {
			const expiry = row?.querySelector( '.albert-user-item__expiry' );
			if ( expiry && text ) {
				expiry.textContent = text;
			}
		},
	};

	function init() {
		ConnectionList.init();
		ConnectionNaming.init();
		AllowedUserFilter.init();
		AllowedUserRemoval.init();
		UserPicker.init();
		SetupMenu.init();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
