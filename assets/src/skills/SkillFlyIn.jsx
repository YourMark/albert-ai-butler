/**
 * Skill fly-in: the shared FlyInShell around the owner skill form or a registered skill's panel.
 *
 * The switch at the top saves at once, like the list's. Text saves only on
 * Save; closing with unsaved text asks first.
 */
import {
	ToggleControl,
	__experimentalConfirmDialog as ConfirmDialog,
} from '@wordpress/components';
import { useCallback, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import FlyInShell from '../shared/FlyInShell';
import OwnerSkillForm from './OwnerSkillForm';
import RegisteredSkillPanel from './RegisteredSkillPanel';
import { unusableReason } from './parts';

/**
 * Render the fly-in.
 *
 * @param {Object}   props           Props.
 * @param {Object}   [props.skill]   The skill row; absent when adding one.
 * @param {Object}   props.payload   `{ templates, abilities, maxBytes }`.
 * @param {Function} props.onClose   Close handler.
 * @param {Function} props.onToggle  Switch handler (skill, enabled).
 * @param {Function} props.onSaved   Called with a saved row.
 * @param {Function} props.onDeleted Called with a deleted slug.
 * @return {Element} The fly-in.
 */
export default function SkillFlyIn( {
	skill,
	payload,
	onClose,
	onToggle,
	onSaved,
	onDeleted,
} ) {
	const [ dirty, setDirty ] = useState( false );
	const [ confirmClose, setConfirmClose ] = useState( false );

	const requestClose = useCallback( () => {
		if ( dirty ) {
			setConfirmClose( true );
			return;
		}
		onClose();
	}, [ dirty, onClose ] );

	const heading = (
		<>
			<h2 id="albert-skill-flyin-title" className="albert-flyin__title">
				{ skill ? skill.slug : __( 'Add a skill', 'albert-ai-butler' ) }
			</h2>
			<span className="albert-flyin__category">
				<span className="albert-flyin__category-label">
					{ __( 'Source', 'albert-ai-butler' ) }
				</span>
				<span className="albert-flyin__category-value">
					{ skill
						? skill.source
						: __( 'This site', 'albert-ai-butler' ) }
				</span>
			</span>
		</>
	);

	const reason = skill ? unusableReason( skill ) : '';
	let help = __(
		'Switched off. Assistants do not see it.',
		'albert-ai-butler'
	);
	if ( skill?.enabled ) {
		help =
			reason ||
			__(
				'On. Assistants see it in their list of skills.',
				'albert-ai-butler'
			);
	}
	const enabled = skill && (
		<div className="albert-flyin__enabled">
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __( 'Use this skill', 'albert-ai-butler' ) }
				help={ help }
				checked={ skill.enabled }
				onChange={ ( value ) => onToggle( skill, value ) }
			/>
		</div>
	);

	const render = ( { body, footer } ) => (
		<FlyInShell
			titleId="albert-skill-flyin-title"
			heading={ heading }
			onRequestClose={ requestClose }
			footer={ footer }
		>
			{ enabled }
			{ body }
		</FlyInShell>
	);

	const shared = { onSaved, setDirty, render };

	return (
		<>
			{ ! skill || skill.own ? (
				<OwnerSkillForm
					skill={ skill }
					payload={ payload }
					onDeleted={ onDeleted }
					{ ...shared }
				/>
			) : (
				<RegisteredSkillPanel
					skill={ skill }
					maxBytes={ payload.maxBytes }
					{ ...shared }
				/>
			) }
			{ confirmClose && (
				<ConfirmDialog
					isOpen
					className="albert-skills-modal"
					confirmButtonText={ __( 'Discard', 'albert-ai-butler' ) }
					cancelButtonText={ __(
						'Keep editing',
						'albert-ai-butler'
					) }
					onConfirm={ () => {
						setConfirmClose( false );
						onClose();
					} }
					onCancel={ () => setConfirmClose( false ) }
				>
					{ __(
						'Discard your unsaved changes?',
						'albert-ai-butler'
					) }
				</ConfirmDialog>
			) }
		</>
	);
}
