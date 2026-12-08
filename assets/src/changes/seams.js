/**
 * The screen's public JS seams (`@wordpress/hooks`, namespace
 * `albert.changes.*`) and Free's own entries in them. Contract: apiVersion 1,
 * see the Changes rows in
 * .claude/skills/albert-hooks/SKILL.md.
 */
import { createInterpolateElement } from '@wordpress/element';
import { addFilter, applyFilters } from '@wordpress/hooks';
import { __, _n, sprintf } from '@wordpress/i18n';
import { dayLabel, dayOf } from './format';
import { undoLabel } from './words';

export const API_VERSION = 1;

/**
 * Entries sorted by priority, ids unique (the last one wins).
 *
 * @param {Array} entries Entries with `id` and `priority`.
 * @return {Array} Sorted entries.
 */
function sorted( entries ) {
	if ( ! Array.isArray( entries ) ) {
		return [];
	}
	const byId = new Map();
	entries
		.filter( ( entry ) => entry && entry.id )
		.forEach( ( entry ) => byId.set( entry.id, entry ) );
	return [ ...byId.values() ].sort(
		( a, b ) => ( a.priority ?? 10 ) - ( b.priority ?? 10 )
	);
}

/**
 * The actions on one dot.
 *
 * @param {Object} ctx Context with `dot`.
 * @return {Array} Actions.
 */
export function dotActions( ctx ) {
	return sorted( applyFilters( 'albert.changes.dot_actions', [], ctx ) );
}

/**
 * Toolbar items above the list.
 *
 * @param {Object} ctx Context with `query` and `setQuery`.
 * @return {Array} Items.
 */
export function toolbarItems( ctx ) {
	return sorted( applyFilters( 'albert.changes.toolbar', [], ctx ) );
}

/**
 * Footer nodes under the list.
 *
 * @param {Object} ctx Context.
 * @return {Array} Nodes.
 */
export function footerNodes( ctx ) {
	return sorted( applyFilters( 'albert.changes.footer', [], ctx ) );
}

/**
 * What the screen offers, from the server's answer and the add-ons'.
 *
 * @param {Object} server `capabilities` from the REST response.
 * @return {Object} Capability flags.
 */
export function capabilities( server = {} ) {
	const declared = applyFilters( 'albert.changes.capabilities', [
		'revert',
	] );
	const list = Array.isArray( declared ) ? declared : [ 'revert' ];
	return {
		revert: server.revert !== false && list.includes( 'revert' ),
		revert_to_point:
			!! server.revert_to_point && list.includes( 'revert_to_point' ),
	};
}

/**
 * Free's own entries: the Revert button on each change, and the retention line.
 */
export function registerFreeSeams() {
	addFilter(
		'albert.changes.dot_actions',
		'albert/changes/revert',
		( actions, ctx ) => {
			const dot = ctx?.dot;
			if ( ! dot || ! [ 'assistant', 'revert' ].includes( dot.kind ) ) {
				return actions;
			}
			const revert = dot.revert || {};
			if ( [ 'reverted', 'none', 'cannot' ].includes( revert.state ) ) {
				return actions;
			}
			const later = revert.later_count || 0;
			const blocked =
				revert.state === 'stays' ||
				revert.permitted === false ||
				! ctx.capabilities?.revert;

			return [
				...actions,
				{
					id: 'revert',
					provider: 'albert',
					priority: 10,
					variant: 'secondary',
					label:
						later > 0
							? sprintf(
									/* translators: %d: number of later changes reverted with it. */
									_n(
										'Revert this and %d later change',
										'Revert this and %d later changes',
										later,
										'albert-ai-butler'
									),
									later
							  )
							: undoLabel( dot ),
					disabled: blocked,
					disabledReason: blocked ? revert.message : undefined,
					onClick: ( c ) =>
						c.api.openRevert( dot.id, { includeLater: later > 0 } ),
				},
			];
		},
		10
	);

	addFilter(
		'albert.changes.footer',
		'albert/changes/retention',
		( nodes, ctx ) => [
			...nodes,
			{
				id: 'retention-note',
				priority: 10,
				render: () => {
					const days = ctx?.retention?.days || 0;
					const removed =
						days > 0
							? sprintf(
									/* translators: %d: number of days. */
									_n(
										'Albert keeps the last three conversations that changed each item, and every change from the last %d day.',
										'Albert keeps the last three conversations that changed each item, and every change from the last %d days.',
										days,
										'albert-ai-butler'
									),
									days
							  )
							: __(
									'Albert keeps the last three conversations that changed each item.',
									'albert-ai-butler'
							  );
					const oldest = ctx?.retention?.oldest_at;
					return (
						<p className="albert-changes__footnote">
							{ removed }
							{ oldest && ' ' }
							{ oldest &&
								createInterpolateElement(
									sprintf(
										/* translators: %s: a date. */
										__(
											'The oldest change kept is from <time>%s</time>.',
											'albert-ai-butler'
										),
										dayLabel( dayOf( oldest ), true )
									),
									{ time: <time dateTime={ oldest } /> }
								) }
						</p>
					);
				},
			},
		],
		10
	);
}
