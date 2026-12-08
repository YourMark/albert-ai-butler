/**
 * The owner's saved versions of a skill's text.
 *
 * Core's revisions screen cannot open this post type (it restores through
 * the post editor, which refuses a type without `show_ui`), so the versions
 * are listed here. "Use this version" puts the text in the field; nothing
 * changes until the owner saves.
 */
import { Button, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { dateI18n, getSettings } from '@wordpress/date';
import { fetchHistory } from './api';

/**
 * Who saved a version, and whether it removed the text.
 *
 * @param {Object} item The version.
 * @return {string} The label.
 */
function historyLabel( item ) {
	if ( item.body === '' ) {
		return item.author
			? /* translators: %s: a person's name. */
			  sprintf( __( 'Removed by %s', 'albert-ai-butler' ), item.author )
			: __( 'Removed', 'albert-ai-butler' );
	}
	return item.author
		? /* translators: %s: a person's name. */
		  sprintf( __( 'Saved by %s', 'albert-ai-butler' ), item.author )
		: __( 'Saved', 'albert-ai-butler' );
}

/**
 * Render the history.
 *
 * @param {Object}   props         Props.
 * @param {string}   props.slug    The skill.
 * @param {string}   props.version Changes whenever the skill is saved, to reload.
 * @param {Function} props.onUse   Called with a version's text.
 * @return {Element|null} The section, or null with nothing saved yet.
 */
export default function History( { slug, version, onUse } ) {
	const [ versions, setVersions ] = useState( null );

	useEffect( () => {
		let active = true;
		fetchHistory( slug )
			.then( ( result ) => active && setVersions( result.versions ) )
			.catch( () => active && setVersions( [] ) );
		return () => {
			active = false;
		};
	}, [ slug, version ] );

	if ( versions === null ) {
		return <Spinner />;
	}
	if ( versions.length < 2 ) {
		return null;
	}

	const format = `${ getSettings().formats.date } ${
		getSettings().formats.time
	}`;

	return (
		<section
			className="albert-flyin__section"
			aria-labelledby="albert-skill-history-title"
		>
			<div className="albert-flyin__section-head">
				<h3
					className="albert-flyin__section-title"
					id="albert-skill-history-title"
				>
					{ __( 'History', 'albert-ai-butler' ) }
				</h3>
			</div>
			<ol className="albert-skill-history">
				{ versions.map( ( item ) => (
					<li key={ item.id } className="albert-skill-history__item">
						<span>
							<span className="albert-skill-history__who">
								{ historyLabel( item ) }
							</span>
							{ ' · ' }
							<time dateTime={ item.date }>
								{ dateI18n( format, item.date ) }
							</time>
						</span>
						{ item.current || item.body === '' ? (
							<span>
								{ item.current
									? __( 'Current', 'albert-ai-butler' )
									: '' }
							</span>
						) : (
							<Button
								variant="secondary"
								onClick={ () => onUse( item.body ) }
							>
								{ __( 'Use this version', 'albert-ai-butler' ) }
							</Button>
						) }
					</li>
				) ) }
			</ol>
			<p className="albert-skill-form__hint">
				{ __(
					'Using a version puts its text in the field above. Save to keep it.',
					'albert-ai-butler'
				) }
			</p>
		</section>
	);
}
