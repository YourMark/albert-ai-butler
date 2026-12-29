/**
 * Abilities admin app.
 *
 * Renders the registered abilities as a table, grid or list (see
 * ../shared/data-views) with search, filters, sort, density, layout switch,
 * pagination, and an in-row enabled toggle. Data is loaded once over REST
 * and filtered/sorted/paginated client-side via filterSortAndPaginate. Clicking an ability opens the detail
 * fly-in (FlyInPanel). One bar between the filters and the rows holds either
 * the review state (on the review list, nothing selected) or the bulk actions
 * for a selection, never both; the summary line offers Enable all / Disable all.
 *
 * The accent follows the site's WordPress admin color scheme: the data views
 * and wp-components read --wp-admin-theme-color, which we do not override.
 */
import {
	DataViews,
	filterSortAndPaginate,
	focusItem,
} from '../shared/data-views';
import {
	Button,
	Snackbar,
	Spinner,
	__experimentalConfirmDialog as ConfirmDialog,
} from '@wordpress/components';
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import {
	fetchAbilities,
	fetchSwitchOffer,
	markAbilitiesReviewed,
	restoreUnreviewed,
	setAbilityEnabled,
	setAbilitiesEnabledBulk,
	switchToReplacement,
} from './api';
import { getFields } from './fields';
import { viewFromUrl, syncViewToUrl, openIdFromUrl } from './url';
import Toolbar from './Toolbar';
import { withRowTransition } from './rowTransition';
import { notifyNotification } from '../shared/notifications';
import useNarrowLayout from '../shared/useNarrowLayout';
import FlyInPanel from './FlyInPanel';
import SwitchDialog from './SwitchDialog';
import PolicyNotice from './PolicyNotice';
import ReviewBar from './ReviewBar';
import SummaryCount from './SummaryCount';
import EmptyResults from './EmptyResults';
import {
	NOTHING_KEPT,
	applyFilterAs,
	backToReview,
	isKept,
	keep,
	release,
	scopeOf,
} from './keepInView';
import InfoPopover from '../shared/InfoPopover';

// The row's open button, in every layout.
const TITLE_BUTTONS = '.albert-data-views__title-button';

const SUMMARY_PAGE = 'admin.php?page=albert-abilities';

// The ability the "skills no assistant can read" notification is about.
const GET_SKILL = 'albert/get-skill';

// Where focus goes once the bar changed: its first control, else the first
// row, else (below) the summary line.
const AFTER_BAR = [ '.albert-abilities__bar button', TITLE_BUTTONS ];

const DEFAULT_VIEW = {
	type: 'table',
	search: '',
	page: 1,
	perPage: 20,
	titleField: 'label',
	showMedia: false,
	fields: [
		'category',
		'operation',
		'source',
		'lastUsed',
		'status',
		'rowActions',
	],
	sort: { field: 'label', direction: 'asc' },
	filters: [],
	layout: {
		styles: {
			// Advisory only: the table is `table-layout: auto`, so the browser
			// sizes columns by content and treats these as hints. What actually
			// keeps the table inside its container is the Ability cell's
			// description wrapping rather than running on one line
			// (admin-abilities.css). These stay as the intent for any column
			// whose content leaves the browser a choice.
			label: { minWidth: 200 },
			category: { minWidth: 96, maxWidth: 150 },
			operation: { width: 116 },
			source: { minWidth: 100, maxWidth: 160 },
			lastUsed: { minWidth: 110, maxWidth: 180 },
			status: { width: 84 },
			// 1% makes the table give this column only what its content
			// needs; a pixel width is a hint auto layout grows past.
			rowActions: { width: '1%' },
		},
	},
};

const DEFAULT_LAYOUTS = {
	table: {},
	grid: { layout: { badgeFields: [ 'operation' ] } },
	list: {},
};

/**
 * The rows with `deprecated` and `switch` taken from a fresh payload, the rest kept.
 *
 * @param {Array} rows  The rows on screen.
 * @param {Array} fresh The rows the server sent.
 * @return {Array} The rows.
 */
function refreshDeprecations( rows, fresh ) {
	const byId = new Map( fresh.map( ( row ) => [ row.id, row ] ) );
	return rows.map( ( row ) =>
		byId.has( row.id )
			? {
					...row,
					deprecated: byId.get( row.id ).deprecated ?? null,
					switch: byId.get( row.id ).switch ?? null,
			  }
			: row
	);
}

export default function AbilitiesApp() {
	const [ items, setItems ] = useState( [] );
	const [ categories, setCategories ] = useState( [] );
	const [ sources, setSources ] = useState( [] );
	const [ roles, setRoles ] = useState( [] );
	const [ policy, setPolicy ] = useState( null );
	const [ ownSkills, setOwnSkills ] = useState( [] );
	// Rows a switch would take out of this view; see keepInView.js.
	const [ kept, setKept ] = useState( NOTHING_KEPT );
	// Read by the callbacks, so fields are not rebuilt on every change.
	const keptRef = useRef( kept );
	keptRef.current = kept;
	// Undo and Mark as reviewed are deliberate: the row filters as it is now.
	const releaseFromView = useCallback(
		( ids ) => setKept( ( prev ) => release( prev, ids ) ),
		[]
	);
	// The last review, offered for undo in a snackbar: { key, message, revert }.
	const [ undo, setUndo ] = useState( null );
	// Bumped by a summary count, so its result is spoken even when unchanged.
	const [ announce, setAnnounce ] = useState( 0 );
	// Initialise from the URL so a shared/bookmarked link opens pre-filtered.
	const [ view, setView ] = useState( () => viewFromUrl( DEFAULT_VIEW ) );
	const viewRef = useRef( view );
	viewRef.current = view;

	const setViewOnly = useNarrowLayout( view, setView );
	// A new filter, sort or search lists every row as it is now, so the counts
	// and the list agree; paging and layout keep the rows in view.
	const onChangeView = useCallback(
		( next ) => {
			if ( scopeOf( next ) !== scopeOf( view ) ) {
				setKept( NOTHING_KEPT );
			}
			setViewOnly( next );
		},
		[ view, setViewOnly ]
	);
	const [ selection, setSelection ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( null );
	// Seeded from the URL so something outside this screen can link at an
	// ability rather than at the list. Cleared below if nothing matches, so a
	// stale or hand-edited link degrades to the plain list rather than to a
	// panel that never opens.
	const [ openId, setOpenId ] = useState( () => openIdFromUrl() );
	// 'enable' | 'disable' | null — drives the bulk "all" confirm dialog.
	const [ bulkConfirm, setBulkConfirm ] = useState( null );
	// The deprecated row whose Switch dialog is open, what the server offers
	// for it now (null while loading), and whether it is saving.
	const [ switchFrom, setSwitchFrom ] = useState( null );
	const [ switchOffer, setSwitchOffer ] = useState( null );
	// Raised to close the fly-in after Switch, through its add-on close guard.
	const [ panelCloseRequest, setPanelCloseRequest ] = useState( 0 );
	const [ isSwitching, setIsSwitching ] = useState( false );
	// Ignores an offer that arrives after its dialog closed.
	const switchRequest = useRef( 0 );

	/*
	 * A review can remove the control that had focus: the row's menu. Set
	 * before the update, read after it: a row index (the title button now in
	 * that place).
	 */
	const focusAfterReview = useRef( null );
	/*
	 * Set by an action in the bar, which may change or go with it: 'render'
	 * for the next update, 'items' for the next change to the rows, which a
	 * review makes after its animation.
	 */
	const focusAfterBar = useRef( null );
	const lastItems = useRef( null );
	// A review's own message is in the snackbar; a count said after it would
	// replace it in the screen reader's queue.
	const reviewing = useRef( false );
	const cardRef = useRef( null );
	const summaryRef = useRef( null );
	const dataRef = useRef( [] );
	const itemsRef = useRef( [] );
	itemsRef.current = items;
	// Whether the list shows new rows only, so a review takes rows out of it.
	const onReviewListRef = useRef( false );

	// Move focus to the error banner when one appears so it isn't missed.
	const errorRef = useRef( null );
	// Whether the panel, closed by a switch, leaves focus to the banner instead of its row.
	const panelClosesToBanner = useRef( false );
	useEffect( () => {
		if ( error ) {
			errorRef.current?.focus();
		}
	}, [ error ] );

	// Mirror the view (search, filters, sort, layout, page) into the URL so it
	// can be shared and bookmarked. replaceState keeps history clean.
	useEffect( () => {
		syncViewToUrl( view, openId );
	}, [ view, openId ] );

	useEffect( () => {
		let active = true;
		fetchAbilities()
			.then( ( payload ) => {
				if ( ! active ) {
					return;
				}
				setItems( payload.abilities );
				setCategories( payload.categories );
				setSources( payload.sources );
				setRoles( payload.roles || [] );
				setPolicy( payload.policy || null );
				setOwnSkills( payload.ownSkills || [] );
			} )
			.catch(
				( err ) => active && setError( err.message || String( err ) )
			)
			.finally( () => active && setIsLoading( false ) );
		return () => {
			active = false;
		};
	}, [] );

	const failed = useCallback( () => {
		setUndo( null );
		setKept( NOTHING_KEPT );
		setError(
			__(
				'Could not save your changes. Please try again.',
				'albert-ai-butler'
			)
		);
		fetchAbilities()
			.then( ( payload ) => setItems( payload.abilities ) )
			.catch( () => {} );
	}, [] );

	const onSkillsChange = useCallback( ( id, skills ) => {
		setItems( ( prev ) =>
			prev.map( ( row ) => ( row.id === id ? { ...row, skills } : row ) )
		);
	}, [] );

	/*
	 * Put rows back on the review list, as `id => newSince`; 0 for a time the
	 * screen never had. The server skips a row switched on since, so when it
	 * puts back fewer, the rows are loaded again to show what it did.
	 */
	const putBackOnReview = useCallback( ( since ) => {
		const entries = Object.fromEntries(
			Object.entries( since ).map( ( [ id, time ] ) => [ id, time || 0 ] )
		);
		return restoreUnreviewed( entries ).then( ( result ) => {
			if ( ( result?.restored ?? 0 ) < Object.keys( entries ).length ) {
				fetchAbilities()
					.then( ( payload ) => setItems( payload.abilities ) )
					.catch( () => {} );
			}
		} );
	}, [] );

	/*
	 * Say what a review did and offer to take it back. `previous` are the rows
	 * as they were; `switchedTo` is the state a switch set them to, or null.
	 * `request` is the change on the server: Undo waits for it, so the two
	 * cannot cross. Any earlier Undo goes first: it would restore rows this
	 * change has since moved on. Returns the undo, whose `undone` the caller
	 * reads before applying a late answer.
	 */
	const offerUndo = useCallback(
		( message, previous, switchedTo, request ) => {
			setUndo( null );
			const entry = { undone: false };
			const reviewed = previous.filter( ( row ) => row.isNew );
			if ( reviewed.length === 0 ) {
				return entry;
			}
			// Only what this change kept in view; an earlier switch stays kept.
			const keptHere = previous
				.filter(
					( row ) =>
						! isKept( keptRef.current, viewRef.current, row.id )
				)
				.map( ( row ) => row.id );
			const toggled = switchedTo !== null;
			// Rows the switch changed go back; the others were already so.
			const switchBack = previous
				.filter( ( row ) => toggled && row.enabled !== switchedTo )
				.map( ( row ) => row.id );
			entry.revert = () => {
				entry.undone = true;
				releaseFromView( keptHere );
				setItems( ( prev ) =>
					prev.map( ( row ) => {
						const before = previous.find(
							( old ) => old.id === row.id
						);
						if ( ! before ) {
							return row;
						}
						return {
							...row,
							enabled: switchBack.includes( row.id )
								? before.enabled
								: row.enabled,
							isNew: before.isNew,
							newSince: before.newSince,
						};
					} )
				);
				// A switch reviews too, so it goes back before the review does.
				Promise.resolve( request )
					.catch( () => {} )
					.then( () =>
						switchBack.length
							? setAbilitiesEnabledBulk(
									switchBack,
									! switchedTo
							  )
							: null
					)
					.then( () =>
						putBackOnReview(
							Object.fromEntries(
								reviewed.map( ( row ) => [
									row.id,
									row.newSince,
								] )
							)
						)
					)
					.catch( failed );
			};
			entry.key = Date.now();
			entry.message = message;
			setUndo( entry );
			return entry;
		},
		[ failed, releaseFromView, putBackOnReview ]
	);

	/*
	 * A kept new row switched back to how it was gets its review undone too:
	 * otherwise it sits reviewed and as before, looking untouched, with no
	 * Undo. Returns `id => newSince` for the rows it took back; the caller
	 * saves the switch and then restores them.
	 */
	const returnToReview = useCallback(
		( rows, enabled ) => {
			const since = backToReview(
				keptRef.current,
				viewRef.current,
				rows,
				enabled
			);
			const back = rows.filter(
				( row ) => since[ row.id ] !== undefined
			);
			if ( back.length === 0 ) {
				return since;
			}
			releaseFromView( Object.keys( since ) );
			setUndo( null );
			setItems( ( prev ) =>
				prev.map( ( row ) =>
					since[ row.id ] !== undefined
						? {
								...row,
								enabled,
								isNew: true,
								newSince: since[ row.id ],
						  }
						: row
				)
			);
			speak(
				back.length === 1
					? sprintf(
							/* translators: %s: ability label. */
							__(
								'“%s” is back as it was, and new again, to review.',
								'albert-ai-butler'
							),
							back[ 0 ].label
					  )
					: sprintf(
							/* translators: %d: number of abilities. */
							_n(
								'%d ability is back as it was, and new again, to review.',
								'%d abilities are back as they were, and new again, to review.',
								back.length,
								'albert-ai-butler'
							),
							back.length
					  )
			);
			return since;
		},
		[ releaseFromView ]
	);

	const onToggle = useCallback(
		( item, enabled ) => {
			setError( null );
			const since = returnToReview( [ item ], enabled );
			if ( since[ item.id ] !== undefined ) {
				setAbilityEnabled( item.id, enabled )
					.then( () => putBackOnReview( since ) )
					.catch( failed );
				return;
			}
			setKept( ( prev ) =>
				keep( prev, viewRef.current, [ item ], {
					enabled,
					isNew: false,
				} )
			);
			setItems( ( prev ) =>
				prev.map( ( row ) =>
					row.id === item.id ? { ...row, enabled, isNew: false } : row
				)
			);
			const request = setAbilityEnabled( item.id, enabled );
			const entry = offerUndo(
				sprintf(
					/* translators: %s: ability label. */
					enabled
						? __(
								'“%s” switched on and marked as reviewed.',
								'albert-ai-butler'
						  )
						: __(
								'“%s” switched off and marked as reviewed.',
								'albert-ai-butler'
						  ),
					item.label
				),
				[ item ],
				enabled,
				request
			);
			request
				.then( ( updated ) => {
					// Undone meanwhile: the row is as it was, whatever this says.
					if ( entry.undone ) {
						return;
					}
					setItems( ( prev ) =>
						prev.map( ( row ) =>
							row.id === updated.id ? updated : row
						)
					);
					// What a deprecated ability's fly-in advises depends on its replacement's switch.
					if (
						itemsRef.current.some(
							( row ) => row.deprecated?.replacement === item.id
						)
					) {
						fetchAbilities()
							.then( ( payload ) => {
								// Only what follows from the switch: an Undo meanwhile keeps its rows.
								if ( ! entry.undone ) {
									setItems( ( prev ) =>
										refreshDeprecations(
											prev,
											payload.abilities
										)
									);
								}
							} )
							.catch( () => {} );
					}
				} )
				.catch( ( err ) => {
					// Revert the optimistic change, and the Undo it offered.
					setUndo( null );
					setItems( ( prev ) =>
						prev.map( ( row ) =>
							row.id === item.id
								? {
										...row,
										enabled: item.enabled,
										isNew: item.isNew,
								  }
								: row
						)
					);
					setError( err.message || String( err ) );
				} );
		},
		[ offerUndo, returnToReview, failed, putBackOnReview ]
	);

	const bulkToggle = useCallback(
		( selectedItems, enabled ) => {
			setError( null );
			const ids = selectedItems.map( ( item ) => item.id );
			if ( ids.length === 0 ) {
				return;
			}
			const since = returnToReview( selectedItems, enabled );
			const switched = selectedItems.filter(
				( item ) => since[ item.id ] === undefined
			);
			setKept( ( prev ) =>
				keep( prev, viewRef.current, switched, {
					enabled,
					isNew: false,
				} )
			);
			// Optimistic update, then one bulk request. Only re-fetch on failure to
			// repair the optimistic state — the happy path already matches the server.
			setItems( ( prev ) =>
				prev.map( ( row ) =>
					ids.includes( row.id ) && since[ row.id ] === undefined
						? { ...row, enabled, isNew: false }
						: row
				)
			);
			const reviewedCount = switched.filter(
				( item ) => item.isNew
			).length;
			const result = sprintf(
				/* translators: %d: number of abilities. */
				enabled
					? _n(
							'%d ability enabled.',
							'%d abilities enabled.',
							ids.length,
							'albert-ai-butler'
					  )
					: _n(
							'%d ability disabled.',
							'%d abilities disabled.',
							ids.length,
							'albert-ai-butler'
					  ),
				ids.length
			);
			// The snackbar speaks its own message; without one, say the result here.
			if ( reviewedCount === 0 ) {
				speak( result );
			}
			const request = setAbilitiesEnabledBulk( ids, enabled ).then(
				( response ) =>
					Object.keys( since ).length
						? putBackOnReview( since )
						: response
			);
			offerUndo(
				`${ result } ${ sprintf(
					/* translators: %d: number of new abilities. */
					_n(
						'%d new ability marked as reviewed.',
						'%d new abilities marked as reviewed.',
						reviewedCount,
						'albert-ai-butler'
					),
					reviewedCount
				) }`,
				switched,
				enabled,
				request
			);
			// The server sends `deprecated` and `switch` only for switched-on rows, and
			// they depend on the replacement's switch: refresh those two when either may change.
			const touchesDeprecation =
				enabled ||
				itemsRef.current.some(
					( row ) =>
						( ids.includes( row.id ) &&
							( row.deprecated || row.switch ) ) ||
						ids.includes( row.deprecated?.replacement ) ||
						ids.includes( row.switch?.to )
				);
			request
				.then( () => {
					if ( touchesDeprecation ) {
						fetchAbilities()
							.then( ( payload ) =>
								setItems( ( prev ) =>
									refreshDeprecations(
										prev,
										payload.abilities
									)
								)
							)
							.catch( () => {} );
					}
				} )
				.catch( failed );
			setSelection( [] );
		},
		[ offerUndo, failed, returnToReview, putBackOnReview ]
	);

	// Keeps the abilities switched off: reviewing is choosing, and off is a choice.
	const markReviewed = useCallback(
		( selectedItems, focusTo = null, isAll = false ) => {
			setError( null );
			const reviewed = selectedItems.filter( ( item ) => item.isNew );
			if ( reviewed.length === 0 ) {
				return;
			}
			const ids = reviewed.map( ( item ) => item.id );
			focusAfterReview.current = focusTo;
			reviewing.current = true;
			// Reviewed is done, so the row leaves the review list, animated;
			// a switch flipped by mistake stays put instead (see keepInView).
			const update = () => {
				releaseFromView( ids );
				setItems( ( prev ) =>
					prev.map( ( row ) =>
						ids.includes( row.id ) ? { ...row, isNew: false } : row
					)
				);
			};
			// Only the review list loses the rows, so only it animates.
			if ( onReviewListRef.current ) {
				withRowTransition( cardRef.current, update );
			} else {
				update();
			}
			let message = sprintf(
				/* translators: %d: number of abilities. */
				_n(
					'%d ability marked as reviewed.',
					'%d abilities marked as reviewed.',
					reviewed.length,
					'albert-ai-butler'
				),
				reviewed.length
			);
			if ( isAll ) {
				message = __(
					'All new abilities reviewed.',
					'albert-ai-butler'
				);
			} else if ( reviewed.length === 1 ) {
				message = sprintf(
					/* translators: %s: ability label. */
					__( '“%s” marked as reviewed.', 'albert-ai-butler' ),
					reviewed[ 0 ].label
				);
			}
			const request = markAbilitiesReviewed( ids );
			offerUndo( message, reviewed, null, request );
			request.catch( failed );
			setSelection( [] );
		},
		[ offerUndo, failed, releaseFromView ]
	);

	// The new rows in the list as filtered now, across pages, and all new
	// rows; both set below.
	const listedNewRef = useRef( [] );
	const newCountRef = useRef( 0 );
	const onReviewAll = useCallback( () => {
		const rows = listedNewRef.current;
		focusAfterBar.current = 'items';
		markReviewed( rows, null, rows.length === newCountRef.current );
	}, [ markReviewed ] );

	// Both "all" actions confirm via a styled dialog — enabling can expose
	// write/delete abilities, and disabling all cuts off every integration.
	const setAllEnabled = useCallback( ( enabled ) => {
		setBulkConfirm( enabled ? 'enable' : 'disable' );
	}, [] );

	const confirmBulkAll = useCallback( () => {
		bulkToggle( items, bulkConfirm === 'enable' );
		setBulkConfirm( null );
	}, [ items, bulkConfirm, bulkToggle ] );

	const openSwitch = useCallback( ( item ) => {
		const request = ++switchRequest.current;
		setError( null );
		setSwitchOffer( null );
		setSwitchFrom( item );
		// The row's offer is from page load; rules or switches may have changed since.
		fetchSwitchOffer( item.id )
			.then( ( offer ) => {
				if ( request !== switchRequest.current ) {
					return;
				}
				setSwitchOffer( offer );
				// The dialog opened on a spinner; say its content is there.
				speak( __( 'Switch details loaded.', 'albert-ai-butler' ) );
			} )
			.catch( ( err ) => {
				if ( request !== switchRequest.current ) {
					return;
				}
				setSwitchFrom( null );
				setError( err.message || String( err ) );
				fetchAbilities()
					.then( ( payload ) => setItems( payload.abilities ) )
					.catch( () => {} );
			} );
	}, [] );

	const closeSwitch = useCallback( () => {
		switchRequest.current++;
		setSwitchFrom( null );
		setSwitchOffer( null );
	}, [] );

	/*
	 * Undo puts back the switches the server reported, the replacement first:
	 * should the second request fail, less is on than before, not more. What
	 * carried over (rules, skill links) stays. On a replacement switched off
	 * again that changes nothing; on one that stays on it does, so the message
	 * says so.
	 */
	const confirmSwitch = useCallback(
		( choices ) => {
			const offer = switchOffer;
			const copied = offer.items.some(
				( item ) => item.copy !== false && choices[ item.id ]
			);
			setError( null );
			setIsSwitching( true );
			switchToReplacement( switchFrom.id, choices )
				.then( ( { abilities: rows, wasOn, notCarried } ) => {
					const before = itemsRef.current.filter( ( row ) =>
						rows.some( ( next ) => next.id === row.id )
					);
					const switchedOff = rows
						.filter(
							( row ) => row.id !== offer.to && ! row.enabled
						)
						.map( ( row ) => row.id );
					// Switching reviews them; Undo puts them back on the review list.
					const wasNew = before.filter( ( row ) => row.isNew );
					// Kept in view as a switch keeps them: the replacement on, the rest off.
					setKept( ( prev ) =>
						keep(
							keep(
								prev,
								viewRef.current,
								before.filter( ( row ) => row.id === offer.to ),
								{ enabled: true, isNew: false }
							),
							viewRef.current,
							before.filter( ( row ) => row.id !== offer.to ),
							{ enabled: false, isNew: false }
						)
					);
					setItems( ( prev ) =>
						prev.map(
							( row ) =>
								rows.find( ( next ) => next.id === row.id ) ??
								row
						)
					);
					closeSwitch();
					panelClosesToBanner.current =
						!! openId && notCarried.length > 0;
					setPanelCloseRequest( ( count ) => count + 1 );
					if ( policy ) {
						// Copied rules change what the policy switches on.
						fetchAbilities()
							.then( ( payload ) =>
								setPolicy( payload.policy || null )
							)
							.catch( () => {} );
					}
					const revert = () => {
						// What did not carry over no longer matters.
						setError( null );
						releaseFromView( before.map( ( row ) => row.id ) );
						setItems( ( prev ) =>
							prev.map( ( row ) => {
								const old = before.find(
									( { id } ) => id === row.id
								);
								if (
									! old ||
									( row.id !== offer.to &&
										! switchedOff.includes( row.id ) )
								) {
									return row;
								}
								return {
									...row,
									enabled: row.id === offer.to ? wasOn : true,
									isNew: old.isNew,
									newSince: old.newSince,
								};
							} )
						);
						// In turn: each request rewrites the whole option.
						( wasOn
							? Promise.resolve()
							: setAbilitiesEnabledBulk( [ offer.to ], false )
						)
							.then( () =>
								switchedOff.length
									? setAbilitiesEnabledBulk(
											switchedOff,
											true
									  )
									: null
							)
							.then( () =>
								wasNew.length
									? restoreUnreviewed(
											Object.fromEntries(
												wasNew.map( ( row ) => [
													row.id,
													row.newSince,
												] )
											)
									  )
									: null
							)
							.then( fetchAbilities )
							.then( ( payload ) =>
								setItems( payload.abilities )
							)
							.catch( failed );
					};
					// The snackbar announces its message through wp.a11y.speak().
					setUndo( {
						key: Date.now(),
						message:
							wasOn && copied
								? sprintf(
										/* translators: %s: label of the ability switched to */
										__(
											'Switched to %s. Undo leaves what carried over to it in place.',
											'albert-ai-butler'
										),
										offer.toLabel
								  )
								: sprintf(
										/* translators: %s: label of the ability switched to */
										__(
											'Switched to %s.',
											'albert-ai-butler'
										),
										offer.toLabel
								  ),
						revert,
					} );
					if ( notCarried.length ) {
						setError(
							sprintf(
								/* translators: 1: label of the ability switched to, 2: the dialog's items that failed, as "Link the skill House style to Query Users" */
								__(
									'Switched to %1$s, but this did not carry over: %2$s. Set it by hand, or use Undo.',
									'albert-ai-butler'
								),
								offer.toLabel,
								notCarried.join( '; ' )
							)
						);
						// The banner takes focus.
						return;
					}
					// The replacement's row, or where it is not listed, the row switched from.
					window.requestAnimationFrame( () =>
						focusItem(
							document.querySelector(
								`[data-item-id="${ window.CSS.escape(
									offer.to
								) }"]`
							)
								? offer.to
								: switchFrom.id
						)
					);
				} )
				.catch( ( err ) => {
					closeSwitch();
					setError( err.message || String( err ) );
					// The server may have switched before it failed: show what it has now.
					document.dispatchEvent(
						new window.CustomEvent( 'albert:notifications-changed' )
					);
					fetchAbilities()
						.then( ( payload ) => setItems( payload.abilities ) )
						.catch( () => {} );
				} )
				.finally( () => setIsSwitching( false ) );
		},
		[
			switchFrom,
			switchOffer,
			openId,
			policy,
			releaseFromView,
			failed,
			closeSwitch,
		]
	);

	const actions = useMemo(
		() => [
			{
				id: 'enable',
				label: __( 'Enable', 'albert-ai-butler' ),
				supportsBulk: true,
				isEligible: ( item ) => ! item.enabled,
				callback: ( selectedItems ) =>
					bulkToggle( selectedItems, true ),
			},
			{
				id: 'disable',
				label: __( 'Disable', 'albert-ai-butler' ),
				supportsBulk: true,
				isEligible: ( item ) => item.enabled,
				callback: ( selectedItems ) =>
					bulkToggle( selectedItems, false ),
			},
			{
				id: 'mark-reviewed',
				label: __( 'Mark as reviewed', 'albert-ai-butler' ),
				supportsBulk: true,
				isEligible: ( item ) => item.isNew,
				callback: ( selectedItems ) => markReviewed( selectedItems ),
			},
		],
		[ bulkToggle, markReviewed ]
	);

	const fields = useMemo(
		() =>
			getFields( {
				categories,
				sources,
				onToggle,
				onSwitch: openSwitch,
				onMarkReviewed: ( item ) =>
					markReviewed(
						[ item ],
						dataRef.current.findIndex(
							( row ) => row.id === item.id
						)
					),
			} ),
		[ categories, sources, onToggle, markReviewed, openSwitch ]
	);

	const rows = useMemo(
		() => applyFilterAs( items, kept, view ),
		[ items, kept, view ]
	);
	const { data, paginationInfo } = useMemo(
		() => filterSortAndPaginate( rows, view, fields ),
		[ rows, view, fields ]
	);
	dataRef.current = data;

	// Rows that leave the list, as a review does, can leave this page past the
	// end; show the last page rather than an empty one that says nothing matches.
	const lastPage = Math.max( 1, paginationInfo.totalPages );
	useEffect( () => {
		if ( ! isLoading && view.page > lastPage ) {
			setView( ( prev ) => ( { ...prev, page: lastPage } ) );
		}
	}, [ isLoading, view.page, lastPage ] );

	// The list the summary line opened, if any, and the Status filter.
	const filterOf = ( field ) =>
		( view.filters || [] ).find( ( filter ) => filter.field === field )
			?.value;
	const list = filterOf( 'review' )?.[ 0 ] ?? '';
	const status = filterOf( 'status' );
	const onReviewList = list === 'new';
	onReviewListRef.current = onReviewList;

	// Every row the filters let through, on any page, that still awaits review.
	const listedNew = useMemo(
		() =>
			onReviewList
				? filterSortAndPaginate(
						rows,
						{
							...view,
							page: 1,
							perPage: Math.max( rows.length, 1 ),
						},
						fields
				  ).data.filter( ( row ) => row.isNew )
				: [],
		[ onReviewList, rows, view, fields ]
	);
	listedNewRef.current = listedNew;

	// Runs a frame later, after the menu has handed focus back to a control
	// that is gone, and only when focus did fall to the document.
	useEffect( () => {
		const target = focusAfterReview.current;
		if ( target === null ) {
			return;
		}
		focusAfterReview.current = null;
		window.requestAnimationFrame( () => {
			const active = document.activeElement;
			if ( active && active !== document.body && active.isConnected ) {
				return;
			}
			const titles =
				cardRef.current?.querySelectorAll( TITLE_BUTTONS ) ?? [];
			(
				titles[ target ] ??
				titles[ target - 1 ] ??
				summaryRef.current
			)?.focus();
		} );
	}, [ items ] );

	// After an action in the bar, once the update has rendered: the bar's
	// first control if it is still there, else the first row, else the summary line.
	useEffect( () => {
		const itemsChanged = lastItems.current !== items;
		lastItems.current = items;
		const pending = focusAfterBar.current;
		if ( ! pending || ( pending === 'items' && ! itemsChanged ) ) {
			return;
		}
		focusAfterBar.current = null;
		window.requestAnimationFrame( () => {
			const card = cardRef.current;
			(
				AFTER_BAR.map( ( selector ) =>
					card?.querySelector( selector )
				).find( Boolean ) ?? summaryRef.current
			)?.focus();
		} );
	}, [ items, selection ] );

	const onBarAction = useCallback( ( action ) => {
		focusAfterBar.current =
			action?.id === 'mark-reviewed' ? 'items' : 'render';
	}, [] );

	// Search/filter/sort change the table's content without a page reload or
	// a focus change, so nothing tells a screen-reader user the result count
	// changed unless something announces it. Skipped on the initial load
	// (isFirstResult) since that isn't a filter changing.
	const isFirstResult = useRef( true );
	useEffect( () => {
		if ( isLoading ) {
			return;
		}
		if ( isFirstResult.current ) {
			isFirstResult.current = false;
			return;
		}
		if ( reviewing.current ) {
			return;
		}
		speak(
			sprintf(
				/* translators: %d: number of matching abilities. */
				_n(
					'%d ability found.',
					'%d abilities found.',
					paginationInfo.totalItems,
					'albert-ai-butler'
				),
				paginationInfo.totalItems
			)
		);
	}, [ paginationInfo.totalItems, isLoading, announce ] );

	// After the count above has seen the review's update, whether it changed or not.
	useEffect( () => {
		reviewing.current = false;
	}, [ items ] );

	const getItemId = useCallback( ( item ) => item.id, [] );

	useEffect( () => {
		if (
			! isLoading &&
			openId &&
			! items.some( ( item ) => item.id === openId )
		) {
			setOpenId( null );
		}
	}, [ isLoading, items, openId ] );

	const onClickItem = useCallback( ( item ) => setOpenId( item.id ), [] );

	const onCloseFlyIn = useCallback( () => {
		setOpenId( null );
		if ( ! panelClosesToBanner.current ) {
			focusItem( openId );
			return;
		}
		panelClosesToBanner.current = false;
		window.requestAnimationFrame( () => errorRef.current?.focus() );
	}, [ openId ] );

	const hasUndeclared = useMemo(
		() => items.some( ( item ) => item.operation === 'undeclared' ),
		[ items ]
	);

	const enabledCount = useMemo(
		() => items.filter( ( item ) => item.enabled ).length,
		[ items ]
	);

	const newCount = useMemo(
		() => items.filter( ( item ) => item.isNew ).length,
		[ items ]
	);
	newCountRef.current = newCount;

	// The same rule as the badge and the notification: deprecated here and switched on.
	const deprecatedCount = useMemo(
		() =>
			items.filter( ( item ) => item.enabled && item.deprecated ).length,
		[ items ]
	);

	// The bell was drawn with the page; tell it what this screen resolved.
	const getSkillEnabled = items.find(
		( item ) => item.id === GET_SKILL
	)?.enabled;
	useEffect( () => {
		if ( ! isLoading ) {
			notifyNotification( 'abilities-to-review', newCount === 0 );
		}
	}, [ isLoading, newCount ] );
	useEffect( () => {
		if ( ! isLoading && getSkillEnabled !== undefined ) {
			notifyNotification( 'skills-unreachable', getSkillEnabled );
		}
	}, [ isLoading, getSkillEnabled ] );

	// The snackbar's controls go with it: focus the summary line if focus fell.
	const focusAfterSnackbar = useCallback( () => {
		window.requestAnimationFrame( () => {
			const active = document.activeElement;
			if (
				! active ||
				active === document.body ||
				! active.isConnected
			) {
				summaryRef.current?.focus();
			}
		} );
	}, [] );

	// The data views only count a selection on rows that are on screen.
	const hasSelection = selection.some( ( id ) =>
		data.some( ( item ) => item.id === id )
	);

	/*
	 * A count shows its list in place: one list or Enabled, never two lists
	 * together. Search and the other filters stay. Focus moves to the line
	 * the link was in, and the result count is spoken even when unchanged.
	 */
	const showList = useCallback(
		( value, statusValue = '' ) => {
			const filters = ( view.filters || [] ).filter(
				( filter ) => ! [ 'review', 'status' ].includes( filter.field )
			);
			if ( value ) {
				filters.push( {
					field: 'review',
					operator: 'isAny',
					value: [ value ],
				} );
			}
			if ( statusValue ) {
				filters.push( {
					field: 'status',
					operator: 'is',
					value: statusValue,
				} );
			}
			onChangeView( { ...view, filters, page: 1 } );
			setAnnounce( ( count ) => count + 1 );
			window.requestAnimationFrame( () => summaryRef.current?.focus() );
		},
		[ view, onChangeView ]
	);

	// Empty results: Clear filters, or Show all abilities, resets search and every filter.
	const clearFilters = useCallback( () => {
		onChangeView( { ...view, search: '', filters: [], page: 1 } );
		setAnnounce( ( count ) => count + 1 );
		window.requestAnimationFrame( () => summaryRef.current?.focus() );
	}, [ view, onChangeView ] );

	const openItem = useMemo(
		() => items.find( ( item ) => item.id === openId ) || null,
		[ items, openId ]
	);

	return (
		<div className="albert-page albert-page--full albert-abilities">
			{ /*
			 * `inert` with `aria-hidden` while the fly-in is open: hidden from
			 * assistive tech and out of the tab order, without relying on the
			 * fly-in's focus trap. A string, because React 18 has no boolean `inert`.
			 */ }
			<div
				className="albert-page__header albert-abilities__header"
				aria-hidden={ openItem ? true : undefined }
				inert={ openItem ? '' : undefined }
			>
				<div className="albert-page__text">
					<h1 className="albert-page__title">
						{ __( 'Abilities', 'albert-ai-butler' ) }
					</h1>
					<div className="albert-page__description">
						{ __(
							'Choose which abilities are available through Albert’s MCP endpoint. Open an ability to review its schema and permissions.',
							'albert-ai-butler'
						) }{ ' ' }
						<InfoPopover
							label={ __(
								'About what these switches change',
								'albert-ai-butler'
							) }
						>
							<p>
								{ __(
									'A switched-off ability is left out of Albert’s MCP endpoint, and refused there if an assistant calls it anyway.',
									'albert-ai-butler'
								) }
							</p>
							<p>
								{ __(
									'The ability stays registered in WordPress. Other plugins, the MCP Adapter default server and other MCP servers on this site can still use it.',
									'albert-ai-butler'
								) }
							</p>
						</InfoPopover>
					</div>
				</div>
			</div>

			{ /*
			 * Counts and Enable all / Disable all on one full-width row right
			 * above the list they change, as WordPress puts bulk actions in the
			 * tablenav, not beside the page title.
			 */ }
			<PolicyNotice policy={ policy } hidden={ !! openItem } />

			{ ! isLoading && (
				<div
					className="albert-abilities__summary-row"
					aria-hidden={ openItem ? true : undefined }
					inert={ openItem ? '' : undefined }
				>
					<p
						className="albert-abilities__summary"
						tabIndex={ -1 }
						ref={ summaryRef }
					>
						<SummaryCount
							count={ items.length }
							label={ __( 'registered', 'albert-ai-butler' ) }
							isActive={ list === '' && ! status }
							href={ SUMMARY_PAGE }
							onSelect={ () => showList( '' ) }
						/>
						<span aria-hidden="true">·</span>
						<SummaryCount
							count={ enabledCount }
							label={ __( 'enabled', 'albert-ai-butler' ) }
							isActive={ list === '' && status === 'enabled' }
							href={ `${ SUMMARY_PAGE }&status=enabled` }
							onSelect={ () => showList( '', 'enabled' ) }
						/>
						{ newCount > 0 && (
							<>
								<span aria-hidden="true">·</span>
								<SummaryCount
									count={ newCount }
									label={ __(
										'new, to review',
										'albert-ai-butler'
									) }
									isActive={ list === 'new' }
									href={ `${ SUMMARY_PAGE }&review=new` }
									onSelect={ () => showList( 'new' ) }
								/>
							</>
						) }
						{ deprecatedCount > 0 && (
							<>
								<span aria-hidden="true">·</span>
								<SummaryCount
									count={ deprecatedCount }
									label={ __(
										'deprecated',
										'albert-ai-butler'
									) }
									isActive={ list === 'deprecated' }
									href={ `${ SUMMARY_PAGE }&review=deprecated` }
									onSelect={ () => showList( 'deprecated' ) }
								/>
							</>
						) }
					</p>
					<div className="albert-abilities__bulk-all">
						<Button
							variant="tertiary"
							size="compact"
							disabled={ enabledCount === items.length }
							onClick={ () => setAllEnabled( true ) }
						>
							{ __( 'Enable all', 'albert-ai-butler' ) }
						</Button>
						<Button
							variant="tertiary"
							size="compact"
							disabled={ enabledCount === 0 }
							onClick={ () => setAllEnabled( false ) }
						>
							{ __( 'Disable all', 'albert-ai-butler' ) }
						</Button>
					</div>
				</div>
			) }

			{ error && (
				<div
					className="albert-abilities__error notice notice-error"
					role="alert"
					tabIndex={ -1 }
					ref={ errorRef }
				>
					<p>{ error }</p>
				</div>
			) }

			{ isLoading ? (
				<div className="albert-abilities__loading">
					<Spinner />
				</div>
			) : (
				<div
					className="albert-abilities__card"
					ref={ cardRef }
					aria-hidden={ openItem ? true : undefined }
					inert={ openItem ? '' : undefined }
				>
					<DataViews
						data={ data }
						fields={ fields }
						view={ view }
						onChangeView={ onChangeView }
						actions={ actions }
						defaultLayouts={ DEFAULT_LAYOUTS }
						paginationInfo={ paginationInfo }
						getItemId={ getItemId }
						onClickItem={ onClickItem }
						selection={ selection }
						onChangeSelection={ setSelection }
						empty={
							<EmptyResults
								view={ view }
								fields={ fields }
								onClear={ clearFilters }
								nothingToReview={
									onReviewList && newCount === 0
								}
							/>
						}
					>
						<Toolbar
							view={ view }
							onChangeView={ onChangeView }
							categories={ categories }
							sources={ sources }
							hasUndeclared={ hasUndeclared }
						/>
						{ hasSelection && (
							<div className="albert-abilities__bar">
								<DataViews.BulkActionToolbar
									onFocusAfter={ onBarAction }
								/>
							</div>
						) }
						{ ! hasSelection &&
							onReviewList &&
							listedNew.length > 0 && (
								<div className="albert-abilities__bar">
									<ReviewBar
										count={ listedNew.length }
										onReviewAll={ onReviewAll }
									/>
								</div>
							) }
						<DataViews.Layout />
						<DataViews.Footer />
					</DataViews>
				</div>
			) }

			{ openItem && (
				<FlyInPanel
					ability={ openItem }
					roles={ roles }
					ownSkills={ ownSkills }
					onClose={ onCloseFlyIn }
					onToggle={ onToggle }
					onSkillsChange={ onSkillsChange }
					onMarkReviewed={ ( ability ) =>
						markReviewed( [ ability ] )
					}
					onSwitch={ openSwitch }
					closeRequest={ panelCloseRequest }
				/>
			) }

			{ switchFrom?.switch && (
				<SwitchDialog
					toLabel={ switchFrom.switch.toLabel }
					offer={ switchOffer }
					replacementEnabled={
						!! items.find(
							( item ) => item.id === switchFrom.switch.to
						)?.enabled
					}
					isBusy={ isSwitching }
					onConfirm={ confirmSwitch }
					onCancel={ closeSwitch }
				/>
			) }

			{ undo && (
				<div className="albert-abilities__snackbar">
					<Snackbar
						key={ undo.key }
						// Without it the whole snackbar is one button, and
						// Undo inside it cannot be reached on its own. It also
						// keeps Undo until closed, with no timer to race.
						explicitDismiss
						onRemove={ () => {
							setUndo( null );
							focusAfterSnackbar();
						} }
						actions={ [
							{
								label: __( 'Undo', 'albert-ai-butler' ),
								onClick: () => {
									undo.revert();
									setUndo( null );
									speak(
										sprintf(
											/* translators: %s: what was undone, e.g. "“Find Posts” marked as reviewed." */
											__(
												'Undone: %s',
												'albert-ai-butler'
											),
											undo.message
										)
									);
									focusAfterSnackbar();
								},
							},
						] }
					>
						{ undo.message }
					</Snackbar>
				</div>
			) }

			{ bulkConfirm && (
				<ConfirmDialog
					isOpen
					onConfirm={ confirmBulkAll }
					onCancel={ () => setBulkConfirm( null ) }
					confirmButtonText={
						bulkConfirm === 'enable'
							? __( 'Enable all', 'albert-ai-butler' )
							: __( 'Disable all', 'albert-ai-butler' )
					}
				>
					{ bulkConfirm === 'enable'
						? __(
								'Enable every ability? This includes abilities that can create, change, or permanently delete data.',
								'albert-ai-butler'
						  )
						: __(
								'Disable every ability? None will be available through Albert’s MCP endpoint until you enable them again.',
								'albert-ai-butler'
						  ) }
				</ConfirmDialog>
			) }
		</div>
	);
}
