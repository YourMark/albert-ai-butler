/**
 * The "Changes" sidebar and its entry in the editor's options menu.
 */
import { __ } from '@wordpress/i18n';
import { backup } from '@wordpress/icons';
import EditorChanges from './EditorChanges';
import { useEditorBridge } from './bridge';

const { PluginSidebar, PluginSidebarMoreMenuItem } = wp.editor;

export const SIDEBAR = 'albert-changes';

/**
 * Render the sidebar.
 *
 * @return {Element} The plugin's slots.
 */
export default function ChangesPlugin() {
	const editor = useEditorBridge();

	return (
		<>
			<PluginSidebarMoreMenuItem target={ SIDEBAR } icon={ backup }>
				{ __( 'Changes', 'albert-ai-butler' ) }
			</PluginSidebarMoreMenuItem>
			<PluginSidebar
				name={ SIDEBAR }
				title={ __( 'Changes', 'albert-ai-butler' ) }
				icon={ backup }
			>
				{ editor.postId ? <EditorChanges editor={ editor } /> : null }
			</PluginSidebar>
		</>
	);
}
