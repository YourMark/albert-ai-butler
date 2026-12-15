/**
 * Picks the abilities a skill is sent along with.
 *
 * A list that opens in the form itself, not over it: with this many choices
 * a popover would be cut off at the bottom of the panel.
 */
import { Button } from '@wordpress/components';
import { useId, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Render the field.
 *
 * @param {Object}   props           Props.
 * @param {Array}    props.abilities Every linkable ability (`{ id, label, category }`), by category.
 * @param {Array}    props.linked    The skill's abilities now (`{ id, label, registered, enabled }`): may hold one whose plugin is away.
 * @param {Array}    props.value     Chosen ability ids.
 * @param {Function} props.onChange  Called with the new list of ids.
 * @return {Element} The field.
 */
export default function AbilityField( { abilities, linked, value, onChange } ) {
	const id = useId();
	const [ isOpen, setIsOpen ] = useState( false );
	const [ search, setSearch ] = useState( '' );
	const toggleRef = useRef( null );

	// Two plugins may name an ability the same; those carry their id.
	const names = useMemo( () => {
		const all = new Map(
			[ ...linked, ...abilities ].map( ( ability ) => [
				ability.id,
				ability.label,
			] )
		);
		const labels = [ ...all.values() ];
		all.forEach( ( label, key ) => {
			if ( labels.filter( ( other ) => other === label ).length > 1 ) {
				all.set( key, `${ label } (${ key })` );
			}
		} );
		return all;
	}, [ abilities, linked ] );

	const groups = useMemo( () => {
		const term = search.trim().toLowerCase();
		const found = new Map();
		abilities.forEach( ( ability ) => {
			if (
				`${ names.get( ability.id ) } ${ ability.category }`
					.toLowerCase()
					.includes( term )
			) {
				found.set( ability.category, [
					...( found.get( ability.category ) || [] ),
					ability,
				] );
			}
		} );
		return [ ...found ];
	}, [ abilities, names, search ] );

	const toggle = ( abilityId, chosen ) =>
		onChange(
			chosen
				? [ ...value, abilityId ]
				: value.filter( ( other ) => other !== abilityId )
		);

	const close = () => {
		setIsOpen( false );
		setSearch( '' );
		toggleRef.current?.focus();
	};

	return (
		<div className="albert-skill-form__field">
			<span className="albert-skill-form__label" id={ `${ id }-label` }>
				{ __(
					'Send along with these abilities (optional)',
					'albert-ai-butler'
				) }
			</span>
			{ /* Escape closes the list, not the panel around it. */ }
			{ /* eslint-disable-next-line jsx-a11y/no-static-element-interactions */ }
			<div
				onKeyDown={ ( event ) => {
					if ( isOpen && event.key === 'Escape' ) {
						event.preventDefault();
						close();
					}
				} }
			>
				<Button
					ref={ toggleRef }
					className="albert-skill-select__toggle"
					aria-expanded={ isOpen }
					aria-controls={ `${ id }-list` }
					aria-labelledby={ `${ id }-label ${ id }-count` }
					aria-describedby={ `${ id }-hint` }
					onClick={ () => ( isOpen ? close() : setIsOpen( true ) ) }
				>
					<span
						className="albert-skill-select__text"
						id={ `${ id }-count` }
					>
						{ value.length === 0
							? __( 'Choose abilities', 'albert-ai-butler' )
							: sprintf(
									/* translators: %d: number of chosen abilities. */
									_n(
										'%d ability chosen',
										'%d abilities chosen',
										value.length,
										'albert-ai-butler'
									),
									value.length
							  ) }
					</span>
					<span
						className={ `dashicons dashicons-arrow-${
							isOpen ? 'up' : 'down'
						}-alt2` }
						aria-hidden="true"
					/>
				</Button>

				<div
					id={ `${ id }-list` }
					className="albert-ability-list"
					role="group"
					aria-labelledby={ `${ id }-label` }
					hidden={ ! isOpen }
				>
					<label
						className="albert-search albert-ability-list__search"
						htmlFor={ `${ id }-search` }
					>
						<span
							className="dashicons dashicons-search albert-search__icon"
							aria-hidden="true"
						/>
						<span className="screen-reader-text">
							{ __( 'Search abilities', 'albert-ai-butler' ) }
						</span>
						<input
							id={ `${ id }-search` }
							className="albert-search__input"
							type="search"
							value={ search }
							placeholder={ __(
								'Search abilities',
								'albert-ai-butler'
							) }
							onChange={ ( event ) =>
								setSearch( event.target.value )
							}
							// Enter must not submit the form around the list.
							onKeyDown={ ( event ) =>
								event.key === 'Enter' && event.preventDefault()
							}
						/>
					</label>
					<div className="albert-ability-list__scroll">
						{ groups.map( ( [ category, items ] ) => (
							<fieldset
								key={ category }
								className="albert-ability-list__group"
							>
								<legend>{ category }</legend>
								<ul>
									{ items.map( ( ability ) => (
										<li
											key={ ability.id }
											className="albert-picker__result"
										>
											<input
												type="checkbox"
												id={ `${ id }-${ ability.id }` }
												checked={ value.includes(
													ability.id
												) }
												onChange={ ( event ) =>
													toggle(
														ability.id,
														event.target.checked
													)
												}
											/>
											<label
												htmlFor={ `${ id }-${ ability.id }` }
											>
												{ names.get( ability.id ) }
											</label>
										</li>
									) ) }
								</ul>
							</fieldset>
						) ) }
						<p className="albert-ability-list__none" role="status">
							{ groups.length === 0 &&
								__(
									'No ability matches.',
									'albert-ai-butler'
								) }
						</p>
					</div>
				</div>
			</div>

			{ value.length > 0 && (
				<ul
					className="albert-chips"
					aria-label={ __( 'Chosen abilities', 'albert-ai-butler' ) }
				>
					{ value.map( ( abilityId ) => (
						<li key={ abilityId } className="albert-chip">
							{ names.get( abilityId ) || abilityId }
							<button
								type="button"
								className="albert-chip__remove"
								aria-label={ sprintf(
									/* translators: %s: the ability's name. */
									__( 'Remove %s', 'albert-ai-butler' ),
									names.get( abilityId ) || abilityId
								) }
								onClick={ () => {
									toggle( abilityId, false );
									toggleRef.current?.focus();
								} }
							>
								<span
									className="dashicons dashicons-no-alt"
									aria-hidden="true"
								/>
							</button>
						</li>
					) ) }
				</ul>
			) }

			<p className="albert-skill-form__hint" id={ `${ id }-hint` }>
				{ __(
					'Your assistant decides for itself when to read a skill. Pick abilities here and Albert brings up this skill when your assistant looks up how to use one of them.',
					'albert-ai-butler'
				) }
			</p>
		</div>
	);
}
