/**
 * Parts of a plan or result, grouped by what happens to them, each with an
 * icon and its reason in words.
 */
import { __, sprintf } from '@wordpress/i18n';
import { outcomeOf } from './words';

/**
 * Group parts.
 *
 * @param {Array}   parts  Parts.
 * @param {Object}  labels Thing key => name, to say which thing a part is on.
 * @param {boolean} done   Parts of a result, already written, not of a plan.
 * @return {Object} group => items.
 */
export function grouped( parts, labels = {}, done = false ) {
	const groups = { back: [], failed: [], stays: [], cannot: [] };
	( parts || [] ).forEach( ( part ) => {
		const { group, icon } = outcomeOf( part );
		const on = labels[ part.thing ];
		groups[ group ].push( {
			key: `${ part.change_id }-${ part.key }`,
			icon,
			group,
			what: on
				? /* translators: 1: the thing's name, 2: what changed on it. */
				  sprintf(
						__( '%1$s: %2$s', 'albert-ai-butler' ),
						on,
						part.label
				  )
				: part.label,
			why:
				part.outcome === 'back' ? backLine( part, done ) : part.message,
		} );
	} );
	return groups;
}

/**
 * What a part that comes back goes back to.
 *
 * @param {Object}  part The part.
 * @param {boolean} done Already written.
 * @return {string|undefined} The line.
 */
function backLine( part, done ) {
	if ( ! part.was ) {
		return part.message || undefined;
	}
	return done
		? sprintf(
				/* translators: %s: the earlier text. */
				__( 'Reads “%s” again.', 'albert-ai-butler' ),
				part.was
		  )
		: sprintf(
				/* translators: %s: the earlier text. */
				__( 'Goes back to “%s”.', 'albert-ai-butler' ),
				part.was
		  );
}

/**
 * Render the groups that have items.
 *
 * @param {Object} props        Props.
 * @param {Object} props.groups From grouped().
 * @param {Object} props.titles group => heading text, with %d for the count.
 * @param {string} props.idBase Id prefix for headings.
 * @return {Element} The outcomes.
 */
export default function Outcomes( { groups, titles, idBase } ) {
	return (
		<div className="albert-outcomes">
			{ Object.keys( titles ).map( ( group ) => {
				const items = groups[ group ] || [];
				if ( items.length === 0 ) {
					return null;
				}
				const id = `${ idBase }-${ group }`;
				return (
					<section
						key={ group }
						className="albert-outcomes__group"
						aria-labelledby={ id }
					>
						<h3 className="albert-outcomes__title" id={ id }>
							{ sprintf( titles[ group ], items.length ) }
						</h3>
						<ul className="albert-outcomes__list">
							{ items.map( ( item ) => (
								<li
									key={ item.key }
									className={ `albert-outcomes__item albert-outcomes__item--${ item.group }` }
								>
									<span
										className={ `dashicons dashicons-${ item.icon }` }
										aria-hidden="true"
									/>
									<span>
										<span className="albert-outcomes__what">
											{ item.what }
										</span>
										{ item.why }
									</span>
								</li>
							) ) }
						</ul>
					</section>
				);
			} ) }
		</div>
	);
}
