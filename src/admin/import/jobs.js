/**
 * The imports of this site (DataViews): source, account, status, progress, imported, prepared, size of their files.
 * Actions: Resume (or View report), Cancel import and Delete, both asked first.
 */
import apiFetch from '@wordpress/api-fetch';
import { Card, CardBody, CardHeader } from '@wordpress/components';
import { DataViews, filterSortAndPaginate } from '@wordpress/dataviews/wp';
import { dateI18n, getSettings } from '@wordpress/date';
import { useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import {
	API,
	Confirm,
	ENDED,
	STATUSES,
	UNFINISHED,
	formatBytes,
	formatNumber,
} from './common';

/**
 * The list.
 *
 * @param {Object}                                                        props
 * @param {?Array}                                                        props.jobs     Imports (null while loading).
 * @param {string}                                                        props.busyId   The import running in this tab.
 * @param {(id: string, autoRun: boolean) => void}                        props.onOpen   Opens an import.
 * @param {(id: string) => void}                                          props.onGone   An import was deleted.
 * @param {() => Promise<void>}                                           props.onChange Reloads the list.
 * @param {(status: ?string, message: string, actions: Object[]) => void} props.notify   Says something.
 */
export default function JobsList( {
	jobs,
	busyId,
	onOpen,
	onGone,
	onChange,
	notify,
} ) {
	const items = useMemo( () => jobs ?? [], [ jobs ] );
	const fields = useMemo( () => {
		const unique = ( key, label ) => [
			...new Map(
				items.map( ( job ) => [
					job[ key ],
					{ value: job[ key ], label: job[ label ] || '—' },
				] )
			).values(),
		];
		return [
			{
				id: 'source',
				type: 'text',
				label: __( 'From', 'flaghoist-log-import' ),
				elements: unique( 'source', 'source_label' ),
				filterBy: { operators: [ 'is' ] },
				enableHiding: false,
				render: ( { item } ) => (
					<>
						{ item.source_label }
						{ item.file && (
							<span className="flaghoist-log-import-file-name">
								{ item.file }
							</span>
						) }
					</>
				),
			},
			{
				id: 'account_id',
				type: 'integer',
				label: __( 'Onto', 'flaghoist-log-import' ),
				elements: unique( 'account_id', 'account_label' ),
				filterBy: { operators: [ 'is' ] },
			},
			{
				id: 'status',
				type: 'text',
				label: __( 'Status', 'flaghoist-log-import' ),
				elements: STATUSES,
				filterBy: { operators: [ 'is', 'isNot' ] },
			},
			{
				id: 'progress',
				type: 'number',
				label: __( 'Progress', 'flaghoist-log-import' ),
				getValue: ( { item } ) =>
					item.total ? item.cursor / item.total : 0,
				render: ( { item } ) =>
					sprintf(
						/* translators: 1: posts gone through, 2: posts in all (numbers). */
						__( '%1$s of %2$s', 'flaghoist-log-import' ),
						formatNumber( item.cursor ),
						formatNumber( item.total )
					),
				filterBy: false,
			},
			{
				id: 'imported',
				type: 'integer',
				label: __( 'Imported', 'flaghoist-log-import' ),
				render: ( { item } ) => formatNumber( item.imported ),
				filterBy: false,
			},
			{
				id: 'created',
				type: 'datetime',
				label: __( 'Prepared', 'flaghoist-log-import' ),
				render: ( { item } ) =>
					dateI18n( getSettings().formats.datetime, item.created ),
				filterBy: false,
			},
			{
				id: 'size',
				type: 'integer',
				label: __( 'Files', 'flaghoist-log-import' ),
				render: ( { item } ) => formatBytes( item.size ),
				filterBy: false,
			},
		];
	}, [ items ] );

	const actions = useMemo(
		() => [
			{
				id: 'resume',
				label: __( 'Resume', 'flaghoist-log-import' ),
				isPrimary: true,
				isEligible: ( item ) =>
					UNFINISHED.includes( item.status ) && item.id !== busyId,
				callback: ( [ item ] ) => onOpen( item.id, true ),
			},
			{
				id: 'report',
				label: __( 'View report', 'flaghoist-log-import' ),
				isPrimary: true,
				isEligible: ( item ) => ENDED.includes( item.status ),
				callback: ( [ item ] ) => onOpen( item.id, false ),
			},
			{
				id: 'cancel',
				label: __( 'Cancel import', 'flaghoist-log-import' ),
				modalHeader: __(
					'Cancel this import?',
					'flaghoist-log-import'
				),
				isEligible: ( item ) =>
					UNFINISHED.includes( item.status ) && item.id !== busyId,
				RenderModal: ( { items: [ item ], closeModal } ) => (
					<Confirm
						message={ __(
							'It stops for good, and the pictures it copied that nothing uses are removed. What it imported stays on the timeline; its files stay until you delete it.',
							'flaghoist-log-import'
						) }
						confirmLabel={ __(
							'Cancel import',
							'flaghoist-log-import'
						) }
						onClose={ closeModal }
						onConfirm={ async () => {
							await apiFetch( {
								path: `${ API }/jobs/${ item.id }/cancel`,
								method: 'POST',
							} );
							closeModal();
							notify(
								'success',
								__(
									'Import cancelled. What it imported stays on the timeline.',
									'flaghoist-log-import'
								)
							);
							await onChange();
						} }
					/>
				),
			},
			{
				id: 'delete',
				label: __( 'Delete', 'flaghoist-log-import' ),
				isDestructive: true,
				modalHeader: __(
					'Delete this import?',
					'flaghoist-log-import'
				),
				isEligible: ( item ) => item.id !== busyId,
				RenderModal: ( { items: [ item ], closeModal } ) => (
					<Confirm
						message={ sprintf(
							/* translators: %s: number of posts imported. */
							__(
								'Its files are deleted: the export you uploaded (a file given by its path on the server stays) and its working files, with its report. The %s posts it imported stay on the timeline.',
								'flaghoist-log-import'
							),
							formatNumber( item.imported )
						) }
						confirmLabel={ __( 'Delete', 'flaghoist-log-import' ) }
						isDestructive
						onClose={ closeModal }
						onConfirm={ async () => {
							await apiFetch( {
								path: `${ API }/jobs/${ item.id }`,
								method: 'DELETE',
							} );
							closeModal();
							notify(
								'success',
								__(
									'Import deleted, with its files. Its log posts stay.',
									'flaghoist-log-import'
								)
							);
							onGone( item.id );
							await onChange();
						} }
					/>
				),
			},
		],
		[ busyId, notify, onChange, onGone, onOpen ]
	);

	const [ view, setView ] = useState( {
		type: 'table',
		search: '',
		filters: [],
		page: 1,
		perPage: 20,
		sort: { field: 'created', direction: 'desc' },
		titleField: 'source',
		fields: [
			'account_id',
			'status',
			'progress',
			'imported',
			'created',
			'size',
		],
		layout: {},
	} );
	const { data, paginationInfo } = useMemo(
		() => filterSortAndPaginate( items, view, fields ),
		[ items, view, fields ]
	);

	return (
		<Card className="flaghoist-log-import-card">
			<CardHeader>
				<h2 className="flaghoist-log-import-card-title">
					{ __( 'Imports', 'flaghoist-log-import' ) }
				</h2>
			</CardHeader>
			<CardBody className="flaghoist-log-import-table">
				<DataViews
					data={ data }
					fields={ fields }
					view={ view }
					onChangeView={ setView }
					actions={ actions }
					paginationInfo={ paginationInfo }
					defaultLayouts={ { table: {} } }
					getItemId={ ( item ) => item.id }
					isLoading={ null === jobs }
					search={ false }
					empty={
						<p>
							{ __( 'No import yet.', 'flaghoist-log-import' ) }
						</p>
					}
				/>
			</CardBody>
		</Card>
	);
}
