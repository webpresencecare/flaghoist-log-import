/**
 * Flaghoist Log Import's Import screen on a WordPress site: Playwright's baseURL is that site, logged in as an
 * administrator, and WP-CLI reaches it (WordPress in the folder E2E_WP_PATH names, or where WP-CLI finds it from the
 * current folder). The plugin and Flaghoist Log must be active on that site.
 *
 * The screen loads and passes axe (WCAG 2.2 AA); a visitor gets nothing from the REST routes. A small X archive
 * (tests/e2e/fixtures/tweets.js: two invented posts) is uploaded, read (dry run), imported onto a test account made
 * here, and reported; the warning about the files an import keeps shows in the report and above the list; the import
 * is deleted from the list, and its folder goes. Everything made here (the network, the account, the two entries and
 * the import) is deleted at the end, also when a test failed half way.
 */
import { execFileSync } from 'node:child_process';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import AxeBuilder from '@axe-core/playwright';
import { test, expect } from '@playwright/test';

const SLUG = 'flaghoist-log-import';
const SCREEN = `/wp-admin/admin.php?page=${ SLUG }`;
const STAMP = Date.now();
const WCAG = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const FIXTURE = join(
	dirname( fileURLToPath( import.meta.url ) ),
	'fixtures',
	'tweets.js'
);
const REMOTE_IDS = [ '1850000000000000001', '1850000000000000002' ];
const NETWORK_KEY = `e2e-x-${ STAMP }`;
const NETWORK = `E2E X ${ STAMP }`;
const ACCOUNT = `E2E X account ${ STAMP }`;
const WP_PATH = process.env.E2E_WP_PATH
	? [ `--path=${ process.env.E2E_WP_PATH }` ]
	: [];

test.describe.configure( { mode: 'serial' } );

let root = '';
let accountId = 0;
let networkId = 0;

const wp = ( ...args ) =>
	execFileSync( 'wp', [ ...args, ...WP_PATH, `--url=${ root }/` ], {
		encoding: 'utf8',
		stdio: [ 'ignore', 'pipe', 'pipe' ],
	} ).trim();
const tryWp = ( ...args ) => {
	try {
		return wp( ...args );
	} catch {
		return null;
	}
};
// PHP run by WP-CLI; the values are this file's own constants and numbers, never page content.
const php = ( code ) => wp( 'eval', code );

/** The log posts the fixture's posts became on the test network. */
const entries = () =>
	REMOTE_IDS.map( ( id ) =>
		Number(
			tryWp(
				'eval',
				`echo (int) flaghoist_log_find_post_by_remote( '${ NETWORK_KEY }', '${ id }' );`
			) || 0
		)
	).filter( Boolean );

/** The imports onto the test account. */
const jobs = () =>
	JSON.parse(
		tryWp(
			'eval',
			`echo wp_json_encode( array_values( array_map( fn( $j ) => $j['id'], array_filter( Flaghoist\\Log_Import\\Job::all(), fn( $j ) => ${ accountId } === (int) ( $j['state']['account_id'] ?? 0 ) ) ) ) );`
		) || '[]'
	);

const folderExists = ( id ) =>
	'1' ===
	php(
		`echo is_dir( Flaghoist\\Log_Import\\Job::dir( '${ id }' ) ) ? '1' : '0';`
	);

test.beforeAll( () => {
	root = test.info().project.use.baseURL;
	// An X archive goes onto a network whose protocol is "Other" (''), with an account on it.
	networkId = Number(
		php(
			`$id = Flaghoist\\Log\\Networks::insert( array( 'network_key' => '${ NETWORK_KEY }', 'label' => '${ NETWORK }', 'publisher' => '' ) ); echo is_wp_error( $id ) ? 0 : $id;`
		)
	);
	expect( networkId ).toBeGreaterThan( 0 );
	accountId = Number(
		php(
			`$id = Flaghoist\\Log\\Accounts::insert( array( 'label' => '${ ACCOUNT }', 'network_id' => ${ networkId }, 'handle' => 'e2e_example' ) ); echo is_wp_error( $id ) ? 0 : $id;`
		)
	);
	expect( accountId ).toBeGreaterThan( 0 );
} );

test.afterAll( () => {
	for ( const id of entries() ) {
		tryWp( 'post', 'delete', String( id ), '--force' );
	}
	if ( accountId ) {
		// The import's folder and its uploaded export: Job::delete() removes the upload the job owns.
		tryWp(
			'eval',
			`foreach ( Flaghoist\\Log_Import\\Job::all() as $j ) { if ( ${ accountId } === (int) ( $j['state']['account_id'] ?? 0 ) ) { Flaghoist\\Log_Import\\Job::delete( $j['id'] ); } }`
		);
		tryWp( 'term', 'delete', 'flaghoist_log_account', String( accountId ) );
	}
	if ( networkId ) {
		tryWp( 'term', 'delete', 'flaghoist_log_network', String( networkId ) );
	}
} );

/**
 * WCAG 2.2 AA checks on the screen, once animations (a dialog fading in) have ended.
 *
 * @param {import('@playwright/test').Page} page     The page.
 * @param {string}                          selector Part of the page.
 */
async function expectAccessible( page, selector = '#wpbody-content' ) {
	await page.waitForFunction( () =>
		document
			.getAnimations()
			.every( ( animation ) => 'running' !== animation.playState )
	);
	const results = await new AxeBuilder( { page } )
		.include( selector )
		.withTags( WCAG )
		.analyze();
	expect(
		results.violations.map(
			( v ) =>
				`${ v.id }: ${ v.nodes.map( ( n ) => n.target ).join( ', ' ) }`
		)
	).toEqual( [] );
}

/**
 * Opens a row's action, from the row or its Actions menu.
 *
 * @param {import('@playwright/test').Page} page  The page.
 * @param {string}                          name  Text in the row.
 * @param {RegExp}                          label The action.
 */
async function rowAction( page, name, label ) {
	const row = page.getByRole( 'row' ).filter( { hasText: name } );
	// The list draws its rows after it loads: count the buttons only once the row is there.
	await expect( row ).toBeVisible();
	const direct = row.getByRole( 'button', { name: label } );
	if ( await direct.count() ) {
		await direct.first().click();
		return;
	}
	await row.getByRole( 'button', { name: 'Actions' } ).click();
	await page.getByRole( 'menuitem', { name: label } ).click();
}

test( 'the Import screen loads and is accessible; visitors get nothing', async ( {
	page,
	browser,
} ) => {
	await page.goto( SCREEN );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Import posts' } )
	).toBeVisible();
	await expect(
		page.getByRole( 'heading', { level: 2, name: 'New import' } )
	).toBeVisible();
	await expect( page.getByLabel( /^Import onto/ ) ).toBeVisible();
	await expectAccessible( page );

	const visitor = await browser.newContext( {
		storageState: { cookies: [], origins: [] },
		ignoreHTTPSErrors: true,
	} );
	for ( const path of [ 'sources', 'accounts', 'jobs' ] ) {
		expect(
			(
				await visitor.request.get(
					`${ root }/wp-json/${ SLUG }/v1/${ path }`
				)
			).status()
		).toBe( 401 );
	}
	await visitor.close();
} );

test( 'an X archive: uploaded, read, imported, reported with the warning', async ( {
	page,
} ) => {
	test.setTimeout( 120_000 );
	await page.goto( SCREEN );
	await page.getByLabel( /^Import onto/ ).selectOption( String( accountId ) );
	// The account's network ("Other") takes X only: chosen by itself.
	await expect( page.getByLabel( /^Import from/ ) ).toHaveValue( 'x' );
	// The path choice shows to network administrators only; uploading is the default.
	const upload = page.getByRole( 'radio', {
		name: 'Upload it from this computer',
	} );
	if ( await upload.count() ) {
		await expect( upload ).toBeChecked();
	}

	const chooser = page.waitForEvent( 'filechooser' );
	await page.getByRole( 'button', { name: 'Choose a file' } ).click();
	await ( await chooser ).setFiles( FIXTURE );
	await expect( page.getByText( /^tweets\.js \(/ ) ).toBeVisible();
	// No web request in this test: the posts share no link anyway.
	await page
		.getByRole( 'checkbox', { name: /^Build a link card/ } )
		.uncheck();
	await expectAccessible( page );

	await page
		.getByRole( 'button', {
			name: 'Read the file and show what it would do',
		} )
		.click();
	const panel = page.locator( '.flaghoist-log-import-job' );
	await expect( panel.getByText( /^The file has 2 posts/ ) ).toBeVisible();
	await expect( panel.getByText( 'Posts: 2' ) ).toBeVisible();
	expect( entries() ).toHaveLength( 0 );
	expect( new URL( page.url() ).searchParams.get( 'job' ) ).toMatch(
		/^[a-f0-9]{16}$/
	);
	// The list and the warning now show the new import.
	await expect(
		page.locator(
			'.flaghoist-log-import-screen > .flaghoist-log-import-warning'
		)
	).toBeVisible();
	await expectAccessible( page );

	await panel.getByRole( 'button', { name: 'Import these posts' } ).click();
	await expect( panel.locator( '.flaghoist-log-import-status' ) ).toHaveText(
		'Finished',
		{ timeout: 90_000 }
	);
	await expect(
		panel.getByText( /^Imported 2 · already on the timeline 0/ )
	).toBeVisible();
	await expect(
		panel.locator( '.flaghoist-log-import-warning' )
	).toContainText( 'They hold private data' );
	await expect(
		panel.getByRole( 'link', { name: 'Review the log posts' } )
	).toBeVisible();
	expect( entries() ).toHaveLength( 2 );
	await expectAccessible( page );
} );

test( 'the warning shows while an import exists; Delete removes its files, not its entries', async ( {
	page,
} ) => {
	const [ id ] = jobs();
	expect( id ).toMatch( /^[a-f0-9]{16}$/ );
	expect( folderExists( id ) ).toBe( true );

	await page.goto( SCREEN );
	await expect(
		page.locator(
			'.flaghoist-log-import-screen > .flaghoist-log-import-warning'
		)
	).toContainText( 'guesses their address' );
	await expect(
		page.getByRole( 'row' ).filter( { hasText: ACCOUNT } )
	).toContainText( 'Finished' );
	await expectAccessible( page );

	await rowAction( page, ACCOUNT, /^Delete/ );
	const dialog = page.getByRole( 'dialog' );
	await expect( dialog ).toContainText( 'The 2 posts it imported stay' );
	await expectAccessible( page, '.components-modal__frame' );
	await dialog.getByRole( 'button', { name: 'Delete', exact: true } ).click();
	await expect(
		page
			.locator( '.flaghoist-log-import-notice' )
			.getByText(
				'Import deleted, with its files. Its log posts stay.'
			)
	).toBeVisible();
	await expect(
		page.getByRole( 'row' ).filter( { hasText: ACCOUNT } )
	).toHaveCount( 0 );
	expect( folderExists( id ) ).toBe( false );
	expect( jobs() ).toHaveLength( 0 );
	expect( entries() ).toHaveLength( 2 );
} );
