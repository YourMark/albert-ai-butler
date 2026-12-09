/**
 * The skills as rows: name, when it is used, who made it, and the switch.
 *
 * Rows at every width instead of DataViews' table: there is one column of
 * reading matter and one control, and no headings to explain.
 */
import { FormToggle } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { notOffered, usedWhenLine } from './parts';

/**
 * One row.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.skill    The skill row.
 * @param {Function} props.onOpen   Called with the slug.
 * @param {Function} props.onToggle Called with (skill, enabled).
 * @return {Element} The row.
 */
function Row( { skill, onOpen, onToggle } ) {
	const reason = notOffered( skill );
	return (
		<li className="albert-skill-row">
			<div className="albert-skill-row__text">
				<h2 className="albert-skill-row__title">
					<button
						type="button"
						className="albert-skill-row__open"
						onClick={ () => onOpen( skill.slug ) }
					>
						{ skill.title }
					</button>
				</h2>
				<p className="albert-skill-row__when">
					{ usedWhenLine( skill.usedWhen ) }
				</p>
				<p className="albert-skill-row__meta">
					<span>{ skill.source }</span>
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
					__( 'Use this skill: %s', 'albert-ai-butler' ),
					skill.title
				) }
				onChange={ () => onToggle( skill, ! skill.enabled ) }
			/>
		</li>
	);
}

/**
 * Render the list.
 *
 * @param {Object}   props          Props.
 * @param {Array}    props.skills   The skill rows to show.
 * @param {Function} props.onOpen   Called with a slug.
 * @param {Function} props.onToggle Called with (skill, enabled).
 * @return {Element} The list.
 */
export default function SkillList( { skills, onOpen, onToggle } ) {
	return (
		<ul className="albert-skill-list">
			{ skills.map( ( skill ) => (
				<Row
					key={ skill.slug }
					skill={ skill }
					onOpen={ onOpen }
					onToggle={ onToggle }
				/>
			) ) }
		</ul>
	);
}
