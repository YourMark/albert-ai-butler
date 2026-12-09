/**
 * The form for every skill: a new one, the owner's own, Albert's or an add-on's.
 */
import { Button } from '@wordpress/components';
import {
	createInterpolateElement,
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import InfoPopover from '../shared/InfoPopover';
import AbilityField from './AbilityField';
import { SizeCount, byteLength, errorMessage, formatKb } from './parts';
import { createSkill, saveSkill } from './api';

const FORM_ID = 'albert-skill-form';

const FIELDS = [ 'title', 'usedWhen', 'body' ];

// The Agent Skills limit; a longer sentence is left out of native skills lists.
const USED_WHEN_MAX = 1024;

const TITLE_MAX = 80;

// Which field a refusal from the server is about.
const FIELD_OF = {
	albert_skill_no_title: 'title',
	albert_skill_title_too_long: 'title',
	albert_skill_taken: 'title',
	albert_skill_no_summary: 'usedWhen',
	albert_skill_summary_too_long: 'usedWhen',
	albert_skill_empty: 'body',
	albert_skill_too_large: 'body',
};

/**
 * The line above a form that could not be saved.
 *
 * @param {number} count How many fields need attention.
 * @return {string} The line.
 */
function attention( count ) {
	if ( count === 1 ) {
		return __(
			'One thing needs your attention below. Nothing you typed is lost.',
			'albert-ai-butler'
		);
	}
	return count === 2
		? __(
				'Two things need your attention below. Nothing you typed is lost.',
				'albert-ai-butler'
		  )
		: __(
				'Three things need your attention below. Nothing you typed is lost.',
				'albert-ai-butler'
		  );
}

/**
 * Render the form.
 *
 * @param {Object}   props           Props.
 * @param {Object}   [props.skill]   The skill row; absent when adding one.
 * @param {Object}   props.initial   `{ title, usedWhen, body, abilities }` to start with.
 * @param {string}   [props.example] The example's name, when started from one.
 * @param {Array}    props.skills    Every skill row, to tell a name is taken.
 * @param {Array}    props.abilities Every linkable ability.
 * @param {number}   props.maxBytes  The size limit.
 * @param {Function} props.onSaved   Called with the saved row.
 * @param {Function} props.onCancel  Called on Cancel.
 * @param {Function} props.setDirty  Reports unsaved changes.
 * @param {Function} props.render    Called with `{ body, footer }` to place in the shell.
 * @return {Element} The rendered shell content.
 */
export default function SkillForm( {
	skill,
	initial,
	example,
	skills,
	abilities,
	maxBytes,
	onSaved,
	onCancel,
	setDirty,
	render,
} ) {
	const [ fields, setFields ] = useState( initial );
	const [ problems, setProblems ] = useState( {} );
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const noticeRef = useRef( null );
	const titleRef = useRef( null );

	// What is saved now. A version from History differs from it, so it counts as a change.
	const saved = skill
		? {
				title: skill.title,
				usedWhen: skill.usedWhen,
				body: skill.body,
				abilities: skill.abilities.map( ( { id } ) => id ),
		  }
		: initial;
	const dirty =
		FIELDS.some( ( field ) => fields[ field ] !== saved[ field ] ) ||
		[ ...fields.abilities ].sort().join() !==
			[ ...saved.abilities ].sort().join();
	// Before paint, so leaving the form at once still asks.
	useLayoutEffect( () => {
		setDirty( dirty );
		return () => setDirty( false );
	}, [ dirty, setDirty ] );

	useEffect( () => {
		titleRef.current?.focus();
	}, [] );

	const set = ( field, value ) => {
		setFields( ( prev ) => ( { ...prev, [ field ]: value } ) );
		setProblems( ( prev ) => ( { ...prev, [ field ]: undefined } ) );
	};

	const findProblems = () => {
		const found = {};
		const title = fields.title.trim();
		const taken = skills.find(
			( other ) =>
				other.slug !== skill?.slug &&
				other.title.toLowerCase() === title.toLowerCase()
		);
		if ( title === '' ) {
			found.title = __( 'Give the skill a name.', 'albert-ai-butler' );
		} else if ( taken ) {
			found.title = sprintf(
				/* translators: %s: the skill's name. */
				__(
					'There is already a skill called %s. Choose another name.',
					'albert-ai-butler'
				),
				taken.title
			);
		}
		if ( fields.usedWhen.trim() === '' ) {
			found.usedWhen = __(
				'Say in one sentence when your assistant should use this skill.',
				'albert-ai-butler'
			);
		}
		if ( fields.body.trim() === '' ) {
			found.body = __(
				'Write what your assistant should do.',
				'albert-ai-butler'
			);
		} else if ( byteLength( fields.body ) > maxBytes ) {
			found.body = sprintf(
				/* translators: 1: size of the text, 2: the limit, both in KB. */
				__(
					'This text is too long: %1$s KB, and a skill can have %2$s KB. Shorten it, or split it into two skills.',
					'albert-ai-butler'
				),
				formatKb( byteLength( fields.body ) ),
				Math.round( maxBytes / 1024 )
			);
		}
		return found;
	};

	// After the notice has rendered.
	const focusNotice = () =>
		window.requestAnimationFrame( () => noticeRef.current?.focus() );

	const save = ( event ) => {
		event.preventDefault();
		if ( busy ) {
			return;
		}
		const found = findProblems();
		setProblems( found );
		setError( null );
		if ( Object.keys( found ).length > 0 ) {
			focusNotice();
			return;
		}

		setBusy( true );
		( skill ? saveSkill( skill.slug, fields ) : createSkill( fields ) )
			.then( onSaved )
			.catch( ( err ) => {
				const field = FIELD_OF[ err?.code ];
				if ( field ) {
					setProblems( { [ field ]: errorMessage( err ) } );
				} else {
					setError( errorMessage( err ) );
				}
				setBusy( false );
				focusNotice();
			} );
	};

	const count = FIELDS.filter( ( field ) => problems[ field ] ).length;

	const control = ( field, ...describedBy ) => ( {
		id: `albert-skill-${ field }`,
		value: fields[ field ],
		'aria-required': true,
		'aria-invalid': !! problems[ field ],
		'aria-describedby': [
			problems[ field ] && `albert-skill-${ field }-error`,
			...describedBy,
		]
			.filter( Boolean )
			.join( ' ' ),
		onChange: ( event ) => set( field, event.target.value ),
	} );

	const problem = ( field ) =>
		problems[ field ] && (
			<p
				className="albert-skill-form__error"
				id={ `albert-skill-${ field }-error` }
			>
				{ problems[ field ] }
			</p>
		);

	const body = (
		<form
			id={ FORM_ID }
			className="albert-skill-form"
			onSubmit={ save }
			noValidate
		>
			{ ( count > 0 || error ) && (
				<div
					className="albert-skill-form__alert"
					role="alert"
					tabIndex={ -1 }
					ref={ noticeRef }
				>
					<strong>
						{ __( 'Not saved yet.', 'albert-ai-butler' ) }
					</strong>{ ' ' }
					{ error || attention( count ) }
				</div>
			) }

			{ skill && ! skill.own && (
				<p className="albert-skill-form__note">
					{ sprintf(
						/* translators: %s: who made the skill, e.g. "Albert". */
						__(
							'%1$s wrote this skill. You can change anything. %1$s’s own version stays available, so you can always go back to it.',
							'albert-ai-butler'
						),
						skill.source
					) }
				</p>
			) }
			{ example && (
				<p className="albert-skill-form__note">
					{ createInterpolateElement(
						sprintf(
							/* translators: %s: the example's name. */
							__(
								'This is the example <strong>%s</strong>. Replace the text with your own rules, then save.',
								'albert-ai-butler'
							),
							example
						),
						{ strong: <strong /> }
					) }
				</p>
			) }

			<div className="albert-skill-form__field">
				<label
					className="albert-skill-form__label"
					htmlFor="albert-skill-title"
				>
					{ __( 'Name', 'albert-ai-butler' ) }
				</label>
				<input
					ref={ titleRef }
					className="albert-text-input"
					type="text"
					maxLength={ TITLE_MAX }
					autoComplete="off"
					{ ...control( 'title' ) }
				/>
				{ problem( 'title' ) }
			</div>

			<div className="albert-skill-form__field">
				<label
					className="albert-skill-form__label"
					htmlFor="albert-skill-usedWhen"
				>
					{ __(
						'When should the assistant use this?',
						'albert-ai-butler'
					) }
				</label>
				{ /* A textarea only so a long sentence wraps; Enter does not break it. */ }
				<textarea
					className="albert-textarea albert-skill-form__sentence"
					rows={ 1 }
					maxLength={ USED_WHEN_MAX }
					onKeyDown={ ( event ) =>
						event.key === 'Enter' && event.preventDefault()
					}
					{ ...control( 'usedWhen', 'albert-skill-usedWhen-hint' ) }
				/>
				{ problem( 'usedWhen' ) }
				<p
					className="albert-skill-form__hint"
					id="albert-skill-usedWhen-hint"
				>
					{ __(
						'One sentence. For example: When writing a product page.',
						'albert-ai-butler'
					) }
				</p>
			</div>

			<div className="albert-skill-form__field">
				<div className="albert-skill-form__label-row">
					<label
						className="albert-skill-form__label"
						htmlFor="albert-skill-body"
					>
						{ __( 'What should it do?', 'albert-ai-butler' ) }
					</label>
					<InfoPopover
						inline
						label={ __(
							'How long can this text be?',
							'albert-ai-butler'
						) }
					>
						<p>
							{ sprintf(
								/* translators: 1: the limit in KB, 2: about how many words that is. */
								__(
									'Up to %1$s KB, which is about %2$s words. Shorter works better: your assistant reads all of it each time.',
									'albert-ai-butler'
								),
								Math.round( maxBytes / 1024 ),
								(
									Math.round( maxBytes / 6500 ) * 1000
								).toLocaleString(
									document.documentElement.lang || undefined
								)
							) }
						</p>
					</InfoPopover>
				</div>
				<textarea
					className="albert-textarea albert-skill-form__body"
					{ ...control(
						'body',
						'albert-skill-body-hint',
						'albert-skill-body-size'
					) }
				/>
				{ problem( 'body' ) }
				<p
					className="albert-skill-form__hint"
					id="albert-skill-body-hint"
				>
					{ __(
						'Write it the way you would explain it to a new colleague.',
						'albert-ai-butler'
					) }
				</p>
				<SizeCount
					id="albert-skill-body-size"
					text={ fields.body }
					maxBytes={ maxBytes }
				/>
			</div>

			<AbilityField
				abilities={ abilities }
				linked={ skill?.abilities || [] }
				value={ fields.abilities }
				onChange={ ( value ) => set( 'abilities', value ) }
			/>
		</form>
	);

	const footer = (
		<>
			<Button
				variant="primary"
				size="compact"
				type="submit"
				form={ FORM_ID }
				isBusy={ busy }
				disabled={ busy }
				accessibleWhenDisabled
			>
				{ __( 'Save', 'albert-ai-butler' ) }
			</Button>
			<Button variant="tertiary" size="compact" onClick={ onCancel }>
				{ __( 'Cancel', 'albert-ai-butler' ) }
			</Button>
		</>
	);

	return render( { body, footer } );
}
