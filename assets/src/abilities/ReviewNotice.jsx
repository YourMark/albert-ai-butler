/**
 * Says how many abilities await review, with a way to list just those.
 *
 * Dismissing hides the notice for this user until another ability arrives; the
 * abilities stay on the review list, and the count above the list keeps showing.
 * "Mark all as reviewed" is the review itself: it empties the list and leaves
 * every one of them off.
 */
import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * The notice shown while abilities await review.
 *
 * @param {Object}   props
 * @param {number}   props.count       Abilities awaiting review.
 * @param {boolean}  props.isFiltered  Whether the list already shows only those.
 * @param {Function} props.onShow      Filters the list to the new abilities.
 * @param {Function} props.onReviewAll Marks them all as reviewed, leaving them off.
 * @param {Function} props.onDismiss   Hides the notice.
 * @param {boolean}  props.hidden      Hidden while the fly-in is open.
 * @return {JSX.Element|null} The notice, or nothing when none await review.
 */
export default function ReviewNotice( {
	count,
	isFiltered,
	onShow,
	onReviewAll,
	onDismiss,
	hidden,
} ) {
	if ( count === 0 ) {
		return null;
	}

	return (
		<div
			className="albert-abilities__review notice notice-warning is-dismissible"
			aria-hidden={ hidden ? true : undefined }
			inert={ hidden ? '' : undefined }
		>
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
					'Switch each one on or off, or mark it as reviewed to keep it off.',
					'albert-ai-butler'
				) }
			</p>
			<p className="albert-abilities__review-actions">
				{ ! isFiltered && (
					<Button
						variant="secondary"
						size="compact"
						onClick={ onShow }
					>
						{ _n(
							'Show the new ability',
							'Show the new abilities',
							count,
							'albert-ai-butler'
						) }
					</Button>
				) }
				<Button
					variant="tertiary"
					size="compact"
					onClick={ onReviewAll }
				>
					{ __( 'Mark all as reviewed', 'albert-ai-butler' ) }
				</Button>
			</p>
			<button
				type="button"
				className="notice-dismiss"
				onClick={ onDismiss }
			>
				<span className="screen-reader-text">
					{ __( 'Dismiss this notice.', 'albert-ai-butler' ) }
				</span>
			</button>
		</div>
	);
}
