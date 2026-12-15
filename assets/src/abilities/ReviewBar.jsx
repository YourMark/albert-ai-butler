/**
 * The table bar's review state: how many abilities await review, and
 * "Mark all as reviewed". Shown on the review list (`review=new`) while
 * nothing is selected; a selection turns the bar into the bulk bar.
 */
import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * @param {Object}   props             Props.
 * @param {number}   props.count       Abilities awaiting review.
 * @param {Function} props.onReviewAll Marks them all as reviewed, leaving them off.
 * @return {Element} The bar.
 */
export default function ReviewBar( { count, onReviewAll } ) {
	return (
		<div className="albert-bulk-bar">
			<div className="albert-abilities__review-message">
				{ /* The notification center's triangle, constant markup from AbilitiesPage. */ }
				<span
					className="albert-abilities__review-icon"
					dangerouslySetInnerHTML={ {
						__html: window.albertAbilities?.warningIcon ?? '',
					} }
				/>
				<p>
					<strong>
						{ sprintf(
							/* translators: %d: number of new abilities. */
							_n(
								'%d new ability is switched off until you review it.',
								'%d new abilities are switched off until you review them.',
								count,
								'albert-ai-butler'
							),
							count
						) }
					</strong>{ ' ' }
					{ __(
						'Switch on the ones you want assistants to use, then mark the rest as reviewed.',
						'albert-ai-butler'
					) }
				</p>
			</div>
			<div className="albert-bulk-bar__actions">
				<Button
					variant="secondary"
					size="small"
					onClick={ onReviewAll }
				>
					{ __( 'Mark all as reviewed', 'albert-ai-butler' ) }
				</Button>
			</div>
		</div>
	);
}
