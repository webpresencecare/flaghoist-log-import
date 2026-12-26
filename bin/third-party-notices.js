#!/usr/bin/env node
/**
 * Third-party notices: `build/third-party-notices.txt` names every npm package whose code is inside the built files,
 * with its version, its license and its license text.
 *
 * Two halves, both part of `npm run build`:
 * - `withBundledPackages( config )` (webpack.config.js) adds a small plugin to the webpack configuration. Each
 *   production build then writes, next to its files, the list of the package folders its chunks really contain
 *   (`third-party-packages-<n>.json`). Only modules that webpack kept in a chunk count, and the stylesheets of
 *   packages that the build read: a package that webpack dropped, or one that WordPress provides when the page runs
 *   (an external), is not in the list.
 * - Run as a script (`postbuild` in package.json), this file merges those lists, deletes them, and writes the notices
 *   from each package's own `package.json` and license files. No package: no file.
 *
 * The result depends on the installed packages only: the same package-lock.json gives the same bytes, and no path of
 * the machine is written.
 *
 * Usage: node bin/third-party-notices.js [folder]   (default: build; run after every build, see package.json)
 */
/* eslint-disable no-console -- A command-line script: its output is the console. */
const {
	existsSync,
	readdirSync,
	readFileSync,
	rmSync,
	writeFileSync,
} = require( 'node:fs' );
const { join, relative, resolve, sep } = require( 'node:path' );

const NAME = 'BundledPackages';
const NOTICES = 'third-party-notices.txt';
const LIST = /^third-party-packages-\d+\.json$/;
const STYLESHEET = /\.(?:css|scss|sass)$/;
const LICENSE_FILE = /^(?:licen[cs]e|copying|unlicense|notice)(?:[.-].*)?$/i;
const MARKER = `${ sep }node_modules${ sep }`;
// A package that was itself bundled before it was published names each file it took in, in a comment of its own line:
// "// ../<folder>/<file>" for a package from the same repository.
const TAKEN_IN = /^\/\/ \.\.\/([a-z0-9][a-z0-9._-]*)\//gm;
const RULE = '-'.repeat( 80 );

/**
 * The folder of the npm package a file belongs to.
 *
 * @param {string} file Absolute path of a file.
 * @return {string|null} The package's folder, or null for a file outside node_modules.
 */
function packageFolder( file ) {
	const at = file.lastIndexOf( MARKER );
	if ( -1 === at ) {
		return null;
	}
	const parts = file.slice( at + MARKER.length ).split( sep );
	const depth = parts[ 0 ].startsWith( '@' ) ? 2 : 1;
	if ( parts.length <= depth ) {
		return null;
	}
	return join(
		file.slice( 0, at + MARKER.length ),
		...parts.slice( 0, depth )
	);
}

/**
 * Lists the packages in the chunks of each production build.
 */
class BundledPackagesPlugin {
	/**
	 * @param {number} index Position of the configuration (wp-scripts gives two when it also builds script modules).
	 */
	constructor( index ) {
		this.index = index;
	}

	/**
	 * @param {Object} compiler The webpack compiler.
	 */
	apply( compiler ) {
		if ( 'production' !== compiler.options.mode ) {
			return;
		}
		// After the files are written: the chunks are final, and every file the build read is known.
		compiler.hooks.afterEmit.tap( NAME, ( compilation ) => {
			// Package folder (relative to the project) => folder names of the packages its own build took in.
			const found = new Map();
			const add = ( file ) => {
				const folder = packageFolder( file );
				if ( null === folder ) {
					return null;
				}
				const key = relative( process.cwd(), folder );
				if ( ! found.has( key ) ) {
					found.set( key, new Set() );
				}
				return found.get( key );
			};
			const visit = ( module ) => {
				// Modules that webpack joined into one: each of them.
				if ( module.modules ) {
					module.modules.forEach( visit );
					return;
				}
				if ( ! module.resource ) {
					return;
				}
				const takenIn = add( module.resource.split( '?' )[ 0 ] );
				const source = takenIn
					? module.originalSource?.()?.source()
					: null;
				if ( source ) {
					for ( const match of String( source ).matchAll(
						TAKEN_IN
					) ) {
						takenIn.add( match[ 1 ] );
					}
				}
			};
			for ( const chunk of compilation.chunks ) {
				for ( const module of compilation.chunkGraph.getChunkModulesIterable(
					chunk
				) ) {
					visit( module );
				}
			}
			// Stylesheets of packages that Sass or PostCSS read: their rules are in the built styles.
			for ( const file of compilation.fileDependencies ) {
				if ( STYLESHEET.test( file ) ) {
					add( file );
				}
			}
			const list = [ ...found ]
				.map( ( [ folder, takenIn ] ) => [
					folder,
					[ ...takenIn ].sort(),
				] )
				.sort( ( a, b ) => ( a[ 0 ] < b[ 0 ] ? -1 : 1 ) );
			writeFileSync(
				join(
					compilation.outputOptions.path,
					`third-party-packages-${ this.index }.json`
				),
				JSON.stringify( list )
			);
		} );
	}
}

/**
 * Adds the plugin to a webpack configuration, or to each one of a list.
 *
 * @param {Object|Object[]} config A webpack configuration, or several.
 * @return {Object|Object[]} The same, with the plugin.
 */
function withBundledPackages( config ) {
	const add = ( one, index ) => ( {
		...one,
		plugins: [
			...( one.plugins ?? [] ),
			new BundledPackagesPlugin( index ),
		],
	} );
	return Array.isArray( config ) ? config.map( add ) : add( config, 0 );
}

/**
 * The license a package.json names.
 *
 * @param {Object} data A parsed package.json.
 * @return {string} The license, or "not named in package.json".
 */
function licenseName( data ) {
	const named = ( value ) =>
		'string' === typeof value ? value : ( value?.type ?? '' );
	const license =
		named( data.license ) ||
		( Array.isArray( data.licenses ) ? data.licenses : [] )
			.map( named )
			.filter( Boolean )
			.join( ' OR ' );
	return license || 'not named in package.json';
}

/**
 * One package's part of the notices.
 *
 * @param {string}   folder  The package's folder.
 * @param {string[]} takenIn Folder names of the packages its own build took in.
 * @return {Object} `name`, `version` and `text`.
 */
function notice( folder, takenIn ) {
	const data = JSON.parse(
		readFileSync( join( folder, 'package.json' ), 'utf8' )
	);
	const license = licenseName( data );
	const scope = data.name.startsWith( '@' )
		? data.name.split( '/' )[ 0 ] + '/'
		: '';
	const lines = [
		RULE,
		`${ data.name } ${ data.version }`,
		`License: ${ license }`,
	];
	if ( takenIn.length ) {
		lines.push(
			'This package was published with code of these packages of the same project already inside it: ' +
				takenIn.map( ( name ) => scope + name ).join( ', ' ) +
				'.'
		);
	}
	lines.push( RULE, '' );
	const files = readdirSync( folder, { withFileTypes: true } )
		.filter(
			( entry ) => entry.isFile() && LICENSE_FILE.test( entry.name )
		)
		.map( ( entry ) => entry.name )
		.sort();
	if ( ! files.length ) {
		lines.push(
			`(The package has no license file. Its package.json says: ${ license }.)`,
			''
		);
	}
	for ( const file of files ) {
		const text = readFileSync( join( folder, file ), 'utf8' )
			.replace( /^\uFEFF/, '' )
			.replace( /\r\n?/g, '\n' )
			.replace( /[ \t]+$/gm, '' )
			.trim();
		lines.push( text, '' );
	}
	return {
		name: data.name,
		version: data.version,
		text: lines.join( '\n' ),
	};
}

/**
 * Merges the lists the builds wrote, deletes them, and writes the notices.
 *
 * @param {string} root The build folder.
 */
function main( root ) {
	const lists = readdirSync( root, { recursive: true, withFileTypes: true } )
		.filter( ( entry ) => entry.isFile() && LIST.test( entry.name ) )
		.map( ( entry ) => join( entry.parentPath, entry.name ) );
	if ( ! lists.length ) {
		console.error(
			`No package list in ${ root }: run npm run build (webpack.config.js adds the list to every build).`
		);
		process.exitCode = 1;
		return;
	}
	const found = new Map();
	for ( const file of lists ) {
		for ( const [ folder, takenIn ] of JSON.parse(
			readFileSync( file, 'utf8' )
		) ) {
			const path = resolve( folder );
			if ( ! found.has( path ) ) {
				found.set( path, new Set() );
			}
			takenIn.forEach( ( name ) => found.get( path ).add( name ) );
		}
		rmSync( file );
	}
	// The same package and version installed in two folders is one notice.
	const notices = new Map();
	for ( const [ folder, takenIn ] of found ) {
		const one = notice( folder, [ ...takenIn ].sort() );
		notices.set( `${ one.name } ${ one.version }`, one );
	}
	const target = join( root, NOTICES );
	if ( ! notices.size ) {
		if ( existsSync( target ) ) {
			rmSync( target );
		}
		console.log(
			'Third-party notices: no npm package in the built files, no file.'
		);
		return;
	}
	const sorted = [ ...notices.keys() ].sort();
	writeFileSync(
		target,
		[
			'Third-party notices',
			'',
			'The built scripts and styles of this folder contain code of the npm packages below. Each one is used under',
			'its own license, which follows its name and version. This file is written by the build: do not edit it.',
			'',
			...sorted.map( ( key ) => notices.get( key ).text ),
		].join( '\n' )
	);
	console.log(
		`Third-party notices: ${ sorted.length } package(s) in ${ target }.`
	);
}

if ( require.main === module ) {
	main( process.argv[ 2 ] ?? 'build' );
}

module.exports = { withBundledPackages };
