/**
 * Opens the approval page in the user's default browser.
 */

import { spawn } from 'node:child_process';
import path from 'node:path';

/**
 * The program and arguments that open a URL on a platform.
 *
 * Never a shell: the URL is one argument, so nothing in it is parsed as a
 * command. On Windows `start` is a cmd built-in that would need cmd's string
 * parsing, so the URL handler is called through rundll32 instead. Full
 * paths where they are fixed: Windows looks in the working folder before
 * PATH, so a planted rundll32.exe there would run instead.
 *
 * @param {string} url        The URL.
 * @param {string} platform   A process.platform value.
 * @param {Object} [env]      Environment variables.
 * @return {{command: string, args: string[]}} What to spawn.
 */
export function openerFor( url, platform, env = process.env ) {
	if ( platform === 'darwin' ) {
		return { command: '/usr/bin/open', args: [ url ] };
	}

	if ( platform === 'win32' ) {
		return {
			command: path.win32.join(
				env.SystemRoot || env.SYSTEMROOT || 'C:\\Windows',
				'System32',
				'rundll32.exe'
			),
			args: [ 'url.dll,FileProtocolHandler', url ],
		};
	}

	return { command: 'xdg-open', args: [ url ] };
}

/**
 * Open a web page. Only http and https: the URL comes from the site's
 * metadata, and any other scheme could start a local program.
 *
 * @param {string}   url                 The page.
 * @param {Object}   [options]
 * @param {string}   [options.platform]  Defaults to this computer's.
 * @param {Function} [options.spawnImpl] Defaults to child_process.spawn.
 * @return {Promise<void>} Resolves once the opener started.
 */
export function openBrowser(
	url,
	{ platform = process.platform, spawnImpl = spawn } = {}
) {
	const { protocol } = new URL( url );

	if ( protocol !== 'http:' && protocol !== 'https:' ) {
		return Promise.reject(
			new Error( `Refusing to open a ${ protocol } address.` )
		);
	}

	const { command, args } = openerFor( url, platform );

	return new Promise( ( resolve, reject ) => {
		const child = spawnImpl( command, args, {
			stdio: 'ignore',
			detached: true,
			shell: false,
			windowsHide: true,
		} );

		child.once( 'error', reject );
		child.once( 'spawn', () => {
			child.unref();
			resolve();
		} );
	} );
}
