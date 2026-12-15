/**
 * Behaviour of the notification center and the "Needs your attention" card.
 *
 * Loads the markup PHP really renders (render-fixture.php) with the real
 * stylesheets, core's tooltip and assets/js/admin-notifications.js into
 * headless Chromium, with the ajax endpoint stubbed. Runs once with motion
 * and once with reduced motion.
 *
 * Usage: npm run test:notifications
 * Screenshots of every state: SCREENSHOTS=/some/dir npm run test:notifications
 */

/* eslint-disable no-console, @wordpress/no-global-active-element -- A CLI test that reports to the terminal and inspects page focus. */

import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const root = join( dirname( fileURLToPath( import.meta.url ) ), '..', '..' );
const findWordPress = ( dir ) => {
	if ( existsSync( join( dir, 'wp-admin', 'css', 'common.css' ) ) ) {
		return dir;
	}

	return dir === dirname( dir ) ? null : findWordPress( dirname( dir ) );
};
// WordPress core's admin CSS and tooltip script. Set WP_ROOT when the plugin
// does not live inside a WordPress install.
const wpRoot = process.env.WP_ROOT || findWordPress( root ) || root;
const origin = 'http://albert.test';

const fixture = ( state, dir = '', current = 'Dashboard' ) =>
	execFileSync( 'php', [
		join( root, 'tests/Dashboard/render-fixture.php' ),
		state,
		dir,
		current,
	] ).toString();

// What the refresh endpoint answers for these fixture items.
const itemsHtml = ( keys ) =>
	execFileSync( 'php', [
		join( root, 'tests/Dashboard/render-fixture.php' ),
		'items',
		keys.join( ',' ),
	] ).toString();

/**
 * How the stubbed endpoint answers.
 *
 * @param {string|Object} respond ok, fail or gone, or the status and JSON themselves.
 * @return {Object} Status and JSON.
 */
const answer = ( respond ) => {
	if ( typeof respond === 'object' ) {
		return respond;
	}

	if ( respond === 'fail' ) {
		return { status: 500, json: { success: false } };
	}

	if ( respond === 'gone' ) {
		return {
			status: 404,
			json: { success: false, data: { code: 'gone' } },
		};
	}

	return { status: 200, json: { success: true } };
};

/**
 * Open the fixture in one state.
 *
 * @param {import('playwright').Browser} browser         Browser.
 * @param {Object}                       options         Options.
 * @param {string}                       options.state   Fixture state.
 * @param {string}                       options.motion  'reduce' or 'no-preference'.
 * @param {string|Function}              options.respond ok, fail or gone, or a function of the posted body.
 * @param {number}                       options.width   Viewport width.
 * @param {string}                       options.dir     'rtl' for right to left.
 * @param {string}                       options.current The current tab's label.
 * @param {number}                       options.delay   Milliseconds before the endpoint answers.
 * @param {boolean}                      options.script  False to load the page without JavaScript.
 */
const open = async (
	browser,
	{
		state = 'busy',
		motion = 'reduce',
		respond = 'ok',
		width = 1280,
		dir = '',
		current = 'Dashboard',
		delay = 0,
		script = true,
	} = {}
) => {
	const context = await browser.newContext( {
		javaScriptEnabled: script,
		reducedMotion: motion,
		viewport: { width, height: 900 },
	} );
	const tab = await context.newPage();
	const html = fixture( state, dir, current );
	tab.posted = [];

	await tab.route( `${ origin }/**`, async ( route ) => {
		const path = new URL( route.request().url() ).pathname;

		if ( path === '/' ) {
			return route.fulfill( { contentType: 'text/html', body: html } );
		}

		if ( path === '/ajax' ) {
			const body = route.request().postData() || '';
			const { status, json } = answer(
				typeof respond === 'function' ? respond( body ) : respond
			);
			tab.posted.push( body );
			await new Promise( ( resolve ) => setTimeout( resolve, delay ) );
			return route.fulfill( {
				status,
				contentType: 'application/json',
				body: JSON.stringify( json ),
			} );
		}

		const file = path.startsWith( '/wp-' )
			? join( wpRoot, path )
			: join( root, path );

		if ( ! existsSync( file ) ) {
			return route.fulfill( { status: 404, body: '' } );
		}

		return route.fulfill( {
			contentType: path.endsWith( '.css' )
				? 'text/css'
				: 'text/javascript',
			body: readFileSync( file ),
		} );
	} );

	await tab.goto( `${ origin }/` );

	return tab;
};

const focused = ( tab ) =>
	tab.evaluate( () => {
		const el = document.activeElement;
		return (
			el?.id ||
			el?.getAttribute( 'aria-label' ) ||
			el?.innerText.replace( /\s*\n\s*/g, '' ).trim()
		);
	} );

const card = '[data-albert-attention-card]';
const panel = '#albert-notifications';
const crossIn = ( scope, id ) => `${ scope } [data-albert-dismiss="${ id }"]`;
const line = '.albert-attention__item--dismissed';
const dismissedText =
	'Dismissed. Albert shows it again only if something changes.';
const abilities = '5 new abilities are switched off until you review them';

const press = async ( tab, selector ) => {
	await tab.focus( selector );
	await tab.keyboard.press( 'Enter' );
};

const spoken = ( tab ) => tab.evaluate( () => window.spoken );
const text = ( tab, selector ) => tab.locator( selector ).textContent();
const count = ( tab, selector ) => tab.locator( selector ).count();
const badgeClass = ( tab ) =>
	tab.getAttribute( '.albert-bell__badge', 'class' );
const label = ( tab ) => tab.getAttribute( '.albert-bell', 'aria-label' );
const pill = ( scope ) =>
	`${ scope } .albert-attention__count .albert-attention__count-number`;

const cases = {
	'the bell counts problems and warnings, like the panel': async ( tab ) => {
		assert.ok( await tab.locator( '.albert-bell' ).isVisible() );
		assert.equal(
			await label( tab ),
			'Notifications, 2 problems, 3 warnings'
		);
		assert.equal( await text( tab, '.albert-bell__badge' ), '5' );
		assert.match( await badgeClass( tab ), /--problem/ );
		assert.equal( await text( tab, pill( panel ) ), '5' );
		assert.equal(
			await count( tab, `${ panel } .albert-attention__item` ),
			5
		);
		assert.equal(
			await tab
				.locator( `${ panel } .albert-attention__item` )
				.first()
				.getAttribute( 'data-albert-item' ),
			'client-limit-reached',
			'Problems first.'
		);
		const ids = ( scope ) =>
			tab
				.locator( `${ scope } .albert-attention__item` )
				.evaluateAll( ( rows ) =>
					rows.map( ( row ) => row.dataset.albertItem )
				);
		assert.deepEqual(
			await ids( card ),
			await ids( panel ),
			'The card lists what the panel lists, in the same order.'
		);
		assert.equal( await text( tab, pill( card ) ), '5' );
		assert.equal( await count( tab, `${ panel } h3` ), 0, 'No groups.' );
	},

	'the item: explanation, one button, date, then the cross': async (
		tab
	) => {
		const row = `${ card } [data-albert-item="abilities-to-review"]`;
		const cross = crossIn( card, 'abilities-to-review' );

		assert.equal(
			await tab.getAttribute( cross, 'aria-label' ),
			`Dismiss: ${ abilities }`
		);
		assert.equal( await tab.getAttribute( cross, 'title' ), 'Dismiss' );
		assert.equal(
			await tab.evaluate(
				( selector ) =>
					document.querySelector( selector ).lastElementChild.dataset
						.albertDismiss,
				row
			),
			'abilities-to-review',
			'The cross is the last element of the item.'
		);
		const crossBox = await tab.locator( cross ).boundingBox();
		const rowBox = await tab.locator( row ).boundingBox();
		assert.ok(
			crossBox.x + crossBox.width > rowBox.x + rowBox.width - 20 &&
				crossBox.y < rowBox.y + 20,
			'Placed top right.'
		);
		assert.equal( crossBox.width, 28 );
		assert.match(
			await tab.getAttribute( `${ row } a`, 'class' ),
			/\balbert-button-tertiary\b/
		);
		assert.doesNotMatch(
			await tab.getAttribute( `${ row } a`, 'class' ),
			/(^|\s)button(\s|$)/,
			'Tertiary, not a secondary button.'
		);
		assert.equal(
			( await tab.locator( `${ row } a` ).boundingBox() ).height,
			28
		);
		const textStart = ( selector ) =>
			tab.evaluate( ( target ) => {
				const range = document.createRange();
				range.selectNodeContents( document.querySelector( target ) );
				return Math.round( range.getBoundingClientRect().left );
			}, selector );
		assert.equal(
			await textStart( `${ row } a` ),
			await textStart( `${ row } .albert-attention__detail` ),
			'The action starts where the item text starts.'
		);
		assert.equal( await count( tab, `${ row } a svg` ), 0, 'No arrow.' );
		assert.equal( await text( tab, `${ row } time` ), '6 days ago' );
		assert.equal(
			await count( tab, `[data-albert-item="addon-urgent"] button` ),
			0,
			'A problem has no cross.'
		);
		assert.equal(
			await count( tab, 'details, .albert-attention__more' ),
			0
		);
		assert.equal(
			await count( tab, `${ panel } .albert-notifications__header svg` ),
			0,
			'No cross in the panel header.'
		);
		assert.equal(
			( await text( tab, '.albert-notifications__close' ) ).trim(),
			'Close'
		);
	},

	'focus order: the action before the cross': async ( tab ) => {
		await tab.focus(
			`${ card } [data-albert-item="abilities-to-review"] a`
		);
		await tab.keyboard.press( 'Tab' );
		assert.equal( await focused( tab ), `Dismiss: ${ abilities }` );
	},

	'the bell opens the panel and Escape returns focus to it': async (
		tab
	) => {
		await press( tab, '.albert-bell' );
		assert.ok( await tab.locator( panel ).isVisible() );
		assert.equal( await focused( tab ), 'albert-notifications-title' );
		assert.equal(
			await tab.getAttribute( '.albert-bell', 'aria-expanded' ),
			'true'
		);
		await tab.keyboard.press( 'Tab' );
		assert.equal( await focused( tab ), 'Close', 'Close, then the items.' );

		await tab.keyboard.press( 'Escape' );
		assert.ok( await tab.locator( panel ).isHidden() );
		assert.ok(
			await tab.evaluate( () =>
				document.activeElement.classList.contains( 'albert-bell' )
			)
		);
	},

	'Close returns focus to the bell': async ( tab ) => {
		await press( tab, '.albert-bell' );
		await press( tab, '.albert-notifications__close' );
		assert.ok( await tab.locator( panel ).isHidden() );
		assert.ok(
			await tab.evaluate( () =>
				document.activeElement.classList.contains( 'albert-bell' )
			)
		);
	},

	'tabbing out of the panel closes it': async ( tab ) => {
		await press( tab, '.albert-bell' );
		await tab.focus( crossIn( panel, 'skills-unreachable' ) );
		await tab.keyboard.press( 'Tab' );
		assert.ok( await tab.locator( panel ).isHidden() );
	},

	'Shift+Tab from the bell closes the panel': async ( tab ) => {
		await press( tab, '.albert-bell' );
		await tab.focus( '.albert-bell' );
		await tab.keyboard.press( 'Shift+Tab' );
		assert.ok( await tab.locator( panel ).isHidden() );
		assert.equal(
			await tab.getAttribute( '.albert-bell', 'aria-expanded' ),
			'false'
		);
	},

	'a screen that resolves an item updates the bell and both lists': async (
		tab
	) => {
		const notify = ( detail ) =>
			tab.evaluate(
				( payload ) =>
					document.dispatchEvent(
						new CustomEvent( 'albert:notification', {
							detail: payload,
						} )
					),
				detail
			);
		const shown = ( scope ) =>
			count( tab, `${ scope } .albert-attention__item:visible` );

		await notify( { id: 'abilities-to-review' } );
		assert.equal(
			await label( tab ),
			'Notifications, 2 problems, 2 warnings'
		);
		assert.equal( await text( tab, '.albert-bell__badge' ), '4' );
		assert.equal( await text( tab, pill( card ) ), '4' );
		await tab.click( '.albert-bell' );
		assert.equal( await text( tab, pill( panel ) ), '4' );
		assert.equal( await shown( panel ), 4 );
		assert.equal( await shown( card ), 4 );

		await notify( { id: 'abilities-to-review', resolved: false } );
		assert.equal(
			await label( tab ),
			'Notifications, 2 problems, 3 warnings'
		);
		assert.equal( await shown( panel ), 5 );

		await notify( { id: 'skills' } );
		assert.equal( await shown( panel ), 5, 'A prefix needs a colon.' );
	},

	'a click outside closes the panel': async ( tab ) => {
		await tab.click( '.albert-bell' );
		await tab.mouse.click( 600, 850 );
		assert.ok( await tab.locator( panel ).isHidden() );
	},

	'the cross leaves a line with Undo, and Undo restores': async ( tab ) => {
		await press( tab, crossIn( card, 'abilities-to-review' ) );

		assert.equal(
			await count(
				tab,
				`${ line }[data-albert-item="abilities-to-review"]`
			),
			2,
			'In the card and the panel.'
		);
		assert.equal(
			await text( tab, `${ card } .albert-attention__dismissed p` ),
			dismissedText
		);
		assert.equal( await count( tab, `${ card } ${ line } svg` ), 1 );
		assert.equal( await focused( tab ), `Undo: ${ abilities }` );
		assert.equal( await text( tab, pill( card ) ), '4' );
		assert.equal( await text( tab, pill( panel ) ), '4' );
		assert.equal( await text( tab, '.albert-bell__badge' ), '4' );
		assert.deepEqual( await spoken( tab ), [ dismissedText ] );

		await tab.keyboard.press( 'Enter' );
		await tab
			.locator( `${ card } ${ line }` )
			.waitFor( { state: 'detached' } );

		assert.match(
			tab.posted[ 0 ],
			/albert_dismiss_attention[\s\S]*abilities-to-review/
		);
		assert.match(
			tab.posted[ 1 ],
			/albert_undo_dismiss[\s\S]*abilities-to-review/
		);
		assert.equal(
			await tab
				.locator( `${ card } .albert-attention__item` )
				.nth( 3 )
				.getAttribute( 'data-albert-item' ),
			'abilities-to-review',
			'Back in its own place.'
		);
		assert.equal( await text( tab, pill( card ) ), '5' );
		assert.equal( await text( tab, pill( panel ) ), '5' );
		assert.equal( await text( tab, '.albert-bell__badge' ), '5' );
		assert.equal(
			await focused( tab ),
			`Dismiss: ${ abilities }`,
			'Focus is back on the cross.'
		);
		assert.deepEqual( await spoken( tab ), [ dismissedText, 'Restored.' ] );
	},

	'Undo of an item resolved meanwhile keeps it hidden': async ( tab ) => {
		await press( tab, crossIn( card, 'abilities-to-review' ) );
		await tab.evaluate( () =>
			document.dispatchEvent(
				new CustomEvent( 'albert:notification', {
					detail: { id: 'abilities-to-review' },
				} )
			)
		);
		await tab.keyboard.press( 'Enter' );
		await tab
			.locator( `${ card } ${ line }` )
			.waitFor( { state: 'detached' } );

		assert.equal(
			await count(
				tab,
				'.albert-attention__item[data-albert-item="abilities-to-review"]:visible'
			),
			0
		);
		assert.equal( await text( tab, pill( card ) ), '4' );
		assert.equal( await focused( tab ), 'albert-attention-title' );
	},

	'lines stay until the next page load': async ( tab ) => {
		await press( tab, crossIn( card, 'skills-unreachable' ) );
		await press( tab, crossIn( card, 'abilities-to-review' ) );
		assert.equal( await count( tab, `${ card } ${ line }` ), 2 );
	},
};

const failures = [];
const browser = await chromium.launch();

const run = async ( name, options, test ) => {
	const tab = await open( browser, options );

	try {
		await test( tab );
		console.log( `ok   ${ name } (${ options.motion })` );
	} catch ( error ) {
		failures.push( name );
		console.error(
			`FAIL ${ name } (${ options.motion }): ${ error.message }`
		);
	}

	await tab.context().close();
};

try {
	for ( const motion of [ 'no-preference', 'reduce' ] ) {
		for ( const [ name, test ] of Object.entries( cases ) ) {
			await run( name, { motion }, test );
		}

		await run(
			'warnings only: warning badge; all dismissed hides pill and badge',
			{ motion, state: 'warnings' },
			async ( tab ) => {
				assert.match( await badgeClass( tab ), /--warning/ );
				assert.equal( await text( tab, '.albert-bell__badge' ), '3' );
				assert.equal( await label( tab ), 'Notifications, 3 warnings' );

				for ( const id of [
					'endpoint-override-invalid',
					'abilities-to-review',
					'skills-unreachable',
				] ) {
					await press( tab, crossIn( card, id ) );
				}

				assert.ok(
					await tab.locator( '.albert-bell__badge' ).isHidden()
				);
				assert.equal( await label( tab ), 'Notifications' );
				assert.ok(
					await tab
						.locator( `${ card } .albert-attention__count` )
						.isHidden()
				);
				assert.ok(
					await tab
						.locator( `${ panel } .albert-attention__count` )
						.isHidden()
				);
				assert.equal( await count( tab, `${ card } ${ line }` ), 3 );
			}
		);

		await run(
			'nothing: no badge, the empty card and an empty panel',
			{ motion, state: 'calm' },
			async ( tab ) => {
				assert.ok(
					await tab.locator( '.albert-bell__badge' ).isHidden()
				);
				assert.equal( await label( tab ), 'Notifications' );
				assert.ok(
					await tab.locator( '.albert-attention__empty' ).isVisible()
				);
				await press( tab, '.albert-bell' );
				assert.equal(
					await text( tab, '.albert-notifications__none' ),
					'Nothing needs your attention.'
				);
			}
		);

		await run(
			'an add-on item with only a title renders cleanly',
			{ motion, state: 'addon' },
			async ( tab ) => {
				const row = `${ card } [data-albert-item="addon-bare"]`;
				assert.equal(
					await count(
						tab,
						`${ row } .albert-attention__detail, ${ row } a, ${ row } button`
					),
					0
				);
				assert.equal(
					await text( tab, `${ row } time` ),
					'3 hours ago',
					'Dated when first seen, like every item.'
				);
			}
		);

		await run(
			'a failed dismiss brings the item back and says so',
			{ motion, respond: 'fail' },
			async ( tab ) => {
				await press( tab, crossIn( card, 'abilities-to-review' ) );
				await tab
					.locator( `${ card } .albert-attention__error` )
					.waitFor();
				assert.equal( await count( tab, line ), 0 );
				assert.equal(
					await focused( tab ),
					`Dismiss: ${ abilities }`,
					'Focus is back on the cross, ready to try again.'
				);
				assert.equal( await text( tab, '.albert-bell__badge' ), '5' );
				assert.deepEqual( await spoken( tab ), [
					dismissedText,
					'This could not be dismissed. Try again.',
				] );
			}
		);

		await run(
			'Undo on a dismiss that then fails says so once',
			{ motion, respond: 'fail', delay: 300 },
			async ( tab ) => {
				await press( tab, crossIn( card, 'abilities-to-review' ) );
				await press( tab, `${ card } ${ line } [data-albert-undo]` );
				await tab
					.locator( `${ card } .albert-attention__error` )
					.waitFor();
				assert.equal( tab.posted.length, 1, 'No undo request.' );
				assert.equal( await focused( tab ), `Dismiss: ${ abilities }` );
				assert.deepEqual( await spoken( tab ), [
					dismissedText,
					'This could not be dismissed. Try again.',
				] );
			}
		);

		await run(
			'without the panel the card still dismisses and counts',
			{ motion, state: 'no-panel' },
			async ( tab ) => {
				assert.equal( await count( tab, panel ), 0 );
				assert.equal( await text( tab, pill( card ) ), '3' );
				await press( tab, crossIn( card, 'skills-unreachable' ) );
				assert.equal( await count( tab, `${ card } ${ line }` ), 1 );
				assert.equal( await text( tab, pill( card ) ), '2' );
				assert.deepEqual( await spoken( tab ), [ dismissedText ] );
			}
		);

		await run(
			'an item that no longer applies goes without Undo',
			{ motion, respond: 'gone' },
			async ( tab ) => {
				await press( tab, crossIn( card, 'abilities-to-review' ) );
				await tab.waitForFunction(
					() =>
						! document.querySelector(
							'.albert-attention__item--dismissed'
						)
				);
				assert.equal(
					await count(
						tab,
						'[data-albert-item="abilities-to-review"]'
					),
					0
				);
				assert.equal( await focused( tab ), 'albert-attention-title' );
				assert.deepEqual( await spoken( tab ), [
					dismissedText,
					'This no longer applies.',
				] );
			}
		);
	}

	// Refresh: busy is limit, urgent, endpoint, abilities, skills.
	const refreshTo = ( keys ) => ( body ) =>
		body.includes( 'albert_notifications' )
			? {
					status: 200,
					json: { success: true, data: { html: itemsHtml( keys ) } },
			  }
			: 'ok';
	const changed = ( tab ) =>
		tab.evaluate( () =>
			document.dispatchEvent(
				new window.CustomEvent( 'albert:notifications-changed' )
			)
		);
	const settled = ( tab, total ) =>
		tab.waitForFunction(
			( n ) =>
				document.querySelectorAll(
					'#albert-notifications .albert-attention__item'
				).length === n,
			total
		);

	await run(
		'a change redraws the panel; focus moves to the row now in its place',
		{
			motion: 'reduce',
			respond: refreshTo( [ 'limit', 'urgent', 'endpoint', 'skills' ] ),
		},
		async ( tab ) => {
			await press( tab, '.albert-bell' );
			await tab.focus(
				`${ panel } [data-albert-item="abilities-to-review"] a`
			);
			await changed( tab );
			await settled( tab, 4 );

			assert.match( tab.posted[ 0 ], /albert_notifications[\s\S]*n3/ );
			assert.equal(
				await count( tab, '[data-albert-item="abilities-to-review"]' ),
				1,
				'Gone from the panel; the card keeps it until the page loads.'
			);
			assert.equal( await focused( tab ), 'Switch on Get skill ability' );
			assert.ok( await tab.locator( panel ).isVisible(), 'Still open.' );
			assert.equal( await text( tab, '.albert-bell__badge' ), '4' );
			assert.equal(
				await label( tab ),
				'Notifications, 2 problems, 2 warnings'
			);
			assert.deepEqual( await spoken( tab ), [
				'Notifications updated: 2 problems, 2 warnings.',
			] );
		}
	);

	await run(
		'a row that stays keeps focus on the same control',
		{
			motion: 'reduce',
			respond: refreshTo( [ 'limit', 'urgent', 'endpoint', 'skills' ] ),
		},
		async ( tab ) => {
			await press( tab, '.albert-bell' );
			await tab.focus( crossIn( panel, 'skills-unreachable' ) );
			await changed( tab );
			await settled( tab, 4 );
			assert.equal(
				await focused( tab ),
				'Dismiss: 3 skills apply to this site but no assistant can read them'
			);
		}
	);

	await run(
		'a reworded item is read out',
		{
			motion: 'reduce',
			state: 'warnings',
			respond: ( body ) =>
				body.includes( 'albert_notifications' )
					? {
							status: 200,
							json: {
								success: true,
								data: {
									html: itemsHtml( [
										'endpoint',
										'abilities',
										'skills',
									] ).replace(
										'5 new abilities are',
										'4 new abilities are'
									),
								},
							},
					  }
					: 'ok',
		},
		async ( tab ) => {
			await changed( tab );
			await tab.waitForFunction( () => window.spoken.length > 0 );
			assert.deepEqual( await spoken( tab ), [
				'Notifications updated: 3 warnings. 4 new abilities are switched off until you review them.',
			] );
		}
	);

	await run(
		'the last item going leaves the empty panel, focus on its heading',
		{ motion: 'reduce', state: 'status', respond: refreshTo( [] ) },
		async ( tab ) => {
			await press( tab, '.albert-bell' );
			await tab.focus( `${ panel } [data-albert-item] a` );
			await changed( tab );
			await settled( tab, 0 );
			assert.equal( await focused( tab ), 'albert-notifications-title' );
			assert.ok(
				await tab.locator( '.albert-notifications__none' ).isVisible()
			);
			assert.ok( await tab.locator( '.albert-bell__badge' ).isHidden() );
			assert.deepEqual( await spoken( tab ), [
				'Notifications updated: nothing needs your attention.',
			] );
		}
	);

	await run(
		'nothing changed: nothing redrawn or said',
		{
			motion: 'reduce',
			respond: refreshTo( [
				'limit',
				'urgent',
				'endpoint',
				'abilities',
				'skills',
			] ),
		},
		async ( tab ) => {
			await tab.evaluate( () => {
				document.querySelector(
					'.albert-notifications__list li'
				).dataset.mark = 'kept';
			} );
			await changed( tab );
			await tab.waitForTimeout( 200 );
			assert.equal( tab.posted.length, 1 );
			assert.equal(
				await count( tab, `${ panel } li[data-mark="kept"]` ),
				1,
				'The same rows.'
			);
			assert.deepEqual( await spoken( tab ), [] );
		}
	);

	await run(
		'a dismissed line with Undo survives a redraw',
		{
			motion: 'reduce',
			respond: refreshTo( [ 'limit', 'urgent', 'endpoint' ] ),
		},
		async ( tab ) => {
			await press( tab, '.albert-bell' );
			await press( tab, crossIn( panel, 'skills-unreachable' ) );
			await changed( tab );
			await settled( tab, 4 );
			assert.equal(
				await count( tab, `${ panel } ${ line }` ),
				1,
				'The line stays, with its Undo.'
			);
		}
	);

	await run(
		'one connection error: the status card is its title, the card lists it first',
		{ motion: 'reduce', state: 'status' },
		async ( tab ) => {
			const status = '.albert-setupdone--problem';
			assert.equal(
				( await text( tab, `${ status } h2` ) ).trim(),
				"Problem: New assistants can't connect: the connection limit is reached"
			);
			assert.equal(
				await count( tab, `${ status } a, ${ status } button` ),
				0,
				'No controls.'
			);
			assert.equal(
				await count( tab, `${ status } .albert-setupdone__detail` ),
				0
			);
			assert.equal(
				await tab
					.locator( `${ card } .albert-attention__item` )
					.first()
					.getAttribute( 'data-albert-item' ),
				'client-limit-reached'
			);
			assert.deepEqual( await spoken( tab ), [], 'Nothing on load.' );
		}
	);

	await run(
		"two connection errors: Assistants can't connect",
		{ motion: 'reduce', state: 'two' },
		async ( tab ) => {
			assert.equal(
				( await text( tab, '.albert-setupdone--problem h2' ) ).trim(),
				"Assistants can't connect"
			);
			assert.equal( await text( tab, pill( card ) ), '5' );
		}
	);

	await run(
		'assistants can connect: the status card is unchanged',
		{ motion: 'reduce', state: 'warnings' },
		async ( tab ) => {
			assert.equal( await count( tab, '.albert-setupdone--problem' ), 0 );
			assert.equal(
				( await text( tab, '.albert-setupdone__title' ) ).trim(),
				'Albert is connected and ready'
			);
		}
	);

	await run(
		'reflow: no horizontal scroll at 320px',
		{ motion: 'reduce', width: 320, state: 'two' },
		async ( tab ) => {
			await tab.click( '.albert-bell' );
			assert.ok(
				await tab.evaluate(
					() =>
						document.documentElement.scrollWidth <=
						window.innerWidth
				)
			);
		}
	);

	const layout = ( tab ) =>
		tab.evaluate( () => {
			const rect = ( selector ) =>
				document.querySelector( selector ).getBoundingClientRect();
			const divider = window.getComputedStyle(
				document.querySelector( '.albert-nav__notifications' ),
				'::before'
			);
			return {
				viewport: document.documentElement.clientWidth,
				bell: rect( '.albert-bell' ),
				tabs: rect( '.albert-nav__list' ),
				last: rect( '.albert-nav__item:last-child' ),
				panel: rect( '#albert-notifications' ),
				divider: {
					width: divider.width,
					height: divider.height,
					color: divider.backgroundColor,
				},
			};
		} );

	for ( const width of [ 1280, 2560 ] ) {
		await run(
			`the bell sits after Settings at ${ width }px, at the same place on every screen`,
			{ motion: 'reduce', width },
			async ( tab ) => {
				const box = await layout( tab );
				assert.equal(
					Math.round( box.bell.left - box.last.right ),
					28 + 1 + 20
				);
				assert.equal( box.divider.width, '1px' );
				assert.equal( box.divider.height, '20px' );
				assert.ok(
					box.bell.left < 1000,
					'the bell follows the tabs, not the page width'
				);
				await tab.context().close();

				for ( const current of [
					'Abilities',
					'Skills',
					'Context',
					'Connections',
					'Approvals',
					'Settings',
				] ) {
					const other = await open( browser, {
						width,
						current,
					} );
					await other.addStyleTag( {
						content: '.wrap { max-width: 640px; }',
					} );
					assert.equal(
						( await layout( other ) ).bell.left,
						box.bell.left,
						current
					);
					await other.context().close();
				}
			}
		);
	}

	await run(
		'the panel opens under the bell, from its start',
		{ motion: 'reduce' },
		async ( tab ) => {
			await tab.click( '.albert-bell' );
			const box = await layout( tab );
			assert.ok( box.panel.top >= box.bell.bottom );
			assert.equal( box.panel.left, box.bell.left );
		}
	);

	await run(
		'the panel keeps 12px from the viewport end when it would pass it',
		{ motion: 'reduce', width: 900 },
		async ( tab ) => {
			await tab.click( '.albert-bell' );
			const box = await layout( tab );
			assert.ok( box.bell.left + 420 > box.viewport - 12 );
			assert.equal( box.panel.right, box.viewport - 12 );
		}
	);

	await run(
		'right to left: the bell and the panel mirror',
		{ motion: 'reduce', dir: 'rtl' },
		async ( tab ) => {
			await tab.click( '.albert-bell' );
			const box = await layout( tab );
			assert.equal(
				Math.round( box.last.left - box.bell.right ),
				28 + 1 + 20
			);
			assert.equal( box.panel.right, box.bell.right );
		}
	);

	await run(
		'phone: the tabs scroll, the bell stays at the end of the row',
		{ motion: 'reduce', width: 375, state: 'two' },
		async ( tab ) => {
			await tab.click( '.albert-bell' );
			const box = await layout( tab );
			assert.ok(
				await tab.evaluate( () => {
					const list = document.querySelector( '.albert-nav__list' );
					return list.scrollWidth > list.clientWidth;
				} ),
				'the tabs scroll'
			);
			assert.ok( box.bell.top < box.tabs.bottom, 'bell on the tab row' );
			assert.ok( box.bell.right <= box.viewport, 'bell in view' );
			assert.ok( box.panel.left >= 12, 'panel inset on the start' );
			assert.equal( box.panel.right, box.viewport - 12 );
		}
	);

	await run(
		'without the script there is no dead bell',
		{ script: false },
		async ( tab ) => {
			assert.equal( await count( tab, '.albert-bell' ), 1 );
			assert.equal(
				await tab.locator( '.albert-bell' ).isVisible(),
				false
			);
		}
	);

	for ( const width of [ 1440, 375 ] ) {
		await run(
			`opening the panel leaves the page where it is at ${ width }px`,
			{ motion: 'reduce', width },
			async ( tab ) => {
				// A page that can scroll, so a focus that scrolls would show.
				await tab.addStyleTag( {
					content: '.fixture-content { min-block-size: 300vh; }',
				} );
				const where = () =>
					tab.evaluate( () => ( {
						scroll: window.scrollY,
						bell: document
							.querySelector( '.albert-bell' )
							.getBoundingClientRect().top,
					} ) );
				const before = await where();
				await tab.click( '.albert-bell' );
				await tab.waitForTimeout( 300 );
				assert.deepEqual( await where(), before );
			}
		);
	}

	if ( process.env.SCREENSHOTS ) {
		const shots = [
			[ '01-dashboard', {} ],
			[ '02-notification-center-open', {}, 'open' ],
			[ '03-after-dismiss', {}, 'dismiss' ],
			[ '04-calm', { state: 'calm' } ],
			[ '05-calm-notification-center-open', { state: 'calm' }, 'open' ],
			[ '08-narrow-card', { width: 375 } ],
			[ '09-narrow-panel', { width: 375 }, 'open' ],
			[ '10-rtl', { dir: 'rtl' }, 'open' ],
			[ '11-two-connection-problems', { state: 'two' } ],
			[ '12-warnings-only', { state: 'warnings' } ],
		];

		for ( const [ name, options, action ] of shots ) {
			const tab = await open( browser, options );
			if ( action === 'open' ) {
				await tab.click( '.albert-bell' );
			}
			if ( action === 'dismiss' ) {
				await press( tab, crossIn( card, 'skills-unreachable' ) );
			}
			await tab.screenshot( {
				path: join( process.env.SCREENSHOTS, `${ name }.png` ),
				fullPage: true,
			} );
			await tab.context().close();
		}
	}
} finally {
	await browser.close();
}

process.exit( failures.length ? 1 : 0 );
