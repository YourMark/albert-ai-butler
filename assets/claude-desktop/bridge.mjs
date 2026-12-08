/**
 * Albert's Claude Desktop bridge.
 *
 * Claude Desktop starts this on its built-in Node with the site's MCP URL in
 * the environment (see the extension's manifest.json). The file holds no
 * secret: the bridge asks the user to approve the connection in the browser
 * once, and keeps the sign-in in their home folder.
 *
 * Plain modules on Node's built-ins only, so what runs is what you read.
 */

import { run } from './proxy.mjs';

// Exit even while an approval is still waiting: Claude Desktop has gone.
process.exit( await run() );
