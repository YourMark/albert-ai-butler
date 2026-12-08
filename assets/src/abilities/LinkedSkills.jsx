/**
 * "Skills sent along": the skills linked to this ability, and linking the owner's own.
 *
 * The other direction of the Skills screen's ability picker. Albert's and
 * add-ons' links are their maker's and shown fixed; the owner links or
 * unlinks their own skills here, saved at once like the rest of the fly-in.
 */
import { Button, SelectControl } from '@wordpress/components';
import { useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Section } from '../shared/FlyInShell';
import { linkSkill } from './api';

/**
 * Render the section.
 *
 * @param {Object}   props           Props.
 * @param {Object}   props.ability   The ability row (`skills` holds the linked ones).
 * @param {Array}    props.ownSkills Slugs of the owner's own skills.
 * @param {Function} props.onChange  Called with the ability's new list of linked skills.
 * @param {Function} props.onStatus  Reports `saving`, `saved` or null for the footer.
 * @return {Element} The section.
 */
export default function LinkedSkills( {
	ability,
	ownSkills,
	onChange,
	onStatus,
} ) {
	const linked = Array.isArray( ability.skills ) ? ability.skills : [];
	const [ choice, setChoice ] = useState( '' );
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const bodyRef = useRef( null );

	// The button that was pressed may be gone; focus the picker, or the section.
	const refocus = () =>
		window.requestAnimationFrame( () => {
			const body = bodyRef.current;
			( body?.querySelector( 'select' ) || body )?.focus();
		} );

	const linkable = ownSkills.filter(
		( slug ) => ! linked.some( ( skill ) => skill.slug === slug )
	);

	const change = ( slug, isLinked ) => {
		setBusy( true );
		setError( null );
		onStatus( 'saving' );
		linkSkill( slug, ability.id, isLinked )
			.then( ( result ) => {
				onChange( result.abilitySkills );
				setChoice( '' );
				onStatus( 'saved' );
				refocus();
			} )
			.catch( ( err ) => {
				setError(
					err?.message ||
						__(
							'Could not save your changes. Please try again.',
							'albert-ai-butler'
						)
				);
				onStatus( null );
			} )
			.finally( () => setBusy( false ) );
	};

	return (
		<Section title={ __( 'Skills sent along', 'albert-ai-butler' ) }>
			<div
				ref={ bodyRef }
				className="albert-linked-skills__body"
				tabIndex={ -1 }
				role="group"
				aria-label={ __( 'Skills sent along', 'albert-ai-butler' ) }
			>
				<p className="albert-linked-skills__intro">
					{ __(
						'When an assistant looks up this ability, Albert hands it these skills too.',
						'albert-ai-butler'
					) }
				</p>

				{ linked.length > 0 ? (
					<ul className="albert-linked-skills">
						{ linked.map( ( skill ) => (
							<li
								key={ skill.slug }
								className="albert-linked-skills__item"
							>
								<span className="albert-linked-skills__text">
									<a
										className="albert-linked-skills__name"
										href={ `admin.php?page=albert-skills&skill=${ encodeURIComponent(
											skill.slug
										) }` }
									>
										{ skill.slug }
									</a>
									<span className="albert-linked-skills__meta">
										{ [
											skill.source,
											skill.enabled
												? __( 'On', 'albert-ai-butler' )
												: __(
														'Switched off',
														'albert-ai-butler'
												  ),
											! skill.own &&
												sprintf(
													/* translators: %s: who ships the skill, e.g. "Albert". */
													__(
														'Linked by %s',
														'albert-ai-butler'
													),
													skill.source
												),
										]
											.filter( Boolean )
											.join( ' · ' ) }
									</span>
								</span>
								{ skill.own && (
									<Button
										variant="secondary"
										onClick={ () =>
											change( skill.slug, false )
										}
										disabled={ busy }
										accessibleWhenDisabled
									>
										{ __( 'Unlink', 'albert-ai-butler' ) }
										<span className="screen-reader-text">
											{ ` ${ skill.slug }` }
										</span>
									</Button>
								) }
							</li>
						) ) }
					</ul>
				) : (
					<p className="albert-linked-skills__intro">
						{ __( 'No skill is linked yet.', 'albert-ai-butler' ) }
					</p>
				) }

				<div className="albert-linked-skills__add">
					{ linkable.length > 0 ? (
						<div className="albert-linked-skills__row">
							<SelectControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								label={ __(
									'Link one of your skills',
									'albert-ai-butler'
								) }
								value={ choice }
								options={ [
									{
										value: '',
										label: __(
											'Choose a skill',
											'albert-ai-butler'
										),
									},
									...linkable.map( ( slug ) => ( {
										value: slug,
										label: slug,
									} ) ),
								] }
								onChange={ setChoice }
							/>
							<Button
								variant="secondary"
								onClick={ () => change( choice, true ) }
								disabled={ busy || choice === '' }
								accessibleWhenDisabled
							>
								{ __( 'Link', 'albert-ai-butler' ) }
							</Button>
						</div>
					) : null }
					<p className="albert-linked-skills__hint">
						{ __(
							'Only skills you wrote can be linked here. Albert’s and add-ons’ skills come with the links their maker chose.',
							'albert-ai-butler'
						) }{ ' ' }
						<a href="admin.php?page=albert-skills">
							{ ownSkills.length > 0
								? __( 'Go to Skills', 'albert-ai-butler' )
								: __( 'Add a skill', 'albert-ai-butler' ) }
						</a>
					</p>
					{ error && (
						<p className="albert-linked-skills__error" role="alert">
							{ error }
						</p>
					) }
				</div>
			</div>
		</Section>
	);
}
