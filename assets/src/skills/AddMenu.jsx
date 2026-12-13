/**
 * "Add skill": one button that opens a menu with every way to add one.
 */
import {
	Button,
	Dropdown,
	MenuGroup,
	MenuItem,
	NavigableMenu,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { plus } from '@wordpress/icons';

/**
 * Render the button and its menu.
 *
 * @param {Object}   props           Props.
 * @param {Object}   props.examples  Examples to start from, keyed by id.
 * @param {Function} props.onAdd     Called with an example id, or null for an empty page.
 * @param {Function} props.onUpload  Opens the upload dialog.
 * @param {Object}   [props.addRef]  Ref for the button, where focus returns.
 * @param {string}   [props.align]   `end` (default) or `center`.
 * @return {Element} The menu button.
 */
export default function AddMenu( {
	examples,
	onAdd,
	onUpload,
	addRef,
	align = 'end',
} ) {
	const entries = Object.entries( examples );
	return (
		<Dropdown
			className="albert-add-skill"
			popoverProps={ {
				placement: align === 'end' ? 'bottom-end' : 'bottom',
				offset: 4,
				className: 'albert-add-skill__popover',
			} }
			renderToggle={ ( { isOpen, onToggle } ) => (
				<Button
					ref={ addRef }
					variant="primary"
					size="compact"
					icon={ plus }
					aria-haspopup="menu"
					aria-expanded={ isOpen }
					onClick={ onToggle }
					onKeyDown={ ( event ) => {
						if ( ! isOpen && event.key === 'ArrowDown' ) {
							event.preventDefault();
							onToggle();
						}
					} }
				>
					{ __( 'Add skill', 'albert-ai-butler' ) }
				</Button>
			) }
			renderContent={ ( { onClose } ) => {
				const choose = ( action ) => () => {
					onClose();
					action();
				};
				return (
					<NavigableMenu
						role="menu"
						aria-label={ __( 'Add skill', 'albert-ai-butler' ) }
					>
						<MenuGroup>
							<MenuItem
								info={ __(
									'Start with an empty page.',
									'albert-ai-butler'
								) }
								onClick={ choose( () => onAdd( null ) ) }
							>
								{ __(
									'Write a new skill',
									'albert-ai-butler'
								) }
							</MenuItem>
						</MenuGroup>
						{ entries.length > 0 && (
							<MenuGroup
								label={ __(
									'Or start from an example you can change',
									'albert-ai-butler'
								) }
							>
								{ entries.map( ( [ id, example ] ) => (
									<MenuItem
										key={ id }
										info={ example.description }
										onClick={ choose( () => onAdd( id ) ) }
									>
										{ example.title }
									</MenuItem>
								) ) }
							</MenuGroup>
						) }
						<MenuGroup>
							<MenuItem
								info={ __(
									'Use a skill you downloaded or got from someone else.',
									'albert-ai-butler'
								) }
								onClick={ choose( onUpload ) }
							>
								{ __(
									'Upload a skill file',
									'albert-ai-butler'
								) }
							</MenuItem>
						</MenuGroup>
					</NavigableMenu>
				);
			} }
		/>
	);
}
