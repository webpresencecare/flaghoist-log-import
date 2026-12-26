/**
 * The start form (DataForm): the account, the source (only those its network takes), the export (an upload, or a
 * path on this server where the source allows it) and the options that apply to the source. Sends it to `jobs`
 * (POST, multipart): nothing is imported, the answer is the dry run.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	FormFileUpload,
	Notice,
	TextControl,
} from '@wordpress/components';
import { DataForm, useFormValidity } from '@wordpress/dataviews/wp';
import { useId, useMemo, useState } from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';

import { API, CONFIG, formatBytes } from './common';

/**
 * Whether a source may be given by its path on the server: the source allows it, and so does this person (network
 * administrators only, on a network: Sources::may_use_paths()).
 *
 * @param {?Object} source Source.
 * @return {boolean} Whether the path choice shows.
 */
const takesPath = ( source ) => !! CONFIG.mayUsePaths && !! source?.path;

const OPTION_FIELDS = [
	'reposts',
	'link_cards',
	'linkedin_pages',
	'timezone',
	'before',
	'page',
	'update_text',
	'include_direct',
];

/**
 * The export file: a button that opens the file picker, the chosen file, the server's limit.
 *
 * @param {Object}                  props
 * @param {Object}                  props.data     The form's values.
 * @param {Object}                  props.field    The field.
 * @param {(edits: Object) => void} props.onChange Receives the change.
 * @param {?Object}                 props.source   The chosen source.
 */
function FileEdit( { data, field, onChange, source } ) {
	const id = useId();
	const accept = ( source?.extensions || [] )
		.map( ( extension ) => `.${ extension }` )
		.join( ',' );
	const tooBig = data.file && data.file.size > CONFIG.maxUpload;
	const limit = formatBytes( CONFIG.maxUpload );
	return (
		<fieldset className="flaghoist-log-import-file">
			<legend className="flaghoist-log-import-label">
				{ field.label }
			</legend>
			<div className="flaghoist-log-import-row">
				<FormFileUpload
					__next40pxDefaultSize
					variant="secondary"
					accept={ accept }
					aria-describedby={ `${ id }-chosen ${ id }-help` }
					onChange={ ( event ) =>
						onChange( {
							file: event.currentTarget.files?.[ 0 ] || null,
						} )
					}
				>
					{
						/* translators: Button that opens the browser's file window, to choose the file to import. */
						__( 'Choose a file', 'flaghoist-log-import' )
					}
				</FormFileUpload>
				<span id={ `${ id }-chosen` } aria-live="polite">
					{ data.file
						? sprintf(
								/* translators: 1: file name, 2: its size, such as 3 MB. */
								_x(
									'%1$s (%2$s)',
									'file and size',
									'flaghoist-log-import'
								),
								data.file.name,
								formatBytes( data.file.size )
							)
						: __( 'No file chosen.', 'flaghoist-log-import' ) }
				</span>
			</div>
			{ tooBig && (
				<Notice status="error" isDismissible={ false }>
					{ takesPath( source )
						? sprintf(
								/* translators: %s: the server's upload limit, such as 64 MB. */
								__(
									'That file is larger than this server accepts (%s): copy it to the server and give its path instead, or use the command line.',
									'flaghoist-log-import'
								),
								limit
							)
						: sprintf(
								/* translators: %s: the server's upload limit, such as 64 MB. */
								__(
									'That file is larger than this server accepts (%s): use the command line.',
									'flaghoist-log-import'
								),
								limit
							) }
				</Notice>
			) }
			<p id={ `${ id }-help` } className="flaghoist-log-import-help">
				{ sprintf(
					/* translators: %s: the server's upload limit, such as 64 MB. */
					__( 'Up to %s on this server.', 'flaghoist-log-import' ),
					limit
				) }
			</p>
		</fieldset>
	);
}

/**
 * A day, typed with the browser's date picker.
 *
 * @param {Object}                  props
 * @param {Object}                  props.data     The form's values.
 * @param {Object}                  props.field    The field.
 * @param {(edits: Object) => void} props.onChange Receives the change.
 */
function DayEdit( { data, field, onChange } ) {
	return (
		<TextControl
			__next40pxDefaultSize
			type="date"
			label={ field.label }
			help={ field.description }
			value={ data[ field.id ] }
			onChange={ ( value ) => onChange( { [ field.id ]: value } ) }
		/>
	);
}

/**
 * The start form.
 *
 * @param {Object}                                                        props
 * @param {Array}                                                         props.sources    Sources (GET sources).
 * @param {Array}                                                         props.accounts   Accounts (GET accounts).
 * @param {(answer: Object) => void}                                      props.onPrepared Receives { job, report }.
 * @param {(status: ?string, message: string, actions: Object[]) => void} props.notify     Says something.
 */
export default function StartForm( { sources, accounts, onPrepared, notify } ) {
	const [ data, setData ] = useState( {
		account_id: 0,
		source: '',
		where: 'upload',
		file: null,
		path: '',
		reposts: true,
		link_cards: true,
		linkedin_pages: true,
		timezone: CONFIG.siteTimezone || '',
		before: '',
		page: '',
		update_text: false,
		include_direct: false,
	} );
	const [ busy, setBusy ] = useState( false );

	const byKey = useMemo(
		() =>
			Object.fromEntries(
				sources.map( ( source ) => [ source.key, source ] )
			),
		[ sources ]
	);
	const account = accounts.find( ( item ) => item.id === data.account_id );
	const source = byKey[ data.source ] || null;
	const usePath = takesPath( source ) && 'path' === data.where;
	const takes = ( item, option ) =>
		!! byKey[ item.source ]?.options?.includes( option );

	const fields = useMemo( () => {
		const sourceOptions = ( account?.sources || [] )
			.filter( ( key ) => byKey[ key ] )
			.map( ( key ) => ( { value: key, label: byKey[ key ].label } ) );
		const flag = ( id, label ) => ( {
			id,
			type: 'boolean',
			label,
			isVisible: ( item ) => takes( item, id ),
		} );
		return [
			{
				id: 'account_id',
				type: 'integer',
				label: __( 'Import onto', 'flaghoist-log-import' ),
				description: __(
					'The account the posts belong to. Only the accounts whose network suits an export are listed; retired accounts are fine.',
					'flaghoist-log-import'
				),
				elements: accounts.map( ( item ) => ( {
					value: item.id,
					label: item.label,
				} ) ),
				getValue: ( { item } ) => item.account_id || '',
				setValue: ( { item, value } ) => {
					const id = Number( value ) || 0;
					const keys = (
						accounts.find( ( entry ) => entry.id === id )
							?.sources || []
					).filter( ( key ) => byKey[ key ] );
					let next = keys.includes( item.source ) ? item.source : '';
					if ( ! next && 1 === keys.length ) {
						next = keys[ 0 ];
					}
					return { account_id: id, source: next };
				},
				isValid: { required: true },
			},
			{
				id: 'source',
				type: 'text',
				label: __( 'Import from', 'flaghoist-log-import' ),
				description: source
					? sprintf(
							/* translators: 1: what the source imports, 2: which file to give. */
							__(
								'What it imports: %1$s. The file: %2$s.',
								'flaghoist-log-import'
							),
							source.what,
							source.file_help
						)
					: __(
							'Choose the account first: the sources its network takes are listed.',
							'flaghoist-log-import'
						),
				elements: sourceOptions,
				isDisabled: () => ! sourceOptions.length,
				isValid: { required: true },
			},
			{
				id: 'where',
				type: 'text',
				Edit: 'radio',
				label: __( 'The export', 'flaghoist-log-import' ),
				elements: [
					{
						value: 'upload',
						label: __(
							'Upload it from this computer',
							'flaghoist-log-import'
						),
					},
					{
						value: 'path',
						label: __(
							'It is already on this server (for an archive too large to upload)',
							'flaghoist-log-import'
						),
					},
				],
				isVisible: ( item ) => takesPath( byKey[ item.source ] ),
			},
			{
				id: 'file',
				label: __( 'Export file', 'flaghoist-log-import' ),
				Edit: ( props ) => (
					<FileEdit
						{ ...props }
						source={ byKey[ props.data.source ] }
					/>
				),
				isVisible: ( item ) =>
					!! item.source &&
					! (
						takesPath( byKey[ item.source ] ) &&
						'path' === item.where
					),
			},
			{
				id: 'path',
				type: 'text',
				label: __( 'Path on this server', 'flaghoist-log-import' ),
				placeholder: '/path/to/the/export',
				description: __(
					'A folder, a .zip or a file, inside the folder that holds WordPress’s folder, or inside the uploads folder. Nothing given by its path is ever deleted by the importer.',
					'flaghoist-log-import'
				),
				isVisible: ( item ) =>
					takesPath( byKey[ item.source ] ) && 'path' === item.where,
				isValid: { maxLength: 4096 },
			},
			flag(
				'reposts',
				__(
					'Include the posts I reposted or boosted (each shows the original post)',
					'flaghoist-log-import'
				)
			),
			flag(
				'link_cards',
				__(
					'Build a link card for the address each post shared (one web request each, and the Wayback Machine for pages that are gone: the slow part)',
					'flaghoist-log-import'
				)
			),
			flag(
				'linkedin_pages',
				__(
					'Read LinkedIn’s public pages (copies of the posts I answered or reposted, my own posts’ pictures, the real addresses behind lnkd.in links); without it, only the export’s data',
					'flaghoist-log-import'
				)
			),
			{
				id: 'timezone',
				type: 'text',
				label: __(
					'Time zone of the browser that collected the file',
					'flaghoist-log-import'
				),
				description: __(
					'Used only when the file does not record one.',
					'flaghoist-log-import'
				),
				elements: [
					{
						value: '',
						label: __(
							'The site’s time zone',
							'flaghoist-log-import'
						),
					},
					...( CONFIG.timezones || [] ).map( ( zone ) => ( {
						value: zone,
						label: zone,
					} ) ),
				],
				isVisible: ( item ) => takes( item, 'timezone' ),
			},
			{
				id: 'before',
				type: 'text',
				label: __(
					'Only what was posted before',
					'flaghoist-log-import'
				),
				description: __(
					'Optional. For example, to copy a renamed Page’s old posts onto an account kept under its old name.',
					'flaghoist-log-import'
				),
				Edit: DayEdit,
				isVisible: ( item ) => takes( item, 'before' ),
			},
			{
				id: 'page',
				type: 'text',
				label: __( 'Page name', 'flaghoist-log-import' ),
				description: __(
					'Optional: the Page’s name as the file writes it, when it cannot be read from the file.',
					'flaghoist-log-import'
				),
				isVisible: ( item ) => takes( item, 'page' ),
				isValid: { maxLength: 200 },
			},
			flag(
				'update_text',
				__(
					'Update the text of entries already on the timeline (when this file has the full texts that an earlier file had cut); an entry edited by hand is left alone',
					'flaghoist-log-import'
				)
			),
			flag(
				'include_direct',
				__(
					'Also import my direct messages (posts only the people they mention could see), as private entries',
					'flaghoist-log-import'
				)
			),
		];
		// takes() only reads byKey.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ accounts, account, byKey, source ] );

	const form = useMemo(
		() => ( {
			layout: { type: 'regular' },
			fields: [
				'account_id',
				'source',
				'where',
				'file',
				'path',
				...OPTION_FIELDS,
			],
		} ),
		[]
	);
	const { validity, isValid } = useFormValidity( data, fields, form );
	const hasExport = usePath
		? '' !== data.path.trim()
		: !! data.file && data.file.size <= CONFIG.maxUpload;
	const ready = isValid && !! source && hasExport;

	const submit = async ( event ) => {
		event.preventDefault();
		if ( ! ready || busy ) {
			return;
		}
		const body = new window.FormData();
		body.append( 'account_id', String( data.account_id ) );
		body.append( 'source', data.source );
		if ( usePath ) {
			body.append( 'path', data.path.trim() );
		} else {
			body.append( 'export', data.file, data.file.name );
		}
		for ( const name of source.options || [] ) {
			let value = data[ name ];
			if ( 'boolean' === typeof value ) {
				value = value ? '1' : '0';
			}
			body.append( name, value );
		}
		setBusy( true );
		notify(
			'info',
			__(
				'Reading the file… A large export takes a while.',
				'flaghoist-log-import'
			)
		);
		try {
			const answer = await apiFetch( {
				path: `${ API }/jobs`,
				method: 'POST',
				body,
			} );
			notify( null, '' );
			onPrepared( answer );
		} catch ( error ) {
			setBusy( false );
			notify( 'error', error.message );
		}
	};

	if ( ! accounts.length ) {
		return (
			<Notice
				status="info"
				isDismissible={ false }
				className="flaghoist-log-import-notice"
				actions={
					CONFIG.accountsUrl
						? [
								{
									label: __(
										'Networks and accounts',
										'flaghoist-log-import'
									),
									url: CONFIG.accountsUrl,
								},
							]
						: []
				}
			>
				{ __(
					'First add the account the posts belong to, in Flaghoist Log’s Networks and accounts: on a network whose protocol matches the export, or, for X / Twitter, on a network whose protocol is “Other”. An account you no longer use can be added as retired.',
					'flaghoist-log-import'
				) }
			</Notice>
		);
	}

	return (
		<Card className="flaghoist-log-import-card">
			<CardHeader>
				<h2 className="flaghoist-log-import-card-title">
					{ __( 'New import', 'flaghoist-log-import' ) }
				</h2>
			</CardHeader>
			<CardBody>
				<p>
					{ __(
						'Brings the posts you made on a platform onto the timeline, from the export file the platform gives you. Nothing is imported until you have read what it would do, and nothing is ever imported twice.',
						'flaghoist-log-import'
					) }
				</p>
				<form onSubmit={ submit } noValidate>
					<DataForm
						data={ data }
						fields={ fields }
						form={ form }
						validity={ validity }
						onChange={ ( edits ) =>
							setData( ( current ) => ( {
								...current,
								...edits,
							} ) )
						}
					/>
					<div className="flaghoist-log-import-buttons is-start">
						<Button
							__next40pxDefaultSize
							variant="primary"
							type="submit"
							isBusy={ busy }
							disabled={ busy || ! ready }
							accessibleWhenDisabled
						>
							{ __(
								'Read the file and show what it would do',
								'flaghoist-log-import'
							) }
						</Button>
					</div>
				</form>
			</CardBody>
		</Card>
	);
}
