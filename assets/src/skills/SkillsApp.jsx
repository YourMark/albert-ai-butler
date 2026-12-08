/**
 * Albert → Skills screen.
 *
 * Every skill on the site on the same DataViews table Abilities uses, with
 * the instant switch at the end of each row. Clicking a row opens its
 * fly-in: the owner's own skill to edit, or Albert's or an add-on's to add
 * lines to or replace. Data loads once over REST and is filtered client-side.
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
import { fetchSkills, setSkillEnabled } from './api';
import { getFields } from './fields';
import { viewFromUrl, syncViewToUrl } from './url';
import Toolbar, { CreateButtons } from './Toolbar';
import SkillFlyIn from './SkillFlyIn';
import UploadDialog from './UploadDialog';
import { errorMessage } from './parts';
import useNarrowLayout from '../shared/useNarrowLayout';

const NEW_SKILL = '\u0000new';

const DEFAULT_VIEW = {
	type: 'table',
	search: '',
	page: 1,
	perPage: 20,
	titleField: 'slug',
	showMedia: false,
	fields: [ 'source', 'status' ],
	sort: { field: 'slug', direction: 'asc' },
	filters: [],
	layout: {
		styles: {
			slug: { minWidth: 240 },
			source: { minWidth: 120, maxWidth: 200 },
			status: { width: 84 },
		},
	},
};

const DEFAULT_LAYOUTS = {
	table: {},
	grid: {},
	list: {},
};

export default function SkillsApp() {
	const [ items, setItems ] = useState( [] );
	const [ payload, setPayload ] = useState( {
		templates: {},
		abilities: [],
		maxBytes: 32768,
	} );
	const [ view, setView ] = useState( () => viewFromUrl( DEFAULT_VIEW ) );
	const onChangeView = useNarrowLayout( view, setView );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( null );
	const [ isReachable, setIsReachable ] = useState( true );
	// `&skill=<slug>` opens that skill, as the Abilities screen links to it.
	const [ openSlug, setOpenSlug ] = useState( () =>
		new URLSearchParams( window.location.search ).get( 'skill' )
	);
	const [ uploading, setUploading ] = useState( false );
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
								? __( '“%s” switched on.', 'albert-ai-butler' )
								: __( '“%s” switched off.', 'albert-ai-butler' ),
							item.slug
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

	const onDeleted = useCallback(
		( slug, row ) => {
			if ( row ) {
				replaceRow( row );
			} else {
				setItems( ( prev ) =>
					prev.filter( ( item ) => item.slug !== slug )
				);
			}
			setOpenSlug( null );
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
				onSaved( row );
				speak( __( 'Skill added.', 'albert-ai-butler' ) );
			} );
		},
		[ onSaved ]
	);

	const sources = useMemo( () => {
		const seen = new Set();
		items.forEach( ( item ) => seen.add( item.source ) );
		return [ ...seen ]
			.sort()
			.map( ( value ) => ( { value, label: value } ) );
	}, [ items ] );

	const fields = useMemo(
		() => getFields( { sources, onToggle } ),
		[ sources, onToggle ]
	);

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
	const onClickItem = useCallback( ( item ) => open( item.slug ), [ open ] );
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
	const offCount = items.filter( ( item ) => ! item.enabled ).length;

	const actions = (
		<CreateButtons
			onUpload={ () => setUploading( true ) }
			onAdd={ () => open( NEW_SKILL ) }
			addRef={ addRef }
		/>
	);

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
						{ createInterpolateElement(
							__(
								'Skills are short guides an assistant reads when a task calls for one. Anything it should know in every conversation belongs in <a>Instructions</a> instead.',
								'albert-ai-butler'
							),
							// eslint-disable-next-line jsx-a11y/anchor-has-content -- Filled by createInterpolateElement.
							{ a: <a href="admin.php?page=albert-context" /> }
						) }
					</p>
					{ ! isLoading && (
						<div className="albert-skills__summary-row">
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
								<span>
									{ createInterpolateElement(
										sprintf(
											/* translators: %s: number of skills switched off, wrapped in <strong>. */
											_n(
												'<strong>%s</strong> switched off',
												'<strong>%s</strong> switched off',
												offCount,
												'albert-ai-butler'
											),
											offCount
										),
										{ strong: <strong /> }
									) }
								</span>
							</p>
						</div>
					) }
				</div>
			</header>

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
							'The Get skill ability is switched off, so assistants get no skills list and cannot fetch a skill by name. Skills still reach them as prompts, with the abilities they belong to, and in apps that load skills themselves. To stop a skill, switch it off here.',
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
			{ ! isLoading && items.length === 0 && (
				<div className="albert-skills__empty">
					<p className="albert-hint albert-hint--info">
						{ __(
							'No skills are registered on this site.',
							'albert-ai-butler'
						) }
					</p>
					{ actions }
				</div>
			) }
			{ ! isLoading && items.length > 0 && (
				<div
					className="albert-skills__card"
					aria-hidden={ hidden ? true : undefined }
					inert={ hidden ? '' : undefined }
				>
					<DataViews
						data={ data }
						fields={ fields }
						view={ view }
						onChangeView={ onChangeView }
						defaultLayouts={ DEFAULT_LAYOUTS }
						paginationInfo={ paginationInfo }
						getItemId={ getItemId }
						onClickItem={ onClickItem }
					>
						<Toolbar
							view={ view }
							onChangeView={ onChangeView }
							sources={ sources }
							actions={ actions }
						/>
						<DataViews.Layout />
						<DataViews.Footer />
					</DataViews>
				</div>
			) }

			{ isOpen && (
				<SkillFlyIn
					skill={ openItem }
					payload={ payload }
					onClose={ onCloseFlyIn }
					onToggle={ onToggle }
					onSaved={ onSaved }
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
