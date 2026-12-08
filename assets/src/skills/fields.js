/**
 * DataViews field definitions for the Skills screen.
 *
 * Laid out like Abilities: the skill, its source, and the switch at the end
 * of the row. No status column (Mark, design round 3): a short reason shows
 * in the skill cell only when the skill cannot be used now.
 */
import { FormToggle } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { SINGLE_SELECT } from '../shared/ToolbarControls';
import { unusableReason } from './parts';

const STATUS_ELEMENTS = [
	{ value: 'enabled', label: __( 'On', 'albert-ai-butler' ) },
	{ value: 'disabled', label: __( 'Switched off', 'albert-ai-butler' ) },
];

/**
 * The markers a row carries: the owner's lines, a replacement, an update, a name clash.
 *
 * @param {Object} item The skill row.
 * @return {Array} `{ id, label, tone }`.
 */
function markers( item ) {
	const list = [];
	if ( item.additions ) {
		list.push( {
			id: 'additions',
			label: __( 'Has your lines', 'albert-ai-butler' ),
			tone: 'info',
		} );
	}
	if ( item.replacement ) {
		list.push( {
			id: 'replaced',
			label: __( 'Your text', 'albert-ai-butler' ),
			tone: 'outline',
		} );
	}
	if ( item.updated ) {
		list.push( {
			id: 'updated',
			label: sprintf(
				/* translators: %s: who ships the skill, e.g. "Albert". */
				__( 'Updated by %s', 'albert-ai-butler' ),
				item.source
			),
			tone: 'warning',
		} );
	}
	if ( item.conflict ) {
		list.push( {
			id: 'conflict',
			label: __( 'Name also used by an add-on', 'albert-ai-butler' ),
			tone: 'warning',
		} );
	}
	return list;
}

/**
 * The "Skill" cell: name with its markers after it, summary, and why it cannot be used now.
 *
 * @param {Object} props      Render props.
 * @param {Object} props.item The skill row.
 * @return {Element} The cell.
 */
function SkillCell( { item } ) {
	const notes = markers( item );
	const reason = item.enabled ? unusableReason( item ) : '';
	return (
		<div className="albert-skill-cell">
			<div className="albert-skill-cell__title">
				<span className="albert-skill-cell__slug">{ item.slug }</span>
				{ notes.length > 0 && (
					// Inline after the name, so the markers follow its last word when it wraps.
					<ul
						className="albert-skill-cell__markers"
						aria-label={ __( 'Notes', 'albert-ai-butler' ) }
					>
						{ notes.map( ( note ) => (
							<li key={ note.id }>
								<span
									className={ `albert-badge albert-badge--${ note.tone }` }
								>
									{ note.label }
								</span>
							</li>
						) ) }
					</ul>
				) }
			</div>
			{ item.summary && (
				<span className="albert-skill-cell__desc">
					{ item.summary }
				</span>
			) }
			{ reason && (
				<span className="albert-skill-cell__reason">
					<span
						className="dashicons dashicons-clock"
						aria-hidden="true"
					/>
					{ sprintf(
						/* translators: %s: why the skill is not offered, e.g. "Requires WooCommerce." */
						__( 'Not offered now: %s', 'albert-ai-butler' ),
						reason
					) }
				</span>
			) }
		</div>
	);
}

/**
 * The in-row switch. Stops propagation so it never opens the fly-in.
 *
 * @param {Object}   props          Render props.
 * @param {Object}   props.item     The skill row.
 * @param {Function} props.onToggle Called with (item, nextEnabled).
 * @return {Element} The switch.
 */
function EnabledToggle( { item, onToggle } ) {
	return (
		<FormToggle
			checked={ item.enabled }
			aria-label={ sprintf(
				/* translators: %s: skill name. */
				__( 'Use %s', 'albert-ai-butler' ),
				item.slug
			) }
			onClick={ ( event ) => event.stopPropagation() }
			onChange={ () => onToggle( item, ! item.enabled ) }
		/>
	);
}

/**
 * Build the DataViews fields array.
 *
 * @param {Object}   options          Options.
 * @param {Array}    options.sources  Source filter elements ({ value, label }).
 * @param {Function} options.onToggle Switch handler (item, nextEnabled).
 * @return {Array} DataViews fields.
 */
export function getFields( { sources, onToggle } ) {
	return [
		{
			id: 'slug',
			label: __( 'Skill', 'albert-ai-butler' ),
			enableHiding: false,
			enableSorting: true,
			enableGlobalSearch: true,
			filterBy: false,
			getValue: ( { item } ) => item.slug,
			render: SkillCell,
		},
		// Search-only: no render and never in the view's fields.
		{
			id: 'summary',
			label: __( 'Description', 'albert-ai-butler' ),
			enableHiding: false,
			enableGlobalSearch: true,
			filterBy: false,
			getValue: ( { item } ) => item.summary,
		},
		{
			id: 'source',
			label: __( 'Source', 'albert-ai-butler' ),
			enableSorting: true,
			elements: sources,
			filterBy: SINGLE_SELECT,
			getValue: ( { item } ) => item.source,
			render: ( { item } ) => item.source,
		},
		{
			id: 'status',
			label: __( 'On', 'albert-ai-butler' ),
			enableHiding: false,
			elements: STATUS_ELEMENTS,
			filterBy: SINGLE_SELECT,
			getValue: ( { item } ) => ( item.enabled ? 'enabled' : 'disabled' ),
			render: ( { item } ) => (
				<EnabledToggle item={ item } onToggle={ onToggle } />
			),
		},
	];
}
