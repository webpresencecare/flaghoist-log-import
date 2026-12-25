/**
 * Flaghoist Log's Import screen: the warning about the files imports keep (whenever there are imports), the start
 * form or the open import, and the list of imports. Everything goes through the plugin's REST routes (Rest); the open
 * import is kept in the address (`&job=<id>`), so a reload comes back to it.
 */
import apiFetch from '@wordpress/api-fetch';
import { Spinner } from '@wordpress/components';
import {
	createRoot,
	useCallback,
	useEffect,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { API, FilesWarning, useNotice } from './common';
import StartForm from './form';
import JobPanel from './job';
import JobsList from './jobs';
import './screen.scss';

/**
 * Puts the open import in the address, or takes it out.
 *
 * @param {string} id Job id ('' for none).
 */
function remember( id ) {
	const url = new URL( window.location.href );
	if ( id ) {
		url.searchParams.set( 'job', id );
	} else {
		url.searchParams.delete( 'job' );
	}
	window.history.replaceState( null, '', url );
}

function App() {
	const [ notice, notify ] = useNotice();
	const [ form, setForm ] = useState( null );
	const [ jobs, setJobs ] = useState( null );
	const [ open, setOpen ] = useState( () => {
		const id = new URL( window.location.href ).searchParams.get( 'job' );
		return /^[a-f0-9]{16}$/.test( id || '' )
			? { id, autoRun: false, initial: null, opened: 0 }
			: null;
	} );
	const [ busyId, setBusyId ] = useState( '' );

	const loadJobs = useCallback( async () => {
		try {
			setJobs( await apiFetch( { path: `${ API }/jobs` } ) );
		} catch ( error ) {
			setJobs( [] );
			notify( 'error', error.message );
		}
	}, [ notify ] );

	useEffect( () => {
		Promise.all( [
			apiFetch( { path: `${ API }/sources` } ),
			apiFetch( { path: `${ API }/accounts` } ),
		] )
			.then( ( [ sources, accounts ] ) =>
				setForm( { sources, accounts } )
			)
			.catch( ( error ) => notify( 'error', error.message ) );
		loadJobs();
	}, [ loadJobs, notify ] );

	const openJob = useCallback( ( id, autoRun = false, initial = null ) => {
		// A new key each time: Resume on the import already open starts it again.
		setOpen( { id, autoRun, initial, opened: Date.now() } );
		remember( id );
	}, [] );
	const close = useCallback( () => {
		setOpen( null );
		remember( '' );
	}, [] );
	const gone = useCallback(
		( id ) => {
			if ( open?.id === id ) {
				close();
			}
		},
		[ open, close ]
	);

	let main = <Spinner />;
	if ( open ) {
		main = (
			<JobPanel
				key={ `${ open.id }-${ open.opened }` }
				id={ open.id }
				initial={ open.initial }
				autoRun={ open.autoRun }
				onBusy={ setBusyId }
				onChange={ loadJobs }
				onClose={ close }
				notify={ notify }
			/>
		);
	} else if ( form ) {
		main = (
			<StartForm
				sources={ form.sources }
				accounts={ form.accounts }
				notify={ notify }
				onPrepared={ ( answer ) => {
					openJob( answer.job.id, false, answer );
					loadJobs();
				} }
			/>
		);
	}

	return (
		<div className="flaghoist-log-import-screen">
			{ notice }
			{ jobs?.length > 0 && (
				<FilesWarning
					size={ jobs.reduce( ( sum, job ) => sum + job.size, 0 ) }
				/>
			) }
			{ main }
			{ ( null === jobs || jobs.length > 0 ) && (
				<JobsList
					key="jobs"
					jobs={ jobs }
					busyId={ busyId }
					onOpen={ ( id, autoRun ) => {
						if ( busyId ) {
							notify(
								'info',
								__(
									'Stop the import under way first.',
									'flaghoist-log-import'
								)
							);
							return;
						}
						openJob( id, autoRun );
					} }
					onGone={ gone }
					onChange={ loadJobs }
					notify={ notify }
				/>
			) }
		</div>
	);
}

const root = document.getElementById( 'flaghoist-log-import-import' );
if ( root ) {
	createRoot( root ).render( <App /> );
}
