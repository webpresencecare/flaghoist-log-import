/**
 * Reports: the dry run (what the file holds, what would be fetched), the running counts, and the lists of a
 * finished import (posts not imported, posts imported with a remark), each a DataViews table.
 */
import { Notice } from '@wordpress/components';
import { DataViews, filterSortAndPaginate } from '@wordpress/dataviews/wp';
import { dateI18n, getSettings } from '@wordpress/date';
import { useMemo, useState } from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';

import { formatNumber } from './common';

/**
 * A day of an ISO date, in the site's format ('' when there is none).
 *
 * @param {string} iso Date.
 * @return {string} Day.
 */
function day( iso ) {
	return iso ? dateI18n( getSettings().formats.date, iso ) : '';
}

/**
 * What the file holds and what the import would do (a runner's dry_run()).
 *
 * @param {Object} props
 * @param {Object} props.report The dry run.
 */
export function DryRunReport( { report } ) {
	const kinds = {
		post: __( 'Posts', 'flaghoist-log-import' ),
		thread: __(
			'Posts continuing a thread of your own',
			'flaghoist-log-import'
		),
		reply: __(
			'Replies to other people (with the post you replied to)',
			'flaghoist-log-import'
		),
		quote: __(
			'Quotes (with the post you quoted)',
			'flaghoist-log-import'
		),
		repost: __(
			'Reposts (with the original post)',
			'flaghoist-log-import'
		),
		reaction: __(
			'Reactions to other people’s posts and comments',
			'flaghoist-log-import'
		),
	};
	const total = Number( report.total ) || 0;
	const duplicates = Number( report.duplicates ) || 0;
	const skipped = Number( report.skipped_early ) || 0;
	const pages = Number( report.linkedin_pages ) || 0;
	// [ count, its line ]: only the lines with a count are shown.
	const lines = [
		[
			duplicates,
			( n ) =>
				sprintf(
					/* translators: %s: a number of posts. */
					__(
						'Already on the timeline, so left as they are: %s',
						'flaghoist-log-import'
					),
					n
				),
		],
		...Object.entries( report.by_kind || {} ).map( ( [ kind, count ] ) => [
			count,
			( n ) =>
				sprintf(
					/* translators: 1: a kind of post, such as Replies; 2: how many. */
					_x(
						'%1$s: %2$s',
						'kind of post and number of posts',
						'flaghoist-log-import'
					),
					kinds[ kind ] || kind,
					n
				),
		] ),
		[
			report.pictures,
			( n ) =>
				sprintf(
					/* translators: %s: a number of posts. */
					__( 'Posts with pictures: %s', 'flaghoist-log-import' ),
					n
				),
		],
		[
			report.blob_count,
			( n ) =>
				sprintf(
					/* translators: %s: a number of files. */
					__( 'Picture files to copy: %s', 'flaghoist-log-import' ),
					n
				),
		],
		[
			report.link_cards,
			( n ) =>
				sprintf(
					/* translators: %s: a number of link cards. */
					__(
						'Link cards to build (one web request each, the slow part): %s',
						'flaghoist-log-import'
					),
					n
				),
		],
		[
			report.originals_count,
			( n ) =>
				sprintf(
					/* translators: %s: a number of posts. */
					__(
						'Other people’s posts to look up on their servers (public, read only): %s',
						'flaghoist-log-import'
					),
					n
				),
		],
		[
			report.requests,
			( n ) =>
				sprintf(
					/* translators: %s: a number of web requests. */
					__(
						'Web requests in all: about %s',
						'flaghoist-log-import'
					),
					n
				),
		],
	]
		.filter( ( [ count ] ) => Number( count ) > 0 )
		.map( ( [ count, line ] ) => line( formatNumber( count ) ) );

	return (
		<div className="flaghoist-log-import-report">
			{ !! report.handle && (
				<p>
					{ sprintf(
						/* translators: %s: the account handle the export belongs to, such as @name.bsky.social. */
						__( 'Export of %s', 'flaghoist-log-import' ),
						'@' + String( report.handle ).replace( /^@/, '' )
					) }
				</p>
			) }
			<p>
				{ sprintf(
					/* translators: 1: number of posts, 2: first day, 3: last day. */
					__(
						'The file has %1$s posts, from %2$s to %3$s.',
						'flaghoist-log-import'
					),
					formatNumber( total ),
					day( report.first ),
					day( report.last )
				) }
			</p>
			{ lines.length > 0 && (
				<ul className="flaghoist-log-import-list">
					{ lines.map( ( line ) => (
						<li key={ line }>{ line }</li>
					) ) }
				</ul>
			) }
			{ pages > 0 && (
				<p>
					{ sprintf(
						/* translators: 1: number of LinkedIn pages, 2: minutes. */
						__(
							'It will read about %1$s public LinkedIn pages, spaced out: roughly %2$s minutes.',
							'flaghoist-log-import'
						),
						formatNumber( pages ),
						formatNumber( Math.ceil( ( pages * 2 ) / 60 ) )
					) }
				</p>
			) }
			<p>
				{ __(
					'Nothing has been imported yet. The import can be stopped and continued at any time.',
					'flaghoist-log-import'
				) }
			</p>
			{ total > 0 && duplicates >= total && (
				<Notice status="info" isDismissible={ false }>
					{ __(
						'Nothing to import: everything in this file is already on the timeline.',
						'flaghoist-log-import'
					) }
				</Notice>
			) }
			{ skipped > 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: number of records. */
						_n(
							'%s record cannot be imported (no believable date, nothing to keep, or not readable): it will be listed in the report with its reason.',
							'%s records cannot be imported (no believable date, nothing to keep, or not readable): each will be listed in the report with its reason.',
							skipped,
							'flaghoist-log-import'
						),
						formatNumber( skipped )
					) }
				</Notice>
			) }
			{ report.notes?.length > 0 && (
				<>
					<h3 className="flaghoist-log-import-subtitle">
						{ __( 'Notes', 'flaghoist-log-import' ) }
					</h3>
					<ul className="flaghoist-log-import-list">
						{ report.notes.map( ( note, index ) => (
							<li key={ index }>{ String( note ) }</li>
						) ) }
					</ul>
				</>
			) }
		</div>
	);
}

/**
 * The running counts of an import.
 *
 * @param {Object} props
 * @param {Object} props.stats The job's counters.
 */
export function Counts( { stats = {} } ) {
	const count = ( key ) => formatNumber( stats[ key ] );
	return (
		<p className="flaghoist-log-import-counts">
			{ sprintf(
				/* translators: 1: imported, 2: already on the timeline, 3: skipped, 4: failed, 5: pictures (numbers). */
				__(
					'Imported %1$s · already on the timeline %2$s · skipped %3$s · failed %4$s · pictures %5$s',
					'flaghoist-log-import'
				),
				count( 'imported' ),
				count( 'duplicate' ),
				count( 'skipped' ),
				count( 'failed' ),
				count( 'pictures' )
			) }
			{ ( stats.updated > 0 || stats.edited > 0 ) && (
				<>
					<br />
					{ sprintf(
						/* translators: 1: entries whose text was updated, 2: entries left alone (numbers). */
						__(
							'Text updated %1$s · left alone (edited by hand?) %2$s',
							'flaghoist-log-import'
						),
						count( 'updated' ),
						count( 'edited' )
					) }
				</>
			) }
		</p>
	);
}

/**
 * A list of a finished import: the posts not imported (with why), or imported with a remark.
 *
 * @param {Object}  props
 * @param {string}  props.title    Heading.
 * @param {Array}   props.entries  [ { ref, text, kind? } ].
 * @param {boolean} props.withKind Whether to show failed or skipped.
 */
export function EntryList( { title, entries, withKind = false } ) {
	const items = useMemo(
		() =>
			entries.map( ( entry, index ) => ( {
				id: index,
				ref: String( entry?.ref ?? '' ),
				kind: String( entry?.kind ?? '' ),
				text: String( entry?.text ?? '' ),
			} ) ),
		[ entries ]
	);
	const fields = useMemo(
		() => [
			{
				id: 'ref',
				type: 'text',
				label: __( 'Post', 'flaghoist-log-import' ),
				enableGlobalSearch: true,
				enableHiding: false,
			},
			{
				id: 'kind',
				type: 'text',
				label: __( 'Outcome', 'flaghoist-log-import' ),
				elements: [
					{
						value: 'failed',
						label: __( 'Failed', 'flaghoist-log-import' ),
					},
					{
						value: 'skipped',
						label: __( 'Skipped', 'flaghoist-log-import' ),
					},
				],
				filterBy: { operators: [ 'is' ] },
			},
			{
				id: 'text',
				type: 'text',
				label: withKind
					? __( 'What happened', 'flaghoist-log-import' )
					: __( 'Remark', 'flaghoist-log-import' ),
				enableGlobalSearch: true,
				enableSorting: false,
			},
		],
		[ withKind ]
	);
	const [ view, setView ] = useState( {
		type: 'table',
		search: '',
		filters: [],
		page: 1,
		perPage: 20,
		titleField: 'ref',
		fields: withKind ? [ 'kind', 'text' ] : [ 'text' ],
		layout: {},
	} );
	const { data, paginationInfo } = useMemo(
		() => filterSortAndPaginate( items, view, fields ),
		[ items, view, fields ]
	);
	if ( ! entries.length ) {
		return null;
	}
	return (
		<section className="flaghoist-log-import-entries">
			<h3 className="flaghoist-log-import-subtitle">
				{ sprintf(
					/* translators: 1: list title, 2: how many entries. */
					_x(
						'%1$s (%2$s)',
						'list title and number of entries',
						'flaghoist-log-import'
					),
					title,
					formatNumber( entries.length )
				) }
			</h3>
			<DataViews
				data={ data }
				fields={ fields }
				view={ view }
				onChangeView={ setView }
				paginationInfo={ paginationInfo }
				defaultLayouts={ { table: {} } }
				getItemId={ ( item ) => String( item.id ) }
				searchLabel={ __( 'Search this list', 'flaghoist-log-import' ) }
			/>
		</section>
	);
}
