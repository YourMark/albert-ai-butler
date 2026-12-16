/**
 * The data-views root: holds the shared state and renders either the composed
 * children or the default toolbar, layout and footer.
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __ } from '@wordpress/i18n';
import { DataViewsContext } from './context';
import { normalizeFields } from './filterSortAndPaginate';
import { getSelectableItems } from './selection';
import Layout from './Layout';
import { Footer, BulkActionToolbar, selectedMessage } from './Footer';
import { ViewConfig, LayoutSwitcher } from './ViewConfig';
import Search from './Search';

const DEFAULT_LAYOUTS = { table: {} };
const NO_ACTIONS = [];
const NO_SELECTION = [];
// Defaults outside the component, so the context memo below holds.
const BY_ID = ( item ) => item.id;
const ALWAYS = () => true;

/**
 * @param {Object}   props                   DataViews' props.
 * @param {Array}    props.data              The rows on the current page.
 * @param {Array}    props.fields            Field definitions.
 * @param {Object}   props.view              The view.
 * @param {Function} props.onChangeView      View setter.
 * @param {Array}    props.actions           Actions; only bulk ones are rendered.
 * @param {Object}   props.defaultLayouts    Offered layouts, keyed by type.
 * @param {Object}   props.paginationInfo    `{ totalItems, totalPages }`.
 * @param {Function} props.getItemId         Row to id.
 * @param {Function} props.onClickItem       Opens a row.
 * @param {Function} props.isItemClickable   Whether a row opens.
 * @param {Array}    props.selection         Selected ids, when controlled.
 * @param {Function} props.onChangeSelection Selection setter.
 * @param {Element}  props.empty             Shown when there are no rows.
 * @param {boolean}  props.isLoading         Whether rows are loading.
 * @param {Element}  props.children          Custom composition.
 * @return {Element} The data views.
 */
export default function DataViews( {
	data,
	fields,
	view,
	onChangeView,
	actions = NO_ACTIONS,
	defaultLayouts = DEFAULT_LAYOUTS,
	paginationInfo,
	getItemId = BY_ID,
	onClickItem,
	isItemClickable = ALWAYS,
	selection: controlledSelection,
	onChangeSelection,
	empty,
	isLoading = false,
	children,
} ) {
	const [ ownSelection, setOwnSelection ] = useState( NO_SELECTION );
	const rawSelection = controlledSelection ?? ownSelection;

	// Like DataViews, a selection only counts the rows actually on screen, so
	// a filter or page change never leaves a hidden row selected.
	const selection = useMemo(
		() =>
			rawSelection.filter( ( id ) =>
				data.some( ( item ) => getItemId( item ) === id )
			),
		[ rawSelection, data, getItemId ]
	);

	const setSelection = useCallback(
		( next ) => {
			if ( controlledSelection === undefined ) {
				setOwnSelection( next );
			}
			onChangeSelection?.( next );
		},
		[ controlledSelection, onChangeSelection ]
	);

	// The bulk bar appears above the rows, before the checkbox in reading
	// order, so its count is spoken (WCAG 4.1.3), the first time with where.
	const selectedCount = selection.length;
	const lastCount = useRef( selectedCount );
	useEffect( () => {
		const previous = lastCount.current;
		lastCount.current = selectedCount;
		// No "cleared" message: it would talk over the page change that
		// clears a selection, and Clear selection moves focus on.
		if ( selectedCount === previous || selectedCount === 0 ) {
			return;
		}
		const count = `${ selectedMessage(
			selectedCount,
			paginationInfo?.totalItems ?? data.length
		) }.`;
		speak(
			previous === 0
				? `${ count } ${ __(
						'Bulk actions are above the list.',
						'albert-ai-butler'
				  ) }`
				: count
		);
	}, [ selectedCount ] );

	const normalizedFields = useMemo(
		() => normalizeFields( fields ),
		[ fields ]
	);

	const hasBulkActions = useMemo(
		() => getSelectableItems( data, actions ).length > 0,
		[ data, actions ]
	);

	// Where focus goes once a bulk action or Clear selection removes the bulk bar it
	// was on: the select-all checkbox if the layout has one, else the layout.
	const selectAllRef = useRef( null );
	const layoutRef = useRef( null );
	const restoreFocus = useCallback( () => {
		window.requestAnimationFrame( () => {
			( selectAllRef.current || layoutRef.current )?.focus();
		} );
	}, [] );

	const value = useMemo(
		() => ( {
			data,
			fields: normalizedFields,
			view,
			onChangeView,
			actions,
			defaultLayouts,
			paginationInfo,
			getItemId,
			onClickItem,
			isItemClickable,
			selection,
			setSelection,
			hasBulkActions,
			empty,
			isLoading,
			selectAllRef,
			layoutRef,
			restoreFocus,
		} ),
		[
			data,
			normalizedFields,
			view,
			onChangeView,
			actions,
			defaultLayouts,
			paginationInfo,
			getItemId,
			onClickItem,
			isItemClickable,
			selection,
			setSelection,
			hasBulkActions,
			empty,
			isLoading,
			restoreFocus,
		]
	);

	return (
		<DataViewsContext.Provider value={ value }>
			<div className="albert-data-views">
				{ children ?? (
					<>
						<div className="albert-toolbar">
							<div className="albert-toolbar__group">
								<Search />
							</div>
							<div className="albert-toolbar__group albert-toolbar__group--end">
								<ViewConfig />
								<LayoutSwitcher />
							</div>
						</div>
						<BulkActionToolbar />
						<Layout />
						<Footer />
					</>
				) }
			</div>
		</DataViewsContext.Provider>
	);
}
