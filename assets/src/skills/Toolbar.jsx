/**
 * The Skills list's toolbar: search, and who made the skill.
 */
import { DataViews } from '@wordpress/dataviews/wp';
import { __ } from '@wordpress/i18n';
import { FilterSelect, withAll } from '../shared/ToolbarControls';

/**
 * Render the toolbar.
 *
 * @param {Object}   props              Props.
 * @param {Object}   props.view         The current DataViews view.
 * @param {Function} props.onChangeView View setter.
 * @param {Array}    props.sources      "Made by" options.
 * @return {Element} The toolbar.
 */
export default function Toolbar( { view, onChangeView, sources } ) {
	return (
		<div className="albert-toolbar">
			<div className="albert-toolbar__group">
				<DataViews.Search
					label={ __( 'Search skills', 'albert-ai-butler' ) }
				/>
				<FilterSelect
					view={ view }
					onChangeView={ onChangeView }
					label={ __( 'Made by', 'albert-ai-butler' ) }
					field="source"
					options={ withAll(
						sources,
						__( 'All skills', 'albert-ai-butler' )
					) }
				/>
			</div>
		</div>
	);
}
