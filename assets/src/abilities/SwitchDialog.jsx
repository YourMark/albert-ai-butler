/**
 * The Switch dialog: move from a deprecated ability to its replacement.
 *
 * Everything it shows comes with the row (`switch`), so it opens without a
 * request. Add-ons supply the checkboxes through the PHP
 * `albert/abilities/switch_items` filter.
 */
import { Button, CheckboxControl, Modal, Notice } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

const PANEL_URL = 'admin.php?page=albert-abilities&ability=';

/**
 * One ability in a list: its label and id.
 *
 * @param {Object} props       Props.
 * @param {string} props.id    Ability id.
 * @param {string} props.label Ability label.
 * @return {Element} The list item.
 */
function AbilityItem( { id, label } ) {
	return (
		<li>
			{ label } <code>{ id }</code>
		</li>
	);
}

/**
 * The confirmation dialog.
 *
 * @param {Object}   props                    Props.
 * @param {Object}   props.offer              The row's `switch`: { to, toLabel, from, items, rulesNotCopied }.
 * @param {boolean}  props.replacementEnabled Whether the replacement is already switched on.
 * @param {boolean}  props.isBusy             Whether the switch is being saved.
 * @param {Function} props.onConfirm          Called with the checkboxes, by item id.
 * @param {Function} props.onCancel           Closes without switching.
 * @return {Element} The dialog.
 */
export default function SwitchDialog( {
	offer,
	replacementEnabled = false,
	isBusy = false,
	onConfirm,
	onCancel,
} ) {
	const [ choices, setChoices ] = useState( () =>
		Object.fromEntries(
			offer.items.map( ( item ) => [ item.id, item.checked ] )
		)
	);

	return (
		<Modal
			title={ sprintf(
				/* translators: %s: label of the ability that replaces the deprecated one */
				__( 'Switch to %s', 'albert-ai-butler' ),
				offer.toLabel
			) }
			onRequestClose={ onCancel }
			className="albert-switch"
		>
			<section className="albert-switch__group">
				<h2 className="albert-switch__heading">
					{ replacementEnabled
						? __( 'Stays on', 'albert-ai-butler' )
						: __( 'Switches on', 'albert-ai-butler' ) }
				</h2>
				<ul className="albert-switch__list">
					<AbilityItem id={ offer.to } label={ offer.toLabel } />
				</ul>
			</section>

			<section className="albert-switch__group">
				<h2 className="albert-switch__heading">
					{ __( 'Switches off', 'albert-ai-butler' ) }
				</h2>
				<ul className="albert-switch__list">
					{ offer.from.map( ( ability ) => (
						<AbilityItem key={ ability.id } { ...ability } />
					) ) }
				</ul>
			</section>

			{ offer.items.length > 0 && (
				<fieldset className="albert-switch__group">
					<legend className="albert-switch__heading">
						{ __( 'Carry over', 'albert-ai-butler' ) }
					</legend>
					<ul className="albert-switch__items">
						{ offer.items.map( ( item ) => (
							<li key={ item.id }>
								<CheckboxControl
									__nextHasNoMarginBottom
									label={ item.label }
									help={ item.detail || undefined }
									checked={ !! choices[ item.id ] }
									onChange={ ( checked ) =>
										setChoices( ( prev ) => ( {
											...prev,
											[ item.id ]: checked,
										} ) )
									}
								/>
								{ item.manual.length > 0 && (
									<>
										<h3 className="albert-switch__subheading">
											{ __(
												'Set these by hand',
												'albert-ai-butler'
											) }
										</h3>
										<ul className="albert-switch__list">
											{ item.manual.map( ( line ) => (
												<li key={ line }>{ line }</li>
											) ) }
										</ul>
										<a
											href={
												PANEL_URL +
												encodeURIComponent( offer.to )
											}
										>
											{ sprintf(
												/* translators: %s: label of the ability that replaces the deprecated one */
												__(
													'Open %s',
													'albert-ai-butler'
												),
												offer.toLabel
											) }
										</a>
									</>
								) }
							</li>
						) ) }
					</ul>
				</fieldset>
			) }

			{ offer.rulesNotCopied && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: label of the ability that replaces the deprecated one */
						__(
							'Albert Premium’s rules on these abilities are not copied. Update Albert Premium to copy them, or set them on %s by hand.',
							'albert-ai-butler'
						),
						offer.toLabel
					) }
				</Notice>
			) }

			<div className="albert-switch__actions">
				<Button
					variant="secondary"
					onClick={ onCancel }
					disabled={ isBusy }
				>
					{ __( 'Cancel', 'albert-ai-butler' ) }
				</Button>
				<Button
					variant="primary"
					onClick={ () => onConfirm( choices ) }
					isBusy={ isBusy }
					disabled={ isBusy }
					accessibleWhenDisabled
				>
					{ __( 'Switch', 'albert-ai-butler' ) }
				</Button>
			</div>
		</Modal>
	);
}
