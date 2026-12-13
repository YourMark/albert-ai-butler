/**
 * Where the bridge keeps its sign-in for one site, between runs.
 *
 * One JSON file per MCP URL, readable by the user only. Claude Desktop can
 * start the bridge twice at once, so anything that changes the sign-in runs
 * under a lock file; the other instance waits and then reads what was saved.
 */

import { createHash } from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const sleep = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) );

/**
 * The default folder, under the user's home.
 *
 * @return {string} The folder.
 */
export function defaultDirectory() {
	return path.join( os.homedir(), '.albert-ai-butler', 'claude-desktop' );
}

/**
 * Whether the process that wrote a lock is still running.
 *
 * @param {number} pid The process ID.
 * @return {boolean} True when it runs, or when we may not ask.
 */
function isRunning( pid ) {
	try {
		process.kill( pid, 0 );
		return true;
	} catch ( error ) {
		return error.code === 'EPERM';
	}
}

export class Store {
	/**
	 * @param {string} serverUrl             The MCP URL the sign-in belongs to.
	 * @param {Object} options
	 * @param {string} [options.directory]   Folder for the files.
	 * @param {number} [options.staleLockMs] Age after which a lock is ignored, even if its process runs.
	 */
	constructor(
		serverUrl,
		{ directory = defaultDirectory(), staleLockMs = 10 * 60 * 1000 } = {}
	) {
		const name = createHash( 'sha256' )
			.update( serverUrl )
			.digest( 'hex' )
			.slice( 0, 32 );

		this.serverUrl = serverUrl;
		this.directory = directory;
		this.file = path.join( directory, `${ name }.json` );
		this.lockFile = path.join( directory, `${ name }.lock` );
		this.staleLockMs = staleLockMs;
	}

	/**
	 * Create the folder, and tighten it if it already existed: mkdir's mode
	 * only applies to a folder it creates.
	 */
	ensureDirectory() {
		fs.mkdirSync( this.directory, { recursive: true, mode: 0o700 } );
		fs.chmodSync( this.directory, 0o700 );
	}

	/**
	 * What is saved for this site.
	 *
	 * @return {Object} The saved data, or an empty object.
	 */
	read() {
		try {
			const data = JSON.parse( fs.readFileSync( this.file, 'utf8' ) );
			return data && data.serverUrl === this.serverUrl ? data : {};
		} catch {
			return {};
		}
	}

	/**
	 * Merge values into the saved data. Written to a temporary file and
	 * renamed, so a reader never sees half a file.
	 *
	 * @param {Object} values Keys to set; a key set to undefined is removed.
	 * @return {Object} The saved data.
	 */
	update( values ) {
		this.ensureDirectory();

		const data = { ...this.read(), ...values, serverUrl: this.serverUrl };
		const temporary = `${ this.file }.${ process.pid }.tmp`;

		fs.writeFileSync( temporary, JSON.stringify( data, null, '\t' ), {
			mode: 0o600,
		} );
		fs.chmodSync( temporary, 0o600 );
		fs.renameSync( temporary, this.file );

		return JSON.parse( JSON.stringify( data ) );
	}

	/**
	 * Take the lock, or report that a live process holds it.
	 *
	 * @return {boolean} True when taken.
	 */
	tryLock() {
		this.ensureDirectory();

		try {
			fs.writeFileSync(
				this.lockFile,
				JSON.stringify( { pid: process.pid, at: Date.now() } ),
				{ flag: 'wx', mode: 0o600 }
			);
			return true;
		} catch ( error ) {
			if ( error.code !== 'EEXIST' ) {
				throw error;
			}
		}

		let holder = {};
		try {
			holder = JSON.parse( fs.readFileSync( this.lockFile, 'utf8' ) );
		} catch {
			// Being written right now, or unreadable: treat as held, it ages out.
			holder = { at: Date.now() };
		}

		const stale =
			! Number.isInteger( holder.pid ) ||
			! isRunning( holder.pid ) ||
			Date.now() - holder.at > this.staleLockMs;
		if ( stale ) {
			fs.rmSync( this.lockFile, { force: true } );
			return this.tryLock();
		}

		return false;
	}

	/**
	 * Run a task while holding the lock, waiting for another instance first.
	 *
	 * @param {Function} task              Async task.
	 * @param {Object}   options
	 * @param {number}   options.timeoutMs How long to wait for the lock.
	 * @param {number}   [options.pollMs]  How often to look.
	 * @return {Promise<*>} The task's result.
	 */
	async withLock( task, { timeoutMs, pollMs = 500 } ) {
		const deadline = Date.now() + timeoutMs;

		while ( ! this.tryLock() ) {
			if ( Date.now() > deadline ) {
				throw new Error(
					'Another Claude Desktop window is still connecting to this site.'
				);
			}
			await sleep( pollMs );
		}

		try {
			return await task();
		} finally {
			fs.rmSync( this.lockFile, { force: true } );
		}
	}
}
