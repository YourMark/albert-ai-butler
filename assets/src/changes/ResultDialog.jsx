/**
 * The result of a revert that did not all come back: what was reverted,
 * what didn't come out, and what stayed, each with why.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import Dialog from './Dialog';
import Outcomes, { grouped } from './Outcomes';

/**
 * Whether a result needs this dialog rather than a notice.
 *
 * @param {Object} result The revert result.
 * @return {boolean} True when anything did not come back.
 */
export function needsDialog( result ) {
	const groups = grouped( result.parts );
	return (
		result.outcome !== 'back' ||
		groups.failed.length > 0 ||
		( result.errors || [] ).length > 0
	);
}

/**
 * Render the dialog.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.result  The revert result.
 * @param {Object}   props.labels  Thing key => name.
 * @param {string}   [props.edit]  Edit link of the thing, when there is one.
 * @param {string}   [props.returnFocus] Id to focus on close when the opener is gone.
 * @param {Function} props.onClose Close.
 * @return {Element} The dialog.
 */
export default function ResultDialog( {
	result,
	labels,
	edit,
	returnFocus,
	onClose,
} ) {
	const groups = grouped( result.parts, labels, true );
	const total = ( result.parts || [] ).length;
	const back = groups.back.length;
	const title =
		back === 0
			? __( 'Nothing was reverted', 'albert-ai-butler' )
			: __( 'Partly reverted', 'albert-ai-butler' );

	return (
		<Dialog
			titleId="albert-result-title"
			descId="albert-result-desc"
			className="albert-dialog--wide"
			status
			title={ title }
			description={
				back === 0
					? __(
							'Everything stayed as it was. Here is why.',
							'albert-ai-butler'
					  )
					: sprintf(
							/* translators: 1: parts back, 2: all parts. The number agrees with the first. */
							_n(
								'%1$d of %2$d parts is back as it was. Here is what stayed.',
								'%1$d of %2$d parts are back as they were. Here is what stayed.',
								back,
								'albert-ai-butler'
							),
							back,
							total
					  )
			}
			onClose={ onClose }
			returnFocus={ returnFocus }
			footer={
				<>
					{ edit && (
						<a className="button" href={ edit }>
							{ __(
								'Open it in the editor',
								'albert-ai-butler'
							) }
						</a>
					) }
					<button
						type="button"
						className="button button-primary"
						onClick={ onClose }
					>
						{ __( 'Done', 'albert-ai-butler' ) }
					</button>
				</>
			}
		>
			<Outcomes
				groups={ {
					...groups,
					stays: [ ...groups.stays, ...groups.cannot ],
				} }
				idBase="albert-result"
				titles={ {
					/* translators: %d: count. */
					back: __( 'Reverted (%d)', 'albert-ai-butler' ),
					/* translators: %d: count. */
					failed: __( 'Didn’t come out (%d)', 'albert-ai-butler' ),
					/* translators: %d: count. */
					stays: __( 'Stayed as it was (%d)', 'albert-ai-butler' ),
				} }
			/>
			{ ( result.errors || [] ).length > 0 && (
				<ul className="albert-revert__errors">
					{ result.errors.map( ( e, i ) => (
						<li key={ i }>{ e.message || e.code }</li>
					) ) }
				</ul>
			) }
			{ ( result.notes || [] ).map( ( note ) => (
				<p key={ note.code } className="albert-revert__note">
					{ note.message }
				</p>
			) ) }
		</Dialog>
	);
}
