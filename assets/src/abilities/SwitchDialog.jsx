/**
 * The Switch dialog: move from a deprecated ability to its replacement.
 *
 * What it lists comes from the server when it opens (`GET abilities/switch`),
 * not from the row, so it shows the rules and switches as they are now.
 * Albert's skills and add-ons' rules supply the items through the PHP
 * `albert/abilities/switch_items` filter.
 */
import {
	Button,
	CheckboxControl,
	Modal,
	Notice,
	Spinner,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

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
 * One ability's rules to set by hand, as a sentence led by its label.
 *
 * @param {Object} item An item with `manual` lines.
 * @return {string} The line.
 */
function manualLine( item ) {
	const rules = item.manual
		.map( ( line ) => line.replace( /\.$/, '' ) )
		.join( '. ' );
	return item.ability
		? sprintf(
				/* translators: 1: ability label, 2: its rules, as sentences */
				__( '%1$s: %2$s.', 'albert-ai-butler' ),
				item.ability,
				rules
		  )
		: `${ rules }.`;
}

/**
 * Why Albert Premium's rules are not copied, by `rulesNotCopied`.
 *
 * @param {string} reason  'update' or 'inactive'.
 * @param {string} toLabel Label of the replacement.
 * @return {string} The notice.
 */
function notCopiedMessage( reason, toLabel ) {
	return reason === 'update'
		? sprintf(
				/* translators: %s: label of the ability that replaces the deprecated one */
				__(
					'Albert Premium’s rules on these abilities are not copied. Update Albert Premium to copy them, or set them on %s by hand.',
					'albert-ai-butler'
				),
				toLabel
		  )
		: sprintf(
				/* translators: %s: label of the ability that replaces the deprecated one */
				__(
					'Albert Premium’s rules on these abilities do not apply to %s.',
					'albert-ai-butler'
				),
				toLabel
		  );
}

/**
 * The offer and its choices, once loaded.
 *
 * @param {Object}   props                    Props.
 * @param {Object}   props.offer              { to, toLabel, from, items, rulesNotCopied }.
 * @param {boolean}  props.replacementEnabled Whether the replacement is already switched on.
 * @param {boolean}  props.isBusy             Whether the switch is being saved.
 * @param {Function} props.onConfirm          Called with the checkboxes, by item id.
 * @param {Function} props.onCancel           Closes without switching.
 * @return {Element} The dialog body.
 */
function SwitchOffer( {
	offer,
	replacementEnabled,
	isBusy,
	onConfirm,
	onCancel,
} ) {
	const [ choices, setChoices ] = useState( () =>
		Object.fromEntries(
			offer.items
				.filter( ( item ) => item.copy !== false )
				.map( ( item ) => [ item.id, item.checked ] )
		)
	);
	const copyable = offer.items.filter( ( item ) => item.copy !== false );
	const notes = offer.items.filter( ( item ) => item.copy === false );
	const manual = offer.items.filter( ( item ) => item.manual.length > 0 );
	// A fieldset groups checkboxes; with only notes it is a plain section.
	const Group = copyable.length > 0 ? 'fieldset' : 'section';
	const Heading = copyable.length > 0 ? 'legend' : 'h2';

	return (
		<>
			<section className="albert-switch-dialog__group">
				<h2 className="albert-switch-dialog__heading">
					{ replacementEnabled
						? __( 'Stays on', 'albert-ai-butler' )
						: __( 'Switches on', 'albert-ai-butler' ) }
				</h2>
				<ul className="albert-switch-dialog__list">
					<AbilityItem id={ offer.to } label={ offer.toLabel } />
				</ul>
			</section>

			<section className="albert-switch-dialog__group">
				<h2 className="albert-switch-dialog__heading">
					{ __( 'Switches off', 'albert-ai-butler' ) }
				</h2>
				<ul className="albert-switch-dialog__list">
					{ offer.from.map( ( ability ) => (
						<AbilityItem
							key={ ability.id }
							id={ ability.id }
							label={ ability.label }
						/>
					) ) }
				</ul>
				{ offer.from.some( ( ability ) => ability.perUser ) && (
					<p className="albert-switch-dialog__note">
						{ sprintf(
							/* translators: %s: label of the ability that replaces the deprecated one */
							__(
								'Switched off for everyone on this site, including roles %s shows less to.',
								'albert-ai-butler'
							),
							offer.toLabel
						) }
					</p>
				) }
			</section>

			{ offer.items.length > 0 && (
				<Group className="albert-switch-dialog__group">
					<Heading className="albert-switch-dialog__heading">
						{ __( 'Carries over', 'albert-ai-butler' ) }
					</Heading>
					{ copyable.length > 0 && (
						<ul className="albert-switch-dialog__items">
							{ copyable.map( ( item ) => (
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
								</li>
							) ) }
						</ul>
					) }
					{ notes.map( ( item ) => (
						<p
							key={ item.id }
							className="albert-switch-dialog__note"
						>
							{ item.label }
						</p>
					) ) }
					{ manual.length > 0 && (
						<>
							<h3 className="albert-switch-dialog__subheading">
								{ __( 'Set these by hand', 'albert-ai-butler' ) }
							</h3>
							<ul className="albert-switch-dialog__list">
								{ manual.map( ( item ) => (
									<li key={ item.id }>
										{ manualLine( item ) }
									</li>
								) ) }
							</ul>
							<p className="albert-switch-dialog__note">
								{ sprintf(
									/* translators: %s: label of the ability that replaces the deprecated one */
									__(
										'Until you set them, %s does not apply these rules.',
										'albert-ai-butler'
									),
									offer.toLabel
								) }
							</p>
						</>
					) }
				</Group>
			) }

			{ offer.rulesNotCopied && (
				<Notice status="warning" isDismissible={ false }>
					{ notCopiedMessage( offer.rulesNotCopied, offer.toLabel ) }
				</Notice>
			) }

			<div className="albert-switch-dialog__actions">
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
		</>
	);
}

/**
 * The confirmation dialog.
 *
 * @param {Object}      props                    Props.
 * @param {string}      props.toLabel            Label of the replacement, for the title while loading.
 * @param {Object|null} props.offer              What the server offers; null while loading.
 * @param {boolean}     props.replacementEnabled Whether the replacement is already switched on.
 * @param {boolean}     props.isBusy             Whether the switch is being saved.
 * @param {Function}    props.onConfirm          Called with the checkboxes, by item id.
 * @param {Function}    props.onCancel           Closes without switching.
 * @return {Element} The dialog.
 */
export default function SwitchDialog( {
	toLabel,
	offer,
	replacementEnabled = false,
	isBusy = false,
	onConfirm,
	onCancel,
} ) {
	return (
		<Modal
			title={ sprintf(
				/* translators: %s: label of the ability that replaces the deprecated one */
				__( 'Switch to %s', 'albert-ai-butler' ),
				offer?.toLabel ?? toLabel
			) }
			onRequestClose={ onCancel }
			className="albert-switch-dialog"
		>
			{ offer ? (
				<SwitchOffer
					offer={ offer }
					replacementEnabled={ replacementEnabled }
					isBusy={ isBusy }
					onConfirm={ onConfirm }
					onCancel={ onCancel }
				/>
			) : (
				<p className="albert-switch-dialog__loading">
					<Spinner />
					{ __( 'Loading…', 'albert-ai-butler' ) }
				</p>
			) }
		</Modal>
	);
}
