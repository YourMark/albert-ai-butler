/**
 * Picks what a new skill starts from: an empty page or one of the examples.
 */
import {
	Button,
	Dropdown,
	MenuGroup,
	MenuItemsChoice,
	NavigableMenu,
} from '@wordpress/components';
import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

// MenuItemsChoice needs a value, and no example has this id.
const EMPTY_PAGE = '';

/**
 * Render the picker.
 *
 * @param {Object}      props          Props.
 * @param {Object}      props.examples The examples, keyed by id.
 * @param {string|null} props.value    The chosen example's id, or null for an empty page.
 * @param {Function}    props.onChange Called with the new id, or null.
 * @return {Element} The picker.
 */
export default function StartFrom( { examples, value, onChange } ) {
	const id = useId();
	const choices = [
		{
			value: EMPTY_PAGE,
			label: __( 'Empty page', 'albert-ai-butler' ),
			info: __( 'Write it yourself from the start.', 'albert-ai-butler' ),
		},
		...Object.entries( examples ).map( ( [ key, example ] ) => ( {
			value: key,
			label: example.title,
			info: example.description,
		} ) ),
	];
	const chosen =
		choices.find(
			( choice ) => choice.value === ( value ?? EMPTY_PAGE )
		) || choices[ 0 ];

	return (
		<div className="albert-skill-form__field">
			<span className="albert-skill-form__label" id={ `${ id }-label` }>
				{ __( 'Start from', 'albert-ai-butler' ) }
			</span>
			<Dropdown
				className="albert-skill-select"
				contentClassName="albert-skill-select__popover"
				// Inside the panel's focus trap.
				popoverProps={ {
					inline: true,
					placement: 'bottom-start',
					offset: 4,
				} }
				renderToggle={ ( { isOpen, onToggle } ) => (
					<Button
						className="albert-skill-select__toggle"
						aria-haspopup="menu"
						aria-expanded={ isOpen }
						aria-labelledby={ `${ id }-label ${ id }-title` }
						aria-describedby={ `${ id }-info` }
						onClick={ onToggle }
					>
						<span className="albert-skill-select__text">
							<span
								className="albert-skill-select__title"
								id={ `${ id }-title` }
							>
								{ chosen.label }
							</span>
							<span
								className="albert-skill-select__info"
								id={ `${ id }-info` }
							>
								{ chosen.info }
							</span>
						</span>
						<span
							className="dashicons dashicons-arrow-down-alt2"
							aria-hidden="true"
						/>
					</Button>
				) }
				renderContent={ ( { onClose } ) => (
					<NavigableMenu
						role="menu"
						aria-labelledby={ `${ id }-label` }
					>
						<MenuGroup>
							<MenuItemsChoice
								choices={ choices }
								value={ chosen.value }
								onSelect={ ( next ) => {
									onClose();
									onChange(
										next === EMPTY_PAGE ? null : next
									);
								} }
							/>
						</MenuGroup>
					</NavigableMenu>
				) }
			/>
			{ chosen.value !== EMPTY_PAGE && (
				<p className="albert-skill-form__hint">
					{ __(
						'Replace the parts in square brackets with your own, then save.',
						'albert-ai-butler'
					) }
				</p>
			) }
		</div>
	);
}
