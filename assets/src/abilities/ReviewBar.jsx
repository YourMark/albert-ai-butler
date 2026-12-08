/**
 * The table bar's review state: how many abilities await review, and
 * "Mark all as reviewed". Shown on the review list (`review=new`) while
 * nothing is selected; a selection turns the bar into the bulk bar.
 */
import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

// The warning triangle the notification center draws (Icons::SHAPES['attention']).
const WARNING_ICON = (
	<svg
		width="20"
		height="20"
		viewBox="0 0 20 20"
		aria-hidden="true"
		focusable="false"
	>
		<path
			d="M8.7 3.3a1.5 1.5 0 0 1 2.6 0l6.4 11.2a1.5 1.5 0 0 1-1.3 2.25H3.6a1.5 1.5 0 0 1-1.3-2.25Z"
			fill="none"
			stroke="currentColor"
			strokeWidth="1.5"
			strokeLinejoin="round"
		/>
		<path
			d="M10 7.75v3.5"
			stroke="currentColor"
			strokeWidth="1.5"
			strokeLinecap="round"
		/>
		<circle cx="10" cy="13.9" r=".9" fill="currentColor" />
	</svg>
);

/**
 * @param {Object}   props             Props.
 * @param {number}   props.count       Abilities awaiting review.
 * @param {Function} props.onReviewAll Marks them all as reviewed, leaving them off.
 * @return {Element} The bar.
 */
export default function ReviewBar( { count, onReviewAll } ) {
	return (
		<div className="albert-bulk-bar albert-abilities__review-bar">
			<div className="albert-abilities__review-message">
				<span className="albert-abilities__review-icon">
					{ WARNING_ICON }
				</span>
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
				<Button variant="secondary" size="small" onClick={ onReviewAll }>
					{ __( 'Mark all as reviewed', 'albert-ai-butler' ) }
				</Button>
			</div>
		</div>
	);
}
