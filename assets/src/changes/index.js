/**
 * Albert: Changes admin app entry. Public handle `albert-changes-app`; an
 * add-on enqueued on `albert/changes/enqueue_assets` adds its filters at its
 * top level, before this mounts on DOMContentLoaded.
 */
import { mountApp } from '../shared/mountApp';
import ChangesApp from './ChangesApp';
import { registerFreeSeams } from './seams';

registerFreeSeams();
mountApp( 'albert-changes-root', <ChangesApp /> );
