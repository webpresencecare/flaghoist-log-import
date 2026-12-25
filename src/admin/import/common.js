/**
 * What the Import screen's parts share: configuration, REST namespace, statuses, numbers and sizes in the reader's
 * language, a notice screen readers also hear, a confirmation, and the warning about the files an import keeps.
 */
import { Button, Notice } from '@wordpress/components';
import { useCallback, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';

/** The screen's configuration (Admin::config()). */
export const CONFIG = window.flaghoistLogImport || {};

/** The REST namespace. */
export const API = '/flaghoist-log-import/v1';

/** Statuses of an import that has ended, and of one that has not. */
export const ENDED = [ 'done', 'failed', 'cancelled' ];
export const UNFINISHED = [ 'ready', 'running', 'paused' ];

/** Statuses in words. */
export const STATUSES = [
	{
		value: 'ready',
		label: __( 'Ready (not started)', 'flaghoist-log-import' ),
	},
	{ value: 'running', label: __( 'Under way', 'flaghoist-log-import' ) },
	{ value: 'paused', label: __( 'Paused', 'flaghoist-log-import' ) },
	{ value: 'done', label: __( 'Finished', 'flaghoist-log-import' ) },
	{
		value: 'failed',
		label: __( 'Stopped by an error', 'flaghoist-log-import' ),
	},
	{ value: 'cancelled', label: __( 'Cancelled', 'flaghoist-log-import' ) },
];

/**
 * A status in words.
 *
 * @param {string} status Status key.
 * @return {string} Label.
 */
export function statusLabel( status ) {
	return STATUSES.find( ( item ) => item.value === status )?.label || status;
}

const LOCALE = document.documentElement.lang || undefined;

/**
 * Intl.NumberFormat in the page's language (the browser's when that one is unknown).
 *
 * @param {Object} options Intl options.
 * @return {Intl.NumberFormat} Formatter.
 */
function numberFormat( options = {} ) {
	try {
		return new Intl.NumberFormat( LOCALE, options );
	} catch {
		return new Intl.NumberFormat( undefined, options );
	}
}

/**
 * A count in the page's language.
 *
 * @param {number} value Number.
 * @return {string} Formatted.
 */
export function formatNumber( value ) {
	return numberFormat().format( Number( value ) || 0 );
}

/**
 * A size in bytes, in the page's language (1,024 bytes to the kilobyte, as WordPress counts).
 *
 * @param {number} bytes Bytes.
 * @return {string} Formatted.
 */
export function formatBytes( bytes ) {
	const units = [ 'byte', 'kilobyte', 'megabyte', 'gigabyte' ];
	let value = Number( bytes ) || 0;
	let unit = 0;
	while ( value >= 1024 && unit < units.length - 1 ) {
		value /= 1024;
		unit++;
	}
	return numberFormat( {
		style: 'unit',
		unit: units[ unit ],
		unitDisplay: 'short',
		maximumFractionDigits: unit ? 1 : 0,
	} ).format( value );
}

/**
 * A notice line that screen readers also hear.
 *
 * @return {Array} [ notice element, notify( status, message, actions ) ].
 */
export function useNotice() {
	const [ notice, setNotice ] = useState( null );
	const notify = useCallback( ( status, message, actions = [] ) => {
		setNotice( message ? { status, message, actions } : null );
		if ( message ) {
			speak( message, 'error' === status ? 'assertive' : 'polite' );
		}
	}, [] );
	const element = notice ? (
		<Notice
			status={ notice.status }
			actions={ notice.actions }
			onRemove={ () => setNotice( null ) }
			className="flaghoist-log-import-notice"
		>
			{ notice.message }
		</Notice>
	) : null;
	return [ element, notify ];
}

/**
 * The inside of a confirmation dialog: a question, Back and the action. Says why when the server refuses.
 *
 * @param {Object}              props
 * @param {string}              props.message       The question.
 * @param {string}              props.confirmLabel  The action's button.
 * @param {boolean}             props.isDestructive Whether the action deletes something.
 * @param {() => Promise<void>} props.onConfirm     Does it; throws on error.
 * @param {() => void}          props.onClose       Closes the dialog.
 */
export function Confirm( {
	message,
	confirmLabel,
	isDestructive = false,
	onConfirm,
	onClose,
} ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const confirm = async () => {
		setBusy( true );
		try {
			await onConfirm();
		} catch ( requestError ) {
			setBusy( false );
			setError( requestError.message );
			speak( requestError.message, 'assertive' );
		}
	};
	return (
		<div className="flaghoist-log-import-confirm">
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<p>{ message }</p>
			<div className="flaghoist-log-import-buttons">
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onClose }
				>
					{ __( 'Back', 'flaghoist-log-import' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="primary"
					isDestructive={ isDestructive }
					isBusy={ busy }
					disabled={ busy }
					accessibleWhenDisabled
					onClick={ confirm }
				>
					{ confirmLabel }
				</Button>
			</div>
		</div>
	);
}

/**
 * The warning about what imports keep: shown whenever imports exist, and in a finished
 * import's report.
 *
 * @param {Object} props
 * @param {number} props.size Bytes the imports' files take (0: not said).
 */
export function FilesWarning( { size = 0 } ) {
	return (
		<Notice
			status="warning"
			isDismissible={ false }
			className="flaghoist-log-import-notice flaghoist-log-import-warning"
		>
			<p>
				{ __(
					'Each import keeps its files in the uploads folder until you delete it: the export you uploaded and its working files (what it read and fetched). They hold private data, and the web server can serve them to anyone who guesses their address.',
					'flaghoist-log-import'
				) }
			</p>
			<p>
				{ size > 0
					? sprintf(
							/* translators: %s: a size, such as 12 MB. */
							__(
								'Delete each import once you have checked what it brought onto the timeline (%s to free). The log posts stay.',
								'flaghoist-log-import'
							),
							formatBytes( size )
						)
					: __(
							'Delete each import once you have checked what it brought onto the timeline. The log posts stay.',
							'flaghoist-log-import'
						) }
			</p>
		</Notice>
	);
}
