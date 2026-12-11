/**
 * The skill's text: Markdown to write, and how it reads.
 */
import { Button } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import Markdown from './Markdown';

/**
 * Render the field.
 *
 * @param {Object}  props         Props.
 * @param {Object}  props.control The textarea's props: id, value, onChange and ARIA.
 * @param {Element} props.info    The (i) control.
 * @param {Element} [props.error] What is wrong with the text, if anything.
 * @return {Element} The field.
 */
export default function MarkdownField( { control, info, error } ) {
	const [ preview, setPreview ] = useState( false );

	// A problem is fixed in the text, not in its preview.
	useEffect( () => {
		if ( error ) {
			setPreview( false );
		}
	}, [ error ] );

	return (
		<>
			<div className="albert-skill-form__label-row">
				<label
					className="albert-skill-form__label"
					htmlFor={ control.id }
				>
					{ __( 'What should it do?', 'albert-ai-butler' ) }
				</label>
				{ info }
				<Button
					className="albert-skill-form__mode"
					variant="tertiary"
					size="small"
					onClick={ () => setPreview( ! preview ) }
				>
					{ preview
						? __( 'Back to writing', 'albert-ai-butler' )
						: __( 'Preview', 'albert-ai-butler' ) }
				</Button>
			</div>
			{ /* Hidden, not removed: it keeps its size, its undo history and its label. */ }
			<textarea
				className="albert-textarea albert-skill-form__body"
				hidden={ preview }
				spellCheck
				{ ...control }
			/>
			{ preview &&
				( control.value.trim() === '' ? (
					<p className="albert-skill-form__note">
						{ __(
							'There is nothing to preview yet.',
							'albert-ai-butler'
						) }
					</p>
				) : (
					<Markdown text={ control.value } />
				) ) }
			{ error }
		</>
	);
}
