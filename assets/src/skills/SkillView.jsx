/**
 * A skill to read: the switch, when it is used, what it does, and its abilities.
 */
import { Button, ToggleControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __, sprintf } from '@wordpress/i18n';
import { dateI18n, getSettings } from '@wordpress/date';
import { Section } from '../shared/FlyInShell';
import InfoPopover from '../shared/InfoPopover';
import Markdown from './Markdown';
import { errorMessage, notOffered } from './parts';
import { keepEdit, restoreSkill } from './api';
import { notifyNotification } from '../shared/notifications';

/**
 * Who edited the skill on this site, and when.
 *
 * @param {Object} edited `{ by, date }`; `by` is empty when that account is gone.
 * @return {string} The sentence.
 */
function editedBy( edited ) {
	const date = dateI18n( getSettings().formats.date, edited.date );
	return edited.by
		? sprintf(
				/* translators: 1: a person's name; 2: a date. */
				__(
					'This skill was edited by %1$s on %2$s.',
					'albert-ai-butler'
				),
				edited.by,
				date
		  )
		: sprintf(
				/* translators: %s: a date. */
				__( 'This skill was edited on %s.', 'albert-ai-butler' ),
				date
		  );
}

/**
 * Render the skill.
 *
 * @param {Object}   props           Props.
 * @param {Object}   props.skill     The skill row.
 * @param {string}   props.status    A short result to show by the buttons, e.g. "Saved".
 * @param {Function} props.setStatus Sets it.
 * @param {Function} props.onEdit    Opens the form.
 * @param {Function} props.onToggle  Switch handler (skill, enabled).
 * @param {Function} props.onChanged Called with the row after restoring or keeping.
 * @param {Function} props.onCompare Shows the owner's text beside the maker's.
 * @param {Object}   props.editRef   Ref for the Edit button, where focus returns.
 * @param {Function} props.render    Called with `{ body, footer }` to place in the shell.
 * @return {Element} The rendered shell content.
 */
export default function SkillView( {
	skill,
	status,
	setStatus,
	onEdit,
	onToggle,
	onChanged,
	onCompare,
	editRef,
	render,
} ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const editable = skill.editable === true;
	const reason = notOffered( skill );

	// The button pressed is gone afterwards, so focus goes to Edit.
	const run = ( request, done ) => {
		setBusy( true );
		setError( null );
		request
			.then( ( row ) => {
				onChanged( row );
				if ( skill.updated && ! row.updated ) {
					notifyNotification( `skill-updated:${ skill.slug }` );
				}
				setStatus( done );
				speak( done );
				window.requestAnimationFrame( () => editRef.current?.focus() );
			} )
			.catch( ( err ) => setError( errorMessage( err ) ) )
			.finally( () => setBusy( false ) );
	};

	const restore = () =>
		run(
			restoreSkill( skill.slug ),
			__( 'Restored. Your text is in History.', 'albert-ai-butler' )
		);

	const body = (
		<>
			{ error && (
				<div className="albert-skill-form__alert" role="alert">
					{ error }
				</div>
			) }

			{ skill.edited && (
				<p className="albert-hint albert-hint--info albert-skill-edited">
					<span
						className="dashicons dashicons-edit"
						aria-hidden="true"
					/>
					<span>{ editedBy( skill.edited ) }</span>
					{ skill.ownText && ! skill.updated && (
						<Button
							variant="link"
							onClick={ onCompare }
							disabled={ busy }
							accessibleWhenDisabled
						>
							{ __( 'Compare', 'albert-ai-butler' ) }
						</Button>
					) }
				</p>
			) }

			{ editable && skill.updated && (
				<section className="albert-skill-update">
					<h3 className="albert-skill-update__title">
						{ skill.version
							? sprintf(
									/* translators: 1: who made the skill, e.g. "Albert"; 2: a version number. */
									__(
										'%1$s has a new version of this skill: version %2$s',
										'albert-ai-butler'
									),
									skill.source,
									skill.version
							  )
							: sprintf(
									/* translators: %s: who made the skill, e.g. "Albert". */
									__(
										'%s has a new version of this skill',
										'albert-ai-butler'
									),
									skill.source
							  ) }
					</h3>
					<p>
						{ skill.changed && `${ skill.changed } ` }
						{ __(
							'You are using your own edited text. Whatever you choose, your text is kept and you can switch back.',
							'albert-ai-butler'
						) }
					</p>
					<div className="albert-skill-update__actions">
						<Button
							variant="primary"
							size="compact"
							onClick={ restore }
							disabled={ busy }
							accessibleWhenDisabled
						>
							{ sprintf(
								/* translators: %s: who made the skill, e.g. "Albert". */
								__( 'Use %s’s version', 'albert-ai-butler' ),
								skill.source
							) }
						</Button>
						<Button
							variant="secondary"
							size="compact"
							onClick={ () =>
								run(
									keepEdit( skill.slug ),
									__(
										'You keep your own text.',
										'albert-ai-butler'
									)
								)
							}
							disabled={ busy }
							accessibleWhenDisabled
						>
							{ __( 'Keep mine', 'albert-ai-butler' ) }
						</Button>
						<Button
							variant="tertiary"
							size="compact"
							onClick={ onCompare }
							disabled={ busy }
							accessibleWhenDisabled
						>
							{ __( 'Compare', 'albert-ai-butler' ) }
						</Button>
					</div>
				</section>
			) }

			<div className="albert-flyin__enabled albert-skill-switch">
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Enabled', 'albert-ai-butler' ) }
					help={ reason || undefined }
					checked={ skill.enabled }
					onChange={ ( value ) => onToggle( skill, value ) }
				/>
				<InfoPopover
					inline
					label={ __(
						'How does my assistant get this skill?',
						'albert-ai-butler'
					) }
				>
					<p>
						{ __(
							'Some apps load skills by themselves. Others ask Albert for them.',
							'albert-ai-butler'
						) }
					</p>
				</InfoPopover>
			</div>

			<Section
				title={ __(
					'When the assistant uses this',
					'albert-ai-butler'
				) }
			>
				<p className="albert-skill-view__when">{ skill.usedWhen }</p>
			</Section>

			<Section title={ __( 'What it does', 'albert-ai-butler' ) }>
				<Markdown text={ skill.body } />
			</Section>

			{ skill.abilities.length > 0 && (
				<Section
					title={ __(
						'Sent along with these abilities',
						'albert-ai-butler'
					) }
				>
					<ul className="albert-skill-view__abilities">
						{ skill.abilities.map( ( ability ) => {
							let note = null;
							if ( ability.registered === false ) {
								note = __( '(not on this site)', 'albert-ai-butler' );
							} else if ( ability.enabled === false ) {
								note = __( '(switched off)', 'albert-ai-butler' );
							}

							return (
								<li key={ ability.id }>
									{ ability.label }
									{ note && (
										<span className="albert-skill-view__off">
											{ ' ' }
											{ note }
										</span>
									) }
								</li>
							);
						} ) }
					</ul>
				</Section>
			) }

			{ skill.conflict && (
				<p className="albert-hint">
					<span
						className="dashicons dashicons-info-outline"
						aria-hidden="true"
					/>
					<span>
						{ sprintf(
							/* translators: %s: an add-on's name. */
							__(
								'%s has a skill with the same name. Your assistant gets yours.',
								'albert-ai-butler'
							),
							skill.conflict
						) }
					</span>
				</p>
			) }
			{ ! editable && (
				<p className="albert-hint">
					<span
						className="dashicons dashicons-lock"
						aria-hidden="true"
					/>
					<span>{ skill.editable }</span>
				</p>
			) }
		</>
	);

	const footer = editable ? (
		<>
			<Button
				ref={ editRef }
				variant="primary"
				size="compact"
				onClick={ onEdit }
			>
				{ __( 'Edit skill', 'albert-ai-butler' ) }
			</Button>
			{ skill.edited && (
				<Button
					variant="secondary"
					size="compact"
					onClick={ restore }
					disabled={ busy }
					accessibleWhenDisabled
				>
					{ sprintf(
						/* translators: %s: who made the skill, e.g. "Albert". */
						__( 'Restore %s’s version', 'albert-ai-butler' ),
						skill.source
					) }
				</Button>
			) }
			{ status && (
				<span className="albert-skill-view__status">{ status }</span>
			) }
		</>
	) : null;

	return render( { body, footer } );
}
