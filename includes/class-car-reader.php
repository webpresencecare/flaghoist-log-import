<?php
/**
 * Reads a Bluesky account export: a CAR (Content Addressable aRchive) v1 file holding the account's repository, as
 * `repo.car` from Settings, Privacy and security, Export my data (or `com.atproto.sync.getRepo`).
 *
 * It walks the repository's Merkle Search Tree from the signed commit, so every record comes with its real collection
 * and record key (`app.bsky.feed.post` / `3kabc...`): the key is what makes a post's `at://` address and its bsky.app
 * link. Blocks are indexed by CID with their offset only (the file is streamed, not loaded), and each record is decoded
 * when asked for, so a large export needs little memory. A job indexes the file once, when it is prepared, and keeps
 * each record's position; later steps open the file without indexing it and read a record at its position, checked
 * against its CID.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

use Generator;
use UnexpectedValueException;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// This class streams a local export file (it can be hundreds of MB): WP_Filesystem cannot stream or seek, so the PHP
// file functions are used on purpose.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose

/**
 * CAR v1 and MST reader.
 */
final class Car_Reader {

	/** Largest single block accepted (the protocol limits a record to 1 MB; commit and tree nodes are tiny). */
	public const MAX_BLOCK = 2097152;

	/** Largest header accepted. */
	private const MAX_HEADER = 65536;

	/**
	 * Open file handle.
	 *
	 * @var resource|null
	 */
	private $handle;

	/**
	 * CID text → [ data offset, data length ].
	 *
	 * @var array<string, array{0: int, 1: int}>
	 */
	private array $blocks = array();

	/**
	 * The root CID (the signed commit).
	 *
	 * @var Cid
	 */
	private Cid $root;

	/**
	 * Use open().
	 *
	 * @param resource $handle Open file.
	 */
	private function __construct( $handle ) {
		$this->handle = $handle;
		$this->root   = new Cid( '' );
	}

	/**
	 * Opens a CAR file: reads its header, then indexes every block unless told not to.
	 *
	 * @param string $path  File path.
	 * @param bool   $index Whether to index the blocks (false: only block_at() can read, at a known position).
	 * @return self|WP_Error
	 */
	public static function open( string $path, bool $index = true ): self|WP_Error {
		$handle = is_file( $path ) && is_readable( $path ) ? fopen( $path, 'rb' ) : false;
		if ( false === $handle ) {
			return new WP_Error( 'flaghoist_log_import_unreadable', __( 'That file cannot be read.', 'flaghoist-log-import' ) );
		}
		$reader = new self( $handle );
		try {
			$reader->header();
			if ( $index ) {
				$reader->index();
			}
		} catch ( UnexpectedValueException $e ) {
			$reader->close();
			/* translators: %s: technical reason. */
			return new WP_Error( 'flaghoist_log_import_not_car', sprintf( __( 'That is not a Bluesky export (repo.car): %s.', 'flaghoist-log-import' ), $e->getMessage() ) );
		}
		return $reader;
	}

	/**
	 * Closes the file.
	 *
	 * @return void
	 */
	public function close(): void {
		if ( is_resource( $this->handle ) ) {
			fclose( $this->handle );
		}
		$this->handle = null;
	}

	/**
	 * Number of blocks in the file.
	 *
	 * @return int
	 */
	public function block_count(): int {
		return count( $this->blocks );
	}

	/**
	 * The open file.
	 *
	 * @return resource
	 * @throws UnexpectedValueException When the file is closed.
	 */
	private function handle() {
		if ( ! is_resource( $this->handle ) ) {
			throw new UnexpectedValueException( 'file closed' );
		}
		return $this->handle;
	}

	/**
	 * Reads an unsigned LEB128 varint from the file.
	 *
	 * @param bool $allow_eof Whether reaching the end before the first byte is fine (returns null).
	 * @return int|null
	 * @throws UnexpectedValueException On a truncated or oversized varint.
	 */
	private function varint( bool $allow_eof = false ): ?int {
		$handle = $this->handle();
		$value  = 0;
		$shift  = 0;
		for ( $i = 0; $i < 9; $i++ ) {
			$byte = fgetc( $handle );
			if ( false === $byte ) {
				if ( $allow_eof && 0 === $i ) {
					return null;
				}
				throw new UnexpectedValueException( 'file ended inside a length' );
			}
			$byte   = ord( $byte );
			$value |= ( $byte & 0x7F ) << $shift;
			if ( ! ( $byte & 0x80 ) ) {
				if ( $value < 0 ) {
					// Wrapped past PHP_INT_MAX.
					throw new UnexpectedValueException( 'length too long' );
				}
				return $value;
			}
			$shift += 7;
		}
		throw new UnexpectedValueException( 'length too long' );
	}

	/**
	 * Reads exactly $length bytes.
	 *
	 * @param int $length Bytes.
	 * @return string
	 * @throws UnexpectedValueException If the file is shorter.
	 */
	private function bytes( int $length ): string {
		if ( $length < 1 ) {
			return '';
		}
		$data = fread( $this->handle(), $length );
		if ( false === $data || strlen( $data ) !== $length ) {
			throw new UnexpectedValueException( 'file ended inside a block' );
		}
		return $data;
	}

	/**
	 * Parses the header.
	 *
	 * @return void
	 * @throws UnexpectedValueException If the file is not a CAR v1.
	 */
	private function header(): void {
		$header_length = (int) $this->varint();
		if ( $header_length < 1 || $header_length > self::MAX_HEADER ) {
			throw new UnexpectedValueException( 'bad header' );
		}
		$header = Cbor::decode( $this->bytes( $header_length ) );
		$roots  = is_array( $header ) && is_array( $header['roots'] ?? null ) ? $header['roots'] : array();
		if ( ! is_array( $header ) || 1 !== ( $header['version'] ?? null ) || ! ( ( $roots[0] ?? null ) instanceof Cid ) ) {
			throw new UnexpectedValueException( 'not a CAR version 1 with a root' );
		}
		$this->root = $roots[0];
	}

	/**
	 * Indexes every block (CID → where its data is), from just after the header.
	 *
	 * @return void
	 * @throws UnexpectedValueException If a block is damaged.
	 */
	private function index(): void {
		// Seeking past the end of a file is not an error in PHP, so a truncated download would only fail later, half way
		// through an import: check every block against the real size now.
		$handle    = $this->handle();
		$stat      = fstat( $handle );
		$file_size = is_array( $stat ) ? (int) $stat['size'] : 0;

		while ( true ) {
			$section = $this->varint( true );
			if ( null === $section ) {
				break;
			}
			if ( $section < 1 || $section > self::MAX_BLOCK + 128 ) {
				throw new UnexpectedValueException( 'a block has an impossible size' );
			}
			$start = (int) ftell( $handle );
			$cid   = $this->read_cid();
			$used  = (int) ftell( $handle ) - $start;
			if ( $used >= $section ) {
				throw new UnexpectedValueException( 'a block has no data' );
			}
			$data_length = $section - $used;
			$data_offset = (int) ftell( $handle );
			if ( $data_offset + $data_length > $file_size || 0 !== fseek( $handle, $data_length, SEEK_CUR ) ) {
				throw new UnexpectedValueException( 'file ended inside a block' );
			}
			$this->blocks[ (string) $cid ] = array( $data_offset, $data_length );
		}//end while

		if ( ! isset( $this->blocks[ (string) $this->root ] ) ) {
			throw new UnexpectedValueException( 'the root block is missing' );
		}
	}

	/**
	 * Reads a binary CID from the file (CIDv0 or CIDv1).
	 *
	 * @return Cid
	 * @throws UnexpectedValueException On an unsupported CID.
	 */
	private function read_cid(): Cid {
		$first = $this->bytes( 1 );
		// CIDv0: sha2-256 multihash, 34 bytes.
		if ( "\x12" === $first ) {
			if ( "\x20" !== $this->bytes( 1 ) ) {
				throw new UnexpectedValueException( 'unsupported hash' );
			}
			return new Cid( "\x12\x20" . $this->bytes( 32 ) );
		}
		if ( "\x01" !== $first ) {
			throw new UnexpectedValueException( 'unsupported CID version' );
		}
		$codec  = (int) $this->varint();
		$hash   = (int) $this->varint();
		$digest = (int) $this->varint();
		if ( $digest < 1 || $digest > 64 ) {
			throw new UnexpectedValueException( 'unsupported hash length' );
		}
		return new Cid( "\x01" . self::encode_varint( $codec ) . self::encode_varint( $hash ) . self::encode_varint( $digest ) . $this->bytes( $digest ) );
	}

	/**
	 * Encodes an unsigned varint.
	 *
	 * @param int $value Value (not negative: varint() refuses those).
	 * @return string
	 */
	private static function encode_varint( int $value ): string {
		$out = '';
		do {
			$byte    = $value & 0x7F;
			$value >>= 7;
			$out    .= chr( $value ? $byte | 0x80 : $byte );
		} while ( $value > 0 );
		return $out;
	}

	/**
	 * The raw data of a block.
	 *
	 * @param Cid|string $cid CID.
	 * @return string|null
	 */
	public function block( Cid|string $cid ): ?string {
		$key = (string) $cid;
		if ( ! isset( $this->blocks[ $key ] ) || ! is_resource( $this->handle ) ) {
			return null;
		}
		try {
			if ( 0 !== fseek( $this->handle, $this->blocks[ $key ][0] ) ) {
				return null;
			}
			return $this->bytes( $this->blocks[ $key ][1] );
		} catch ( UnexpectedValueException $e ) {
			// The file changed since it was indexed.
			return null;
		}
	}

	/**
	 * Where a block's data is: [ offset, length ] (from the index).
	 *
	 * @param Cid|string $cid CID.
	 * @return array{0: int, 1: int}|null
	 */
	public function position( Cid|string $cid ): ?array {
		return $this->blocks[ (string) $cid ] ?? null;
	}

	/**
	 * A block read at a known position, without the index: only when its bytes hash to its CID (DAG-CBOR, SHA-256),
	 * so a file changed since the job was prepared is never misread.
	 *
	 * @param int    $offset Data offset.
	 * @param int    $length Data length.
	 * @param string $cid    The block's CID.
	 * @return mixed The decoded block, null when it cannot be read or does not match.
	 */
	public function decoded_at( int $offset, int $length, string $cid ): mixed {
		if ( $offset < 1 || $length < 1 || $length > self::MAX_BLOCK || ! is_resource( $this->handle ) ) {
			return null;
		}
		try {
			if ( 0 !== fseek( $this->handle, $offset ) ) {
				return null;
			}
			$data = $this->bytes( $length );
		} catch ( UnexpectedValueException $e ) {
			return null;
		}
		return hash_equals( $cid, (string) Cid::of_dag_cbor( $data ) ) ? self::decode( $data ) : null;
	}

	/**
	 * A decoded block.
	 *
	 * @param Cid|string $cid CID.
	 * @return mixed Null when missing or unreadable.
	 */
	public function decoded( Cid|string $cid ): mixed {
		$data = $this->block( $cid );
		return null === $data ? null : self::decode( $data );
	}

	/**
	 * Decodes a block's data.
	 *
	 * @param string $data Data.
	 * @return mixed Null when it is not valid DAG-CBOR.
	 */
	private static function decode( string $data ): mixed {
		try {
			return Cbor::decode( $data );
		} catch ( UnexpectedValueException $e ) {
			return null;
		}
	}

	/**
	 * The signed commit (did, version, rev, data).
	 *
	 * @return array<string, mixed>|null
	 */
	public function commit(): ?array {
		$commit = $this->decoded( $this->root );
		return ( is_array( $commit ) && isset( $commit['did'], $commit['data'] ) && is_string( $commit['did'] ) && $commit['data'] instanceof Cid ) ? $commit : null;
	}

	/**
	 * Every record in the repository, in key order: [ collection, rkey, cid ]. The tree is walked iteratively with an
	 * explicit stack and a visited set, so a damaged file with a cycle or a very deep tree cannot recurse forever.
	 *
	 * @param string $only_collection Only this collection (for example `app.bsky.feed.post`), or '' for all.
	 * @return Generator<int, array{0: string, 1: string, 2: Cid}>
	 */
	public function records( string $only_collection = '' ): Generator {
		$commit = $this->commit();
		if ( ! $commit ) {
			return;
		}

		$visited = array();
		// Frames: the node's CID, the node once loaded, the next entry (-1: the left subtree first), the previous key.
		$stack = array( self::frame( $commit['data'] ) );

		while ( $stack ) {
			$top = count( $stack ) - 1;

			// First visit of this node: load it.
			if ( null === $stack[ $top ]['node'] ) {
				$cid = (string) $stack[ $top ]['cid'];
				if ( isset( $visited[ $cid ] ) ) {
					array_pop( $stack );
					continue;
				}
				$visited[ $cid ] = true;
				$node            = $this->decoded( $stack[ $top ]['cid'] );
				if ( ! is_array( $node ) || ! isset( $node['e'] ) || ! is_array( $node['e'] ) || ! array_is_list( $node['e'] ) ) {
					array_pop( $stack );
					continue;
				}
				$stack[ $top ]['node'] = $node;
			}

			$node  = (array) $stack[ $top ]['node'];
			$index = $stack[ $top ]['index'];

			if ( -1 === $index ) {
				$stack[ $top ]['index'] = 0;
				if ( ( $node['l'] ?? null ) instanceof Cid ) {
					$stack[] = self::frame( $node['l'] );
				}
				continue;
			}

			$entries = (array) $node['e'];
			if ( $index >= count( $entries ) ) {
				array_pop( $stack );
				continue;
			}

			$entry    = $entries[ $index ];
			$previous = $stack[ $top ]['key'];
			if ( ! is_array( $entry ) || ! isset( $entry['p'], $entry['k'] ) || ! is_int( $entry['p'] ) || ! is_string( $entry['k'] ) || $entry['p'] < 0 || $entry['p'] > strlen( $previous ) ) {
				array_pop( $stack );
				continue;
			}

			// Each entry: its record (the key is the previous key's prefix and its own suffix), then its right subtree.
			$key                    = substr( $previous, 0, $entry['p'] ) . $entry['k'];
			$stack[ $top ]['key']   = $key;
			$stack[ $top ]['index'] = $index + 1;
			$subtree                = ( $entry['t'] ?? null ) instanceof Cid ? $entry['t'] : null;
			$record                 = ( $entry['v'] ?? null ) instanceof Cid ? $entry['v'] : null;

			if ( $record && str_contains( $key, '/' ) ) {
				list( $collection, $rkey ) = explode( '/', $key, 2 );
				if ( '' === $only_collection || $only_collection === $collection ) {
					yield array( $collection, $rkey, $record );
				}
			}
			if ( $subtree ) {
				$stack[] = self::frame( $subtree );
			}
		}//end while
	}

	/**
	 * A new frame of the tree walk.
	 *
	 * @param Cid $cid The node's CID.
	 * @return array{cid: Cid, node: array<mixed>|null, index: int, key: string}
	 */
	private static function frame( Cid $cid ): array {
		return array(
			'cid'   => $cid,
			'node'  => null,
			'index' => -1,
			'key'   => '',
		);
	}

	/**
	 * Releases the file when the object goes away.
	 */
	public function __destruct() {
		$this->close();
	}
}
