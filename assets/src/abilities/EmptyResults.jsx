/**
 * What the Abilities list says when the filters leave nothing: which search
 * and filters hide everything, and a button that clears them. On the review
 * list with nothing left to review, it says so and offers every ability.
 */
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/**
 * The active search and filters, in words: "search “posts”", "Status: New, to review".
 *
 * @param {Object} view   The view.
 * @param {Array}  fields Field definitions.
 * @return {string[]} One phrase per search or filter.
 */
export function activeFilters( view, fields ) {
	const phrases = [];
	if ( view.search ) {
		phrases.push(
			/* translators: %s: the search text. */
			sprintf( __( 'search “%s”', 'albert-ai-butler' ), view.search )
		);
	}
	( view.filters || [] ).forEach( ( filter ) => {
		const field = fields.find( ( { id } ) => id === filter.field );
		if ( ! field ) {
			return;
		}
		const values = Array.isArray( filter.value )
			? filter.value
			: [ filter.value ];
		const labels = values.map(
			( value ) =>
				field.elements?.find( ( element ) => element.value === value )
					?.label ?? value
		);
		phrases.push(
			sprintf(
				/* translators: 1: filter name, such as Status, 2: its value. */
				__( '%1$s: %2$s', 'albert-ai-butler' ),
				field.label,
				labels.join( ', ' )
			)
		);
	} );
	return phrases;
}

/**
 * @param {Object}   props                 Props.
 * @param {Object}   props.view            The view.
 * @param {Array}    props.fields          Field definitions.
 * @param {Function} props.onClear         Resets search and filters.
 * @param {boolean}  props.nothingToReview On the review list, with no ability left to review.
 * @return {Element} The empty state.
 */
export default function EmptyResults( {
	view,
	fields,
	onClear,
	nothingToReview = false,
} ) {
	if ( nothingToReview ) {
		return (
			<div className="albert-abilities__empty">
				<p>{ __( 'Nothing left to review.', 'albert-ai-butler' ) }</p>
				<Button variant="secondary" size="small" onClick={ onClear }>
					{ __( 'Show all abilities', 'albert-ai-butler' ) }
				</Button>
			</div>
		);
	}

	const phrases = activeFilters( view, fields );

	if ( phrases.length === 0 ) {
		return (
			<p>{ __( 'No abilities are registered.', 'albert-ai-butler' ) }</p>
		);
	}

	return (
		<div className="albert-abilities__empty">
			<p>
				{ sprintf(
					/* translators: %s: the search and filters, as in "Status: Disabled; Category: Menus". */
					__( 'No abilities match %s.', 'albert-ai-butler' ),
					phrases.join(
						/* translators: separates the search and filters in "No abilities match …". */
						__( '; ', 'albert-ai-butler' )
					)
				) }
			</p>
			<Button variant="secondary" size="small" onClick={ onClear }>
				{ __( 'Clear filters', 'albert-ai-butler' ) }
			</Button>
		</div>
	);
}
