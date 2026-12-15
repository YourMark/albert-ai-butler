/**
 * The footer (item count and pagination) and the bulk action bar.
 */
import { Button } from '@wordpress/components';
import { createInterpolateElement } from '@wordpress/element';
import { __, _n, isRTL, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { next, previous } from '@wordpress/icons';
import { useDataViews } from './context';
import {
	getActionsForSelection,
	getEligibleItems,
	getSelectedItems,
} from './selection';
import { SelectAllCheckbox } from './Layout';

/**
 * The footer's item count: "x items", or "x of y items" across pages.
 *
 * @param {number} onPage     Rows on this page.
 * @param {number} totalItems Rows across all pages.
 * @return {string} The message.
 */
function countMessage( onPage, totalItems ) {
	if ( totalItems <= onPage ) {
		return sprintf(
			/* translators: %d: number of items. */
			_n( '%d item', '%d items', totalItems, 'albert-ai-butler' ),
			totalItems
		);
	}
	return sprintf(
		/* translators: 1: items on this page, 2: total number of items. */
		_n(
			'%1$d of %2$d item',
			'%1$d of %2$d items',
			totalItems,
			'albert-ai-butler'
		),
		onPage,
		totalItems
	);
}

/**
 * How many rows are selected, of the rows in the filtered list.
 *
 * @param {number} selected   Selected rows.
 * @param {number} totalItems Rows in the filtered list, across pages.
 * @return {string} The message, without a full stop.
 */
export function selectedMessage( selected, totalItems ) {
	return sprintf(
		/* translators: 1: number of selected items, 2: number of items in the list. The same in English for one or more; the plural follows the selected count. */
		_n(
			'%1$d of %2$d selected',
			'%1$d of %2$d selected',
			selected,
			'albert-ai-butler'
		),
		selected,
		totalItems
	);
}

/**
 * Page select and previous/next buttons. The buttons stay focusable when
 * disabled, so focus is not dropped on the first or last page.
 *
 * @return {Element|null} The pagination.
 */
function Pagination() {
	const { view, onChangeView, paginationInfo } = useDataViews();
	const { totalPages } = paginationInfo;
	if ( ! totalPages || totalPages <= 1 ) {
		return null;
	}
	const current = view.page ?? 1;
	const goTo = ( page ) => {
		onChangeView( { ...view, page } );
		speak(
			sprintf(
				/* translators: 1: current page, 2: total pages. */
				__( 'Page %1$d of %2$d', 'albert-ai-butler' ),
				page,
				totalPages
			)
		);
	};

	return (
		<nav
			className="albert-pagination"
			aria-label={ __( 'Pagination', 'albert-ai-butler' ) }
		>
			<label className="albert-pagination__page">
				{ createInterpolateElement(
					sprintf(
						/* translators: %d: total pages. <select /> is the current page picker. */
						__( 'Page <select /> of %d', 'albert-ai-butler' ),
						totalPages
					),
					{
						select: (
							<select
								className="albert-pagination__select"
								value={ current }
								onChange={ ( event ) =>
									goTo( Number( event.target.value ) )
								}
							>
								{ Array.from(
									{ length: totalPages },
									( _, index ) => (
										<option
											key={ index }
											value={ index + 1 }
										>
											{ index + 1 }
										</option>
									)
								) }
							</select>
						),
					}
				) }
			</label>
			<Button
				size="compact"
				icon={ isRTL() ? next : previous }
				label={ __( 'Previous page', 'albert-ai-butler' ) }
				showTooltip
				tooltipPosition="top"
				disabled={ current <= 1 }
				accessibleWhenDisabled
				onClick={ () => goTo( current - 1 ) }
			/>
			<Button
				size="compact"
				icon={ isRTL() ? previous : next }
				label={ __( 'Next page', 'albert-ai-butler' ) }
				showTooltip
				tooltipPosition="top"
				disabled={ current >= totalPages }
				accessibleWhenDisabled
				onClick={ () => goTo( current + 1 ) }
			/>
		</nav>
	);
}

/**
 * The footer under the layout: item count and pagination. Hidden when there
 * is one page and nothing to select, as in DataViews. The selection count is
 * the bulk bar's, so it is not repeated here.
 *
 * @return {Element|null} The footer.
 */
export function Footer() {
	const { data, view, paginationInfo, hasBulkActions } = useDataViews();
	const { totalItems, totalPages } = paginationInfo;
	const showCount =
		hasBulkActions && [ 'table', 'grid' ].includes( view.type );

	if ( ! totalItems || ! totalPages || ( totalPages <= 1 && ! showCount ) ) {
		return null;
	}

	return (
		<div className="albert-data-views__footer">
			{ showCount && (
				<p className="albert-data-views__count">
					{ /* The table has select-all in its header; the grid has no header. */ }
					{ view.type === 'grid' && <SelectAllCheckbox /> }
					{ countMessage( data.length, totalItems ) }
				</p>
			) }
			<Pagination />
		</div>
	);
}

/**
 * The selection bar: "x of y selected", the bulk actions that apply to at
 * least one selected row as small secondary buttons, and "Clear selection".
 * Select all stays in the column header. Renders nothing without a selection.
 *
 * Where focus goes once an action or Clear selection has run is the screen's
 * call when it passes `onFocusAfter`; otherwise Select all in the header, as
 * DataViews does.
 *
 * @param {Object}   props              Props.
 * @param {Function} props.onFocusAfter Moves focus after an action (passed the action) or Clear selection (passed nothing).
 * @return {Element|null} The bar.
 */
export function BulkActionToolbar( { onFocusAfter } = {} ) {
	const {
		data,
		actions,
		selection,
		setSelection,
		getItemId,
		paginationInfo,
		restoreFocus,
	} = useDataViews();
	const selectedItems = getSelectedItems(
		data,
		actions,
		selection,
		getItemId
	);
	if ( selectedItems.length === 0 ) {
		return null;
	}
	const focusAfter = onFocusAfter ?? restoreFocus;

	return (
		<div
			className="albert-bulk-bar"
			role="group"
			aria-label={ __( 'Bulk actions', 'albert-ai-butler' ) }
		>
			<p className="albert-bulk-bar__count">
				{ selectedMessage(
					selectedItems.length,
					paginationInfo?.totalItems ?? data.length
				) }
			</p>
			<div className="albert-bulk-bar__controls">
				<div className="albert-bulk-bar__actions">
					{ getActionsForSelection( actions, selectedItems ).map(
						( action ) => (
							<Button
								key={ action.id }
								variant="secondary"
								size="small"
								onClick={ () => {
									action.callback(
										getEligibleItems( action, selectedItems )
									);
									focusAfter( action );
								} }
							>
								{ action.label }
							</Button>
						)
					) }
				</div>
				<Button
					size="small"
					className="albert-bulk-bar__clear"
					onClick={ () => {
						setSelection( [] );
						focusAfter();
					} }
				>
					{ __( 'Clear selection', 'albert-ai-butler' ) }
				</Button>
			</div>
		</div>
	);
}
