/**
 * Abilities admin app.
 *
 * Renders the registered abilities as a table, grid or list (see
 * ../shared/data-views) with search, filters, sort, density, layout switch,
 * pagination, and an in-row enabled toggle. Data is loaded once over REST and filtered/sorted/paginated
 * client-side via filterSortAndPaginate. Clicking an ability opens the detail
 * fly-in (FlyInPanel); rows can be bulk enabled/disabled from the selection
 * toolbar, and the header offers Enable all / Disable all.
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
	dismissReviewNotice,
	fetchAbilities,
	markAbilitiesReviewed,
	restoreUnreviewed,
	setAbilityEnabled,
	setAbilitiesEnabledBulk,
} from './api';
import { getFields } from './fields';
import { viewFromUrl, syncViewToUrl, openIdFromUrl } from './url';
import Toolbar from './Toolbar';
import { withRowTransition } from './rowTransition';
import useNarrowLayout from '../shared/useNarrowLayout';
import FlyInPanel from './FlyInPanel';
import PolicyNotice from './PolicyNotice';
import ReviewNotice from './ReviewNotice';
import { filterValue, setFilter } from '../shared/ToolbarControls';
import {
	NOTHING_KEPT,
	applyFilterAs,
	backToReview,
	keep,
	release,
	scopeOf,
} from './keepInView';
import InfoPopover from '../shared/InfoPopover';

// The row's open button.
const TITLE_BUTTONS = '.albert-data-views__title-button';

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

export default function AbilitiesApp() {
	const [ items, setItems ] = useState( [] );
	const [ categories, setCategories ] = useState( [] );
	const [ sources, setSources ] = useState( [] );
	const [ roles, setRoles ] = useState( [] );
	const [ policy, setPolicy ] = useState( null );
	// The last review, offered for undo in a snackbar: { key, message, revert }.
	const [ undo, setUndo ] = useState( null );
	const [ reviewNoticeDismissed, setReviewNoticeDismissed ] =
		useState( false );
	const [ ownSkills, setOwnSkills ] = useState( [] );
	// Initialise from the URL so a shared/bookmarked link opens pre-filtered.
	const [ view, setView ] = useState( () => viewFromUrl( DEFAULT_VIEW ) );
	// Rows a switch would take out of this view; see keepInView.js.
	const [ kept, setKept ] = useState( NOTHING_KEPT );
	// Read by the toggle callbacks, so fields are not rebuilt on every view change.
	const keptRef = useRef( kept );
	keptRef.current = kept;
	const viewRef = useRef( view );
	viewRef.current = view;
	const releaseFromView = useCallback(
		( ids ) => setKept( ( prev ) => release( prev, ids ) ),
		[]
	);
	const scope = scopeOf( view );
	useEffect( () => setKept( NOTHING_KEPT ), [ scope ] );

	const onChangeView = useNarrowLayout( view, setView );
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

	/*
	 * A review can remove the control that had focus: the row's menu, the
	 * notice's buttons. Set before the update, read after it: a row index (the
	 * title button now in that place) or 'summary' (the counts line).
	 */
	const focusAfterReview = useRef( null );
	// A review's own message is in the snackbar; a count said after it would
	// replace it in the screen reader's queue.
	const reviewing = useRef( false );
	const cardRef = useRef( null );
	const summaryRef = useRef( null );
	const dataRef = useRef( [] );

	// Move focus to the error banner when one appears so it isn't missed.
	const errorRef = useRef( null );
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
				setReviewNoticeDismissed( !! payload.reviewNoticeDismissed );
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
		setError(
			__(
				'Could not save your changes. Please try again.',
				'albert-ai-butler'
			)
		);
		setKept( NOTHING_KEPT );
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
	 * Say what a review did and offer to take it back. `previous` are the rows
	 * as they were; when `toggled`, their switches go back too, before they
	 * return to the review list (a toggle reviews, so the order matters).
	 */
	const offerUndo = useCallback(
		( message, previous, toggled ) => {
			const reviewed = previous.filter( ( row ) => row.isNew );
			if ( reviewed.length === 0 ) {
				// An older Undo would revert rows this change has moved on from.
				setUndo( null );
				return;
			}
			const revert = () => {
				releaseFromView( previous.map( ( row ) => row.id ) );
				setItems( ( prev ) =>
					prev.map( ( row ) => {
						const before = previous.find(
							( old ) => old.id === row.id
						);
						return before
							? {
									...row,
									enabled: before.enabled,
									isNew: before.isNew,
									newSince: before.newSince,
							  }
							: row;
					} )
				);
				const switchBack = toggled
					? Promise.all(
							[ true, false ].map( ( state ) => {
								const ids = previous
									.filter( ( row ) => row.enabled === state )
									.map( ( row ) => row.id );
								return ids.length
									? setAbilitiesEnabledBulk( ids, state )
									: null;
							} )
					  )
					: Promise.resolve();
				switchBack
					.then( () =>
						restoreUnreviewed(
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
			setUndo( { key: Date.now(), message, revert } );
		},
		[ failed, releaseFromView ]
	);

	/*
	 * A kept new row switched back to how it was gets its review undone too:
	 * otherwise it sits reviewed and off, looking untouched, with no Undo.
	 * Returns `id => newSince` for the rows it took back; the caller saves the
	 * switch and then restores them.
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
			reviewing.current = true;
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
							__(
								'%d abilities are back as they were, and new again, to review.',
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
					.then( () => restoreUnreviewed( since ) )
					.catch( failed );
				return;
			}
			setKept( ( prev ) =>
				keep( prev, viewRef.current, [ item ], {
					enabled,
					isNew: false,
				} )
			);
			if ( item.isNew ) {
				// The row may leave the "New" list and take the focused switch with it.
				focusAfterReview.current = dataRef.current.findIndex(
					( row ) => row.id === item.id
				);
				reviewing.current = true;
			}
			setItems( ( prev ) =>
				prev.map( ( row ) =>
					row.id === item.id ? { ...row, enabled, isNew: false } : row
				)
			);
			offerUndo(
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
				true
			);
			setAbilityEnabled( item.id, enabled )
				.then( ( updated ) =>
					setItems( ( prev ) =>
						prev.map( ( row ) =>
							row.id === updated.id ? updated : row
						)
					)
				)
				.catch( ( err ) => {
					// Revert the optimistic change; its Undo has nothing to undo.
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
		[ offerUndo, returnToReview, failed ]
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
			reviewing.current ||= reviewedCount > 0;
			offerUndo(
				sprintf(
					/* translators: %d: number of new abilities. */
					enabled
						? _n(
								'Switched on. %d new ability marked as reviewed.',
								'Switched on. %d new abilities marked as reviewed.',
								reviewedCount,
								'albert-ai-butler'
						  )
						: _n(
								'Switched off. %d new ability marked as reviewed.',
								'Switched off. %d new abilities marked as reviewed.',
								reviewedCount,
								'albert-ai-butler'
						  ),
					reviewedCount
				),
				switched,
				true
			);
			setAbilitiesEnabledBulk( ids, enabled )
				.then( () =>
					Object.keys( since ).length
						? restoreUnreviewed( since )
						: null
				)
				.catch( failed );
			setSelection( [] );
		},
		[ offerUndo, failed, returnToReview ]
	);

	/*
	 * Keeps the abilities switched off: reviewing is choosing, and off is a
	 * choice. `all` is "Mark all as reviewed", which releases every kept row.
	 */
	const markReviewed = useCallback(
		( selectedItems, focusTo = null, all = false ) => {
			setError( null );
			const reviewed = selectedItems.filter( ( item ) => item.isNew );
			if ( reviewed.length === 0 ) {
				return;
			}
			const ids = reviewed.map( ( item ) => item.id );
			focusAfterReview.current = focusTo;
			reviewing.current = true;
			const update = () => {
				setKept( ( prev ) =>
					all ? NOTHING_KEPT : release( prev, ids )
				);
				setItems( ( prev ) =>
					prev.map( ( row ) =>
						ids.includes( row.id ) ? { ...row, isNew: false } : row
					)
				);
			};
			// Only the review list loses the rows, so only it animates.
			if ( filterValue( viewRef.current, 'review' ) === 'new' ) {
				withRowTransition( cardRef.current, update );
			} else {
				update();
			}
			offerUndo(
				reviewed.length === 1
					? sprintf(
							/* translators: %s: ability label. */
							__(
								'“%s” marked as reviewed.',
								'albert-ai-butler'
							),
							reviewed[ 0 ].label
					  )
					: sprintf(
							/* translators: %d: number of abilities. */
							__(
								'%d abilities marked as reviewed.',
								'albert-ai-butler'
							),
							reviewed.length
					  ),
				reviewed,
				false
			);
			markAbilitiesReviewed( ids ).catch( failed );
			setSelection( [] );
		},
		[ offerUndo, failed ]
	);

	const onReviewPage = filterValue( view, 'review' ) === 'new';

	// Real links, so they can open in a new tab; a plain click changes the view
	// in place and keeps an Undo that is still on screen.
	const inPlace = useCallback(
		( change ) => ( event ) => {
			if (
				event.button !== 0 ||
				event.metaKey ||
				event.ctrlKey ||
				event.shiftKey ||
				event.altKey
			) {
				return;
			}
			event.preventDefault();
			change();
		},
		[]
	);
	const showNew = inPlace( () =>
		setFilter( view, onChangeView, 'review', 'new' )
	);
	const showAll = inPlace( () =>
		onChangeView( { ...view, search: '', filters: [], page: 1 } )
	);

	// The notice's button is gone once it is dismissed, so say what happened.
	const onDismissReviewNotice = useCallback( () => {
		focusAfterReview.current = 'summary';
		setReviewNoticeDismissed( true );
		speak( __( 'Notice dismissed.', 'albert-ai-butler' ) );
		dismissReviewNotice().catch( () => {} );
	}, [] );

	// Both "all" actions confirm via a styled dialog — enabling can expose
	// write/delete abilities, and disabling all cuts off every integration.
	const setAllEnabled = useCallback( ( enabled ) => {
		setBulkConfirm( enabled ? 'enable' : 'disable' );
	}, [] );

	const confirmBulkAll = useCallback( () => {
		bulkToggle( items, bulkConfirm === 'enable' );
		setBulkConfirm( null );
	}, [ items, bulkConfirm, bulkToggle ] );

	const actions = useMemo(
		() => [
			{
				id: 'enable',
				label: __( 'Enable', 'albert-ai-butler' ),
				supportsBulk: true,
				isEligible: ( item ) => ! item.enabled,
				callback: ( selectedItems, { onActionPerformed } = {} ) => {
					bulkToggle( selectedItems, true );
					onActionPerformed?.( selectedItems );
				},
			},
			{
				id: 'disable',
				label: __( 'Disable', 'albert-ai-butler' ),
				supportsBulk: true,
				isEligible: ( item ) => item.enabled,
				callback: ( selectedItems, { onActionPerformed } = {} ) => {
					bulkToggle( selectedItems, false );
					onActionPerformed?.( selectedItems );
				},
			},
			{
				id: 'mark-reviewed',
				label: __( 'Mark as reviewed', 'albert-ai-butler' ),
				supportsBulk: true,
				isEligible: ( item ) => item.isNew,
				callback: ( selectedItems, { onActionPerformed } = {} ) => {
					markReviewed( selectedItems );
					onActionPerformed?.( selectedItems );
				},
			},
		],
		[ bulkToggle, markReviewed ]
	);

	// Badges are contributed per-row by add-ons (via the PHP
	// `albert/abilities/payload_row` filter), so the filter options are the
	// deduped union of every badge present in the loaded data.
	const badges = useMemo( () => {
		const seen = new Map();
		items.forEach( ( item ) => {
			if ( ! Array.isArray( item.badges ) ) {
				return;
			}
			item.badges.forEach( ( badge ) => {
				if ( ! seen.has( badge.id ) ) {
					seen.set( badge.id, {
						value: badge.id,
						label: badge.label,
					} );
				}
			} );
		} );
		return [ ...seen.values() ];
	}, [ items ] );

	const fields = useMemo(
		() =>
			getFields( {
				categories,
				sources,
				badges,
				onToggle,
				onMarkReviewed: ( item ) =>
					markReviewed(
						[ item ],
						dataRef.current.findIndex(
							( row ) => row.id === item.id
						)
					),
			} ),
		[ categories, sources, badges, onToggle, markReviewed ]
	);

	const { data, paginationInfo } = useMemo(
		() =>
			filterSortAndPaginate(
				applyFilterAs( items, kept, view ),
				view,
				fields
			),
		[ items, kept, view, fields ]
	);
	dataRef.current = data;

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
			const next =
				target === 'summary'
					? null
					: titles[ target ] ?? titles[ target - 1 ];
			( next ?? summaryRef.current )?.focus();
		} );
	}, [ items, reviewNoticeDismissed ] );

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
	}, [ paginationInfo.totalItems, isLoading ] );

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
		focusItem( openId );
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

	const openItem = useMemo(
		() => items.find( ( item ) => item.id === openId ) || null,
		[ items, openId ]
	);

	return (
		<div className="albert-page albert-page--full albert-abilities">
			{ /*
			 * `inert` as well as `aria-hidden`, and the pair is the point.
			 * `aria-hidden` only hides from assistive tech; it leaves the
			 * content tabbable, which is a WCAG 4.1.2 failure the moment
			 * anything can reach it. Today nothing can, because the fly-in traps
			 * focus (verified: 30 tabs, focus never left the dialog), but that
			 * makes correctness depend on a JS trap holding. `inert` is the
			 * browser enforcing it, so the trap becomes belt rather than
			 * load-bearing. Passed as a string because this is React 18, where
			 * `inert` is not yet a known boolean prop.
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
					<p className="albert-page__description">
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
					</p>
				</div>
			</div>

			{ /*
			 * Counts and the two bulk actions, on one full-width row directly
			 * above the list.
			 *
			 * Not in `.albert-page__actions`. That slot is documented as
			 * "primary control and/or save state" and is used for a Back link
			 * and a save status elsewhere; WordPress puts the *create* action
			 * beside a page title ("Add Plugin", "Add Post", "Add User", all
			 * hugging the heading) and puts bulk operations in the tablenav
			 * directly above the table. Enabling or disabling 118 abilities is
			 * a bulk operation on the list below, so the header anchor is the
			 * wrong home for it twice over: wrong kind of action, and far from
			 * the data it changes.
			 *
			 * It also cannot live inside `.albert-page__text`, which is where it
			 * started: that block is capped at the description's measure, so
			 * the buttons right-aligned to 822px while the card, the toolbar and
			 * the table all ended at 1380px. Aligning to an edge nothing draws
			 * is what read as broken.
			 *
			 * Full width, `space-between`: the counts on the left and the
			 * actions that change those counts on the right, sharing the list's
			 * own measure.
			 */ }
			<PolicyNotice policy={ policy } hidden={ !! openItem } />

			{ /* The notice belongs to the review page (`review=new`), where the work is. */ }
			{ ! isLoading && ! reviewNoticeDismissed && onReviewPage && (
				<ReviewNotice
					count={ newCount }
					onReviewAll={ () => markReviewed( items, 'summary', true ) }
					onDismiss={ onDismissReviewNotice }
					hidden={ !! openItem }
				/>
			) }

			{ ! isLoading && (
				<div
					className="albert-abilities__summary-row"
					aria-hidden={ openItem ? true : undefined }
					inert={ openItem ? '' : undefined }
				>
					<p
						className="albert-abilities__summary"
						aria-live="polite"
						tabIndex={ -1 }
						ref={ summaryRef }
					>
						<span>
							<strong>{ items.length }</strong>{ ' ' }
							{ __( 'registered', 'albert-ai-butler' ) }
						</span>
						<span aria-hidden="true">·</span>
						<span>
							<strong>{ enabledCount }</strong>{ ' ' }
							{ __( 'enabled', 'albert-ai-butler' ) }
						</span>
						{ newCount > 0 && (
							<>
								<span aria-hidden="true">·</span>
								{ /*
								 * The way into the review page, which the Dashboard
								 * links to as well. The same element on it, marked
								 * current, so the live region does not hear a swap.
								 */ }
								<a
									className="albert-abilities__review-link"
									href="admin.php?page=albert-abilities&review=new"
									aria-current={
										onReviewPage ? 'page' : undefined
									}
									onClick={ showNew }
								>
									<strong>{ newCount }</strong>{ ' ' }
									{ __(
										'new, to review',
										'albert-ai-butler'
									) }
								</a>
							</>
						) }
						{ newCount === 0 && onReviewPage && (
							<>
								<span aria-hidden="true">·</span>
								<span>
									{ __(
										'Nothing left to review.',
										'albert-ai-butler'
									) }{ ' ' }
									<a
										className="albert-abilities__review-link"
										href="admin.php?page=albert-abilities"
										onClick={ showAll }
									>
										{ __(
											'Show all abilities',
											'albert-ai-butler'
										) }
									</a>
								</span>
							</>
						) }
					</p>
					<div className="albert-abilities__bulk-all">
						<Button
							variant="secondary"
							size="compact"
							disabled={ enabledCount === items.length }
							onClick={ () => setAllEnabled( true ) }
						>
							{ __( 'Enable all', 'albert-ai-butler' ) }
						</Button>
						<Button
							variant="secondary"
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
					>
						<Toolbar
							view={ view }
							onChangeView={ onChangeView }
							categories={ categories }
							sources={ sources }
							badges={ badges }
							hasUndeclared={ hasUndeclared }
							hasNew={ newCount > 0 }
						/>
						{ selection.length > 0 && (
							<div className="albert-abilities__bulkbar">
								<DataViews.BulkActionToolbar />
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
						onRemove={ () => setUndo( null ) }
						actions={ [
							{
								label: __( 'Undo', 'albert-ai-butler' ),
								onClick: () => {
									undo.revert();
									setUndo( null );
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
