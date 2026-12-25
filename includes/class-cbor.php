<?php
/**
 * A small DAG-CBOR decoder: only what the AT Protocol's records, commits and MST nodes use.
 *
 * Maps become associative arrays, arrays become lists, text and byte strings both become PHP strings (a caller that
 * cares which one a field is, knows it: only a few fields are bytes), tag 42 becomes a Cid, and floats are decoded.
 * Anything else (other tags, indefinite lengths, which DAG-CBOR forbids) is refused with an exception. Every length is
 * checked against the data that is really there, the number of values one call decodes is capped, and so is a link's
 * length, so a damaged or hostile block cannot make it loop beyond the input or decode into far more memory than a
 * record needs.
 *
 * @package Flaghoist\Log_Import
 */

declare( strict_types=1 );

namespace Flaghoist\Log_Import;

use UnexpectedValueException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * DAG-CBOR decoding.
 */
final class Cbor {

	/** Maximum nesting, far above anything a record has. */
	public const MAX_DEPTH = 64;

	/** Most values one decode() reads (a record, commit or tree node has at most a few thousand). */
	public const MAX_ITEMS = 50000;

	/** Longest link (tag 42) accepted, in bytes: a CID is about 36. */
	public const MAX_LINK = 100;

	/**
	 * Decodes one value from a string.
	 *
	 * @param string $data   Binary data.
	 * @param int    $offset Where to start; set to the offset after the value.
	 * @return mixed
	 * @throws UnexpectedValueException When the data is not valid DAG-CBOR.
	 */
	public static function decode( string $data, int &$offset = 0 ): mixed {
		if ( $offset < 0 ) {
			throw new UnexpectedValueException( 'CBOR offset is negative' );
		}
		$items = 0;
		return self::read( $data, $offset, strlen( $data ), 0, $items );
	}

	/**
	 * Reads one value.
	 *
	 * @param string $data   Data.
	 * @param int    $offset Offset (by reference).
	 * @param int    $length Data length.
	 * @param int    $depth  Current nesting.
	 * @param int    $items  Values read so far (by reference).
	 * @return mixed
	 * @throws UnexpectedValueException On invalid data.
	 */
	private static function read( string $data, int &$offset, int $length, int $depth, int &$items ): mixed {
		if ( $depth > self::MAX_DEPTH ) {
			throw new UnexpectedValueException( 'CBOR nested too deeply' );
		}
		if ( ++$items > self::MAX_ITEMS ) {
			throw new UnexpectedValueException( 'CBOR holds too many values' );
		}
		if ( $offset >= $length ) {
			throw new UnexpectedValueException( 'CBOR ended unexpectedly' );
		}

		$initial = ord( $data[ $offset++ ] );
		$major   = $initial >> 5;
		$info    = $initial & 31;

		if ( 7 === $major ) {
			return self::simple( $data, $offset, $length, $info );
		}

		$argument = self::argument( $data, $offset, $length, $info );

		switch ( $major ) {
			case 0:
				return $argument;
			case 1:
				return -1 - $argument;
			case 2:
			case 3:
				if ( $argument > $length - $offset ) {
					throw new UnexpectedValueException( 'CBOR string longer than the data' );
				}
				$value   = substr( $data, $offset, $argument );
				$offset += $argument;
				return $value;
			case 4:
				// Each item takes at least one byte, so a count beyond the remaining data is invalid.
				if ( $argument > $length - $offset ) {
					throw new UnexpectedValueException( 'CBOR array longer than the data' );
				}
				$list = array();
				for ( $i = 0; $i < $argument; $i++ ) {
					$list[] = self::read( $data, $offset, $length, $depth + 1, $items );
				}
				return $list;
			case 5:
				if ( $argument > $length - $offset ) {
					throw new UnexpectedValueException( 'CBOR map longer than the data' );
				}
				$map = array();
				for ( $i = 0; $i < $argument; $i++ ) {
					$key = self::read( $data, $offset, $length, $depth + 1, $items );
					if ( ! is_string( $key ) ) {
						throw new UnexpectedValueException( 'CBOR map key is not a string' );
					}
					$map[ $key ] = self::read( $data, $offset, $length, $depth + 1, $items );
				}
				return $map;
			default:
				// Major type 6, a tag (7 was handled above).
				if ( 42 !== $argument ) {
					throw new UnexpectedValueException( 'CBOR tag ' . (int) $argument . ' is not allowed in DAG-CBOR' );
				}
				$bytes = self::read( $data, $offset, $length, $depth + 1, $items );
				if ( ! is_string( $bytes ) || '' === $bytes || "\0" !== $bytes[0] || strlen( $bytes ) > self::MAX_LINK + 1 ) {
					throw new UnexpectedValueException( 'CBOR CID is malformed' );
				}
				return new Cid( substr( $bytes, 1 ) );
		}//end switch
	}

	/**
	 * Reads the argument that follows the initial byte.
	 *
	 * @param string $data   Data.
	 * @param int    $offset Offset (by reference).
	 * @param int    $length Data length.
	 * @param int    $info   The low five bits of the initial byte.
	 * @return int
	 * @throws UnexpectedValueException On an unsupported or truncated argument.
	 */
	private static function argument( string $data, int &$offset, int $length, int $info ): int {
		if ( $info < 24 ) {
			return $info;
		}
		$size = array(
			24 => 1,
			25 => 2,
			26 => 4,
			27 => 8,
		);
		if ( ! isset( $size[ $info ] ) ) {
			throw new UnexpectedValueException( 'CBOR indefinite or reserved length' );
		}
		if ( $offset + $size[ $info ] > $length ) {
			throw new UnexpectedValueException( 'CBOR ended unexpectedly' );
		}
		$value = 0;
		$end   = $offset + $size[ $info ];
		for ( ; $offset < $end; $offset++ ) {
			$value = ( $value << 8 ) | ord( $data[ $offset ] );
		}
		if ( $value < 0 ) {
			// 64-bit values above PHP_INT_MAX wrap negative.
			throw new UnexpectedValueException( 'CBOR integer too large' );
		}
		return $value;
	}

	/**
	 * Major type 7: booleans, null and floats.
	 *
	 * @param string $data   Data.
	 * @param int    $offset Offset (by reference).
	 * @param int    $length Data length.
	 * @param int    $info   Low five bits.
	 * @return bool|float|null
	 * @throws UnexpectedValueException For anything else.
	 */
	private static function simple( string $data, int &$offset, int $length, int $info ): bool|float|null {
		switch ( $info ) {
			case 20:
				return false;
			case 21:
				return true;
			case 22:
				return null;
			case 26:
			case 27:
				$size = 26 === $info ? 4 : 8;
				if ( $offset + $size > $length ) {
					throw new UnexpectedValueException( 'CBOR ended unexpectedly' );
				}
				$value   = unpack( 26 === $info ? 'G' : 'E', substr( $data, $offset, $size ) );
				$offset += $size;
				return is_array( $value ) ? (float) $value[1] : 0.0;
		}
		throw new UnexpectedValueException( 'CBOR simple value not supported' );
	}
}
