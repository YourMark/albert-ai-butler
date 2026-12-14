/**
 * The three layouts: a table, a grid of cards and a stacked list. Which one
 * renders is `view.type`.
 */
import { Icon, Spinner } from '@wordpress/components';
import { useEffect, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { arrowDown, arrowUp } from '@wordpress/icons';
import { useDataViews } from './context';
import {
	getSelectableItems,
	getSelectAllState,
	nextSort,
	toggleAll,
	toggleId,
} from './selection';

// Clicks on these inside a row act on themselves, never on the row's selection.
const INTERACTIVE =
	'a, button, input, select, textarea, label, [role="button"], [role="switch"]';

/**
 * A field's cell content: its own render, else the matching element's label,
 * else the raw value.
 *
 * @param {Object} props       Props.
 * @param {Object} props.field Normalised field.
 * @param {Object} props.item  Row.
 * @return {Element} The value.
 */
function FieldValue( { field, item } ) {
	if ( field.render ) {
		// Called, not mounted: screens rebuild `fields` when their rows change,
		// and a new component type would remount the cell and drop focus.
		return field.render( { item, field } );
	}
	const value = field.getValue( { item } );
	const element = field.elements?.find( ( el ) => el.value === value );
	return element ? element.label : value ?? '';
}

/**
 * The fields that render something for this row, each with its value.
 *
 * Grid and list label every value, so a field that renders nothing (such as an
 * action shown only on some rows) would leave a label with an empty value.
 *
 * @param {Array}  fields Normalised fields.
 * @param {Object} item   Row.
 * @return {Array} `[ field, value ]` pairs.
 */
function renderedFields( fields, item ) {
	return fields
		.map( ( field ) => [ field, FieldValue( { field, item } ) ] )
		.filter( ( [ , value ] ) => value !== null && value !== undefined );
}

/**
 * The row's open button around `children`, or `children` alone when the row
 * does not open.
 *
 * @param {Object}  props          Props.
 * @param {Object}  props.item     Row.
 * @param {Element} props.children The item's name, which names the button.
 * @return {Element} The button.
 */
function OpenButton( { item, children } ) {
	const { onClickItem, isItemClickable } = useDataViews();
	if ( ! onClickItem || ! isItemClickable( item ) ) {
		return children;
	}
	return (
		<button
			type="button"
			className="albert-data-views__title-button"
			onClick={ ( event ) => {
				event.stopPropagation();
				onClickItem( item );
			} }
		>
			{ children }
		</button>
	);
}

/**
 * The title field. A field with its own render gets `OpenButton` and wraps
 * only the item's name in it, so the button is not named by the whole cell.
 *
 * `after` goes right after the name: badges follow its last word, or start
 * the next line when they do not fit. A field's own render must render
 * `after` too, inside its open button, or the grid loses its badges.
 *
 * @param {Object}  props         Props.
 * @param {Object}  props.item    Row.
 * @param {Element} props.after   Shown after the name, such as badges.
 * @param {boolean} props.details False when the table shows the field's `renderDetails` in a cell of its own.
 * @return {Element|null} The title.
 */
function Title( { item, after = null, details = true } ) {
	const { fields, view } = useDataViews();
	const field = fields.find( ( { id } ) => id === view.titleField );
	if ( ! field ) {
		return null;
	}
	if ( field.render ) {
		// Called, not mounted, for the reason in FieldValue.
		return field.render( { item, field, OpenButton, after, details } );
	}
	return (
		<OpenButton item={ item }>
			<FieldValue field={ field } item={ item } />
			{ after }
		</OpenButton>
	);
}

/**
 * A row's selection checkbox, named after the row so a screen reader hears
 * which item it selects.
 *
 * @param {Object}  props            Props.
 * @param {Object}  props.item       Row.
 * @param {boolean} props.selectable Whether any bulk action applies to it.
 * @return {Element} The checkbox.
 */
function RowCheckbox( { item, selectable } ) {
	const { fields, view, getItemId, selection, setSelection } = useDataViews();
	const id = getItemId( item );
	const titleField = fields.find( ( field ) => field.id === view.titleField );
	const name = titleField ? titleField.getValue( { item } ) : id;
	return (
		<input
			type="checkbox"
			className="albert-data-views__checkbox"
			checked={ selection.includes( id ) }
			disabled={ ! selectable }
			aria-label={ sprintf(
				/* translators: %s: item name. */
				__( 'Select %s', 'albert-ai-butler' ),
				name
			) }
			onChange={ () => setSelection( toggleId( selection, id ) ) }
		/>
	);
}

/**
 * "Select all" for the rows on this page, indeterminate when some are.
 *
 * @return {Element} The checkbox.
 */
export function SelectAllCheckbox() {
	const { data, actions, getItemId, selection, setSelection, selectAllRef } =
		useDataViews();
	const ids = getSelectableItems( data, actions ).map( getItemId );
	const state = getSelectAllState( selection, ids );
	const ref = useRef( null );

	useEffect( () => {
		if ( ref.current ) {
			ref.current.indeterminate = state === 'some';
		}
	}, [ state ] );

	// Shared with the bulk bar, which hands focus here once it closes.
	useEffect( () => {
		selectAllRef.current = ref.current;
		return () => {
			selectAllRef.current = null;
		};
	}, [ selectAllRef ] );

	return (
		<input
			ref={ ref }
			type="checkbox"
			className="albert-data-views__checkbox"
			checked={ state === 'all' }
			aria-label={
				state === 'all'
					? __( 'Deselect all', 'albert-ai-butler' )
					: __( 'Select all', 'albert-ai-butler' )
			}
			onChange={ () => setSelection( toggleAll( selection, ids ) ) }
		/>
	);
}

/**
 * The fields shown besides the title, in view order.
 *
 * @param {Array}  fields Normalised fields.
 * @param {Object} view   The view.
 * @return {Array} Visible fields.
 */
function visibleFields( fields, view ) {
	return ( view.fields || [] )
		.filter( ( id ) => id !== view.titleField )
		.map( ( id ) => fields.find( ( field ) => field.id === id ) )
		.filter( Boolean );
}

/**
 * Column width hints from `view.layout.styles`, as DataViews applies them.
 *
 * @param {Object} view The view.
 * @param {string} id   Field id.
 * @return {Object} Inline style.
 */
function columnStyle( view, id ) {
	const { width, minWidth, maxWidth } = view.layout?.styles?.[ id ] ?? {};
	return { width, minWidth, maxWidth };
}

/**
 * A column header: a sort button when the field sorts, plain text otherwise.
 *
 * @param {Object} props           Props.
 * @param {Object} props.field     Normalised field.
 * @param {string} props.className Extra class.
 * @return {Element} The header cell.
 */
function ColumnHeader( { field, className = '' } ) {
	const { view, onChangeView } = useDataViews();
	const sorted = view.sort?.field === field.id ? view.sort.direction : null;
	let ariaSort;
	if ( sorted ) {
		ariaSort = sorted === 'asc' ? 'ascending' : 'descending';
	}
	return (
		<th
			scope="col"
			style={ columnStyle( view, field.id ) }
			aria-sort={ ariaSort }
			className={ `albert-data-table__header ${ className }`.trim() }
		>
			{ field.enableSorting === false ? (
				<span className="albert-data-table__header-label">
					{ field.header }
				</span>
			) : (
				<button
					type="button"
					className="albert-data-table__sort"
					onClick={ () =>
						onChangeView( {
							...view,
							sort: nextSort( view, field.id ),
							page: 1,
						} )
					}
				>
					{ field.header }
					{ sorted && (
						<Icon
							icon={ sorted === 'asc' ? arrowUp : arrowDown }
							size={ 16 }
						/>
					) }
				</button>
			) }
		</th>
	);
}

/**
 * The table layout.
 *
 * @return {Element} The table.
 */
function Table() {
	const {
		data,
		fields,
		view,
		actions,
		getItemId,
		selection,
		setSelection,
		hasBulkActions,
	} = useDataViews();
	const titleField = fields.find( ( field ) => field.id === view.titleField );
	const columns = visibleFields( fields, view );
	const selectable = getSelectableItems( data, actions );
	const density = view.layout?.density || 'balanced';
	/*
	 * A title field with `renderDetails` keeps only the name in the row
	 * header, which a screen reader repeats on every cell; the details get a
	 * cell of their own. Both are blocks, so the browser wraps them in one
	 * anonymous cell and they look like the single cell they replace.
	 */
	const splitTitle = Boolean( titleField?.renderDetails );

	return (
		<div className="albert-data-table__scroll">
			<table
				className={ `albert-data-table albert-data-table--${ density }` }
			>
				<thead>
					<tr>
						{ hasBulkActions && (
							<th
								scope="col"
								className="albert-data-table__checkbox-cell"
							>
								<SelectAllCheckbox />
							</th>
						) }
						{ titleField && (
							<ColumnHeader
								field={ titleField }
								className={
									splitTitle
										? 'albert-data-table__split'
										: ''
								}
							/>
						) }
						{ splitTitle && (
							<th
								scope="col"
								className="albert-data-table__split albert-data-table__details"
							>
								<span className="screen-reader-text">
									{ titleField.detailsHeader ??
										__( 'Details', 'albert-ai-butler' ) }
								</span>
							</th>
						) }
						{ columns.map( ( field ) => (
							<ColumnHeader key={ field.id } field={ field } />
						) ) }
					</tr>
				</thead>
				<tbody>
					{ data.map( ( item ) => {
						const id = getItemId( item );
						const isSelected = selection.includes( id );
						const canSelect = selectable.includes( item );
						return (
							<tr
								key={ id }
								data-item-id={ id }
								className={
									isSelected
										? 'albert-data-table__row is-selected'
										: 'albert-data-table__row'
								}
								// A pointer shortcut DataViews also has; the
								// checkbox is the keyboard and screen reader route.
								onClick={ ( event ) => {
									if (
										! hasBulkActions ||
										! canSelect ||
										event.target.closest( INTERACTIVE ) ||
										window.getSelection()?.type === 'Range'
									) {
										return;
									}
									setSelection( toggleId( selection, id ) );
								} }
							>
								{ hasBulkActions && (
									<td className="albert-data-table__checkbox-cell">
										<RowCheckbox
											item={ item }
											selectable={ canSelect }
										/>
									</td>
								) }
								{ titleField && (
									<th
										scope="row"
										className={
											splitTitle
												? 'albert-data-table__title albert-data-table__split'
												: 'albert-data-table__title'
										}
										style={ columnStyle(
											view,
											titleField.id
										) }
									>
										<Title
											item={ item }
											details={ ! splitTitle }
										/>
									</th>
								) }
								{ splitTitle && (
									<td className="albert-data-table__split albert-data-table__details">
										{ titleField.renderDetails( { item } ) }
									</td>
								) }
								{ columns.map( ( field ) => (
									<td
										key={ field.id }
										style={ columnStyle( view, field.id ) }
									>
										<FieldValue
											field={ field }
											item={ item }
										/>
									</td>
								) ) }
							</tr>
						);
					} ) }
				</tbody>
			</table>
		</div>
	);
}

/**
 * The grid layout: one card per row, badge fields under the title.
 *
 * @return {Element} The grid.
 */
function Grid() {
	const {
		data,
		fields,
		view,
		actions,
		getItemId,
		selection,
		hasBulkActions,
	} = useDataViews();
	const selectable = getSelectableItems( data, actions );
	const badgeIds = view.layout?.badgeFields || [];
	const shown = visibleFields( fields, view );
	const badges = shown.filter( ( field ) => badgeIds.includes( field.id ) );
	const regular = shown.filter(
		( field ) => ! badgeIds.includes( field.id )
	);

	return (
		// role="list" because `list-style: none` drops list semantics in Safari.
		// eslint-disable-next-line jsx-a11y/no-redundant-roles
		<ul className="albert-data-grid" role="list">
			{ data.map( ( item ) => {
				const id = getItemId( item );
				const values = renderedFields( regular, item );
				return (
					<li
						key={ id }
						className="albert-data-grid__item"
						data-item-id={ id }
					>
						<article
							className={
								selection.includes( id )
									? 'albert-data-grid__card is-selected'
									: 'albert-data-grid__card'
							}
						>
							<div className="albert-data-grid__head">
								{ hasBulkActions && (
									<RowCheckbox
										item={ item }
										selectable={ selectable.includes(
											item
										) }
									/>
								) }
								<Title
									item={ item }
									after={
										badges.length > 0 ? (
											<span className="albert-data-grid__badges">
												{ badges.map( ( field ) => (
													<FieldValue
														key={ field.id }
														field={ field }
														item={ item }
													/>
												) ) }
											</span>
										) : null
									}
								/>
							</div>
							{ values.length > 0 && (
								<dl className="albert-data-grid__fields">
									{ values.map( ( [ field, value ] ) => (
										<div
											key={ field.id }
											className="albert-data-grid__field"
										>
											<dt>{ field.label }</dt>
											<dd>{ value }</dd>
										</div>
									) ) }
								</dl>
							) }
						</article>
					</li>
				);
			} ) }
		</ul>
	);
}

/**
 * The list layout: title, then every other field on one meta line, labelled
 * for screen readers only.
 *
 * @return {Element} The list.
 */
function List() {
	const { data, fields, view, getItemId } = useDataViews();
	const shown = visibleFields( fields, view );

	return (
		// eslint-disable-next-line jsx-a11y/no-redundant-roles
		<ul className="albert-data-list" role="list">
			{ data.map( ( item ) => {
				const values = renderedFields( shown, item );
				return (
					<li
						key={ getItemId( item ) }
						className="albert-data-list__item"
						data-item-id={ getItemId( item ) }
					>
						<article className="albert-data-list__row">
							<Title item={ item } />
							{ values.length > 0 && (
								<dl className="albert-data-list__fields">
									{ values.map( ( [ field, value ] ) => (
										<div
											key={ field.id }
											className="albert-data-list__field"
										>
											<dt className="screen-reader-text">
												{ field.label }
											</dt>
											<dd>{ value }</dd>
										</div>
									) ) }
								</dl>
							) }
						</article>
					</li>
				);
			} ) }
		</ul>
	);
}

const LAYOUTS = { table: Table, grid: Grid, list: List };

/**
 * The layout `view.type` names, or the empty / loading state.
 *
 * @return {Element} The layout.
 */
export default function Layout() {
	const { data, view, empty, isLoading, layoutRef } = useDataViews();
	const Current = LAYOUTS[ view.type ] || Table;

	let content = <Current />;
	if ( ! data.length ) {
		content = isLoading ? (
			<Spinner />
		) : (
			<div className="albert-data-views__empty">
				{ empty ?? <p>{ __( 'No results', 'albert-ai-butler' ) }</p> }
			</div>
		);
	}

	return (
		<div
			ref={ layoutRef }
			className={ `albert-data-views__layout albert-data-views__layout--${ view.type }` }
			tabIndex={ -1 }
		>
			{ content }
		</div>
	);
}

/**
 * Focus a row's open button once the page can take focus again, such as after
 * a fly-in closes: its focus return runs while the list is still inert.
 * Falls back to the search field when the row is gone.
 *
 * @param {string} id The row's id.
 */
export function focusItem( id ) {
	window.requestAnimationFrame( () => {
		const row = document.querySelector(
			`[data-item-id="${ window.CSS.escape( id ) }"]`
		);
		(
			row?.querySelector( '.albert-data-views__title-button' ) ??
			document.querySelector( '.albert-data-views input[type="search"]' )
		)?.focus();
	} );
}
