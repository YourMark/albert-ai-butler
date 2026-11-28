/**
 * Albert: the block editor's Changes sidebar. Public handle
 * `albert-changes-editor`; an add-on enqueued on `albert/changes/enqueue_assets`
 * (surface `editor`) adds its filters at its top level, before this renders.
 */
import { registerFreeSeams } from '../changes/seams';
import ChangesPlugin, { SIDEBAR } from './ChangesPlugin';

registerFreeSeams();
wp.plugins.registerPlugin( SIDEBAR, { render: ChangesPlugin } );
