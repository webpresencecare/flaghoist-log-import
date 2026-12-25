<?php
/**
 * A content identifier (CID) as found in DAG-CBOR records and CAR files.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An immutable CID, kept as its binary form; `__toString()` gives the usual text form (base32 lowercase for CIDv1, as in
 * `bafyrei...` / `bafkrei...`; base58btc for CIDv0 `Qm...`).
 */
final class Cid implements \Stringable {

	/**
	 * The binary CID (version, codec, multihash), without any multibase prefix.
	 *
	 * @var string
	 */
	private readonly string $binary;

	/**
	 * Constructor.
	 *
	 * @param string $binary Binary CID.
	 */
	public function __construct( string $binary ) {
		$this->binary = $binary;
	}

	/**
	 * The CID of raw bytes (codec raw, SHA-256): what a blob's name must be, since a blob's name is its content's hash.
	 *
	 * @param string $bytes Content.
	 * @return self
	 */
	public static function of_raw( string $bytes ): self {
		return new self( "\x01\x55\x12\x20" . hash( 'sha256', $bytes, true ) );
	}

	/**
	 * The CID of a DAG-CBOR block (codec dag-cbor, SHA-256): what a repository's record and node CIDs are.
	 *
	 * @param string $bytes Block data.
	 * @return self
	 */
	public static function of_dag_cbor( string $bytes ): self {
		return new self( "\x01\x71\x12\x20" . hash( 'sha256', $bytes, true ) );
	}

	/**
	 * The binary form.
	 *
	 * @return string
	 */
	public function binary(): string {
		return $this->binary;
	}

	/**
	 * The text form.
	 *
	 * @return string
	 */
	public function __toString(): string {
		if ( 34 === strlen( $this->binary ) && "\x12\x20" === substr( $this->binary, 0, 2 ) ) {
			// CIDv0.
			return self::base58( $this->binary );
		}
		return 'b' . self::base32( $this->binary );
	}

	/**
	 * Lowercase RFC 4648 base32 without padding.
	 *
	 * @param string $bytes Binary.
	 * @return string
	 */
	private static function base32( string $bytes ): string {
		if ( '' === $bytes ) {
			return '';
		}
		$alphabet = 'abcdefghijklmnopqrstuvwxyz234567';
		$bits     = '';
		$length   = strlen( $bytes );
		for ( $i = 0; $i < $length; $i++ ) {
			$bits .= str_pad( decbin( ord( $bytes[ $i ] ) ), 8, '0', STR_PAD_LEFT );
		}
		$out = '';
		foreach ( str_split( $bits, 5 ) as $chunk ) {
			$out .= $alphabet[ (int) bindec( str_pad( $chunk, 5, '0', STR_PAD_RIGHT ) ) ];
		}
		return $out;
	}

	/**
	 * Base58btc (CIDv0).
	 *
	 * @param string $bytes Binary.
	 * @return string
	 */
	private static function base58( string $bytes ): string {
		$alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
		$digits   = array( 0 );
		$length   = strlen( $bytes );
		for ( $i = 0; $i < $length; $i++ ) {
			$carry = ord( $bytes[ $i ] );
			$count = count( $digits );
			for ( $j = 0; $j < $count; $j++ ) {
				$carry       += $digits[ $j ] << 8;
				$digits[ $j ] = $carry % 58;
				$carry        = intdiv( $carry, 58 );
			}
			while ( $carry > 0 ) {
				$digits[] = $carry % 58;
				$carry    = intdiv( $carry, 58 );
			}
		}
		$out = '';
		for ( $i = 0; $i < $length && "\0" === $bytes[ $i ]; $i++ ) {
			$out .= '1';
		}
		for ( $i = count( $digits ) - 1; $i >= 0; $i-- ) {
			$out .= $alphabet[ $digits[ $i ] ];
		}
		return $out;
	}
}
