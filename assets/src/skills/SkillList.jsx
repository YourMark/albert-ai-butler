/**
 * The skills as rows: a checkbox, name, when it is used, who made it, and the switch.
 *
 * Rows at every width instead of DataViews' table: there is one column of
 * reading matter, and no headings to explain.
 */
import { Button, CheckboxControl, FormToggle } from '@wordpress/components';
import { useRef } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { notOffered, usedWhenLine } from './parts';

/**
 * One row.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.skill    The skill row.
 * @param {boolean}  props.selected Whether its checkbox is on.
 * @param {Function} props.onSelect Called with the checkbox's new value.
 * @param {Function} props.onOpen   Called with the slug.
 * @param {Function} props.onToggle Called with (skill, enabled).
 * @return {Element} The row.
 */
function Row( { skill, selected, onSelect, onOpen, onToggle } ) {
	const reason = notOffered( skill );
	return (
		<li className="albert-skill-row">
			<CheckboxControl
				__nextHasNoMarginBottom
				checked={ selected }
				aria-label={ sprintf(
					/* translators: %s: the skill's name. */
					__( 'Select %s', 'albert-ai-butler' ),
					skill.title
				) }
				onChange={ onSelect }
			/>
			<div className="albert-skill-row__text">
				<h2 className="albert-skill-row__title">
					<button
						type="button"
						className="albert-skill-row__open"
						onClick={ () => onOpen( skill.slug ) }
					>
						{ skill.title }
					</button>
					{ skill.edited && (
						<span className="albert-badge">
							{ __( 'Edited', 'albert-ai-butler' ) }
						</span>
					) }
					{ skill.updated && (
						<span className="albert-badge albert-badge--info">
							{ __(
								'New version available',
								'albert-ai-butler'
							) }
						</span>
					) }
				</h2>
				<p className="albert-skill-row__when">
					{ usedWhenLine( skill.usedWhen ) }
				</p>
				<p className="albert-skill-row__meta">
					<span>{ skill.source }</span>
					{ reason && (
						<span className="albert-skill-row__reason">
							{ reason }
						</span>
					) }
				</p>
			</div>
			<FormToggle
				checked={ skill.enabled }
				aria-label={ sprintf(
					/* translators: %s: the skill's name. */
					__( '%s enabled', 'albert-ai-butler' ),
					skill.title
				) }
				onChange={ () => onToggle( skill, ! skill.enabled ) }
			/>
		</li>
	);
}

/**
 * Render the list, with the bar that selects every skill and changes the selected ones.
 *
 * @param {Object}   props              Props.
 * @param {Array}    props.skills       The skill rows to show.
 * @param {Array}    props.selection    Selected slugs.
 * @param {Function} props.onSelect     Called with the new selection.
 * @param {Function} props.onOpen       Called with a slug.
 * @param {Function} props.onToggle     Called with (skill, enabled).
 * @param {Function} props.onToggleMany Called with (skills, enabled).
 * @return {Element} The list.
 */
export default function SkillList( {
	skills,
	selection,
	onSelect,
	onOpen,
	onToggle,
	onToggleMany,
} ) {
	const allRef = useRef( null );
	// Only what is shown: a skill hidden by a search is never changed unseen.
	const selected = skills.filter( ( { slug } ) =>
		selection.includes( slug )
	);
	const all = selected.length === skills.length;

	const change = ( enabled ) => {
		onToggleMany(
			selected.filter( ( skill ) => skill.enabled !== enabled ),
			enabled
		);
		// The button pressed goes away.
		allRef.current?.querySelector( 'input' )?.focus();
	};

	return (
		<>
			<div
				className={ `albert-skill-select-bar${
					selected.length > 0 ? ' is-active' : ''
				}` }
			>
				<div ref={ allRef }>
					<CheckboxControl
						__nextHasNoMarginBottom
						label={
							selected.length > 0
								? sprintf(
										/* translators: %d: number of selected skills. */
										_n(
											'%d selected',
											'%d selected',
											selected.length,
											'albert-ai-butler'
										),
										selected.length
								  )
								: __( 'Select all', 'albert-ai-butler' )
						}
						aria-label={
							all
								? __( 'Deselect all', 'albert-ai-butler' )
								: __( 'Select all', 'albert-ai-butler' )
						}
						checked={ all }
						indeterminate={ selected.length > 0 && ! all }
						onChange={ () =>
							onSelect(
								all ? [] : skills.map( ( { slug } ) => slug )
							)
						}
					/>
				</div>
				{ selected.length > 0 && (
					<div className="albert-skill-select-bar__actions">
						<Button
							variant="secondary"
							size="compact"
							disabled={ selected.every(
								( skill ) => skill.enabled
							) }
							accessibleWhenDisabled
							onClick={ () => change( true ) }
						>
							{ __( 'Enable', 'albert-ai-butler' ) }
						</Button>
						<Button
							variant="secondary"
							size="compact"
							disabled={ selected.every(
								( skill ) => ! skill.enabled
							) }
							accessibleWhenDisabled
							onClick={ () => change( false ) }
						>
							{ __( 'Disable', 'albert-ai-butler' ) }
						</Button>
					</div>
				) }
			</div>
			<ul className="albert-skill-list">
				{ skills.map( ( skill ) => (
					<Row
						key={ skill.slug }
						skill={ skill }
						selected={ selection.includes( skill.slug ) }
						onSelect={ ( on ) =>
							onSelect(
								on
									? [ ...selection, skill.slug ]
									: selection.filter(
											( slug ) => slug !== skill.slug
									  )
							)
						}
						onOpen={ onOpen }
						onToggle={ onToggle }
					/>
				) ) }
			</ul>
		</>
	);
}
