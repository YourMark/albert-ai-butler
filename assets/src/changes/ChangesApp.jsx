/**
 * Albert > Changes: what assistants changed, one row per changed thing under
 * the day of its latest change. Open a row for its history and Revert.
 */
import { Spinner } from '@wordpress/components';
import {
	Fragment,
	useCallback,
	useEffect,
	useMemo,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import Conversation from './Conversation';
import RevertDialog from './RevertDialog';
import ResultDialog, { needsDialog } from './ResultDialog';
import ThingRow, { NotRecordedRow, toggleId } from './ThingRow';
import { fetchHistory, fetchList, request } from './api';
import { dayLabel, dayOf } from './format';
import {
	API_VERSION,
	capabilities as resolveCapabilities,
	footerNodes,
	toolbarItems,
} from './seams';

const settings = window.albertChanges || {};

/**
 * The thing key the URL asks to open, as the Dashboard card links it.
 *
 * @return {string|null} The key.
 */
function thingFromUrl() {
	return new URLSearchParams( window.location.search ).get( 'thing' );
}

/**
 * Render the screen.
 *
 * @return {Element} The app.
 */
export default function ChangesApp() {
	const [ list, setList ] = useState( null );
	const [ things, setThings ] = useState( [] );
	const [ page, setPage ] = useState( 1 );
	const [ error, setError ] = useState( '' );
	const [ query, setQueryState ] = useState( {} );
	const [ open, setOpen ] = useState( () => {
		const key = thingFromUrl();
		return key ? { [ key ]: true } : {};
	} );
	const [ histories, setHistories ] = useState( {} );
	const [ reverting, setReverting ] = useState( null );
	const [ result, setResult ] = useState( null );
	const [ conversation, setConversation ] = useState( null );
	const [ notice, setNotice ] = useState( null );

	const load = useCallback(
		( nextPage = 1 ) =>
			fetchList( nextPage, query )
				.then( ( data ) => {
					setList( data );
					setPage( nextPage );
					setThings( ( current ) =>
						nextPage === 1
							? data.things
							: [ ...current, ...data.things ]
					);
				} )
				.catch( ( e ) => setError( e.message ) ),
		[ query ]
	);

	useEffect( () => {
		load( 1 );
	}, [ load ] );

	const loadHistory = useCallback( ( key ) => {
		setHistories( ( current ) => ( {
			...current,
			[ key ]: { loading: true },
		} ) );
		fetchHistory( key )
			.then( ( data ) =>
				setHistories( ( current ) => ( { ...current, [ key ]: data } ) )
			)
			.catch( ( e ) =>
				setHistories( ( current ) => ( {
					...current,
					[ key ]: { error: e.message },
				} ) )
			);
	}, [] );

	const loadEarlier = useCallback(
		( key ) => {
			const current = histories[ key ];
			if ( ! current?.next_before_id || current.loadingMore ) {
				return;
			}
			setHistories( ( all ) => ( {
				...all,
				[ key ]: { ...all[ key ], loadingMore: true },
			} ) );
			fetchHistory( key, current.next_before_id )
				.then( ( data ) =>
					setHistories( ( all ) => {
						const seen = new Set(
							all[ key ].dots.map( ( d ) => d.id )
						);
						return {
							...all,
							[ key ]: {
								...all[ key ],
								dots: [
									...all[ key ].dots,
									...data.dots.filter(
										( d ) => ! seen.has( d.id )
									),
								],
								next_before_id: data.next_before_id,
								loadingMore: false,
							},
						};
					} )
				)
				.catch( () =>
					setHistories( ( all ) => ( {
						...all,
						[ key ]: { ...all[ key ], loadingMore: false },
					} ) )
				);
		},
		[ histories ]
	);

	// Load the history of every open row that has none yet.
	useEffect( () => {
		Object.keys( open )
			.filter( ( key ) => open[ key ] && ! histories[ key ] )
			.forEach( loadHistory );
	}, [ open, histories, loadHistory ] );

	const reloadAll = useCallback( () => {
		setHistories( {} );
		return load( 1 );
	}, [ load ] );

	const caps = useMemo(
		() => resolveCapabilities( list?.capabilities ),
		[ list ]
	);
	const retention = list?.retention || { days: 0 };

	const notify = useCallback( ( message, type = 'info' ) => {
		// The polite live region below announces it; speak() would say it twice.
		setNotice( { message, type } );
	}, [] );

	const baseCtx = useMemo(
		() => ( {
			apiVersion: API_VERSION,
			surface: 'screen',
			capabilities: caps,
			retention,
			api: { request, notify },
			i18n: { __ },
		} ),
		[ caps, retention, notify ]
	);

	const ctxFor = ( dot, thing, history ) => ( {
		...baseCtx,
		thing,
		dot,
		history: {
			dots: history.dots,
			reload: () => loadHistory( thing.key ),
		},
		api: {
			...baseCtx.api,
			openRevert: ( dotId, { includeLater = false } = {} ) => {
				const target = history.dots.find( ( d ) => d.id === dotId );
				if ( target ) {
					setReverting( { thing, dot: target, includeLater } );
				}
			},
		},
	} );

	const afterRevert = ( outcome, labels, edit, focusId ) => {
		setReverting( null );
		setConversation( null );
		reloadAll();
		if ( needsDialog( outcome ) ) {
			setResult( { result: outcome, labels, edit, focusId } );
			return;
		}
		const trashed = ( outcome.trashed || [] ).length > 0;
		const notes = ( outcome.notes || [] ).map( ( note ) => note.message );
		notify(
			[
				trashed
					? __(
							'Reverted. It is in the trash, so you can still bring it back. WordPress empties the trash after 30 days.',
							'albert-ai-butler'
					  )
					: __(
							'Reverted. Albert checked afterwards: it is back as it was.',
							'albert-ai-butler'
					  ),
				...notes,
			].join( ' ' ),
			'success'
		);
	};

	const notRecorded = list?.not_recorded;
	const days = retention.days;
	const notRecordedDays = notRecorded?.days || 14;
	const groups = useMemo( () => {
		const byDay = new Map();
		things.forEach( ( thing ) => {
			const rows = byDay.get( thing.day ) || [];
			rows.push( { at: thing.latest_at, thing } );
			byDay.set( thing.day, rows );
		} );
		( notRecorded?.rows || [] ).forEach( ( line ) => {
			const day = dayOf( line.at );
			const rows = byDay.get( day ) || [];
			rows.push( { at: line.at, line } );
			byDay.set( day, rows );
		} );
		return [ ...byDay.entries() ]
			.sort( ( a, b ) => ( a[ 0 ] < b[ 0 ] ? 1 : -1 ) )
			.map( ( [ day, rows ] ) => [
				day,
				rows.sort( ( a, b ) => ( a.at < b.at ? 1 : -1 ) ),
			] );
	}, [ things, notRecorded ] );

	const setQuery = ( partial ) =>
		setQueryState( ( current ) => ( { ...current, ...partial } ) );
	const toolbar = toolbarItems( { ...baseCtx, query, setQuery } );
	const footer = footerNodes( baseCtx );

	const empty = list && things.length === 0 && ! notRecorded?.count;
	const expiredOnly =
		things.length > 0 &&
		things.every(
			( thing ) =>
				thing.latest?.revert?.state === 'cannot' &&
				[ 'expired', 'revision_gone' ].includes(
					thing.latest.revert.reason
				)
		);

	return (
		<div className="albert-page albert-changes">
			<header className="albert-page__header">
				<div className="albert-page__text">
					<h1 className="albert-page__title" tabIndex={ -1 }>
						{ __( 'Changes', 'albert-ai-butler' ) }
					</h1>
					<p className="albert-page__description">
						{ settings.seesAll &&
							days > 0 &&
							sprintf(
								/* translators: %d: number of days. */
								__(
									'What assistants changed on this site in the last %d days. Open an item to see its history and revert a change. Edits people make are shown for context and are never reverted.',
									'albert-ai-butler'
								),
								days
							) }
						{ settings.seesAll &&
							days === 0 &&
							__(
								'What assistants changed on this site. Open an item to see its history and revert a change. Edits people make are shown for context and are never reverted.',
								'albert-ai-butler'
							) }
						{ ! settings.seesAll &&
							days > 0 &&
							sprintf(
								/* translators: %d: number of days. */
								__(
									'What your assistants changed on this site in the last %d days. You see the changes made through your own connections, and you can revert the ones you could have made yourself.',
									'albert-ai-butler'
								),
								days
							) }
						{ ! settings.seesAll &&
							days === 0 &&
							__(
								'What your assistants changed on this site. You see the changes made through your own connections, and you can revert the ones you could have made yourself.',
								'albert-ai-butler'
							) }
					</p>
				</div>
			</header>

			{ toolbar.length > 0 && (
				<div className="albert-changes__toolbar">
					{ toolbar.map( ( item ) => (
						<Fragment key={ item.id }>
							{ item.render( { ...baseCtx, query, setQuery } ) }
						</Fragment>
					) ) }
				</div>
			) }

			<div aria-live="polite">
				{ notice && (
					<div
						className={ `albert-hint albert-hint--${
							notice.type === 'success' ? 'info' : 'warning'
						} albert-changes__notice` }
					>
						<span
							className={ `dashicons dashicons-${
								notice.type === 'success' ? 'yes' : 'warning'
							}` }
							aria-hidden="true"
						/>
						<p>{ notice.message }</p>
					</div>
				) }
			</div>

			{ error && (
				<p className="albert-hint albert-hint--warning" role="alert">
					{ error }
				</p>
			) }
			{ ! list && ! error && (
				<p role="status">
					<Spinner /> { __( 'Loading changes…', 'albert-ai-butler' ) }
				</p>
			) }

			{ notRecorded?.count > 0 && (
				<div className="albert-hint albert-hint--warning albert-changes__notice">
					<span
						className="dashicons dashicons-warning"
						aria-hidden="true"
					/>
					<div>
						<p>
							<strong>
								{ sprintf(
									/* translators: 1: number of changes, 2: number of days. */
									_n(
										'%1$d change in the last %2$d days was not recorded, so it can’t be reverted.',
										'%1$d changes in the last %2$d days were not recorded, so they can’t be reverted.',
										notRecorded.count,
										'albert-ai-butler'
									),
									notRecorded.count,
									notRecordedDays
								) }
							</strong>
						</p>
						<p>
							{ __(
								'Each one says why below. Albert records everything else as usual.',
								'albert-ai-butler'
							) }
						</p>
					</div>
				</div>
			) }

			{ expiredOnly && (
				<p className="albert-hint">
					{ __(
						'Nothing here can be reverted any more. The changes are still listed so you can see what happened, until they are removed.',
						'albert-ai-butler'
					) }
				</p>
			) }

			{ empty && (
				<section
					className="albert-card"
					aria-labelledby="albert-changes-empty"
				>
					<div className="albert-empty-state">
						<span
							className="dashicons dashicons-backup"
							aria-hidden="true"
						/>
						<h2
							className="albert-card__title"
							id="albert-changes-empty"
						>
							{ days > 0
								? sprintf(
										/* translators: %d: number of days. */
										__(
											'No assistant changes in the last %d days',
											'albert-ai-butler'
										),
										days
								  )
								: __(
										'No assistant changes to revert',
										'albert-ai-butler'
								  ) }
						</h2>
						<p>
							{ days > 0
								? sprintf(
										/* translators: %d: number of days. */
										__(
											'When an assistant changes a post, page, image, category, tag or user through Albert, it shows up here and you can revert it for %d days.',
											'albert-ai-butler'
										),
										days
								  )
								: __(
										'When an assistant changes a post, page, image, category, tag or user through Albert, it shows up here. You can revert it until three later conversations have changed the same item.',
										'albert-ai-butler'
								  ) }
						</p>
						<p className="albert-changes__footnote">
							{ sprintf(
								/* translators: %d: number of days. */
								__(
									'Recording is on. Nothing failed to record in the last %d days.',
									'albert-ai-butler'
								),
								notRecordedDays
							) }
						</p>
					</div>
				</section>
			) }

			{ groups.map( ( [ day, rows ] ) => (
				<section
					key={ day }
					className="albert-changes__day"
					aria-labelledby={ `albert-day-${ day }` }
				>
					<h2
						className="albert-changes__day-title"
						id={ `albert-day-${ day }` }
					>
						{ dayLabel( day ) }
					</h2>
					<ul className="albert-things">
						{ rows.map( ( row ) =>
							row.thing ? (
								<ThingRow
									key={ row.thing.key }
									thing={ row.thing }
									open={ !! open[ row.thing.key ] }
									onToggle={ () =>
										setOpen( ( current ) => ( {
											...current,
											[ row.thing.key ]:
												! current[ row.thing.key ],
										} ) )
									}
									history={ histories[ row.thing.key ] }
									onEarlier={ () =>
										loadEarlier( row.thing.key )
									}
									ctxFor={ ctxFor }
									onConversation={ setConversation }
								/>
							) : (
								<NotRecordedRow
									key={ `n-${ row.line.change_id }` }
									line={ row.line }
								/>
							)
						) }
					</ul>
				</section>
			) ) }

			{ list && page < list.pages && (
				<p className="albert-changes__more">
					<button
						type="button"
						className="button"
						onClick={ () => load( page + 1 ) }
					>
						{ __( 'Show older changes', 'albert-ai-butler' ) }
					</button>
				</p>
			) }

			{ list &&
				! empty &&
				footer.map( ( node ) => (
					<Fragment key={ node.id }>
						{ node.render( baseCtx ) }
					</Fragment>
				) ) }

			{ reverting && (
				<RevertDialog
					thing={ reverting.thing }
					dot={ reverting.dot }
					includeLater={ reverting.includeLater }
					returnFocus={ toggleId( reverting.thing.key ) }
					onClose={ () => setReverting( null ) }
					onDone={ ( outcome ) =>
						afterRevert(
							outcome,
							{ [ reverting.thing.key ]: '' },
							reverting.thing.links?.edit,
							toggleId( reverting.thing.key )
						)
					}
				/>
			) }

			{ conversation && (
				<Conversation
					changeId={ conversation }
					onClose={ () => setConversation( null ) }
					onDone={ ( outcome, labels ) =>
						afterRevert( outcome, labels )
					}
				/>
			) }

			{ result && (
				<ResultDialog
					result={ result.result }
					labels={ result.labels }
					edit={ result.edit }
					returnFocus={ result.focusId }
					onClose={ () => setResult( null ) }
				/>
			) }
		</div>
	);
}
