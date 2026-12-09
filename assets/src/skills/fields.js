/**
 * The fields the Skills list searches, filters and sorts on.
 *
 * DataViews does the filtering; SkillList renders the rows, so none of these
 * needs a `render`.
 */
import { __ } from '@wordpress/i18n';
import { SINGLE_SELECT } from '../shared/ToolbarControls';

/**
 * The "Made by" value of the owner's own skills: not their label, which is translated.
 *
 * @type {string}
 */
export const OWN = 'own';

/**
 * Build the DataViews fields.
 *
 * @param {Array} sources "Made by" options (`{ value, label }`).
 * @return {Array} DataViews fields.
 */
export function getFields( sources ) {
	return [
		{
			id: 'title',
			label: __( 'Name', 'albert-ai-butler' ),
			enableGlobalSearch: true,
			filterBy: false,
			getValue: ( { item } ) => item.title,
		},
		{
			id: 'usedWhen',
			label: __( 'Used when', 'albert-ai-butler' ),
			enableGlobalSearch: true,
			filterBy: false,
			getValue: ( { item } ) => item.usedWhen,
		},
		{
			id: 'source',
			label: __( 'Made by', 'albert-ai-butler' ),
			elements: sources,
			filterBy: SINGLE_SELECT,
			getValue: ( { item } ) => ( item.own ? OWN : item.source ),
		},
	];
}
