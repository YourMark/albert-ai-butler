/**
 * The "View options" popover (sort, density, items per page, visible fields)
 * and the layout switcher, writing to the view the way DataViews does.
 */
import {
	Button,
	CheckboxControl,
	Dropdown,
	DropdownMenu,
	MenuGroup,
	MenuItemsChoice,
	SelectControl,
	__experimentalToggleGroupControl as ToggleGroupControl,
	__experimentalToggleGroupControlOption as ToggleGroupControlOption,
	__experimentalToggleGroupControlOptionIcon as ToggleGroupControlOptionIcon,
} from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { __ } from '@wordpress/i18n';
import {
	arrowDown,
	arrowUp,
	blockTable,
	category,
	cog,
	formatListBullets,
} from '@wordpress/icons';
import { useDataViews } from './context';

const PER_PAGE_SIZES = [ 10, 20, 50, 100 ];

/**
 * @return {Object} Layout type to `{ label, icon }`.
 */
function layoutMeta() {
	return {
		table: { label: __( 'Table', 'albert-ai-butler' ), icon: blockTable },
		grid: { label: __( 'Grid', 'albert-ai-butler' ), icon: category },
		list: {
			label: __( 'List', 'albert-ai-butler' ),
			icon: formatListBullets,
		},
	};
}

/**
 * The popover's content.
 *
 * @return {Element} The controls.
 */
function ViewConfigContent() {
	const { view, onChangeView, fields } = useDataViews();
	const sortable = fields.filter(
		( field ) => field.enableSorting !== false
	);
	const hideable = fields.filter(
		( field ) =>
			field.enableHiding !== false && field.id !== view.titleField
	);
	const visible = view.fields || [];

	const toggleField = ( id, show ) => {
		// Keep the fields in their defined order rather than click order.
		const next = show
			? fields
					.map( ( field ) => field.id )
					.filter(
						( fieldId ) =>
							fieldId === id || visible.includes( fieldId )
					)
			: visible.filter( ( fieldId ) => fieldId !== id );
		onChangeView( { ...view, fields: next } );
	};

	return (
		<div className="albert-view-config">
			<h2 className="albert-view-config__title">
				{ __( 'Appearance', 'albert-ai-butler' ) }
			</h2>
			{ sortable.length > 0 && (
				<div className="albert-view-config__sort">
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Sort by', 'albert-ai-butler' ) }
						value={ view.sort?.field }
						options={ sortable.map( ( field ) => ( {
							value: field.id,
							label: field.label,
						} ) ) }
						onChange={ ( field ) =>
							onChangeView( {
								...view,
								sort: {
									field,
									direction: view.sort?.direction || 'desc',
								},
							} )
						}
					/>
					<ToggleGroupControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						isBlock
						label={ __( 'Order', 'albert-ai-butler' ) }
						value={
							view.sort?.direction ||
							( view.sort?.field ? 'desc' : undefined )
						}
						onChange={ ( direction ) =>
							onChangeView( {
								...view,
								sort: {
									field: view.sort?.field || sortable[ 0 ].id,
									direction,
								},
							} )
						}
					>
						<ToggleGroupControlOptionIcon
							value="asc"
							icon={ arrowUp }
							label={ __( 'Sort ascending', 'albert-ai-butler' ) }
						/>
						<ToggleGroupControlOptionIcon
							value="desc"
							icon={ arrowDown }
							label={ __(
								'Sort descending',
								'albert-ai-butler'
							) }
						/>
					</ToggleGroupControl>
				</div>
			) }
			{ view.type === 'table' && (
				<ToggleGroupControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					isBlock
					label={ __( 'Density', 'albert-ai-butler' ) }
					value={ view.layout?.density || 'balanced' }
					onChange={ ( density ) =>
						onChangeView( {
							...view,
							layout: { ...view.layout, density },
						} )
					}
				>
					<ToggleGroupControlOption
						value="comfortable"
						label={ __( 'Comfortable', 'albert-ai-butler' ) }
					/>
					<ToggleGroupControlOption
						value="balanced"
						label={ __( 'Balanced', 'albert-ai-butler' ) }
					/>
					<ToggleGroupControlOption
						value="compact"
						label={ __( 'Compact', 'albert-ai-butler' ) }
					/>
				</ToggleGroupControl>
			) }
			<ToggleGroupControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				isBlock
				label={ __( 'Items per page', 'albert-ai-butler' ) }
				value={ view.perPage || 10 }
				onChange={ ( perPage ) =>
					onChangeView( {
						...view,
						perPage: Number( perPage ),
						page: 1,
					} )
				}
			>
				{ PER_PAGE_SIZES.map( ( size ) => (
					<ToggleGroupControlOption
						key={ size }
						value={ size }
						label={ String( size ) }
					/>
				) ) }
			</ToggleGroupControl>
			{ hideable.length > 0 && (
				<fieldset className="albert-view-config__properties">
					<legend className="albert-view-config__legend">
						{ __( 'Properties', 'albert-ai-butler' ) }
					</legend>
					{ hideable.map( ( field ) => (
						<CheckboxControl
							key={ field.id }
							__nextHasNoMarginBottom
							label={ field.label }
							checked={ visible.includes( field.id ) }
							onChange={ ( show ) =>
								toggleField( field.id, show )
							}
						/>
					) ) }
				</fieldset>
			) }
		</div>
	);
}

/**
 * The cog button and its popover.
 *
 * @return {Element} The view options.
 */
export function ViewConfig() {
	const popoverId = useInstanceId( ViewConfig, 'albert-view-config' );
	return (
		<Dropdown
			popoverProps={ {
				placement: 'bottom-end',
				offset: 9,
				id: popoverId,
			} }
			renderToggle={ ( { isOpen, onToggle } ) => (
				<Button
					size="compact"
					icon={ cog }
					label={ __( 'View options', 'albert-ai-butler' ) }
					aria-expanded={ isOpen }
					aria-controls={ isOpen ? popoverId : undefined }
					onClick={ onToggle }
				/>
			) }
			renderContent={ () => <ViewConfigContent /> }
		/>
	);
}

/**
 * The layout menu. Switching drops the current `view.layout` and applies the
 * new layout's defaults, as DataViews does.
 *
 * @return {Element|null} The switcher, or null with one layout on offer.
 */
export function LayoutSwitcher() {
	const { view, onChangeView, defaultLayouts } = useDataViews();
	const meta = layoutMeta();
	const available = Object.keys( defaultLayouts ).filter(
		( type ) => meta[ type ]
	);
	if ( available.length <= 1 ) {
		return null;
	}

	return (
		<DropdownMenu
			icon={ meta[ view.type ]?.icon ?? blockTable }
			label={ __( 'Layout', 'albert-ai-butler' ) }
			toggleProps={ { size: 'compact' } }
			popoverProps={ { placement: 'bottom-end' } }
		>
			{ ( { onClose } ) => (
				<MenuGroup>
					<MenuItemsChoice
						value={ view.type }
						choices={ available.map( ( type ) => ( {
							value: type,
							label: meta[ type ].label,
						} ) ) }
						onSelect={ ( type ) => {
							const next = { ...view };
							delete next.layout;
							onChangeView( {
								...next,
								type,
								...defaultLayouts[ type ],
							} );
							onClose();
						} }
					/>
				</MenuGroup>
			) }
		</DropdownMenu>
	);
}
