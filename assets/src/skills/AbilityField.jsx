/**
 * Picks the abilities a skill is always read before.
 *
 * A token field works with labels, and two plugins may name an ability the
 * same, so a name that is not unique carries its id.
 */
import { FormTokenField } from '@wordpress/components';
import { useMemo } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Render the field.
 *
 * @param {Object}   props           Props.
 * @param {Array}    props.abilities Every linkable ability (`{ id, label }`).
 * @param {Array}    props.linked    The skill's abilities now (`{ id, label }`): may hold one whose plugin is away.
 * @param {Array}    props.value     Chosen ability ids.
 * @param {Function} props.onChange  Called with the new list of ids.
 * @return {Element} The field.
 */
export default function AbilityField( { abilities, linked, value, onChange } ) {
	const { nameOf, idOf } = useMemo( () => {
		const all = new Map();
		[ ...linked, ...abilities ].forEach( ( { id, label } ) =>
			all.set( id, label )
		);
		const uses = {};
		all.forEach( ( label ) => {
			uses[ label ] = ( uses[ label ] || 0 ) + 1;
		} );
		const names = new Map();
		const ids = new Map();
		all.forEach( ( label, id ) => {
			const name = uses[ label ] > 1 ? `${ label } (${ id })` : label;
			names.set( id, name );
			ids.set( name, id );
		} );
		return { nameOf: names, idOf: ids };
	}, [ abilities, linked ] );

	return (
		// Enter picks a suggestion; with none it must not submit the form around the field.
		// eslint-disable-next-line jsx-a11y/no-static-element-interactions
		<div
			className="albert-skill-form__field"
			onKeyDown={ ( event ) =>
				event.key === 'Enter' && event.preventDefault()
			}
		>
			<FormTokenField
				__nextHasNoMarginBottom
				help=""
				label={ __(
					'Always read before these abilities (optional)',
					'albert-ai-butler'
				) }
				placeholder={ __( 'Search abilities', 'albert-ai-butler' ) }
				value={ value.map( ( id ) => nameOf.get( id ) || id ) }
				suggestions={ [ ...idOf.keys() ] }
				maxSuggestions={ 30 }
				__experimentalValidateInput={ ( name ) => idOf.has( name ) }
				onChange={ ( names ) =>
					onChange(
						names.map( ( name ) => idOf.get( name ) || name )
					)
				}
			/>
			<p className="albert-skill-form__hint">
				{ __(
					'Your assistant normally decides for itself when to read this skill. Pick abilities here and Albert makes sure it reads the skill every time it uses one of them.',
					'albert-ai-butler'
				) }
			</p>
		</div>
	);
}
