/**
 * The owner's saved versions of a skill.
 *
 * Core's revisions screen cannot open this post type (it restores through
 * the post editor, which refuses a type without `show_ui`), so they are
 * listed here. "Use this version" fills the form; nothing changes until the
 * owner saves.
 */
import { Button, Spinner } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { dateI18n, getSettings } from '@wordpress/date';
import { fetchHistory } from './api';
import { errorMessage } from './parts';

/**
 * What happened, and who did it.
 *
 * @param {Object} version The version.
 * @param {string} source  Who made the skill.
 * @return {string} The label.
 */
function label( version, source ) {
	if ( version.body === '' ) {
		return sprintf(
			/* translators: 1: who made the skill, e.g. "Albert"; 2: a person's name. */
			__( '%1$s’s version restored by %2$s', 'albert-ai-butler' ),
			source,
			version.author
		);
	}
	return sprintf(
		/* translators: %s: a person's name. */
		__( 'Saved by %s', 'albert-ai-butler' ),
		version.author
	);
}

/**
 * Render the history.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.skill    The skill row.
 * @param {Function} props.onUse    Called with a version, to open in the form.
 * @param {Function} props.onBack   Back to the skill.
 * @param {Function} props.render   Called with `{ body, footer }` to place in the shell.
 * @return {Element} The rendered shell content.
 */
export default function History( { skill, onUse, onBack, render } ) {
	const [ versions, setVersions ] = useState( null );
	const [ error, setError ] = useState( null );
	const backRef = useRef( null );

	useEffect( () => {
		backRef.current?.focus();
	}, [] );

	useEffect( () => {
		let active = true;
		fetchHistory( skill.slug )
			.then( ( result ) => active && setVersions( result.versions ) )
			.catch( ( err ) => active && setError( errorMessage( err ) ) );
		return () => {
			active = false;
		};
	}, [ skill.slug ] );

	const { date, time } = getSettings().formats;

	let body;
	if ( error ) {
		body = (
			<div className="albert-skill-form__alert" role="alert">
				{ error }
			</div>
		);
	} else if ( versions === null ) {
		body = <Spinner />;
	} else if ( versions.length === 0 ) {
		body = (
			<p className="albert-skill-form__hint">
				{ __(
					'You have not changed this skill yet. Every version you save will be listed here.',
					'albert-ai-butler'
				) }
			</p>
		);
	} else {
		body = (
			<>
				<p className="albert-skill-form__hint">
					{ __(
						'Pick a version to open it in the form. Nothing changes until you save.',
						'albert-ai-butler'
					) }
				</p>
				<ol className="albert-skill-history">
					{ versions.map( ( version ) => (
						<li
							key={ version.id }
							className="albert-skill-history__item"
						>
							<span>
								<span className="albert-skill-history__who">
									{ label( version, skill.source ) }
								</span>
								<br />
								<time dateTime={ version.date }>
									{ dateI18n(
										`${ date } ${ time }`,
										version.date
									) }
								</time>
							</span>
							{ version.current && (
								<span>
									{ __( 'In use now', 'albert-ai-butler' ) }
								</span>
							) }
							{ ! version.current &&
								version.body !== '' &&
								skill.editable === true && (
									<Button
										variant="secondary"
										size="compact"
										onClick={ () => onUse( version ) }
									>
										{ __(
											'Use this version',
											'albert-ai-butler'
										) }
									</Button>
								) }
						</li>
					) ) }
				</ol>
			</>
		);
	}

	const footer = (
		<Button
			ref={ backRef }
			variant="secondary"
			size="compact"
			onClick={ onBack }
		>
			{ __( 'Back to the skill', 'albert-ai-butler' ) }
		</Button>
	);

	return render( { body, footer } );
}
