/**
 * What the Changes sidebar needs from the block editor, in one place so the
 * panel itself stays free of store calls.
 *
 * The editor packages are read from the `wp` globals the editor page loads,
 * not imported: importing them would mean installing them for the build,
 * which re-resolves the packages the screens bundle. ChangesSidebar.php
 * declares their script handles.
 */
import apiFetch from '@wordpress/api-fetch';
import { useMemo } from '@wordpress/element';

const { dispatch, resolveSelect, select, useSelect } = wp.data;
const { parse } = wp.blocks;
const editorStore = 'core/editor';
const blockEditorStore = 'core/block-editor';
const coreStore = 'core';

let highlighted = null;

/**
 * The block a history line points at, by its path in the saved content.
 * The name must match too: unsaved edits may have moved the blocks, and a
 * wrong block is worse than none. None in the code editor, which shows no blocks.
 *
 * @param {Object} block A diff line's `block`.
 * @return {string|null} The block's client id.
 */
function blockFor( block ) {
	const index = block?.path?.[ 0 ];
	if (
		typeof index !== 'number' ||
		select( editorStore ).getEditorMode?.() === 'text'
	) {
		return null;
	}
	const found = select( editorStore ).getEditorBlocks()[ index ];
	if ( ! found || ( block.name && found.name !== block.name ) ) {
		return null;
	}
	return select( blockEditorStore ).getBlock( found.clientId )
		? found.clientId
		: null;
}

/**
 * Outline one block in the canvas, as the List View does on hover.
 *
 * @param {string|null} clientId The block, or null for none.
 */
function highlight( clientId ) {
	const { toggleBlockHighlight } = dispatch( blockEditorStore );
	if ( highlighted && highlighted !== clientId ) {
		toggleBlockHighlight( highlighted, false );
	}
	highlighted = clientId;
	if ( clientId ) {
		toggleBlockHighlight( clientId, true );
	}
}

/**
 * Scroll the canvas to a block without moving focus there.
 *
 * @param {string} clientId The block.
 */
function scrollTo( clientId ) {
	const frame = document.querySelector( 'iframe[name="editor-canvas"]' );
	const doc = frame?.contentDocument || document;
	const element = doc.querySelector( `[data-block="${ clientId }"]` );
	const still = window.matchMedia?.(
		'(prefers-reduced-motion: reduce)'
	).matches;
	element?.scrollIntoView( {
		block: 'nearest',
		behavior: still ? 'auto' : 'smooth',
	} );
}

/**
 * Select a block, which takes the canvas and focus to it.
 *
 * @param {string} clientId The block.
 */
function show( clientId ) {
	dispatch( blockEditorStore ).selectBlock( clientId );
}

/**
 * Whether the post has edits that are not saved.
 *
 * @return {boolean} True when dirty.
 */
function isDirty() {
	return select( editorStore ).isEditedPostDirty();
}

/**
 * Save the post. Saving is a no-op while it is locked (an upload under way),
 * so it counts as saved only when nothing is left unsaved.
 *
 * @return {Promise<boolean>} Whether it saved.
 */
async function save() {
	if ( select( editorStore ).isPostSavingLocked() ) {
		return false;
	}
	await dispatch( editorStore ).savePost();
	const editor = select( editorStore );
	return ! editor.didPostSaveRequestFail() && ! editor.isEditedPostDirty();
}

/**
 * Load the post as it is saved now into the editor, after a revert wrote it.
 * The fresh record replaces the stored one, then its content replaces the
 * blocks, so the canvas shows the reverted content and nothing reads as
 * unsaved.
 *
 * @return {Promise<void>} Settles once the canvas has it.
 */
async function reload() {
	const id = select( editorStore ).getCurrentPostId();
	const type = select( editorStore ).getCurrentPostType();
	const postType = await resolveSelect( coreStore ).getPostType( type );
	const fresh = await apiFetch( {
		path: `/${ postType?.rest_namespace || 'wp/v2' }/${
			postType?.rest_base || type
		}/${ id }?context=edit`,
	} );

	dispatch( coreStore ).receiveEntityRecords(
		'postType',
		type,
		[ fresh ],
		undefined,
		true
	);
	dispatch( editorStore ).resetEditorBlocks(
		parse( fresh?.content?.raw ?? '' ),
		{ __unstableShouldCreateUndoLevel: false }
	);
}

/**
 * The current post and the editor calls the panel makes.
 *
 * @return {Object} The bridge.
 */
export function useEditorBridge() {
	const { postId, postType, title, isSaving } = useSelect( ( sel ) => {
		const editor = sel( editorStore );
		return {
			postId: editor.getCurrentPostId(),
			postType: editor.getCurrentPostType(),
			title: editor.getEditedPostAttribute( 'title' ),
			isSaving: editor.isSavingPost() && ! editor.isAutosavingPost(),
		};
	}, [] );

	return useMemo(
		() => ( {
			postId,
			postType,
			title,
			isSaving,
			isDirty,
			save,
			reload,
			blockFor,
			highlight,
			scrollTo,
			show,
		} ),
		[ postId, postType, title, isSaving ]
	);
}
