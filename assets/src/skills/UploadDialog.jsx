/**
 * Upload one `.md` skill file: show what Albert read from it, then add it.
 *
 * The server reads the file twice, once to show it and once to save it, so
 * what the owner approves is what is checked; the browser only reads the
 * text and checks the size early.
 */
import { Button, Modal } from '@wordpress/components';
import { useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { uploadSkill } from './api';
import { errorMessage } from './parts';

const KB = ( bytes ) => ( bytes / 1024 ).toFixed( 1 );

/**
 * Render the dialog.
 *
 * @param {Object}   props          Props.
 * @param {number}   props.maxBytes The size limit.
 * @param {Function} props.onAdded  Called with the new skill's row.
 * @param {Function} props.onClose  Close handler.
 * @return {Element} The dialog.
 */
export default function UploadDialog( { maxBytes, onAdded, onClose } ) {
	const [ file, setFile ] = useState( null );
	const [ read, setRead ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const inputRef = useRef( null );
	// Only the latest chosen file's answer counts; an older, slower one is dropped.
	const attempt = useRef( 0 );

	const choose = ( event ) => {
		const chosen = event.target.files?.[ 0 ];
		// Empty the input, so choosing the same file again after fixing it fires `change`.
		event.target.value = '';
		const current = ++attempt.current;
		const latest = () => current === attempt.current;
		setRead( null );
		setFile( null );
		setError( null );
		if ( ! chosen ) {
			return;
		}
		if ( chosen.size > maxBytes ) {
			setFile( { name: chosen.name, size: chosen.size } );
			setError(
				sprintf(
					/* translators: 1: size of the file, 2: the limit, both in KB. */
					__(
						'This file is %1$s KB; a skill can be at most %2$s KB.',
						'albert-ai-butler'
					),
					KB( chosen.size ),
					Math.round( maxBytes / 1024 )
				)
			);
			return;
		}
		setBusy( true );
		chosen
			.text()
			.then( ( text ) => {
				if ( latest() ) {
					setFile( { name: chosen.name, size: chosen.size, text } );
				}
				return uploadSkill( text, true );
			} )
			.then( ( result ) => latest() && setRead( result ) )
			.catch( ( err ) => latest() && setError( errorMessage( err ) ) )
			.finally( () => latest() && setBusy( false ) );
	};

	const add = () => {
		setBusy( true );
		uploadSkill( file.text, false )
			.then( onAdded )
			.catch( ( err ) => {
				setError( errorMessage( err ) );
				setBusy( false );
			} );
	};

	return (
		<Modal
			title={ __( 'Upload a skill', 'albert-ai-butler' ) }
			onRequestClose={ onClose }
			className="albert-skills-modal albert-upload-dialog"
			size="medium"
		>
			<p className="albert-upload__intro">
				{ sprintf(
					/* translators: %s: the size limit in KB. */
					__(
						'One .md file in the Agent Skills format, which other AI tools use too. Up to %s KB.',
						'albert-ai-butler'
					),
					Math.round( maxBytes / 1024 )
				) }
			</p>
			<div className="albert-upload__picker">
				<Button
					variant="secondary"
					icon="upload"
					onClick={ () => inputRef.current?.click() }
				>
					{ __( 'Choose a file', 'albert-ai-butler' ) }
				</Button>
				<input
					ref={ inputRef }
					className="screen-reader-text"
					type="file"
					accept=".md,text/markdown"
					tabIndex={ -1 }
					aria-hidden="true"
					onChange={ choose }
				/>
				<span className="albert-upload__file" aria-live="polite">
					{ file
						? sprintf(
								/* translators: 1: file name, 2: its size in KB. */
								__( '%1$s, %2$s KB', 'albert-ai-butler' ),
								file.name,
								KB( file.size )
						  )
						: __( 'No file chosen', 'albert-ai-butler' ) }
				</span>
			</div>

			{ error && (
				<p className="albert-skill-form__error" role="alert">
					{ error }
				</p>
			) }

			{ read && (
				<>
					<dl className="albert-upload__read">
						<dt>{ __( 'Name', 'albert-ai-butler' ) }</dt>
						<dd>{ read.name }</dd>
						<dt>{ __( 'Summary', 'albert-ai-butler' ) }</dt>
						<dd>
							{ read.summary ||
								__( 'None in the file.', 'albert-ai-butler' ) }
						</dd>
						<dt>{ __( 'Guide text', 'albert-ai-butler' ) }</dt>
						<dd>
							{ sprintf(
								/* translators: %s: size in KB. */
								__( '%s KB', 'albert-ai-butler' ),
								KB( read.bytes )
							) }
						</dd>
						{ read.abilities.length > 0 && (
							<>
								<dt>
									{ __(
										'Sent along with',
										'albert-ai-butler'
									) }
								</dt>
								<dd>{ read.abilities.join( ', ' ) }</dd>
							</>
						) }
					</dl>
					{ read.ignored.includes( 'allowed-tools' ) && (
						<p className="albert-hint albert-hint--info">
							<span
								className="dashicons dashicons-info-outline"
								aria-hidden="true"
							/>
							<span>
								{ __(
									'This file also lists tools the skill may use. Albert ignores that part: a skill never gives an assistant extra permissions. What an assistant can do is set on the Abilities screen.',
									'albert-ai-butler'
								) }
							</span>
						</p>
					) }
					{ read.ignored.includes( 'requires' ) && (
						<p className="albert-hint albert-hint--info">
							<span
								className="dashicons dashicons-info-outline"
								aria-hidden="true"
							/>
							<span>
								{ __(
									'The conditions in this file are not used: your own skills are always offered while they are switched on.',
									'albert-ai-butler'
								) }
							</span>
						</p>
					) }
				</>
			) }

			<div className="albert-upload__actions">
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'albert-ai-butler' ) }
				</Button>
				<Button
					variant="primary"
					onClick={ add }
					disabled={ ! read || busy }
					isBusy={ busy }
					accessibleWhenDisabled
				>
					{ __( 'Add skill', 'albert-ai-butler' ) }
				</Button>
			</div>
		</Modal>
	);
}
