/**
 * Picks the abilities an owner skill is sent along with.
 *
 * The chosen ones stay listed at the top whatever the search says, so an
 * ability is never chosen out of sight. Abilities that delete are left out
 * of the results by default: a guide is rarely about deleting, and a stray
 * link there costs every delete call a skill's worth of tokens.
 */
import { useId, useMemo, useRef, useState } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __, _n, sprintf } from '@wordpress/i18n';

const MAX_RESULTS = 30;

/**
 * One checkbox row.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.ability  `{ id, label }`.
 * @param {boolean}  props.checked  Whether it is chosen.
 * @param {Function} props.onChange Called with (id, checked).
 * @param {string}   props.prefix   Id prefix.
 * @return {Element} The row.
 */
function Row( { ability, checked, onChange, prefix } ) {
	const id = `${ prefix }-${ ability.id.replace( /[^a-z0-9]/gi, '-' ) }`;
	return (
		<li className="albert-picker__result albert-links__result">
			<input
				type="checkbox"
				id={ id }
				checked={ checked }
				onChange={ ( event ) =>
					onChange( ability.id, event.target.checked )
				}
			/>
			<label htmlFor={ id }>
				<span className="albert-picker__name">{ ability.label }</span>
				<span className="albert-links__id">{ ability.id }</span>
			</label>
		</li>
	);
}

/**
 * Render the picker.
 *
 * @param {Object}   props           Props.
 * @param {Array}    props.abilities Every linkable ability (`{ id, label, operation }`).
 * @param {Array}    props.value     Chosen ability ids.
 * @param {Function} props.onChange  Called with the new list of ids.
 * @param {boolean}  props.disabled  Whether editing is off.
 * @return {Element} The picker.
 */
export default function AbilityPicker( {
	abilities,
	value,
	onChange,
	disabled,
} ) {
	const prefix = useId();
	const [ search, setSearch ] = useState( '' );
	const [ withoutDeletes, setWithoutDeletes ] = useState( true );
	const searchRef = useRef( null );

	const chosen = useMemo(
		() =>
			value.map(
				( id ) =>
					abilities.find( ( ability ) => ability.id === id ) || {
						id,
						label: id,
					}
			),
		[ abilities, value ]
	);

	const { results, leftOut } = useMemo( () => {
		const term = search.trim().toLowerCase();
		const open = abilities.filter(
			( ability ) =>
				! value.includes( ability.id ) &&
				( term === '' ||
					ability.label.toLowerCase().includes( term ) ||
					ability.id.includes( term ) )
		);
		const kept = withoutDeletes
			? open.filter( ( ability ) => ability.operation !== 'destructive' )
			: open;
		return {
			results: term === '' ? [] : kept.slice( 0, MAX_RESULTS ),
			leftOut: open.length - kept.length,
		};
	}, [ abilities, value, search, withoutDeletes ] );

	// The row moves between the two lists and unmounts, so focus goes back
	// to the search field and the move is announced.
	const toggle = ( id, checked ) => {
		onChange(
			checked
				? [ ...value, id ]
				: value.filter( ( chosenId ) => chosenId !== id )
		);
		searchRef.current?.focus();
		speak(
			checked
				? /* translators: %s: ability id. */
				  sprintf( __( '%s chosen.', 'albert-ai-butler' ), id )
				: /* translators: %s: ability id. */
				  sprintf( __( '%s removed.', 'albert-ai-butler' ), id )
		);
	};

	return (
		<fieldset className="albert-links" disabled={ disabled }>
			<legend className="albert-skill-form__label">
				{ __(
					'Send it along with these abilities',
					'albert-ai-butler'
				) }
			</legend>
			<p className="albert-skill-form__hint">
				{ __(
					'When an assistant looks up one of these abilities, Albert hands it this skill too, so it does not have to think of asking.',
					'albert-ai-butler'
				) }
			</p>

			{ chosen.length > 0 && (
				<ul
					className="albert-picker__results albert-links__results"
					aria-label={ __( 'Chosen abilities', 'albert-ai-butler' ) }
				>
					{ chosen.map( ( ability ) => (
						<Row
							key={ ability.id }
							ability={ ability }
							checked
							onChange={ toggle }
							prefix={ `${ prefix }-chosen` }
						/>
					) ) }
				</ul>
			) }

			<label
				className="albert-search albert-links__search"
				htmlFor={ `${ prefix }-search` }
			>
				<span
					className="dashicons dashicons-search albert-search__icon"
					aria-hidden="true"
				/>
				<span className="screen-reader-text">
					{ __( 'Search abilities', 'albert-ai-butler' ) }
				</span>
				<input
					ref={ searchRef }
					id={ `${ prefix }-search` }
					className="albert-search__input"
					type="search"
					value={ search }
					placeholder={ __( 'Search abilities', 'albert-ai-butler' ) }
					onChange={ ( event ) => setSearch( event.target.value ) }
					// Enter filters; it must not submit the skill form around the picker.
					onKeyDown={ ( event ) =>
						event.key === 'Enter' && event.preventDefault()
					}
				/>
			</label>

			<p className="albert-skill-form__option">
				<input
					type="checkbox"
					id={ `${ prefix }-no-deletes` }
					checked={ withoutDeletes }
					onChange={ ( event ) =>
						setWithoutDeletes( event.target.checked )
					}
				/>
				<label htmlFor={ `${ prefix }-no-deletes` }>
					{ __(
						'Leave out abilities that delete',
						'albert-ai-butler'
					) }
				</label>
			</p>

			{ results.length > 0 && (
				<ul
					className="albert-picker__results albert-links__results"
					aria-label={ __(
						'Matching abilities',
						'albert-ai-butler'
					) }
				>
					{ results.map( ( ability ) => (
						<Row
							key={ ability.id }
							ability={ ability }
							checked={ false }
							onChange={ toggle }
							prefix={ prefix }
						/>
					) ) }
				</ul>
			) }

			<p className="albert-skill-form__hint" aria-live="polite">
				{ search.trim() !== '' &&
					results.length === 0 &&
					__( 'No ability matches.', 'albert-ai-butler' ) }
				{ search.trim() !== '' &&
					withoutDeletes &&
					leftOut > 0 &&
					' ' +
						sprintf(
							/* translators: %d: number of abilities left out. */
							_n(
								'%d ability that deletes is left out.',
								'%d abilities that delete are left out.',
								leftOut,
								'albert-ai-butler'
							),
							leftOut
						) }
			</p>
		</fieldset>
	);
}
