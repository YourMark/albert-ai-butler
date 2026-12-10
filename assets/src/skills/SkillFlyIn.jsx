/**
 * The skill panel: read a skill, edit it, or look at its history.
 *
 * Text saves only on Save; leaving the form with unsaved changes asks first.
 * The switch saves at once, like the list's.
 */
import {
	DropdownMenu,
	__experimentalConfirmDialog as ConfirmDialog,
} from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { __, sprintf } from '@wordpress/i18n';
import { moreVertical } from '@wordpress/icons';
import FlyInShell from '../shared/FlyInShell';
import CompareDialog from './CompareDialog';
import History from './History';
import SkillForm from './SkillForm';
import SkillView from './SkillView';
import { errorMessage } from './parts';
import { deleteOwnSkill, downloadSkill } from './api';

/**
 * Who made the skill, and its version.
 *
 * @param {Object} skill The skill row.
 * @return {string} The line.
 */
function madeBy( skill ) {
	if ( skill.own ) {
		return __( 'Made on this site', 'albert-ai-butler' );
	}
	// Not while their edit is based on an older version than the maker's.
	return skill.version && ! skill.updated
		? sprintf(
				/* translators: 1: who made the skill, e.g. "Albert"; 2: a version number. */
				__( 'Made by %1$s, version %2$s', 'albert-ai-butler' ),
				skill.source,
				skill.version
		  )
		: sprintf(
				/* translators: %s: who made the skill, e.g. "Albert". */
				__( 'Made by %s', 'albert-ai-butler' ),
				skill.source
		  );
}

/**
 * Render the panel.
 *
 * @param {Object}   props           Props.
 * @param {Object}   [props.skill]   The skill row; absent when adding one.
 * @param {string}   [props.startId] The example a new skill starts from; null for an empty page.
 * @param {Array}    props.skills    Every skill row.
 * @param {Object}   props.payload   `{ templates, abilities, maxBytes }`.
 * @param {Function} props.onClose   Close handler.
 * @param {Function} props.onToggle  Switch handler (skill, enabled).
 * @param {Function} props.onSaved   Called with a saved row, to show it.
 * @param {Function} props.onChanged Called with a row that changed, which may be after the panel closed.
 * @param {Function} props.onDeleted Called with the deleted slug and the row now answering to it, if any.
 * @return {Element} The panel.
 */
export default function SkillFlyIn( {
	skill,
	startId = null,
	skills,
	payload,
	onClose,
	onToggle,
	onSaved,
	onChanged,
	onDeleted,
} ) {
	const [ mode, setMode ] = useState( skill ? 'read' : 'edit' );
	const [ version, setVersion ] = useState( null );
	// A ref, not state: closing right after typing must already see the change.
	const dirty = useRef( false );
	// The answer to a save belongs to this panel, so it stays until that is in.
	const saving = useRef( false );
	const [ status, setStatus ] = useState( '' );
	const [ error, setError ] = useState( null );
	// What to do once the owner agrees to lose unsaved changes.
	const [ leaving, setLeaving ] = useState( null );
	const [ deleting, setDeleting ] = useState( false );
	const [ comparing, setComparing ] = useState( false );
	const editRef = useRef( null );
	const wasReading = useRef( mode === 'read' );

	// Back from the form or History, focus goes to "Edit skill".
	useEffect( () => {
		if ( mode === 'read' && ! wasReading.current ) {
			editRef.current?.focus();
		}
		wasReading.current = mode === 'read';
	}, [ mode ] );

	const go = useCallback( ( next ) => {
		setStatus( '' );
		setError( null );
		setMode( next );
	}, [] );

	const setDirty = useCallback( ( value ) => {
		dirty.current = value;
	}, [] );

	const setSaving = useCallback( ( value ) => {
		saving.current = value;
	}, [] );

	const leave = useCallback( ( then ) => {
		if ( saving.current ) {
			return;
		}
		if ( dirty.current ) {
			setLeaving( () => then );
		} else {
			then();
		}
	}, [] );

	const requestClose = useCallback(
		() => leave( onClose ),
		[ leave, onClose ]
	);

	const saved = ( row ) => {
		onSaved( row );
		go( 'read' );
		setStatus( __( 'Saved', 'albert-ai-butler' ) );
		speak( __( 'Saved', 'albert-ai-butler' ) );
	};

	const remove = () => {
		setDeleting( false );
		deleteOwnSkill( skill.slug )
			.then( ( result ) => onDeleted( skill.slug, result?.row ) )
			.catch( ( err ) => setError( errorMessage( err ) ) );
	};

	let title = skill?.title;
	let subtitle = skill && madeBy( skill );
	if ( ! skill ) {
		title = __( 'Add skill', 'albert-ai-butler' );
		subtitle = __(
			'A short guide for one kind of task.',
			'albert-ai-butler'
		);
	} else if ( mode !== 'read' ) {
		title =
			mode === 'edit'
				? __( 'Edit skill', 'albert-ai-butler' )
				: __( 'History', 'albert-ai-butler' );
		subtitle = skill.own
			? skill.title
			: sprintf(
					/* translators: 1: the skill's name; 2: who made it, e.g. "Albert". */
					__( '%1$s, made by %2$s', 'albert-ai-butler' ),
					skill.title,
					skill.source
			  );
	}

	const heading = (
		<>
			<h2 id="albert-skill-flyin-title" className="albert-flyin__title">
				{ title }
				{ mode === 'read' && skill?.edited && (
					<>
						{ ' ' }
						<span className="albert-badge">
							{ __( 'Edited', 'albert-ai-butler' ) }
						</span>
					</>
				) }
			</h2>
			<p className="albert-skill-flyin__subtitle">{ subtitle }</p>
		</>
	);

	const actions = mode === 'read' && (
		<DropdownMenu
			icon={ moreVertical }
			label={ __( 'More options', 'albert-ai-butler' ) }
			// Inside the panel's focus trap.
			popoverProps={ { inline: true, placement: 'bottom-end' } }
			controls={ [
				{
					title: __( 'Download', 'albert-ai-butler' ),
					onClick: () =>
						downloadSkill( skill.slug ).catch( ( err ) =>
							setError( errorMessage( err ) )
						),
				},
				{
					title: __( 'History', 'albert-ai-butler' ),
					onClick: () => go( 'history' ),
				},
				...( skill.own && skill.editable === true
					? [
							{
								title: __( 'Delete', 'albert-ai-butler' ),
								onClick: () => setDeleting( true ),
							},
					  ]
					: [] ),
			] }
		/>
	);

	const render = ( { body, footer } ) => (
		<FlyInShell
			titleId="albert-skill-flyin-title"
			heading={ heading }
			actions={ actions }
			onRequestClose={ requestClose }
			footer={ footer }
		>
			{ error && (
				<div className="albert-skill-form__alert" role="alert">
					{ error }
				</div>
			) }
			{ body }
		</FlyInShell>
	);

	let content;
	if ( mode === 'edit' ) {
		content = (
			<SkillForm
				skill={ skill }
				version={ version }
				examples={ payload.templates }
				startId={ startId }
				skills={ skills }
				abilities={ payload.abilities }
				maxBytes={ payload.maxBytes }
				onSaved={ saved }
				onCancel={ () => leave( skill ? () => go( 'read' ) : onClose ) }
				setDirty={ setDirty }
				setSaving={ setSaving }
				render={ render }
			/>
		);
	} else if ( mode === 'history' ) {
		content = (
			<History
				skill={ skill }
				onUse={ ( chosen ) => {
					setVersion( chosen );
					go( 'edit' );
				} }
				onBack={ () => go( 'read' ) }
				render={ render }
			/>
		);
	} else {
		content = (
			<SkillView
				skill={ skill }
				status={ status }
				setStatus={ setStatus }
				onEdit={ () => {
					setVersion( null );
					go( 'edit' );
				} }
				onToggle={ onToggle }
				onChanged={ onChanged }
				onCompare={ () => setComparing( true ) }
				editRef={ editRef }
				render={ render }
			/>
		);
	}

	return (
		<>
			{ content }
			{ leaving && (
				<ConfirmDialog
					isOpen
					className="albert-skills-modal"
					confirmButtonText={ __( 'Discard', 'albert-ai-butler' ) }
					cancelButtonText={ __(
						'Keep editing',
						'albert-ai-butler'
					) }
					onConfirm={ () => {
						setLeaving( null );
						leaving();
					} }
					onCancel={ () => setLeaving( null ) }
				>
					{ __(
						'Discard your unsaved changes?',
						'albert-ai-butler'
					) }
				</ConfirmDialog>
			) }
			{ comparing && (
				<CompareDialog
					skill={ skill }
					onClose={ () => setComparing( false ) }
				/>
			) }
			{ deleting && (
				<ConfirmDialog
					isOpen
					className="albert-skills-modal"
					confirmButtonText={ __( 'Delete', 'albert-ai-butler' ) }
					cancelButtonText={ __( 'Keep it', 'albert-ai-butler' ) }
					onConfirm={ remove }
					onCancel={ () => setDeleting( false ) }
				>
					{ sprintf(
						/* translators: %s: the skill's name. */
						__(
							'Delete %s and its history for good?',
							'albert-ai-butler'
						),
						skill.title
					) }
				</ConfirmDialog>
			) }
		</>
	);
}
