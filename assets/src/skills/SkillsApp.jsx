/**
 * Albert → Skills screen.
 *
 * Every skill on the site, with the switch at the end of each row. A name
 * opens the panel to read or edit it. Data loads once over REST and is
 * filtered client-side by DataViews.
 */
import { DataViews, filterSortAndPaginate } from '@wordpress/dataviews/wp';
import { Spinner } from '@wordpress/components';
import {
	createInterpolateElement,
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { fetchSkills, setSkillEnabled, setSkillsEnabled } from './api';
import { OWN, getFields } from './fields';
import { viewFromUrl, syncViewToUrl } from './url';
import AddMenu from './AddMenu';
import SkillList from './SkillList';
import Toolbar from './Toolbar';
import SkillFlyIn from './SkillFlyIn';
import { filterValue } from '../shared/ToolbarControls';
import UploadDialog from './UploadDialog';
import { errorMessage } from './parts';
import InfoPopover from '../shared/InfoPopover';

const NEW_SKILL = '\u0000new';

const DEFAULT_VIEW = {
	type: 'table',
	search: '',
	page: 1,
	perPage: 50,
	fields: [],
	sort: { field: 'title', direction: 'asc' },
	filters: [],
};

const DEFAULT_LAYOUTS = { table: {} };

export default function SkillsApp() {
	const [ items, setItems ] = useState( [] );
	const [ payload, setPayload ] = useState( {
		templates: {},
		abilities: [],
		maxBytes: 32768,
	} );
	const [ view, setView ] = useState( () => viewFromUrl( DEFAULT_VIEW ) );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( null );
	const [ isReachable, setIsReachable ] = useState( true );
	// `&skill=<slug>` opens that skill, as the Abilities screen links to it.
	const [ openSlug, setOpenSlug ] = useState( () =>
		new URLSearchParams( window.location.search ).get( 'skill' )
	);
	const [ exampleId, setExampleId ] = useState( null );
	const [ uploading, setUploading ] = useState( false );
	const [ selection, setSelection ] = useState( [] );
	const addRef = useRef( null );
	const errorRef = useRef( null );
	// What opened the fly-in, to take focus back on close.
	const openerRef = useRef( null );

	useEffect( () => {
		syncViewToUrl( view );
	}, [ view ] );

	// Drop `&skill=` once that fly-in is closed, so a reload shows the list.
	useEffect( () => {
		const url = new URL( window.location.href );
		if ( ! openSlug && url.searchParams.has( 'skill' ) ) {
			url.searchParams.delete( 'skill' );
			window.history.replaceState( null, '', url );
		}
	}, [ openSlug ] );

	useEffect( () => {
		if ( error ) {
			errorRef.current?.focus();
		}
	}, [ error ] );

	useEffect( () => {
		let active = true;
		fetchSkills()
			.then( ( result ) => {
				if ( ! active ) {
					return;
				}
				setItems(
					Array.isArray( result?.skills ) ? result.skills : []
				);
				setIsReachable( result?.reachable !== false );
				setPayload( {
					templates: result?.templates || {},
					abilities: result?.abilities || [],
					maxBytes: result?.maxBytes || 32768,
				} );
			} )
			.catch( ( err ) => active && setError( errorMessage( err ) ) )
			.finally( () => active && setIsLoading( false ) );
		return () => {
			active = false;
		};
	}, [] );

	const replaceRow = useCallback( ( row ) => {
		setItems( ( prev ) => {
			const exists = prev.some( ( item ) => item.slug === row.slug );
			return exists
				? prev.map( ( item ) =>
						item.slug === row.slug ? row : item
				  )
				: [ ...prev, row ];
		} );
	}, [] );

	const onToggle = useCallback(
		( item, enabled ) => {
			setError( null );
			replaceRow( { ...item, enabled } );
			setSkillEnabled( item.slug, enabled )
				.then( ( row ) => {
					replaceRow( row );
					speak(
						sprintf(
							/* translators: %s: skill name. */
							enabled
								? __( '“%s” enabled.', 'albert-ai-butler' )
								: __( '“%s” disabled.', 'albert-ai-butler' ),
							item.title
						)
					);
				} )
				.catch( ( err ) => {
					replaceRow( item );
					setError( errorMessage( err ) );
				} );
		},
		[ replaceRow ]
	);

	const onToggleMany = useCallback( ( skills, enabled ) => {
		const slugs = skills.map( ( item ) => item.slug );
		// Puts each given row in place of the one with its slug.
		const place = ( rows ) =>
			setItems( ( prev ) =>
				prev.map(
					( item ) =>
						rows.find( ( row ) => row.slug === item.slug ) || item
				)
			);
		setError( null );
		setSelection( [] );
		place( skills.map( ( item ) => ( { ...item, enabled } ) ) );
		setSkillsEnabled( slugs, enabled )
			.then( ( result ) => {
				place( result.skills );
				speak(
					sprintf(
						/* translators: %d: number of skills. */
						enabled
							? _n(
									'%d skill enabled.',
									'%d skills enabled.',
									slugs.length,
									'albert-ai-butler'
							  )
							: _n(
									'%d skill disabled.',
									'%d skills disabled.',
									slugs.length,
									'albert-ai-butler'
							  ),
						slugs.length
					)
				);
			} )
			.catch( ( err ) => {
				place( skills );
				setError( errorMessage( err ) );
			} );
	}, [] );

	const onSaved = useCallback(
		( row ) => {
			replaceRow( row );
			setOpenSlug( row.slug );
		},
		[ replaceRow ]
	);

	// Focus goes back to what opened the fly-in, or to "Add skill" when that is gone.
	const returnFocus = useCallback( () => {
		window.requestAnimationFrame( () => {
			const doc = addRef.current?.ownerDocument;
			if (
				! doc ||
				( doc.activeElement && doc.activeElement !== doc.body )
			) {
				return;
			}
			const opener = openerRef.current;
			openerRef.current = null;
			if ( opener?.isConnected && opener !== doc.body ) {
				opener.focus();
			} else {
				addRef.current?.focus();
			}
		} );
	}, [] );

	const open = useCallback( ( slug ) => {
		const active = addRef.current?.ownerDocument?.activeElement;
		openerRef.current = active || null;
		setOpenSlug( slug );
	}, [] );

	const onAdd = useCallback(
		( id ) => {
			setExampleId( id );
			open( NEW_SKILL );
		},
		[ open ]
	);

	const onDeleted = useCallback(
		( slug, row ) => {
			if ( row ) {
				replaceRow( row );
			} else {
				setItems( ( prev ) =>
					prev.filter( ( item ) => item.slug !== slug )
				);
			}
			// Unless they closed it and opened another since.
			setOpenSlug( ( current ) => ( current === slug ? null : current ) );
			speak( __( 'Skill deleted.', 'albert-ai-butler' ) );
			returnFocus();
		},
		[ replaceRow, returnFocus ]
	);

	const onAdded = useCallback(
		( row ) => {
			setUploading( false );
			// After the dialog has returned focus, so the fly-in can take it.
			window.requestAnimationFrame( () => {
				replaceRow( row );
				setOpenSlug( ( current ) => current || row.slug );
				speak( __( 'Skill added.', 'albert-ai-butler' ) );
			} );
		},
		[ replaceRow ]
	);

	// "This site" is always a choice: with no skills of their own yet, it explains how to write one.
	const sources = useMemo(
		() => [
			...[
				...new Set(
					items
						.filter( ( item ) => ! item.own )
						.map( ( item ) => item.source )
				),
			]
				.sort()
				.map( ( value ) => ( { value, label: value } ) ),
			{ value: OWN, label: __( 'This site', 'albert-ai-butler' ) },
		],
		[ items ]
	);

	const fields = useMemo( () => getFields( sources ), [ sources ] );

	const { data, paginationInfo } = useMemo(
		() => filterSortAndPaginate( items, view, fields ),
		[ items, view, fields ]
	);

	const isFirstResult = useRef( true );
	useEffect( () => {
		if ( isLoading ) {
			return;
		}
		if ( isFirstResult.current ) {
			isFirstResult.current = false;
			return;
		}
		speak(
			sprintf(
				/* translators: %d: number of matching skills. */
				_n(
					'%d skill found.',
					'%d skills found.',
					paginationInfo.totalItems,
					'albert-ai-butler'
				),
				paginationInfo.totalItems
			)
		);
	}, [ paginationInfo.totalItems, isLoading ] );

	const getItemId = useCallback( ( item ) => item.slug, [] );
	const onCloseFlyIn = useCallback( () => {
		setOpenSlug( null );
		returnFocus();
	}, [ returnFocus ] );

	const openItem = useMemo(
		() => items.find( ( item ) => item.slug === openSlug ) || null,
		[ items, openSlug ]
	);
	const isOpen = openSlug === NEW_SKILL || !! openItem;
	const hidden = isOpen || uploading;
	const enabledCount = items.filter( ( item ) => item.enabled ).length;
	const noneYet =
		filterValue( view, 'source' ) === OWN &&
		! items.some( ( item ) => item.own );

	const addMenu = {
		examples: payload.templates,
		onAdd,
		onUpload: () => setUploading( true ),
	};

	return (
		<div className="albert-page albert-page--full albert-skills">
			<header
				className="albert-page__header albert-skills__header"
				aria-hidden={ hidden ? true : undefined }
				inert={ hidden ? '' : undefined }
			>
				<div className="albert-page__text">
					<h1 className="albert-page__title">
						{ __( 'Skills', 'albert-ai-butler' ) }
					</h1>
					<p className="albert-page__description">
						{ __(
							'Teach your AI assistant how you want a task done, like writing a product page.',
							'albert-ai-butler'
						) }{ ' ' }
						<InfoPopover
							label={ __(
								'What is a skill?',
								'albert-ai-butler'
							) }
						>
							<h2>
								{ __( 'What is a skill?', 'albert-ai-butler' ) }
							</h2>
							<p>
								{ __(
									'A short guide for one kind of task. Your assistant reads it only when that task comes up.',
									'albert-ai-butler'
								) }
							</p>
							<p>
								{ createInterpolateElement(
									__(
										'Something your assistant should always know, like who your customers are, belongs in <a>Context</a>.',
										'albert-ai-butler'
									),
									// eslint-disable-next-line jsx-a11y/anchor-has-content -- Filled by createInterpolateElement.
									{
										a: (
											<a href="admin.php?page=albert-context" />
										),
									}
								) }
							</p>
						</InfoPopover>
					</p>
				</div>
			</header>

			{ ! isLoading && (
				<div
					className="albert-skills__bar"
					aria-hidden={ hidden ? true : undefined }
					inert={ hidden ? '' : undefined }
				>
					<p className="albert-skills__summary">
						<span>
							{ createInterpolateElement(
								sprintf(
									/* translators: %s: number of skills, wrapped in <strong>. */
									_n(
										'<strong>%s</strong> skill',
										'<strong>%s</strong> skills',
										items.length,
										'albert-ai-butler'
									),
									items.length
								),
								{ strong: <strong /> }
							) }
						</span>
						<span aria-hidden="true">·</span>
						<span>
							{ createInterpolateElement(
								sprintf(
									/* translators: %s: number of enabled skills, wrapped in <strong>. */
									__(
										'<strong>%s</strong> enabled',
										'albert-ai-butler'
									),
									enabledCount
								),
								{ strong: <strong /> }
							) }
						</span>
					</p>
					<AddMenu { ...addMenu } addRef={ addRef } />
				</div>
			) }

			{ error && (
				<div
					className="albert-skills__error notice notice-error"
					role="alert"
					tabIndex={ -1 }
					ref={ errorRef }
				>
					<p>{ error }</p>
				</div>
			) }

			{ ! isLoading && ! isReachable && (
				<p className="albert-hint albert-hint--warning">
					<span
						className="dashicons dashicons-warning"
						aria-hidden="true"
					/>
					<span>
						{ __(
							'The Get skill ability is switched off. Assistants that ask Albert for skills cannot read most of these now.',
							'albert-ai-butler'
						) }{ ' ' }
						<a
							href={ `admin.php?page=albert-abilities&ability=${ encodeURIComponent(
								'albert/get-skill'
							) }` }
						>
							{ __( 'Switch it on', 'albert-ai-butler' ) }
						</a>
					</span>
				</p>
			) }

			{ isLoading && (
				<div className="albert-skills__loading">
					<Spinner />
				</div>
			) }
			{ ! isLoading && (
				<div
					className="albert-skills__card"
					aria-hidden={ hidden ? true : undefined }
					inert={ hidden ? '' : undefined }
				>
					<DataViews
						data={ data }
						fields={ fields }
						view={ view }
						onChangeView={ setView }
						defaultLayouts={ DEFAULT_LAYOUTS }
						paginationInfo={ paginationInfo }
						getItemId={ getItemId }
					>
						<Toolbar
							view={ view }
							onChangeView={ setView }
							sources={ sources }
						/>
						{ data.length > 0 && (
							<SkillList
								skills={ data }
								onOpen={ open }
								onToggle={ onToggle }
								selection={ selection }
								onSelect={ setSelection }
								onToggleMany={ onToggleMany }
							/>
						) }
						{ data.length === 0 && noneYet && (
							<div className="albert-skills__empty">
								<h2>
									{ __(
										'You haven’t written a skill yet',
										'albert-ai-butler'
									) }
								</h2>
								<p>
									{ __(
										'Write one for something you keep explaining to your assistant. For example: how you write product pages, or which pages it must leave alone.',
										'albert-ai-butler'
									) }
								</p>
								<AddMenu { ...addMenu } align="center" />
							</div>
						) }
						{ data.length === 0 && ! noneYet && (
							<div className="albert-skills__empty">
								<p>
									{ __(
										'No skill matches your search.',
										'albert-ai-butler'
									) }
								</p>
							</div>
						) }
						<DataViews.Footer />
					</DataViews>
				</div>
			) }

			{ isOpen && (
				<SkillFlyIn
					skill={ openItem }
					startId={ exampleId }
					skills={ items }
					payload={ payload }
					onClose={ onCloseFlyIn }
					onToggle={ onToggle }
					onSaved={ onSaved }
					onChanged={ replaceRow }
					onDeleted={ onDeleted }
				/>
			) }

			{ uploading && (
				<UploadDialog
					maxBytes={ payload.maxBytes }
					onAdded={ onAdded }
					onClose={ () => setUploading( false ) }
				/>
			) }
		</div>
	);
}
