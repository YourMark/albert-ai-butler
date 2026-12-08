/**
 * Side-by-side comparison of a registered skill's new text and the owner's replacement.
 *
 * Two answers (Mark, design round 3): use the new version, keeping the
 * owner's text as their own lines under it, or keep theirs. A line only on
 * one side is an `ins` (new version) or `del` (yours): underlined or struck
 * through, with a hidden word for screen readers, so colour is never the only cue.
 */
import { Button, Modal } from '@wordpress/components';
import { useMemo } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Each line of `text`, wrapped in `Tag` when `other` has no such line.
 *
 * A line-set comparison, not a diff: enough to point the owner at what
 * differs, cheap on 32 KB texts.
 *
 * @param {string} text  The side to render.
 * @param {string} other The other side.
 * @param {string} Tag   `ins` or `del`.
 * @param {string} word  Hidden label read before a marked line.
 * @return {Array} Elements.
 */
function markLines( text, other, Tag, word ) {
	const others = new Set(
		other.split( '\n' ).map( ( line ) => line.trim() )
	);
	return text.split( '\n' ).map( ( line, index ) => {
		const key = `${ index }-${ line }`;
		return line.trim() !== '' && ! others.has( line.trim() ) ? (
			<Tag key={ key } className="albert-compare__changed">
				<span className="screen-reader-text">{ word }</span>
				{ line + '\n' }
			</Tag>
		) : (
			<span key={ key }>{ line + '\n' }</span>
		);
	} );
}

/**
 * Render the dialog.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.skill    The skill row.
 * @param {boolean}  props.busy     Whether an answer is being saved.
 * @param {string}   [props.error]  Why the last answer was not saved.
 * @param {Function} props.onChoose Called with `to-additions` or `keep`.
 * @param {Function} props.onClose  Close handler.
 * @return {Element} The dialog.
 */
export default function CompareDialog( {
	skill,
	busy,
	error,
	onChoose,
	onClose,
} ) {
	const theirs = useMemo(
		() =>
			markLines(
				skill.original,
				skill.replacement,
				'ins',
				__( 'Added:', 'albert-ai-butler' )
			),
		[ skill.original, skill.replacement ]
	);
	const mine = useMemo(
		() =>
			markLines(
				skill.replacement,
				skill.original,
				'del',
				__( 'Not in the new version:', 'albert-ai-butler' )
			),
		[ skill.original, skill.replacement ]
	);

	return (
		<Modal
			title={ sprintf(
				/* translators: %s: skill name. */
				__( 'Compare versions of %s', 'albert-ai-butler' ),
				skill.slug
			) }
			onRequestClose={ onClose }
			className="albert-skills-modal albert-compare-dialog"
			size="fill"
		>
			<p className="albert-compare__intro">
				{ __(
					'Lines only in the new version are underlined. Lines only in yours are struck through.',
					'albert-ai-butler'
				) }
			</p>
			<div className="albert-compare">
				<figure className="albert-compare__side">
					<figcaption
						className="albert-compare__caption"
						id="albert-compare-theirs"
					>
						{ sprintf(
							/* translators: %s: who ships the skill, e.g. "Albert". */
							__( '%s’s new version', 'albert-ai-butler' ),
							skill.source
						) }
					</figcaption>
					<pre
						className="albert-compare__text"
						tabIndex={ 0 }
						role="region"
						aria-labelledby="albert-compare-theirs"
					>
						{ theirs }
					</pre>
				</figure>
				<figure className="albert-compare__side">
					<figcaption
						className="albert-compare__caption"
						id="albert-compare-mine"
					>
						{ __( 'Your version', 'albert-ai-butler' ) }
					</figcaption>
					<pre
						className="albert-compare__text"
						tabIndex={ 0 }
						role="region"
						aria-labelledby="albert-compare-mine"
					>
						{ mine }
					</pre>
				</figure>
			</div>
			{ error && (
				<p className="albert-skill-form__error" role="alert">
					{ error }
				</p>
			) }
			<ul className="albert-compare__choices">
				<li className="albert-compare__choice">
					<Button
						variant="primary"
						onClick={ () => onChoose( 'to-additions' ) }
						disabled={ busy }
						accessibleWhenDisabled
					>
						{ sprintf(
							/* translators: %s: who ships the skill, e.g. "Albert". */
							__( 'Use %s’s new version', 'albert-ai-butler' ),
							skill.source
						) }
					</Button>
					<span>
						{ __(
							'The new text is used, and your text is kept as your own lines under it, for you to edit. Remove what the new text now covers.',
							'albert-ai-butler'
						) }
					</span>
				</li>
				<li className="albert-compare__choice">
					<Button
						variant="secondary"
						onClick={ () => onChoose( 'keep' ) }
						disabled={ busy }
						accessibleWhenDisabled
					>
						{ __( 'Keep mine', 'albert-ai-butler' ) }
					</Button>
					<span>
						{ __(
							'Nothing changes. This notice goes away until the next update.',
							'albert-ai-butler'
						) }
					</span>
				</li>
			</ul>
		</Modal>
	);
}
