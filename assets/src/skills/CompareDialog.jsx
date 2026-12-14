/**
 * The owner's text of a skill beside its maker's, with the differences marked.
 *
 * WordPress builds and escapes the table (`wp_text_diff()`), as it does for a
 * post's revisions, and its admin styles already cover it.
 */
import { Modal, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { compareSkill } from './api';
import { errorMessage } from './parts';

/**
 * Render the dialog.
 *
 * @param {Object}   props         Props.
 * @param {Object}   props.skill   The skill row.
 * @param {Function} props.onClose Close handler.
 * @return {Element} The dialog.
 */
export default function CompareDialog( { skill, onClose } ) {
	const [ diff, setDiff ] = useState( null );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		let active = true;
		compareSkill( skill.slug )
			.then( ( result ) => {
				if ( active ) {
					setDiff( result.diff );
					speak( __( 'Comparison loaded.', 'albert-ai-butler' ) );
				}
			} )
			.catch( ( err ) => active && setError( errorMessage( err ) ) );
		return () => {
			active = false;
		};
	}, [ skill.slug ] );

	return (
		<Modal
			title={ sprintf(
				/* translators: 1: the skill's name; 2: who made it, e.g. "Albert". */
				__( '%1$s: your text and %2$s’s version', 'albert-ai-butler' ),
				skill.title,
				skill.source
			) }
			onRequestClose={ onClose }
			className="albert-skills-modal"
			size="large"
		>
			{ error && (
				<p className="albert-skill-form__error" role="alert">
					{ error }
				</p>
			) }
			{ ! error && diff === null && <Spinner /> }
			{ diff === '' && (
				<p>
					{ __(
						'The words are the same in both texts.',
						'albert-ai-butler'
					) }
				</p>
			) }
			{ diff && (
				<>
					<p>
						{ __(
							'Only the parts that differ are shown.',
							'albert-ai-butler'
						) }
					</p>
					<div
						className="albert-skill-compare"
						// Scrolls sideways on a phone, so the keyboard must reach it.
						role="region"
						aria-label={ __( 'Differences', 'albert-ai-butler' ) }
						tabIndex={ 0 }
						dangerouslySetInnerHTML={ { __html: diff } }
					/>
				</>
			) }
		</Modal>
	);
}
