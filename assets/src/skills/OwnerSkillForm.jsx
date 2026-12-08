/**
 * Fly-in body for the owner's own skill: add one (from a template or blank) or edit it.
 *
 * A plain text field with a hint and the size against the limit; no
 * preconditions and no preview (Mark, design round 3). The name is fixed
 * once saved, because it is what assistants ask for.
 */
import { Button } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import AbilityPicker from './AbilityPicker';
import History from './History';
import {
	ConfirmButton,
	ReapprovalNote,
	SizeCount,
	byteLength,
	errorMessage,
	firstSentence,
} from './parts';
import {
	createSkill,
	deleteOwnSkill,
	downloadSkill,
	saveOwnSkill,
} from './api';

const NAME_PATTERN = /^[a-z0-9]+(-[a-z0-9]+)*$/;

// The Agent Skills limit; a longer summary is left out of native skills lists.
const SUMMARY_MAX = 1024;

const FORM_ID = 'albert-skill-form';

/**
 * Render the form.
 *
 * @param {Object}   props           Props.
 * @param {Object}   [props.skill]   The skill row; absent when adding one.
 * @param {Object}   props.payload   `{ templates, abilities, maxBytes }`.
 * @param {Function} props.onSaved   Called with the saved row.
 * @param {Function} props.onDeleted Called with the deleted slug and the row now answering to it, if any.
 * @param {Function} props.setDirty  Reports unsaved changes.
 * @param {Function} props.render    Called with `{ body, footer }` to place in the shell.
 * @return {Element} The rendered shell content.
 */
export default function OwnerSkillForm( {
	skill,
	payload,
	onSaved,
	onDeleted,
	setDirty,
	render,
} ) {
	const isNew = ! skill;
	const editable = isNew || skill.editable === true;
	const [ template, setTemplate ] = useState( '' );
	const [ pendingTemplate, setPendingTemplate ] = useState( null );
	const replaceRef = useRef( null );
	const templatesRef = useRef( null );
	const [ name, setName ] = useState( skill?.slug || '' );
	const [ summary, setSummary ] = useState( skill?.summary || '' );
	const [ body, setBody ] = useState( skill?.body || '' );
	const [ abilities, setAbilities ] = useState(
		skill ? skill.abilities.map( ( ability ) => ability.id ) : []
	);
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ invalid, setInvalid ] = useState( {} );
	const [ saved, setSaved ] = useState( false );
	const bodyRef = useRef( null );
	const errorRef = useRef( null );

	const linked = skill
		? skill.abilities.map( ( ability ) => ability.id ).join( ' ' )
		: '';
	const dirty = isNew
		? body.trim() !== '' || summary.trim() !== ''
		: summary !== skill.summary ||
		  body !== skill.body ||
		  abilities.join( ' ' ) !== linked;

	useEffect( () => setDirty( dirty ), [ dirty, setDirty ] );
	useEffect( () => {
		if ( dirty ) {
			setSaved( false );
		}
	}, [ dirty ] );

	// A fresh row from the server (after a save) is what the fields now hold.
	useEffect( () => {
		if ( skill ) {
			setSummary( skill.summary );
			setBody( skill.body );
			setAbilities( linked === '' ? [] : linked.split( ' ' ) );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- Only when the saved row changes.
	}, [ skill?.summary, skill?.body, linked ] );
	useEffect( () => {
		if ( error ) {
			errorRef.current?.focus();
		}
	}, [ error ] );

	const nameValid = NAME_PATTERN.test( name ) && name.length <= 64;
	const tooLong = byteLength( body ) > payload.maxBytes;
	// Save stays enabled for an incomplete form, so pressing it can say what is missing.
	const canSave = editable && ! busy && ( isNew || dirty );

	const problems = () => {
		const found = {};
		if ( isNew && name === '' ) {
			found.name = __( 'Give the skill a name.', 'albert-ai-butler' );
		} else if ( isNew && ! nameValid ) {
			found.name = __(
				'Use only small letters, numbers and hyphens, for example house-style.',
				'albert-ai-butler'
			);
		}
		if ( summary.trim() === '' ) {
			found.summary = __(
				'Add a summary: one sentence on when to use this skill.',
				'albert-ai-butler'
			);
		} else if ( summary.length > SUMMARY_MAX ) {
			found.summary = sprintf(
				/* translators: 1: number of characters in the summary, 2: the limit. */
				__(
					'The summary has %1$d characters. Keep it to %2$d.',
					'albert-ai-butler'
				),
				summary.length,
				SUMMARY_MAX
			);
		}
		if ( body.trim() === '' ) {
			found.body = __(
				'Write the guide text the assistant should follow.',
				'albert-ai-butler'
			);
		}
		return found;
	};

	// Typing in a field clears its error.
	const change = ( field, set ) => ( event ) => {
		set( event.target.value );
		setInvalid( ( prev ) => ( { ...prev, [ field ]: undefined } ) );
	};

	const describedBy = ( field, ...ids ) =>
		[ ...ids, invalid[ field ] && `albert-skill-${ field }-error` ]
			.filter( Boolean )
			.join( ' ' );

	const fieldError = ( field ) =>
		invalid[ field ] && (
			<p
				className="albert-skill-form__error"
				id={ `albert-skill-${ field }-error` }
			>
				{ invalid[ field ] }
			</p>
		);

	const applyTemplate = ( id ) => {
		setTemplate( id );
		setPendingTemplate( null );
		const chosen = payload.templates[ id ];
		setName( chosen?.name || '' );
		setSummary( chosen?.summary || '' );
		setBody( chosen?.body || '' );
	};

	// Another template would overwrite what the owner typed: ask first.
	const chooseTemplate = ( id ) => {
		const current = payload.templates[ template ];
		const typed =
			name !== ( current?.name || '' ) ||
			summary !== ( current?.summary || '' ) ||
			body !== ( current?.body || '' );
		if ( typed ) {
			setPendingTemplate( id );
			return;
		}
		applyTemplate( id );
	};

	useEffect( () => {
		if ( pendingTemplate !== null ) {
			replaceRef.current?.focus();
		}
	}, [ pendingTemplate ] );

	const save = ( event ) => {
		event.preventDefault();
		if ( ! canSave ) {
			return;
		}

		const found = problems();
		setInvalid( found );
		const first = [ 'name', 'summary', 'body' ].find(
			( field ) => found[ field ]
		);
		if ( first || tooLong ) {
			event.currentTarget.ownerDocument
				.getElementById( `albert-skill-${ first || 'body' }` )
				?.focus();
			return;
		}

		setBusy( true );
		setError( null );
		const fields = { summary, body, abilities };
		( isNew
			? createSkill( { ...fields, name } )
			: saveOwnSkill( skill.slug, fields )
		)
			.then( ( row ) => {
				setSaved( true );
				onSaved( row );
			} )
			.catch( ( err ) => setError( errorMessage( err ) ) )
			.finally( () => setBusy( false ) );
	};

	const remove = () => {
		setBusy( true );
		deleteOwnSkill( skill.slug )
			.then( ( result ) => onDeleted( skill.slug, result?.row ) )
			.catch( ( err ) => {
				setError( errorMessage( err ) );
				setBusy( false );
			} );
	};

	const useVersion = ( text ) => {
		setBody( text );
		bodyRef.current?.focus();
	};

	const templates = Object.entries( payload.templates || {} );

	const content = (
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

			{ skill?.conflict && (
				<p className="albert-hint albert-hint--warning">
					<span
						className="dashicons dashicons-warning"
						aria-hidden="true"
					/>
					<span>
						{ sprintf(
							/* translators: %s: who else registers a skill with this name, e.g. an add-on's name. */
							__(
								'%s also has a skill with this name. Assistants get yours.',
								'albert-ai-butler'
							),
							skill.conflict
						) }
					</span>
				</p>
			) }

			{ isNew && templates.length > 0 && (
				<fieldset
					className="albert-field-fieldset albert-skill-form__field"
					ref={ templatesRef }
				>
					<legend className="albert-skill-form__label">
						{ __( 'Start from', 'albert-ai-butler' ) }
					</legend>
					<div className="albert-radio-cards">
						<label
							className="albert-radio-card"
							htmlFor="albert-skill-template-blank"
						>
							<input
								id="albert-skill-template-blank"
								type="radio"
								name="albert-skill-template"
								checked={ template === '' }
								onChange={ () => chooseTemplate( '' ) }
							/>
							<span className="albert-radio-card__body">
								<span className="albert-radio-card__title">
									{ __(
										'A blank skill',
										'albert-ai-butler'
									) }
								</span>
								<span className="albert-radio-card__description">
									{ __(
										'Write it yourself from the start.',
										'albert-ai-butler'
									) }
								</span>
							</span>
						</label>
						{ templates.map( ( [ id, item ] ) => (
							<label
								key={ id }
								className="albert-radio-card"
								htmlFor={ `albert-skill-template-${ id }` }
							>
								<input
									id={ `albert-skill-template-${ id }` }
									type="radio"
									name="albert-skill-template"
									checked={ template === id }
									onChange={ () => chooseTemplate( id ) }
								/>
								<span className="albert-radio-card__body">
									<span className="albert-radio-card__title">
										{ item.title }
									</span>
									{ item.description && (
										<span className="albert-radio-card__description">
											{ item.description }
										</span>
									) }
								</span>
							</label>
						) ) }
					</div>
					{ pendingTemplate !== null && (
						<p
							className="albert-skill-flyin__confirm albert-skill-form__confirm"
							role="group"
							aria-label={ __(
								'Replace what you typed?',
								'albert-ai-butler'
							) }
						>
							<span>
								{ __(
									'Replace what you typed with this template?',
									'albert-ai-butler'
								) }
							</span>
							<Button
								ref={ replaceRef }
								variant="secondary"
								onClick={ () =>
									applyTemplate( pendingTemplate )
								}
							>
								{ __( 'Replace', 'albert-ai-butler' ) }
							</Button>
							<Button
								variant="tertiary"
								onClick={ () => {
									setPendingTemplate( null );
									templatesRef.current
										?.querySelector( 'input:checked' )
										?.focus();
								} }
							>
								{ __( 'Keep mine', 'albert-ai-butler' ) }
							</Button>
						</p>
					) }
				</fieldset>
			) }

			{ isNew && (
				<div className="albert-skill-form__field">
					<label
						className="albert-skill-form__label"
						htmlFor="albert-skill-name"
					>
						{ __( 'Name', 'albert-ai-butler' ) }
					</label>
					<input
						className="albert-text-input"
						id="albert-skill-name"
						type="text"
						value={ name }
						maxLength={ 64 }
						aria-required="true"
						aria-invalid={ !! invalid.name }
						aria-describedby={ describedBy(
							'name',
							'albert-skill-name-hint'
						) }
						onChange={ change( 'name', setName ) }
					/>
					{ fieldError( 'name' ) }
					<p
						className="albert-skill-form__hint"
						id="albert-skill-name-hint"
					>
						{ __(
							'Small letters, numbers and hyphens, for example house-style. The assistant asks for the skill by this name, so it cannot change later.',
							'albert-ai-butler'
						) }
					</p>
				</div>
			) }

			<div className="albert-skill-form__field">
				<label
					className="albert-skill-form__label"
					htmlFor="albert-skill-summary"
				>
					{ __( 'Summary', 'albert-ai-butler' ) }
				</label>
				<textarea
					className="albert-textarea"
					id="albert-skill-summary"
					rows={ 3 }
					value={ summary }
					readOnly={ ! editable }
					aria-required="true"
					aria-invalid={ !! invalid.summary }
					aria-describedby={ describedBy(
						'summary',
						'albert-skill-summary-hint',
						'albert-skill-preview'
					) }
					onChange={ change( 'summary', setSummary ) }
				/>
				{ fieldError( 'summary' ) }
				<p
					className="albert-skill-form__hint"
					id="albert-skill-summary-hint"
				>
					{ __(
						'The assistant decides whether to read a skill from its first sentence. Say when to use it, for example "Use when writing a product page."',
						'albert-ai-butler'
					) }
				</p>
				<div className="albert-index-preview" id="albert-skill-preview">
					<span className="albert-index-preview__label">
						{ __(
							'The assistant’s list of skills will show',
							'albert-ai-butler'
						) }
					</span>
					<p className="albert-index-preview__line">
						{ `${ name || '…' }: ${ firstSentence( summary ) }` }
					</p>
				</div>
			</div>

			<div className="albert-skill-form__field">
				<label
					className="albert-skill-form__label"
					htmlFor="albert-skill-body"
				>
					{ __( 'Guide text', 'albert-ai-butler' ) }
				</label>
				<textarea
					ref={ bodyRef }
					className="albert-textarea albert-textarea--body"
					id="albert-skill-body"
					value={ body }
					readOnly={ ! editable }
					aria-required="true"
					aria-invalid={ !! invalid.body || tooLong }
					aria-describedby={ describedBy(
						'body',
						'albert-skill-body-hint',
						'albert-skill-size',
						tooLong && 'albert-skill-size-error'
					) }
					onChange={ change( 'body', setBody ) }
				/>
				{ fieldError( 'body' ) }
				<p
					className="albert-skill-form__hint"
					id="albert-skill-body-hint"
				>
					{ isNew && template !== ''
						? __(
								'Replace the lines in brackets with your own. Nothing reaches an assistant until you save.',
								'albert-ai-butler'
						  )
						: __(
								'Plain text or Markdown. Short headings and lists help the assistant find its way.',
								'albert-ai-butler'
						  ) }
				</p>
				<SizeCount
					id="albert-skill-size"
					text={ body }
					maxBytes={ payload.maxBytes }
				/>
			</div>

			<div className="albert-skill-form__field">
				<AbilityPicker
					abilities={ payload.abilities || [] }
					value={ abilities }
					onChange={ setAbilities }
					disabled={ ! editable }
				/>
			</div>

			{ ! isNew && (
				<History
					slug={ skill.slug }
					version={ skill.body }
					onUse={ useVersion }
				/>
			) }

			<ReapprovalNote />
		</form>
	);

	const footer = (
		<>
			<span className="albert-skill-flyin__footer-start">
				{ ! isNew && editable && (
					<ConfirmButton
						label={ __( 'Delete skill', 'albert-ai-butler' ) }
						question={ __(
							'Delete this skill and its history for good?',
							'albert-ai-butler'
						) }
						confirmLabel={ __( 'Delete', 'albert-ai-butler' ) }
						onConfirm={ remove }
						busy={ busy }
						destructive
					/>
				) }
			</span>
			<span className="albert-skills__create">
				{ ! isNew && (
					<Button
						variant="secondary"
						icon="download"
						onClick={ () => downloadSkill( skill.slug ) }
					>
						{ __( 'Download', 'albert-ai-butler' ) }
					</Button>
				) }
				<span className="albert-skill-flyin__saved" role="status">
					{ saved ? __( 'Saved', 'albert-ai-butler' ) : '' }
				</span>
				<Button
					variant="primary"
					type="submit"
					form={ FORM_ID }
					disabled={ ! canSave }
					isBusy={ busy }
					accessibleWhenDisabled
				>
					{ isNew
						? __( 'Save skill', 'albert-ai-butler' )
						: __( 'Save', 'albert-ai-butler' ) }
				</Button>
			</span>
		</>
	);

	return render( { body: content, footer } );
}
