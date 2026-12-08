/**
 * Fly-in body for a skill Albert or an add-on ships.
 *
 * Additions first (Mark, design round 3): the main way to adjust one is to
 * add your own lines, so the maker's text stays and its updates arrive.
 * Replacing the whole text is the secondary path; when the maker then
 * updates it, a notice offers the new version (keeping the owner's text as
 * their lines) or keeping theirs.
 */
import { Button } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import CompareDialog from './CompareDialog';
import History from './History';
import {
	ConfirmButton,
	ReapprovalNote,
	SizeCount,
	byteLength,
	errorMessage,
} from './parts';
import {
	downloadSkill,
	resolveUpdate,
	saveAdditions,
	saveReplacement,
} from './api';

const FORM_ID = 'albert-skill-registered-form';

/**
 * Render the panel.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.skill    The skill row.
 * @param {number}   props.maxBytes The size limit.
 * @param {Function} props.onSaved  Called with the saved row.
 * @param {Function} props.setDirty Reports unsaved changes.
 * @param {Function} props.render   Called with `{ body, footer }` to place in the shell.
 * @return {Element} The rendered shell content.
 */
export default function RegisteredSkillPanel( {
	skill,
	maxBytes,
	onSaved,
	setDirty,
	render,
} ) {
	const editable = skill.editable === true;
	const replaced = skill.replacement !== '';
	const [ replacing, setReplacing ] = useState( false );
	const [ adding, setAdding ] = useState( skill.additions !== '' );
	const [ additions, setAdditions ] = useState( skill.additions );
	const [ replacement, setReplacement ] = useState( skill.replacement );
	const [ comparing, setComparing ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ emptyReplacement, setEmptyReplacement ] = useState( false );
	const [ justSaved, setJustSaved ] = useState( false );
	const fieldRef = useRef( null );
	const addRef = useRef( null );
	const errorRef = useRef( null );

	// A fresh row from the server (after a save) resets the fields.
	useEffect( () => {
		setAdditions( skill.additions );
		setReplacement( skill.replacement );
		setAdding( skill.additions !== '' );
	}, [ skill.additions, skill.replacement ] );

	useEffect( () => {
		if ( error ) {
			errorRef.current?.focus();
		}
	}, [ error ] );

	const editingReplacement = replaced || replacing;
	const text = editingReplacement ? replacement : additions;
	const saved = editingReplacement ? skill.replacement : skill.additions;
	const dirty = text !== saved;
	useEffect( () => setDirty( dirty ), [ dirty, setDirty ] );
	useEffect( () => {
		if ( dirty ) {
			setJustSaved( false );
		}
	}, [ dirty ] );

	// Resolves to whether it saved, so a caller can act on success only.
	const run = ( request ) => {
		setBusy( true );
		setError( null );
		return request
			.then( ( row ) => {
				setReplacing( false );
				onSaved( row );
				return true;
			} )
			.catch( ( err ) => {
				setError( errorMessage( err ) );
				return false;
			} )
			.finally( () => setBusy( false ) );
	};

	// After removing text the field is gone: focus goes to "Add your own lines".
	const remove = ( request ) =>
		run( request ).then(
			( ok ) =>
				ok &&
				window.requestAnimationFrame( () => addRef.current?.focus() )
		);

	const focusField = () =>
		window.requestAnimationFrame( () => fieldRef.current?.focus() );

	const startAdding = () => {
		setAdding( true );
		focusField();
	};

	const startReplacing = () => {
		setReplacement(
			skill.additions
				? `${ skill.original }\n\n${ skill.additions }`
				: skill.original
		);
		setReplacing( true );
		focusField();
	};

	const save = ( event ) => {
		event.preventDefault();
		if ( ! canSave ) {
			return;
		}
		if ( tooLong || ( editingReplacement && replacement.trim() === '' ) ) {
			setEmptyReplacement( ! tooLong );
			fieldRef.current?.focus();
			return;
		}
		run(
			editingReplacement
				? saveReplacement( skill.slug, replacement )
				: saveAdditions( skill.slug, additions )
		).then( ( ok ) => ok && setJustSaved( true ) );
	};

	const choose = ( choice ) =>
		run( resolveUpdate( skill.slug, choice ) ).then(
			( ok ) => ok && setComparing( false )
		);

	const tooLong = byteLength( text ) > maxBytes;
	// Save stays enabled for empty or oversize text, so pressing it can say why.
	const canSave = editable && ! busy && dirty;

	const sentAlong = skill.abilities.length > 0 && (
		<section className="albert-flyin__section">
			<div className="albert-flyin__section-head">
				<h3 className="albert-flyin__section-title">
					{ sprintf(
						/* translators: %s: who ships the skill, e.g. "Albert". */
						__( '%s sends it along with', 'albert-ai-butler' ),
						skill.source
					) }
				</h3>
			</div>
			<ul className="albert-links__readonly">
				{ skill.abilities.map( ( ability ) => (
					<li key={ ability.id }>{ ability.label }</li>
				) ) }
			</ul>
		</section>
	);

	const originalText = (
		<details className="albert-skill-original" open={ ! adding }>
			<summary id="albert-skill-original-title">
				{ sprintf(
					/* translators: 1: who ships the skill, e.g. "Albert"; 2: its size in KB. */
					__(
						'%1$s’s text (%2$s KB, read only)',
						'albert-ai-butler'
					),
					skill.source,
					( byteLength( skill.original ) / 1024 ).toFixed( 1 )
				) }
			</summary>
			<pre
				className="albert-skill-flyin__body"
				tabIndex={ 0 }
				role="region"
				aria-labelledby="albert-skill-original-title"
			>
				{ skill.original }
			</pre>
		</details>
	);

	let content;
	if ( editingReplacement ) {
		content = (
			<>
				{ replaced && skill.updated && (
					<div className="albert-hint albert-hint--warning">
						<span
							className="dashicons dashicons-update"
							aria-hidden="true"
						/>
						<div>
							<p>
								<strong>
									{ sprintf(
										/* translators: %s: who ships the skill, e.g. "Albert". */
										__(
											'%s updated this skill.',
											'albert-ai-butler'
										),
										skill.source
									) }
								</strong>{ ' ' }
								{ __(
									'You use your own text, so the update is not in it.',
									'albert-ai-butler'
								) }
							</p>
							<p>
								<Button
									variant="secondary"
									onClick={ () => setComparing( true ) }
									disabled={ ! editable }
									accessibleWhenDisabled
								>
									{ __(
										'Compare versions',
										'albert-ai-butler'
									) }
								</Button>
							</p>
						</div>
					</div>
				) }
				<p className="albert-hint">
					<span
						className="dashicons dashicons-info-outline"
						aria-hidden="true"
					/>
					<span>
						{ sprintf(
							/* translators: %s: who ships the skill, e.g. "Albert". */
							__(
								'Your text replaces %s’s, so its updates no longer arrive on their own. When there is a new version, a notice shows here and on the Skills list.',
								'albert-ai-butler'
							),
							skill.source
						) }
					</span>
				</p>
				<div className="albert-skill-form__field">
					<label
						className="albert-skill-form__label"
						htmlFor="albert-skill-replacement"
					>
						{ __( 'Your text', 'albert-ai-butler' ) }
					</label>
					<textarea
						ref={ fieldRef }
						className="albert-textarea albert-textarea--body"
						id="albert-skill-replacement"
						value={ replacement }
						readOnly={ ! editable }
						aria-invalid={ emptyReplacement || tooLong }
						aria-describedby={ [
							'albert-skill-replacement-size',
							tooLong && 'albert-skill-replacement-size-error',
							emptyReplacement &&
								'albert-skill-replacement-error',
						]
							.filter( Boolean )
							.join( ' ' ) }
						onChange={ ( event ) => {
							setReplacement( event.target.value );
							setEmptyReplacement( false );
						} }
					/>
					{ emptyReplacement && (
						<p
							className="albert-skill-form__error"
							id="albert-skill-replacement-error"
						>
							{ sprintf(
								/* translators: %s: who ships the skill, e.g. "Albert". */
								__(
									'Your text is empty. Write it, or go back to %s’s text.',
									'albert-ai-butler'
								),
								skill.source
							) }
						</p>
					) }
					<SizeCount
						id="albert-skill-replacement-size"
						text={ replacement }
						maxBytes={ maxBytes }
					/>
				</div>
			</>
		);
	} else {
		content = (
			<>
				{ originalText }
				{ adding ? (
					<div className="albert-skill-form__field">
						<label
							className="albert-skill-form__label"
							htmlFor="albert-skill-additions"
						>
							{ __( 'Your own lines', 'albert-ai-butler' ) }
						</label>
						<textarea
							ref={ fieldRef }
							className="albert-textarea albert-textarea--body"
							id="albert-skill-additions"
							value={ additions }
							readOnly={ ! editable }
							aria-invalid={ tooLong }
							aria-describedby={ `albert-skill-additions-hint albert-skill-additions-size${
								tooLong ? ' albert-skill-additions-size-error' : ''
							}` }
							onChange={ ( event ) =>
								setAdditions( event.target.value )
							}
						/>
						<p
							className="albert-skill-form__hint"
							id="albert-skill-additions-hint"
						>
							{ sprintf(
								/* translators: %s: who ships the skill, e.g. "Albert". */
								__(
									'The assistant reads %s’s text first, then these lines, under "Additions for this site". When the text is updated, your lines stay.',
									'albert-ai-butler'
								),
								skill.source
							) }
						</p>
						<SizeCount
							id="albert-skill-additions-size"
							text={ additions }
							maxBytes={ maxBytes }
						/>
					</div>
				) : (
					editable && (
						<div className="albert-skill-form__field">
							<Button
								ref={ addRef }
								variant="primary"
								onClick={ startAdding }
							>
								{ __(
									'Add your own lines',
									'albert-ai-butler'
								) }
							</Button>
							<p className="albert-skill-form__hint">
								{ sprintf(
									/* translators: %s: who ships the skill, e.g. "Albert". */
									__(
										'For what is particular to this site. %s’s text stays and its updates still arrive.',
										'albert-ai-butler'
									),
									skill.source
								) }
							</p>
						</div>
					)
				) }
				{ editable && (
					<div className="albert-skill-form__field albert-skill-replace">
						<Button variant="link" onClick={ startReplacing }>
							{ sprintf(
								/* translators: %s: who ships the skill, e.g. "Albert". */
								__( 'Replace %s’s text', 'albert-ai-butler' ),
								skill.source
							) }
						</Button>
						<p className="albert-skill-form__hint">
							{ __(
								'Edit a copy of the whole text instead. Its updates then no longer arrive on their own.',
								'albert-ai-butler'
							) }
						</p>
					</div>
				) }
			</>
		);
	}

	const body = (
		<form
			id={ FORM_ID }
			className="albert-skill-form"
			onSubmit={ save }
			noValidate
		>
			{ error && (
				<div
					className="albert-skill-form__notice notice notice-error"
					role="alert"
					tabIndex={ -1 }
					ref={ errorRef }
				>
					<p>{ error }</p>
				</div>
			) }
			{ ! editable && (
				<p className="albert-hint albert-hint--info">
					<span
						className="dashicons dashicons-lock"
						aria-hidden="true"
					/>
					<span>{ skill.editable }</span>
				</p>
			) }
			{ skill.summary && (
				<section className="albert-flyin__section">
					<div className="albert-flyin__section-head">
						<h3 className="albert-flyin__section-title">
							{ __( 'Summary', 'albert-ai-butler' ) }
						</h3>
					</div>
					<p className="albert-skill-flyin__summary">
						{ skill.summary }
					</p>
				</section>
			) }
			{ content }
			<History
				slug={ skill.slug }
				version={ skill.body }
				onUse={ ( value ) => {
					if ( editingReplacement ) {
						setReplacement( value );
					} else {
						setAdditions( value );
						setAdding( true );
					}
					focusField();
				} }
			/>
			{ sentAlong }
			{ ( adding || editingReplacement ) && <ReapprovalNote /> }
		</form>
	);

	let reset = null;
	if ( editable && replaced ) {
		reset = (
			<ConfirmButton
				label={ sprintf(
					/* translators: %s: who ships the skill, e.g. "Albert". */
					__( 'Back to %s’s text', 'albert-ai-butler' ),
					skill.source
				) }
				question={ __(
					'Remove your text? It stays in History, and so do any lines you had added before replacing.',
					'albert-ai-butler'
				) }
				confirmLabel={ __( 'Remove', 'albert-ai-butler' ) }
				onConfirm={ () =>
					remove( saveReplacement( skill.slug, null ) )
				}
				busy={ busy }
			/>
		);
	} else if ( editable && replacing ) {
		reset = (
			<Button variant="link" onClick={ () => setReplacing( false ) }>
				{ __( 'Cancel', 'albert-ai-butler' ) }
			</Button>
		);
	} else if ( editable && skill.additions !== '' ) {
		reset = (
			<ConfirmButton
				label={ __( 'Remove your lines', 'albert-ai-butler' ) }
				question={ __(
					'Remove your lines? They stay in History.',
					'albert-ai-butler'
				) }
				confirmLabel={ __( 'Remove', 'albert-ai-butler' ) }
				onConfirm={ () => remove( saveAdditions( skill.slug, null ) ) }
				busy={ busy }
				destructive
			/>
		);
	}

	const footer = (
		<>
			<span className="albert-skill-flyin__footer-start">{ reset }</span>
			<span className="albert-skills__create">
				<Button
					variant="secondary"
					icon="download"
					onClick={ () => downloadSkill( skill.slug ) }
				>
					{ __( 'Download', 'albert-ai-butler' ) }
				</Button>
				<span className="albert-skill-flyin__saved" role="status">
					{ justSaved ? __( 'Saved', 'albert-ai-butler' ) : '' }
				</span>
				{ ( adding || editingReplacement ) && (
					<Button
						variant="primary"
						type="submit"
						form={ FORM_ID }
						disabled={ ! canSave }
						isBusy={ busy }
						accessibleWhenDisabled
					>
						{ __( 'Save', 'albert-ai-butler' ) }
					</Button>
				) }
			</span>
		</>
	);

	return (
		<>
			{ render( { body, footer } ) }
			{ comparing && (
				<CompareDialog
					skill={ skill }
					busy={ busy }
					error={ error }
					onChoose={ choose }
					onClose={ () => setComparing( false ) }
				/>
			) }
		</>
	);
}
