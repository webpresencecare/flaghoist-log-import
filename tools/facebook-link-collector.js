/**
 * Facebook link collector: a helper for Flaghoist Log Import, NOT part of the plugin's PHP and never loaded by WordPress.
 *
 * Facebook's data export has no post addresses and no audiences, and a Page has no export at all. This script runs in
 * YOUR OWN browser, on YOUR OWN Activity log (or profile), logged in as you: it reads the rows the page shows while you
 * let it scroll, remembers each row's address, words, day, time and audience, and saves a small JSON file. Nothing is
 * sent anywhere, no password is asked for or used; it only reads the page you are looking at and clicks nothing.
 * Then `wp flaghoist-log-import facebook-links <file>` matches those rows to the timeline, or the Import screen imports
 * a Page's file (see docs/user/facebook-collector.md).
 *
 * How: open the Activity log, open the browser console (F12, Console), paste this whole file, press Enter, then:
 *   flaghoistCollect.probe()   // looks at what is on screen now and shows what it found: CHECK THIS FIRST
 *   flaghoistCollect.start()   // scrolls down by itself and collects (stop it any time with flaghoistCollect.stop())
 *   flaghoistCollect.save()    // downloads facebook-links.json with everything collected so far (start() also does it when it ends)
 *   flaghoistCollect.owner( 'YourProfileName' )   // only on a timeline: count only facebook.com/NAME/posts/... addresses
 *
 * Facebook changes its page markup often: if probe() finds nothing, note what it printed and the script can be adjusted.
 * The file: `items` (one per row: `url`, `text` on one line and cut at 1500 characters, `lines` the whole row with its
 * line breaks, `tail` its last 80 characters, `day`), `timezone` (the browser's time zone) and `collector` (this
 * script's number, also flaghoistCollect.version; the plugin does not read it). The plugin also reads files without
 * `timezone` and rows without `lines` (the time zone is then the one given with the import, and long texts stay cut).
 */
( function () {
	'use strict';

	const POST_HREF =
		/\/(?:posts|videos|reel|permalink)\/[^/?#]*\d|\/photos?\/|\/photo(?:\.php)?\?|permalink\.php|story\.php|\/share\/[pvr]\/|\/watch\/?\?v=/;
	const items = new Map();
	let owner = '';
	let lastLink = null;
	let running = false;
	let stopFlag = false;

	let box = null;

	/**
	 * Shows a message in a small box on the page (Facebook may hide console.log) and in the console, and returns it.
	 * @param {string} message Text.
	 * @return {string} The same text.
	 */
	function say( message ) {
		try {
			if ( ! box ) {
				box = document.createElement( 'div' );
				box.style.cssText =
					'position:fixed;right:12px;bottom:12px;z-index:2147483647;max-width:420px;padding:10px 14px;background:#111;color:#fff;font:13px/1.4 sans-serif;border-radius:6px;white-space:pre-wrap;box-shadow:0 2px 12px rgba(0,0,0,.4)';
				box.title = 'Click to hide';
				box.addEventListener( 'click', function () {
					box.style.display = 'none';
				} );
				document.body.appendChild( box );
			}
			box.style.display = 'block';
			box.textContent = '[flaghoistCollect] ' + message;
			// eslint-disable-next-line no-console -- Facebook may hide the box; the console keeps the message.
			console.log( '[flaghoistCollect] ' + message );
		} catch {
			// Nothing to show it on; the returned text still reaches the console.
		}
		return message;
	}

	/**
	 * A cut of a text that never leaves half an emoji (a lone surrogate) at either end.
	 * @param {string} s    Text.
	 * @param {number} from Start.
	 * @param {number} [to] End.
	 * @return {string} The cut.
	 */
	function cut( s, from, to ) {
		return s
			.slice( from, to )
			.replace(
				/[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?:^|[^\uD800-\uDBFF])[\uDC00-\uDFFF]/g,
				function ( m ) {
					return m.length > 1 ? m.slice( 0, -1 ) : '';
				}
			);
	}

	function clean( s ) {
		return ( s || '' ).replace( /\s+/g, ' ' ).trim();
	}

	/**
	 * Like clean() but keeps the line breaks: spaces collapse inside a line, three or more breaks become one blank line.
	 * @param {string} s Text.
	 * @return {string} The text.
	 */
	function lines( s ) {
		return ( s || '' )
			.replace( /\r\n?/g, '\n' )
			.replace( /[^\S\n]+/g, ' ' )
			.replace( / *\n */g, '\n' )
			.replace( /\n{3,}/g, '\n\n' )
			.trim();
	}

	/**
	 * Whether an address is one of the profile's own posts (when an owner was set with flaghoistCollect.owner('name'); otherwise every post address counts).
	 * @param {string} href Address.
	 * @return {boolean} Whether it counts.
	 */
	function mine( href ) {
		if ( ! POST_HREF.test( href ) ) {
			return false;
		}
		if ( ! owner ) {
			return true;
		}
		try {
			return (
				0 ===
				new URL( href, window.location.origin ).pathname
					.toLowerCase()
					.indexOf( '/' + owner.toLowerCase() + '/' )
			);
		} catch {
			return false;
		}
	}

	/**
	 * The address with Facebook's tracking parameters removed (the plugin cleans it again).
	 * @param {string} href Address.
	 * @return {string} The address, '' when it is none.
	 */
	function tidy( href ) {
		try {
			const u = new URL( href, window.location.origin );
			[
				'__cft__[0]',
				'__tn__',
				'notif_id',
				'notif_t',
				'ref',
				'rdid',
				'fbclid',
			].forEach( function ( k ) {
				u.searchParams.delete( k );
			} );
			Array.from( u.searchParams.keys() ).forEach( function ( k ) {
				if ( /^__cft__|^__tn__/.test( k ) ) {
					u.searchParams.delete( k );
				}
			} );
			u.hash = '';
			return u.toString();
		} catch {
			return '';
		}
	}

	/**
	 * A date the page shows next to the post, as an ISO string, when it can be read without guessing.
	 * @param {Element} link    The post's link.
	 * @param {Element} article The post.
	 * @return {string|null} ISO date.
	 */
	function dateOf( link, article ) {
		const abbr = article.querySelector( 'abbr[data-utime]' );
		if ( abbr ) {
			return new Date(
				Number( abbr.getAttribute( 'data-utime' ) ) * 1000
			).toISOString();
		}
		const raw = clean(
			link.getAttribute( 'aria-label' ) ||
				link.getAttribute( 'title' ) ||
				link.textContent
		);
		if ( /\b(19|20)\d\d\b/.test( raw ) ) {
			const parsed = Date.parse( raw );
			if ( ! isNaN( parsed ) ) {
				return new Date( parsed ).toISOString();
			}
		}
		return null;
	}

	function looksLikeTimestamp( text ) {
		return text.length > 0 && text.length <= 40 && /\d/.test( text );
	}

	/** Reads the posts on screen now. Returns how many NEW ones were added. */
	function collect() {
		const before = items.size;
		document
			.querySelectorAll( '[role="article"]' )
			.forEach( function ( article ) {
				if (
					article.parentElement &&
					article.parentElement.closest( '[role="article"]' )
				) {
					return; // A comment, inside a post.
				}
				const links = Array.from(
					article.querySelectorAll( 'a[href]' )
				).filter( function ( a ) {
					return mine( a.href );
				} );
				if ( ! links.length ) {
					return;
				}
				const stamp = links.filter( function ( a ) {
					return looksLikeTimestamp( clean( a.textContent ) );
				} )[ 0 ];
				const link = stamp || links[ 0 ];
				const url = tidy( link.href );
				const text = clean(
					undefined !== article.innerText
						? article.innerText
						: article.textContent
				).slice( 0, 1500 );
				if ( ! url || ! text ) {
					return;
				}
				const key = url + '|' + text.slice( 0, 80 );
				if ( ! items.has( key ) ) {
					items.set( key, {
						url,
						text,
						time: dateOf( link, article ),
						time_text: clean(
							link.getAttribute( 'aria-label' ) ||
								link.textContent
						).slice( 0, 60 ),
						stamp_found: !! stamp,
					} );
				}
			} );
		return items.size - before;
	}

	/**
	 * The smallest block around a post address that holds only that one post address (the "row" of a list).
	 * @param {Element} link A post's link.
	 * @return {Element} The row.
	 */
	function rowOf( link ) {
		let row = link;
		let node = link.parentElement;
		for (
			let depth = 0;
			node && node !== document.body && depth < 10;
			depth++
		) {
			const distinct = {};
			node.querySelectorAll( 'a[href]' ).forEach( function ( a ) {
				if ( mine( a.href ) ) {
					distinct[ tidy( a.href ) ] = true;
				}
			} );
			if ( Object.keys( distinct ).length > 1 ) {
				break;
			}
			row = node;
			node = node.parentElement;
		}
		return row;
	}

	/**
	 * A bare outline of an element: tags, roles and post addresses, text cut short, no ids, classes or tokens. Safe to send.
	 * @param {Element} el    Element.
	 * @param {number}  depth Depth.
	 * @return {string} The outline.
	 */
	function outline( el, depth ) {
		if ( depth > 16 ) {
			return '';
		}
		const pad = new Array( depth + 1 ).join( '  ' );
		let out =
			pad +
			'<' +
			el.tagName.toLowerCase() +
			( el.getAttribute( 'role' )
				? ' role=' + el.getAttribute( 'role' )
				: '' ) +
			( el.tagName === 'A' && mine( el.href )
				? ' href=' + tidy( el.href )
				: '' ) +
			'>';
		const kids = Array.from( el.childNodes );
		const text = kids
			.filter( function ( n ) {
				return n.nodeType === 3 && clean( n.textContent );
			} )
			.map( function ( n ) {
				return clean( n.textContent );
			} )
			.join( ' ' );
		out += text ? ' "' + text.slice( 0, 70 ) + '"' : '';
		out += '\n';
		kids.forEach( function ( n ) {
			if (
				n.nodeType === 1 &&
				'SCRIPT' !== n.tagName &&
				'STYLE' !== n.tagName &&
				'SVG' !== n.tagName.toUpperCase()
			) {
				out += outline( n, depth + 1 );
			}
		} );
		return out;
	}

	/**
	 * For pages that are not a timeline (the Activity log): every post address on the page, with the text of the smallest block around it that holds
	 * only that one post address (the "row" of the list).
	 */
	function collectRows() {
		const before = items.size;
		const all = Array.from( document.querySelectorAll( 'a[href]' ) ).filter(
			function ( a ) {
				return mine( a.href );
			}
		);
		all.forEach( function ( link ) {
			const url = tidy( link.href );
			if ( ! url ) {
				return;
			}
			const row = rowOf( link );
			lastLink = link;
			if ( row.querySelectorAll( '[role="listitem"]' ).length > 1 ) {
				return; // A block holding several list entries (the notifications panel, the whole list), not one row.
			}
			const full = clean(
				undefined !== row.innerText ? row.innerText : row.textContent
			);
			const text = cut( full, 0, 1500 );
			const key = url + '|' + text.slice( 0, 80 );
			if ( text && ! items.has( key ) ) {
				items.set( key, {
					url,
					text,
					tail: cut( full, -80 ), // The time sits at the end of a row; a long text is cut above and would lose it.
					time: dateOf( link, row ),
					time_text: clean(
						link.getAttribute( 'aria-label' ) || link.textContent
					).slice( 0, 60 ),
					stamp_found: false,
					mode: 'rows',
				} );
			}
		} );
		return items.size - before;
	}

	const MONTHS = {
		january: 1,
		february: 2,
		march: 3,
		april: 4,
		may: 5,
		june: 6,
		july: 7,
		august: 8,
		september: 9,
		october: 10,
		november: 11,
		december: 12,
	};
	const DAY =
		/^(\d{1,2}) (January|February|March|April|May|June|July|August|September|October|November|December) (\d{4})/;

	/**
	 * The first piece of text inside an element (cheap: stops at the first non-empty text node).
	 * @param {Element} el Element.
	 * @return {string} Text.
	 */
	function firstText( el ) {
		const walker = document.createTreeWalker(
			el,
			window.NodeFilter.SHOW_TEXT
		);
		let node;
		while ( ( node = walker.nextNode() ) ) {
			const t = clean( node.textContent );
			if ( t ) {
				return t;
			}
		}
		return '';
	}

	/**
	 * The day Facebook shows for a row, as YYYY-MM-DD: the date header that opens the day block around it. A day with several rows has ONE
	 * header above them all, so a row's own text often has none; the block does.
	 * @param {Element} el Element.
	 * @return {string|null} The day.
	 */
	function dayOf( el ) {
		for ( let n = el, i = 0; n && i < 26; i++, n = n.parentElement ) {
			const m = DAY.exec( firstText( n ).slice( 0, 40 ) );
			if ( m ) {
				return (
					m[ 3 ] +
					'-' +
					( '0' + MONTHS[ m[ 2 ].toLowerCase() ] ).slice( -2 ) +
					'-' +
					( '0' + m[ 1 ] ).slice( -2 )
				);
			}
		}
		return null;
	}

	/**
	 * The Activity log: every row has a "View" link that is the address of THAT post or comment (a comment's has comment_id, a reply's also
	 * reply_comment_id; the words "comment" inside a sentence link to the parent, not to this row). A row is the biggest block around its View link
	 * that holds no other View link.
	 */
	function collectViews() {
		const before = items.size;
		const views = Array.from(
			document.querySelectorAll( 'a[href]' )
		).filter( function ( a ) {
			return (
				'View' === clean( a.textContent ) &&
				/^https?:\/\/[^/]*facebook\.com\//.test( a.href ) &&
				! /notif_id=|\/notifications/.test( a.href )
			);
		} );
		views.forEach( function ( link ) {
			const url = tidy( link.href );
			if ( ! url ) {
				return;
			}
			if ( owner && ! /[?&]comment_id=/.test( url ) && ! mine( url ) ) {
				return;
			}
			let row = link;
			for (
				let i = 0, node = link.parentElement;
				node && node !== document.body && i < 8;
				i++, node = node.parentElement
			) {
				let count = 0;
				node.querySelectorAll( 'a[href]' ).forEach( function ( a ) {
					if ( 'View' === clean( a.textContent ) ) {
						count++;
					}
				} );
				if ( count > 1 ) {
					break;
				}
				row = node;
			}
			lastLink = link;
			const raw =
				undefined !== row.innerText ? row.innerText : row.textContent;
			const full = clean( raw );
			if ( full && ! items.has( url ) ) {
				items.set( url, {
					url,
					text: cut( full, 0, 1500 ),
					lines: lines( raw ), // The whole row, not cut (its line breaks separate day, header, text and footer).
					tail: cut( full, -80 ), // The time sits at the end of a row; a long text is cut above and would lose it.
					day: dayOf( row ),
					time: null,
					time_text: '',
					stamp_found: false,
					mode: 'view',
				} );
			}
		} );
		return items.size - before;
	}

	/** Reads what is on screen: the timeline's posts when the page has them, otherwise the rows of a list such as the Activity log. */
	function read() {
		const viewed = collectViews();
		if (
			viewed ||
			( items.size && 'view' === Array.from( items.values() )[ 0 ].mode )
		) {
			return viewed;
		}
		const added = collect();
		return document.querySelector( '[role="article"]' ) && added
			? added
			: added + collectRows();
	}

	function save() {
		read(); // Whatever has loaded since the last look.
		const data = {
			collected_at: new Date().toISOString(),
			collector: 12,
			timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || '',
			source: window.location.href,
			count: items.size,
			items: Array.from( items.values() ),
		};
		const blob = new Blob( [ JSON.stringify( data, null, 1 ) ], {
			type: 'application/json',
		} );
		const a = document.createElement( 'a' );
		a.href = URL.createObjectURL( blob );
		a.download = 'facebook-links.json';
		document.body.appendChild( a );
		a.click();
		a.remove();
		return say(
			'saved ' +
				items.size +
				' posts to facebook-links.json (look in your Downloads folder).'
		);
	}

	function probe() {
		const added = read();
		const arts = document.querySelectorAll( '[role="article"]' ).length;
		let out =
			arts +
			' posts on screen, ' +
			added +
			' with a post address collected.';
		Array.from( items.values() )
			.slice( 0, 3 )
			.forEach( function ( it ) {
				out +=
					'\n' +
					it.url +
					'\n  date: ' +
					( it.time || '(none)' ) +
					' / "' +
					it.time_text +
					'"\n  text: ' +
					it.text.slice( 0, 100 );
			} );
		if ( ! added ) {
			out +=
				'\nNothing found. Scroll a little so some posts are on screen and run flaghoistCollect.probe() again; if still nothing, open an issue with this message: https://github.com/webpresencecare/flaghoist-log-import/issues';
		}
		return say( out );
	}

	/** The oldest date read so far, to show how far back the page has loaded. */
	function oldest() {
		let min = null;
		items.forEach( function ( it ) {
			if ( it.time && ( null === min || it.time < min ) ) {
				min = it.time;
			}
		} );
		return min ? min.slice( 0, 10 ) : 'unknown';
	}

	/**
	 * Scrolls down by itself, collecting. Keeps what it already has when started again, so it can be run several times.
	 *
	 * @param {number} minutes  Longest run (default 120).
	 * @param {number} patience How many seconds without anything new before giving up (default 90).
	 */
	function start( minutes, patience ) {
		if ( running ) {
			return 'already running.';
		}
		running = true;
		stopFlag = false;
		const deadline = Date.now() + ( minutes || 120 ) * 60000;
		const limit = Math.ceil( ( patience || 90 ) / 2.5 );
		let idle = 0;
		let rounds = 0;
		let reason = '';
		say(
			'scrolling down by itself (' +
				items.size +
				' posts so far). Stop with flaghoistCollect.stop(); the file is saved when it ends.'
		);
		( function step() {
			if ( stopFlag || Date.now() > deadline || idle >= limit ) {
				if ( stopFlag ) {
					reason = 'stopped by you';
				} else if ( idle >= limit ) {
					reason =
						'nothing new loaded for ' +
						( patience || 90 ) +
						' seconds';
				} else {
					reason = 'time limit';
				}
				running = false;
				say(
					'finished (' +
						reason +
						'): ' +
						items.size +
						' posts, back to ' +
						oldest() +
						'.'
				);
				save();
				return;
			}
			const added = read();
			idle = added ? 0 : idle + 1;
			rounds++;
			if ( 0 === rounds % 4 ) {
				say(
					items.size +
						' posts collected, back to ' +
						oldest() +
						( idle > 4
							? ' (waiting for Facebook to load more...)'
							: '' ) +
						'. Stop with flaghoistCollect.stop().'
				);
			}
			// Scroll to the very bottom (what makes Facebook load the next batch), then a little up and down to wake it.
			if ( lastLink && lastLink.isConnected && lastLink.scrollIntoView ) {
				lastLink.scrollIntoView( { block: 'end' } ); // Also works when the list scrolls inside its own panel.
			}
			window.scrollTo( 0, document.documentElement.scrollHeight );
			if ( idle > 3 && 0 === idle % 3 ) {
				window.scrollBy( 0, -600 );
			}
			setTimeout( step, 2500 );
		} )();
		return 'started: watch the box at the bottom right of the page.';
	}

	window.flaghoistCollect = {
		version: 12,
		probe,
		start,
		stop() {
			stopFlag = true;
			return say( 'stopping: the file will be saved in a moment.' );
		},
		save,
		/**
		 * Only count the post addresses of this profile (its name as in facebook.com/NAME/posts/...), e.g. flaghoistCollect.owner( 'profile-name' ). Clears what was collected.
		 * @param {string} name Profile name.
		 * @return {string} What happened.
		 */
		owner( name ) {
			owner = String( name || '' ).replace( /^\/+|\/+$/g, '' );
			items.clear();
			return say(
				owner
					? 'only addresses of facebook.com/' +
							owner +
							'/... are counted; collected list cleared.'
					: 'every post address counts again; collected list cleared.'
			);
		},
		oldest,
		/**
		 * Checks the collection against the page: counts the rows the page shows (each starts with a link to your own name, e.g. "Jane Doe")
		 * per month and compares with what was collected. Run it while the full list is still loaded on the page, after start() has finished.
		 * @param {string} name Your name as the rows show it.
		 * @return {string} The comparison.
		 */
		audit( name ) {
			if ( ! name ) {
				return say(
					'give your name as the rows show it: flaghoistCollect.audit( "Jane Doe" )'
				);
			}
			const page = {};
			let total = 0;
			Array.from( document.querySelectorAll( 'a[href]' ) ).forEach(
				function ( a ) {
					if (
						clean( a.textContent ) === name &&
						! /notif_id=/.test( a.href )
					) {
						const day = dayOf( a ) || 'unknown';
						page[ day.slice( 0, 7 ) ] =
							( page[ day.slice( 0, 7 ) ] || 0 ) + 1;
						total++;
					}
				}
			);
			const got = {};
			items.forEach( function ( it ) {
				const month = ( it.day || 'unknown' ).slice( 0, 7 );
				got[ month ] = ( got[ month ] || 0 ) + 1;
			} );
			const months = Object.keys( page )
				.concat( Object.keys( got ) )
				.filter( function ( m, i, all ) {
					return all.indexOf( m ) === i;
				} )
				.sort();
			let out =
				'page shows ' +
				total +
				' rows with your name, collected ' +
				items.size +
				'.';
			months.forEach( function ( m ) {
				out +=
					'\n' +
					m +
					': page ' +
					( page[ m ] || 0 ) +
					' / collected ' +
					( got[ m ] || 0 ) +
					( ( page[ m ] || 0 ) > ( got[ m ] || 0 )
						? '   <-- not collected'
						: '' );
			} );
			return say( out );
		},
		/**
		 * An outline of the first n rows' structure (no private data other than the post text, cut short), to adapt the script to the page.
		 * @param {number} [n] Rows (default 2).
		 * @return {string} The outline.
		 */
		shape( n ) {
			const links = Array.from(
				document.querySelectorAll( 'a[href]' )
			).filter( function ( a ) {
				return mine( a.href );
			} );
			const seen = [];
			let out = '';
			links.forEach( function ( l ) {
				const row = rowOf( l );
				if ( seen.length < ( n || 2 ) && seen.indexOf( row ) < 0 ) {
					seen.push( row );
					out +=
						'--- row ' + seen.length + ' ---\n' + outline( row, 0 );
				}
			} );
			return out || 'no row found';
		},
		/**
		 * Shows the first n collected entries in full (to see what they look like).
		 * @param {number} [n] Entries (default 5).
		 * @return {string} The entries.
		 */
		dump( n ) {
			return Array.from( items.values() )
				.slice( 0, n || 5 )
				.map( function ( it, i ) {
					return (
						i +
						1 +
						'. ' +
						it.url +
						'\n   date: ' +
						( it.time || '(none)' ) +
						' / "' +
						it.time_text +
						'"\n   text: ' +
						it.text.slice( 0, 400 )
					);
				} )
				.join( '\n\n' );
		},
		items() {
			return Array.from( items.values() );
		},
	};
	say( 'ready. Now type: flaghoistCollect.probe()' );
} )();
