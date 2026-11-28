/**
 * Custom toolbar for the Skills DataViews screen.
 *
 * Same composition as the Abilities toolbar (search and filters left,
 * view controls right), with the two actions that add a skill at the end.
 */
import { DataViews } from '@wordpress/dataviews/wp';
import { Button, SelectControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { FilterSelect, setSort, withAll } from '../shared/ToolbarControls';

const SORT_OPTIONS = [
	{ value: 'slug', label: __( 'Sort: Name', 'albert-ai-butler' ) },
	{ value: 'source', label: __( 'Sort: Source', 'albert-ai-butler' ) },
];

const STATUS_FILTER = [
	{ value: '', label: __( 'On and off', 'albert-ai-butler' ) },
	{ value: 'enabled', label: __( 'On', 'albert-ai-butler' ) },
	{ value: 'disabled', label: __( 'Switched off', 'albert-ai-butler' ) },
];

/**
 * The buttons that add a skill.
 *
 * @param {Object}   props          Props.
 * @param {Function} props.onUpload Opens the upload dialog.
 * @param {Function} props.onAdd    Opens the new skill fly-in.
 * @param {Object}   props.addRef   Ref for the Add button, where focus returns.
 * @return {Element} The buttons.
 */
export function CreateButtons( { onUpload, onAdd, addRef } ) {
	return (
		<span className="albert-skills__create">
			<Button variant="secondary" icon="upload" onClick={ onUpload }>
				{ __( 'Upload skill', 'albert-ai-butler' ) }
			</Button>
			<Button
				variant="primary"
				icon="plus-alt2"
				onClick={ onAdd }
				ref={ addRef }
			>
				{ __( 'Add skill', 'albert-ai-butler' ) }
			</Button>
		</span>
	);
}

/**
 * The custom toolbar.
 *
 * @param {Object}   props              Props.
 * @param {Object}   props.view         The current DataViews view.
 * @param {Function} props.onChangeView View setter.
 * @param {Array}    props.sources      Source filter elements.
 * @param {Element}  props.actions      The create buttons.
 * @return {Element} The toolbar.
 */
export default function Toolbar( { view, onChangeView, sources, actions } ) {
	return (
		<div className="albert-toolbar">
			<div className="albert-toolbar__group">
				<DataViews.Search />
				<FilterSelect
					view={ view }
					onChangeView={ onChangeView }
					label={ __( 'Filter by source', 'albert-ai-butler' ) }
					field="source"
					options={ withAll(
						sources,
						__( 'All sources', 'albert-ai-butler' )
					) }
				/>
				<FilterSelect
					view={ view }
					onChangeView={ onChangeView }
					label={ __( 'Filter by on or off', 'albert-ai-butler' ) }
					field="status"
					options={ STATUS_FILTER }
				/>
			</div>
			<div className="albert-toolbar__group albert-toolbar__group--end">
				<SelectControl
					__nextHasNoMarginBottom
					hideLabelFromVision
					label={ __( 'Sort skills', 'albert-ai-butler' ) }
					value={ view.sort?.field || 'slug' }
					options={ SORT_OPTIONS }
					onChange={ ( field ) =>
						setSort( view, onChangeView, field )
					}
				/>
				<DataViews.ViewConfig />
				<DataViews.LayoutSwitcher />
				{ actions }
			</div>
		</div>
	);
}
