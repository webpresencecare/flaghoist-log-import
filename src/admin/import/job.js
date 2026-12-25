/**
 * One import: its dry run and Start while it waits; the progress bar while it runs, driving `jobs/<id>/run` step by
 * step (about 20 seconds each) until it ends, waiting out pauses, with Stop; then its report, the warning about its
 * files, and Delete.
 *
 * Leaving the page is safe: the import keeps its place, and Resume (in the list) continues it.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Modal,
	Notice,
	Spinner,
} from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import {
	useCallback,
	useEffect,
	useId,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';

import {
	API,
	CONFIG,
	Confirm,
	ENDED,
	FilesWarning,
	formatNumber,
	statusLabel,
} from './common';
import { Counts, DryRunReport, EntryList } from './report';

/**
 * Waits, unless Stop wakes it up first.
 *
 * @param {number} ms   Milliseconds.
 * @param {Object} wake Ref that receives the function that ends the wait early.
 * @return {Promise<void>} Resolves when the time is up or Stop is pressed.
 */
function wait( ms, wake ) {
	return new Promise( ( resolve ) => {
		const timer = window.setTimeout( resolve, ms );
		wake.current = () => {
			window.clearTimeout( timer );
			resolve();
		};
	} );
}

/**
 * The import panel.
 *
 * @param {Object}                                                        props
 * @param {string}                                                        props.id       Job id.
 * @param {?Object}                                                       props.initial  { job, report } from prepare.
 * @param {boolean}                                                       props.autoRun  Continue it at once.
 * @param {(id: string) => void}                                          props.onBusy   Says which import runs here ('' when none).
 * @param {() => void}                                                    props.onChange The import changed (reload the list).
 * @param {() => void}                                                    props.onClose  Back to the form.
 * @param {(status: ?string, message: string, actions: Object[]) => void} props.notify   Says something.
 */
export default function JobPanel( {
	id,
	initial = null,
	autoRun = false,
	onBusy,
	onChange,
	onClose,
	notify,
} ) {
	const [ job, setJob ] = useState( initial?.job || null );
	const [ report, setReport ] = useState( initial?.report || null );
	const [ summary, setSummary ] = useState( null );
	const [ running, setRunning ] = useState( false );
	const [ confirm, setConfirm ] = useState( '' );
	const [ loadError, setLoadError ] = useState( '' );
	const heading = useRef( null );
	const stopped = useRef( false );
	const wake = useRef( null );
	const driving = useRef( false );
	const progressId = useId();

	const status = summary?.status || job?.status || '';
	const ended = ENDED.includes( status );

	// The heading takes the focus, so keyboard and screen reader users land on the import.
	useEffect( () => {
		heading.current?.focus();
	}, [] );

	const stop = useCallback( () => {
		stopped.current = true;
		wake.current?.();
	}, [] );

	const drive = useCallback( async () => {
		if ( driving.current ) {
			return;
		}
		driving.current = true;
		stopped.current = false;
		setRunning( true );
		onBusy( id );
		notify( null, '' );
		speak( __( 'Importing…', 'flaghoist-log-import' ) );
		try {
			while ( ! stopped.current ) {
				const next = await apiFetch( {
					path: `${ API }/jobs/${ id }/run`,
					method: 'POST',
				} );
				setSummary( next );
				if ( ENDED.includes( next.status ) ) {
					speak( statusLabel( next.status ) );
					break;
				}
				if ( 'paused' === next.status ) {
					speak(
						__(
							'Paused: the service asked to slow down. It starts again by itself.',
							'flaghoist-log-import'
						)
					);
					await wait(
						Math.max( 3, next.retry_after || 0 ) * 1000,
						wake
					);
				}
			}
		} catch ( error ) {
			notify(
				'error',
				sprintf(
					/* translators: %s: why the step failed. */
					__(
						'The import stopped: %s It keeps its place: continue it later.',
						'flaghoist-log-import'
					),
					error.message
				)
			);
		} finally {
			driving.current = false;
			wake.current = null;
			setRunning( false );
			onBusy( '' );
			onChange();
		}
	}, [ id, notify, onBusy, onChange ] );

	// Load the import (when it was not just prepared), then continue it when asked to.
	useEffect( () => {
		let live = true;
		const load = async () => {
			try {
				const answer = await apiFetch( {
					path: `${ API }/jobs/${ id }`,
				} );
				if ( ! live ) {
					return;
				}
				setJob( answer.job );
				setSummary( answer.summary );
				if ( answer.report ) {
					setReport( answer.report );
				}
				if (
					autoRun &&
					[ 'running', 'paused' ].includes( answer.summary?.status )
				) {
					drive();
				}
			} catch ( error ) {
				if ( live ) {
					setLoadError( error.message );
				}
			}
		};
		if ( ! initial ) {
			load();
		}
		return () => {
			live = false;
			stop();
		};
		// Once per import: the panel is keyed by its id.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const cancel = async () => {
		const answer = await apiFetch( {
			path: `${ API }/jobs/${ id }/cancel`,
			method: 'POST',
		} );
		setConfirm( '' );
		setJob( answer.job );
		setSummary( answer.summary );
		notify(
			'success',
			sprintf(
				/* translators: %s: number of pictures removed. */
				__(
					'Import cancelled. Pictures it copied that nothing uses were removed: %s. What it imported stays on the timeline.',
					'flaghoist-log-import'
				),
				formatNumber( answer.removed_pictures )
			)
		);
		onChange();
	};

	const remove = async () => {
		await apiFetch( { path: `${ API }/jobs/${ id }`, method: 'DELETE' } );
		setConfirm( '' );
		notify(
			'success',
			__(
				'Import deleted, with its files. Its log posts stay.',
				'flaghoist-log-import'
			)
		);
		onChange();
		onClose();
	};

	const title = job
		? sprintf(
				/* translators: 1: source name, 2: account name. */
				__( '%1$s onto %2$s', 'flaghoist-log-import' ),
				job.source_label,
				job.account_label || '—'
			)
		: __( 'Import', 'flaghoist-log-import' );

	const total = summary?.total ?? job?.total ?? 0;
	const cursor = summary?.cursor ?? job?.cursor ?? 0;
	const pausedUntil = summary?.paused_until
		? dateI18n( getSettings().formats.time, summary.paused_until * 1000 )
		: '';

	let line = '';
	if ( running && 'paused' === status ) {
		line = sprintf(
			/* translators: %s: a time of day. */
			__(
				'Paused until %s: the service asked to slow down. It starts again by itself.',
				'flaghoist-log-import'
			),
			pausedUntil
		);
	} else if ( running ) {
		line = __(
			'Importing… You can leave this page: the import keeps its place, and Resume continues it.',
			'flaghoist-log-import'
		);
	} else if ( 'paused' === status ) {
		line = sprintf(
			/* translators: %s: a time of day. */
			__(
				'Paused until %s. Continue starts it again once that time has passed.',
				'flaghoist-log-import'
			),
			pausedUntil
		);
	} else if ( 'running' === status ) {
		line = __(
			'Stopped. Continue picks it up where it left off.',
			'flaghoist-log-import'
		);
	}

	const back = (
		<Button
			__next40pxDefaultSize
			variant="tertiary"
			onClick={ onClose }
			disabled={ running }
			accessibleWhenDisabled
		>
			{ __( 'New import', 'flaghoist-log-import' ) }
		</Button>
	);

	return (
		<Card className="flaghoist-log-import-card flaghoist-log-import-job">
			<CardHeader>
				<h2
					className="flaghoist-log-import-card-title"
					ref={ heading }
					tabIndex={ -1 }
				>
					{ title }
				</h2>
				<span className="flaghoist-log-import-status">
					{ statusLabel( status ) }
				</span>
			</CardHeader>
			<CardBody>
				{ loadError && (
					<Notice status="error" isDismissible={ false }>
						{ loadError }
					</Notice>
				) }
				{ ! job && ! loadError && <Spinner /> }

				{ job && 'ready' === status && report && ! running && (
					<>
						<DryRunReport report={ report } />
						<div className="flaghoist-log-import-buttons is-start">
							<Button
								__next40pxDefaultSize
								variant="primary"
								onClick={ drive }
							>
								{ __(
									'Import these posts',
									'flaghoist-log-import'
								) }
							</Button>
							<Button
								__next40pxDefaultSize
								variant="secondary"
								onClick={ () => setConfirm( 'cancel' ) }
							>
								{ __(
									'Cancel import',
									'flaghoist-log-import'
								) }
							</Button>
							{ back }
						</div>
					</>
				) }

				{ job &&
					( running ||
						[ 'running', 'paused' ].includes( status ) ) && (
						<div className="flaghoist-log-import-progress">
							<label htmlFor={ progressId }>
								{ sprintf(
									/* translators: 1: posts gone through, 2: posts in all (numbers). */
									__(
										'%1$s of %2$s posts gone through',
										'flaghoist-log-import'
									),
									formatNumber( cursor ),
									formatNumber( total )
								) }
							</label>
							<progress
								id={ progressId }
								max={ Math.max( 1, total ) }
								value={ Math.min(
									cursor,
									Math.max( 1, total )
								) }
							/>
							<Counts stats={ summary?.stats } />
							<p role="status">{ line }</p>
							{ summary?.pause_reason && 'paused' === status && (
								<p>{ summary.pause_reason }</p>
							) }
							<div className="flaghoist-log-import-buttons is-start">
								{ running ? (
									<Button
										__next40pxDefaultSize
										variant="secondary"
										onClick={ stop }
									>
										{ __( 'Stop', 'flaghoist-log-import' ) }
									</Button>
								) : (
									<>
										<Button
											__next40pxDefaultSize
											variant="primary"
											onClick={ drive }
										>
											{ __(
												'Continue',
												'flaghoist-log-import'
											) }
										</Button>
										<Button
											__next40pxDefaultSize
											variant="secondary"
											onClick={ () =>
												setConfirm( 'cancel' )
											}
										>
											{ __(
												'Cancel import',
												'flaghoist-log-import'
											) }
										</Button>
										{ back }
									</>
								) }
							</div>
						</div>
					) }

				{ job && ended && ! running && (
					<FinalReport
						summary={ summary }
						onDelete={ () => setConfirm( 'delete' ) }
						back={ back }
					/>
				) }
			</CardBody>

			{ 'cancel' === confirm && (
				<Modal
					title={ __(
						'Cancel this import?',
						'flaghoist-log-import'
					) }
					onRequestClose={ () => setConfirm( '' ) }
					className="flaghoist-log-import-modal"
				>
					<Confirm
						message={ __(
							'It stops for good, and the pictures it copied that nothing uses are removed. What it imported stays on the timeline; its files stay until you delete it.',
							'flaghoist-log-import'
						) }
						confirmLabel={ __(
							'Cancel import',
							'flaghoist-log-import'
						) }
						onConfirm={ cancel }
						onClose={ () => setConfirm( '' ) }
					/>
				</Modal>
			) }
			{ 'delete' === confirm && (
				<Modal
					title={ __(
						'Delete this import?',
						'flaghoist-log-import'
					) }
					onRequestClose={ () => setConfirm( '' ) }
					className="flaghoist-log-import-modal"
				>
					<Confirm
						message={ __(
							'Its files are deleted: the export you uploaded (a file given by its path on the server stays) and its working files, with its report. The posts it imported stay on the timeline.',
							'flaghoist-log-import'
						) }
						confirmLabel={ __( 'Delete', 'flaghoist-log-import' ) }
						isDestructive
						onConfirm={ remove }
						onClose={ () => setConfirm( '' ) }
					/>
				</Modal>
			) }
		</Card>
	);
}

/**
 * The report of an ended import: its counts, why it stopped, every post not imported and every remark, the warning
 * about its files, and what to do next.
 *
 * @param {Object}     props
 * @param {?Object}    props.summary  The summary.
 * @param {() => void} props.onDelete Asks to delete the import.
 * @param {Object}     props.back     The New import button.
 */
function FinalReport( { summary, onDelete, back } ) {
	if ( ! summary ) {
		return <Spinner />;
	}
	return (
		<div className="flaghoist-log-import-final">
			{ summary.error && (
				<Notice status="error" isDismissible={ false }>
					{ summary.error }
				</Notice>
			) }
			<Counts stats={ summary.stats } />
			<EntryList
				key="problems"
				title={ __( 'Not imported', 'flaghoist-log-import' ) }
				entries={ summary.problems || [] }
				withKind
			/>
			<EntryList
				key="notes"
				title={ __(
					'Imported, with a remark',
					'flaghoist-log-import'
				) }
				entries={ summary.notes || [] }
			/>
			<FilesWarning />
			<div className="flaghoist-log-import-buttons is-start">
				<Button
					__next40pxDefaultSize
					variant="primary"
					href={ CONFIG.entriesUrl }
				>
					{ __( 'Review the log posts', 'flaghoist-log-import' ) }
				</Button>
				{ CONFIG.wallUrl && (
					<Button
						__next40pxDefaultSize
						variant="secondary"
						href={ CONFIG.wallUrl }
					>
						{ __( 'View the timeline', 'flaghoist-log-import' ) }
					</Button>
				) }
				<Button
					__next40pxDefaultSize
					variant="secondary"
					isDestructive
					onClick={ onDelete }
				>
					{ __( 'Delete this import', 'flaghoist-log-import' ) }
				</Button>
				{ back }
			</div>
		</div>
	);
}
