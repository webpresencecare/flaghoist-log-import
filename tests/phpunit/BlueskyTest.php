<?php
/**
 * The Bluesky source: DAG-CBOR and CAR reading, the mapper, the dry run, a run onto the timeline, duplicates on a
 * second run, blobs checked against their CID, and no request but public lookups. The CAR files are built here from
 * made-up records (never a real export).
 *
 * @package Flaghoist\Log_Import
 */

use Flaghoist\Log\Accounts;
use Flaghoist\Log\Entry;
use Flaghoist\Log\Taxonomies;
use Flaghoist\Log_Import\Bluesky_Mapper;
use Flaghoist\Log_Import\Bluesky_Resolver;
use Flaghoist\Log_Import\Bluesky_Runner;
use Flaghoist\Log_Import\Car_Reader;
use Flaghoist\Log_Import\Cbor;
use Flaghoist\Log_Import\Cid;
use Flaghoist\Log_Import\Job;
use Flaghoist\Log_Import\Wall;

/**
 * @covers \Flaghoist\Log_Import\Cbor
 * @covers \Flaghoist\Log_Import\Cid
 * @covers \Flaghoist\Log_Import\Car_Reader
 * @covers \Flaghoist\Log_Import\Bluesky_Mapper
 * @covers \Flaghoist\Log_Import\Bluesky_Resolver
 * @covers \Flaghoist\Log_Import\Bluesky_Runner
 */
class BlueskyTest extends Import_TestCase {

	private const DID   = 'did:plc:abcdefghijklmnopqrstuvwx';
	private const OTHER = 'did:plc:zzzzzzzzzzzzzzzzzzzzzzzz';
	private const PDS   = 'https://pds.example';

	/** A 1×1 PNG, in hexadecimal. */
	private const PNG = '89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c4890000000d4944415478da636460f85f0f0002870180eb47ba920000000049454e44ae426082';

	/**
	 * Temporary files made by a test.
	 *
	 * @var list<string>
	 */
	private array $files = array();

	public function set_up(): void {
		parent::set_up();
		add_filter( 'flaghoist_log_import_retry_delays', '__return_empty_array' );
	}

	public function tear_down(): void {
		remove_filter( 'flaghoist_log_import_retry_delays', '__return_empty_array' );
		$pictures = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'meta_key'       => Bluesky_Resolver::BLOB_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the test's own few pictures.
			)
		);
		foreach ( $pictures as $id ) {
			wp_delete_attachment( (int) $id, true );
		}
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		parent::tear_down();
	}

	// Building test data.

	/**
	 * DAG-CBOR of a value: Cid as tag 42, strings as text, lists, maps (keys in DAG-CBOR order).
	 */
	private function cbor( mixed $value ): string {
		if ( $value instanceof Cid ) {
			$bytes = "\0" . $value->binary();
			return "\xd8\x2a" . $this->head( 2, strlen( $bytes ) ) . $bytes;
		}
		if ( is_bool( $value ) ) {
			return $value ? "\xf5" : "\xf4";
		}
		if ( null === $value ) {
			return "\xf6";
		}
		if ( is_int( $value ) ) {
			return $value >= 0 ? $this->head( 0, $value ) : $this->head( 1, -1 - $value );
		}
		if ( is_string( $value ) ) {
			return $this->head( 3, strlen( $value ) ) . $value;
		}
		if ( array_is_list( $value ) ) {
			return $this->head( 4, count( $value ) ) . implode( '', array_map( array( $this, 'cbor' ), $value ) );
		}
		$keys = array_map( 'strval', array_keys( $value ) );
		usort( $keys, static fn( string $a, string $b ): int => array( strlen( $a ), $a ) <=> array( strlen( $b ), $b ) );
		$out = $this->head( 5, count( $keys ) );
		foreach ( $keys as $key ) {
			$out .= $this->cbor( $key ) . $this->cbor( $value[ $key ] );
		}
		return $out;
	}

	private function head( int $major, int $n ): string {
		$type = $major << 5;
		if ( $n < 24 ) {
			return chr( $type | $n );
		}
		if ( $n < 256 ) {
			return chr( $type | 24 ) . chr( $n );
		}
		if ( $n < 65536 ) {
			return chr( $type | 25 ) . pack( 'n', $n );
		}
		return chr( $type | 26 ) . pack( 'N', $n );
	}

	private function varint( int $n ): string {
		$out = '';
		do {
			$byte = $n & 0x7F;
			$n  >>= 7;
			$out .= chr( $n ? $byte | 0x80 : $byte );
		} while ( $n );
		return $out;
	}

	/**
	 * A TID record key for a time.
	 */
	private function tid( int $unix, int $clock = 1 ): string {
		$value = ( $unix * 1000000 ) << 10 | $clock;
		$out   = '';
		for ( $i = 0; $i < 13; $i++ ) {
			$out   = Bluesky_Mapper::TID_ALPHABET[ $value & 31 ] . $out;
			$value = $value >> 5;
		}
		return $out;
	}

	private function dag_cid( string $block ): Cid {
		return new Cid( "\x01\x71\x12\x20" . hash( 'sha256', $block, true ) );
	}

	/**
	 * A repository CAR: records (key "collection/rkey" → record), the first two keys in a left subtree.
	 *
	 * @param array<string, array<string, mixed>> $records Records.
	 * @return string Bytes.
	 */
	private function car( array $records, string $did = self::DID ): string {
		$blocks = array();
		$cids   = array();
		foreach ( $records as $key => $record ) {
			$data         = $this->cbor( $record );
			$cids[ $key ] = $this->dag_cid( $data );
			$blocks[]     = array( $cids[ $key ], $data );
		}
		$keys = array_keys( $cids );
		sort( $keys, SORT_STRING );
		$node   = function ( array $keys, ?Cid $left ) use ( $cids, &$blocks ): Cid {
			$entries  = array();
			$previous = '';
			foreach ( $keys as $key ) {
				$prefix = 0;
				$max    = min( strlen( $previous ), strlen( $key ) );
				while ( $prefix < $max && $previous[ $prefix ] === $key[ $prefix ] ) {
					++$prefix;
				}
				$entries[] = array(
					'p' => $prefix,
					'k' => substr( $key, $prefix ),
					'v' => $cids[ $key ],
					't' => null,
				);
				$previous  = $key;
			}
			$data     = $this->cbor(
				array(
					'l' => $left,
					'e' => $entries,
				)
			);
			$cid      = $this->dag_cid( $data );
			$blocks[] = array( $cid, $data );
			return $cid;
		};
		$left   = count( $keys ) > 2 ? $node( array_slice( $keys, 0, 2 ), null ) : null;
		$root   = $node( null === $left ? $keys : array_slice( $keys, 2 ), $left );
		$commit = $this->cbor(
			array(
				'did'     => $did,
				'version' => 3,
				'data'    => $root,
				'rev'     => '3kexample',
				'prev'    => null,
			)
		);
		$head   = $this->dag_cid( $commit );
		array_unshift( $blocks, array( $head, $commit ) );

		$header = $this->cbor(
			array(
				'version' => 1,
				'roots'   => array( $head ),
			)
		);
		$out    = $this->varint( strlen( $header ) ) . $header;
		foreach ( $blocks as list( $cid, $data ) ) {
			$out .= $this->varint( strlen( $cid->binary() ) + strlen( $data ) ) . $cid->binary() . $data;
		}
		return $out;
	}

	private function file( string $bytes ): string {
		$path = get_temp_dir() . 'flaghoist-log-import-' . wp_generate_password( 8, false ) . '.car';
		file_put_contents( $path, $bytes );
		$this->files[] = $path;
		return $path;
	}

	private function png(): string {
		return (string) hex2bin( self::PNG );
	}

	private function blob( string $bytes ): array {
		return array(
			'$type'    => 'blob',
			'ref'      => Cid::of_raw( $bytes ),
			'mimeType' => 'image/png',
			'size'     => strlen( $bytes ),
		);
	}

	private function at_uri( string $did, string $rkey, string $collection = 'app.bsky.feed.post' ): string {
		return 'at://' . $did . '/' . $collection . '/' . $rkey;
	}

	private function time( int $day ): int {
		return gmmktime( 10, 0, 0, 1, $day, 2024 );
	}

	private function iso( int $day ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', $this->time( $day ) );
	}

	/**
	 * Seven importable records (post with a picture, self-reply, reply, quote, link, repost, post with an impossible
	 * date), one without any date, and a like.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function records(): array {
		$post = static fn( string $text, string $date, array $more = array() ): array => array_merge(
			array(
				'$type'     => 'app.bsky.feed.post',
				'text'      => $text,
				'createdAt' => $date,
			),
			$more
		);
		$a    = $this->tid( $this->time( 1 ) );
		return array(
			'app.bsky.feed.post/' . $a   => $post(
				'Hello #Flaghoist world',
				$this->iso( 1 ),
				array(
					'langs'  => array( 'EN' ),
					'facets' => array(
						array(
							'index'    => array(
								'byteStart' => 6,
								'byteEnd'   => 16,
							),
							'features' => array(
								array(
									'$type' => 'app.bsky.richtext.facet#tag',
									'tag'   => 'Flaghoist',
								),
							),
						),
					),
					'embed'  => array(
						'$type'  => 'app.bsky.embed.images',
						'images' => array(
							array(
								'image' => $this->blob( $this->png() ),
								'alt'   => 'A dot',
							),
						),
					),
				)
			),
			'app.bsky.feed.post/' . $this->tid( $this->time( 2 ) ) => $post(
				'Second in my thread',
				$this->iso( 2 ),
				array(
					'reply' => array(
						'root'   => array( 'uri' => $this->at_uri( self::DID, $a ) ),
						'parent' => array( 'uri' => $this->at_uri( self::DID, $a ) ),
					),
				)
			),
			'app.bsky.feed.post/' . $this->tid( $this->time( 3 ) ) => $post(
				'A reply to someone',
				$this->iso( 3 ),
				array(
					'reply' => array(
						'root'   => array( 'uri' => $this->at_uri( self::OTHER, 'xxxxxxxxxxxxx' ) ),
						'parent' => array( 'uri' => $this->at_uri( self::OTHER, 'xxxxxxxxxxxxx' ) ),
					),
				)
			),
			'app.bsky.feed.post/' . $this->tid( $this->time( 4 ) ) => $post(
				'Quoting this',
				$this->iso( 4 ),
				array(
					'embed' => array(
						'$type'  => 'app.bsky.embed.record',
						'record' => array( 'uri' => $this->at_uri( self::OTHER, 'yyyyyyyyyyyyy' ) ),
					),
				)
			),
			'app.bsky.feed.post/' . $this->tid( $this->time( 5 ) ) => $post(
				'Read this',
				$this->iso( 5 ),
				array(
					'embed' => array(
						'$type'    => 'app.bsky.embed.external',
						'external' => array(
							'uri'         => 'https://site.example/article',
							'title'       => 'An article',
							'description' => 'About things',
						),
					),
				)
			),
			'app.bsky.feed.repost/' . $this->tid( $this->time( 6 ) ) => array(
				'$type'     => 'app.bsky.feed.repost',
				'subject'   => array( 'uri' => $this->at_uri( self::OTHER, 'zzzzzzzzzzzzz' ) ),
				'createdAt' => $this->iso( 6 ),
			),
			'app.bsky.feed.post/' . $this->tid( $this->time( 7 ) ) => $post( 'Odd clock', '1999-01-01T00:00:00Z' ),
			'app.bsky.feed.post/notatid' => $post( 'No date at all', '' ),
			'app.bsky.feed.like/' . $this->tid( $this->time( 8 ) ) => array(
				'$type'     => 'app.bsky.feed.like',
				'subject'   => array( 'uri' => $this->at_uri( self::OTHER, 'yyyyyyyyyyyyy' ) ),
				'createdAt' => $this->iso( 8 ),
			),
		);
	}

	private function answer_network( string $blob = '', string $handle = 'me.example' ): void {
		$this->http[ Bluesky_Resolver::DIRECTORY . self::DID ]                 = array(
			200,
			(string) wp_json_encode(
				array(
					'id'          => self::DID,
					'alsoKnownAs' => array( 'at://' . $handle ),
					'service'     => array(
						array(
							'id'              => '#atproto_pds',
							'type'            => 'AtprotoPersonalDataServer',
							'serviceEndpoint' => self::PDS,
						),
					),
				)
			),
		);
		$this->http[ self::PDS . '/xrpc/com.atproto.sync.getBlob*' ]           = array( 200, '' !== $blob ? $blob : $this->png() );
		$this->http[ Bluesky_Resolver::API . '/xrpc/app.bsky.feed.getPosts*' ] = array(
			200,
			(string) wp_json_encode(
				array(
					'posts' => array(
						$this->post_view( 'xxxxxxxxxxxxx', 'The post I answered' ),
						$this->post_view( 'yyyyyyyyyyyyy', 'The post I quoted' ),
					),
				)
			),
		);
	}

	private function post_view( string $rkey, string $text ): array {
		return array(
			'uri'    => $this->at_uri( self::OTHER, $rkey ),
			'author' => array(
				'did'         => self::OTHER,
				'handle'      => 'other.example',
				'displayName' => 'Other Person',
			),
			'record' => array(
				'$type'     => 'app.bsky.feed.post',
				'text'      => $text,
				'createdAt' => '2023-12-01T00:00:00Z',
			),
		);
	}

	private function context(): array {
		return array(
			'did'         => self::DID,
			'handle'      => 'me.example',
			'network_key' => 'bluesky',
			'account_id'  => 7,
		);
	}

	// CBOR and CID.

	public function test_cbor_decodes_the_dag_cbor_subset(): void {
		$cid    = Cid::of_raw( 'bytes' );
		$data   = $this->cbor(
			array(
				'n'    => 1000000,
				'neg'  => -25,
				's'    => 'héllo',
				'list' => array( true, false, null ),
				'link' => $cid,
			)
		);
		$offset = 0;
		$value  = Cbor::decode( $data, $offset );
		$this->assertSame( strlen( $data ), $offset );
		$this->assertSame( 1000000, $value['n'] );
		$this->assertSame( -25, $value['neg'] );
		$this->assertSame( 'héllo', $value['s'] );
		$this->assertSame( array( true, false, null ), $value['list'] );
		$this->assertInstanceOf( Cid::class, $value['link'] );
		$this->assertSame( (string) $cid, (string) $value['link'] );
		$this->assertStringStartsWith( 'bafkrei', (string) $cid );
		$this->assertSame( 1.5, Cbor::decode( "\xfb" . pack( 'E', 1.5 ) ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function bad_cbor(): array {
		return array(
			'empty'              => array( '' ),
			'string past end'    => array( "\x65ab" ),
			'array past end'     => array( "\x9a\xff\xff\xff\xff" ),
			'indefinite length'  => array( "\x9f\x01\xff" ),
			'other tag'          => array( "\xc1\x01" ),
			'malformed CID'      => array( "\xd8\x2a\x42\x01\x02" ),
			'integer too large'  => array( "\x1b\xff\xff\xff\xff\xff\xff\xff\xff" ),
			'map key not string' => array( "\xa1\x01\x02" ),
			'nested too deeply'  => array( str_repeat( "\x81", 100 ) . "\x01" ),
			'half float'         => array( "\xf9\x3c\x00" ),
			'too many values'    => array( "\x99\xea\x60" . str_repeat( "\x00", 60000 ) ),
			'link too long'      => array( "\xd8\x2a\x58\xc9\x00" . str_repeat( "\x01", 200 ) ),
		);
	}

	/**
	 * @dataProvider bad_cbor
	 */
	public function test_cbor_refuses_what_dag_cbor_does_not_allow( string $data ): void {
		$this->expectException( UnexpectedValueException::class );
		Cbor::decode( $data );
	}

	// CAR.

	public function test_car_reader_walks_the_tree_in_key_order(): void {
		$records = $this->records();
		$reader  = Car_Reader::open( $this->file( $this->car( $records ) ) );
		$this->assertInstanceOf( Car_Reader::class, $reader );
		$this->assertSame( count( $records ) + 3, $reader->block_count() ); // Records, two tree nodes, the commit.
		$this->assertSame( self::DID, $reader->commit()['did'] );

		$keys = array();
		foreach ( $reader->records() as list( $collection, $rkey, $cid ) ) {
			$keys[] = $collection . '/' . $rkey;
			$this->assertSame( $records[ $collection . '/' . $rkey ]['$type'], $reader->decoded( $cid )['$type'] );
		}
		$expected = array_keys( $records );
		sort( $expected, SORT_STRING );
		$this->assertSame( $expected, $keys );

		$reposts = iterator_to_array( $reader->records( 'app.bsky.feed.repost' ), false );
		$this->assertCount( 1, $reposts );
		$reader->close();
	}

	public function test_car_reader_refuses_damaged_files(): void {
		$car = $this->car( $this->records() );
		foreach ( array( substr( $car, 0, -10 ), 'not a car at all', "\x00", substr( $car, 0, 40 ) ) as $bytes ) {
			$reader = Car_Reader::open( $this->file( $bytes ) );
			$this->assertWPError( $reader );
			$this->assertSame( 'flaghoist_log_import_not_car', $reader->get_error_code() );
		}
		$this->assertSame( 'flaghoist_log_import_unreadable', Car_Reader::open( '/nonexistent/repo.car' )->get_error_code() );
	}

	// Mapper.

	public function test_mapper_maps_a_post_with_its_picture(): void {
		$records = $this->records();
		$rkey    = $this->tid( $this->time( 1 ) );
		$m       = Bluesky_Mapper::map_post( $rkey, $records[ 'app.bsky.feed.post/' . $rkey ], $this->context() );

		$this->assertSame( 'post', $m['item']['kind'] );
		$this->assertSame( 7, $m['item']['account_id'] );
		$this->assertSame( $this->at_uri( self::DID, $rkey ), $m['item']['remote_post_id'] );
		$this->assertSame( 'https://bsky.app/profile/me.example/post/' . $rkey, $m['item']['remote_post_url'] );
		$this->assertSame( $this->iso( 1 ), $m['item']['published_gmt'] );
		$this->assertSame( 'en', $m['item']['language'] );
		$this->assertSame( array( 'Flaghoist' ), $m['item']['hashtags'] );
		$this->assertSame( 'Hello #Flaghoist world', $m['text'] );
		$this->assertCount( 1, $m['blobs'] );
		$this->assertSame( (string) Cid::of_raw( $this->png() ), $m['blobs']['image-0']['cid'] );
		$this->assertSame( 'A dot', $m['blobs']['image-0']['alt'] );
		$this->assertSame( array(), $m['originals'] );
	}

	public function test_mapper_maps_replies_threads_quotes_and_reposts(): void {
		$records = $this->records();
		$ctx     = $this->context();
		$key     = fn( int $day, string $collection = 'app.bsky.feed.post' ): string => $collection . '/' . $this->tid( $this->time( $day ) );

		$thread = Bluesky_Mapper::map_post( $this->tid( $this->time( 2 ) ), $records[ $key( 2 ) ], $ctx );
		$this->assertSame( 'reply', $thread['item']['kind'] );
		$this->assertSame( $this->at_uri( self::DID, $this->tid( $this->time( 1 ) ) ), $thread['self_parent'] );

		$reply = Bluesky_Mapper::map_post( $this->tid( $this->time( 3 ) ), $records[ $key( 3 ) ], $ctx );
		$this->assertSame( 'reply', $reply['item']['kind'] );
		$this->assertSame( '', $reply['self_parent'] );
		$this->assertSame( 'https://bsky.app/profile/' . self::OTHER . '/post/xxxxxxxxxxxxx', $reply['item']['reference_url'] );
		$this->assertSame( array( $this->at_uri( self::OTHER, 'xxxxxxxxxxxxx' ) => 'reply_parent' ), $reply['originals'] );

		$quote = Bluesky_Mapper::map_post( $this->tid( $this->time( 4 ) ), $records[ $key( 4 ) ], $ctx );
		$this->assertSame( 'quote', $quote['item']['kind'] );
		$this->assertSame( array( $this->at_uri( self::OTHER, 'yyyyyyyyyyyyy' ) => 'quote' ), $quote['originals'] );

		$link = Bluesky_Mapper::map_post( $this->tid( $this->time( 5 ) ), $records[ $key( 5 ) ], $ctx );
		$this->assertSame( 'https://site.example/article', $link['item']['link']['url'] );
		$this->assertSame( 'An article', $link['item']['link']['title'] );

		$repost = Bluesky_Mapper::map_repost( $this->tid( $this->time( 6 ) ), $records[ $key( 6, 'app.bsky.feed.repost' ) ], $ctx );
		$this->assertSame( 'repost', $repost['item']['kind'] );
		$this->assertSame( $this->at_uri( self::DID, $this->tid( $this->time( 6 ) ), 'app.bsky.feed.repost' ), $repost['item']['remote_post_id'] );
		$this->assertSame( array( $this->at_uri( self::OTHER, 'zzzzzzzzzzzzz' ) => 'repost' ), $repost['originals'] );

		$both = Bluesky_Mapper::map_post(
			$this->tid( $this->time( 9 ) ),
			array(
				'$type'     => 'app.bsky.feed.post',
				'text'      => 'Quote with a picture',
				'createdAt' => $this->iso( 9 ),
				'embed'     => array(
					'$type'  => 'app.bsky.embed.recordWithMedia',
					'record' => array( 'record' => array( 'uri' => $this->at_uri( self::OTHER, 'yyyyyyyyyyyyy' ) ) ),
					'media'  => array(
						'$type'  => 'app.bsky.embed.images',
						'images' => array( array( 'image' => $this->blob( $this->png() ) ) ),
					),
				),
			),
			$ctx
		);
		$this->assertSame( 'quote', $both['item']['kind'] );
		$this->assertCount( 1, $both['blobs'] );

		$this->assertSame( array(), Bluesky_Mapper::map_post( 'abc', array( '$type' => 'app.bsky.feed.like' ), $ctx ) );
		$this->assertSame( array(), Bluesky_Mapper::map_repost( 'abc', array( '$type' => 'app.bsky.feed.repost' ), $ctx ) );
	}

	public function test_mapper_dates_come_from_the_key_when_the_record_is_not_believable(): void {
		$rkey                = $this->tid( $this->time( 7 ) );
		list( $date, $note ) = Bluesky_Mapper::date_for( $rkey, '1999-01-01T00:00:00Z' );
		$this->assertSame( $this->iso( 7 ), $date );
		$this->assertNotSame( '', $note );
		$this->assertSame( $this->time( 7 ), Bluesky_Mapper::tid_to_time( $rkey ) );
		$this->assertSame( '', Bluesky_Mapper::date_for( 'self', '' )[0] );
	}

	// The runner.

	public function test_dry_run_counts_without_any_request(): void {
		$account = $this->account( 'bluesky', 'bluesky' );
		$this->answer_network();
		$id = $this->job( Bluesky_Runner::prepare( $this->file( $this->car( $this->records() ) ), $account ) );
		$this->assertCount( 1, $this->requests, 'Preparing reads the identity document, once.' );
		$this->requests = array();
		$report         = Bluesky_Runner::dry_run( $id );

		$this->assertSame( array(), $this->requests );
		$this->assertSame( 7, $report['total'] );
		$this->assertSame( 'me.example', $report['handle'] );
		$this->assertSame( 1, $report['skipped_early'] );
		$this->assertSame( 0, $report['duplicates'] );
		$this->assertSame( 1, $report['self_threads'] );
		$this->assertEqualsCanonicalizing(
			array(
				'post'   => 3,
				'thread' => 1,
				'reply'  => 1,
				'quote'  => 1,
				'repost' => 1,
			),
			$report['by_kind']
		);
		$this->assertSame( 1, $report['pictures'] );
		$this->assertSame( 1, $report['blob_count'] );
		$this->assertSame( 1, $report['link_cards'] );
		$this->assertSame( 3, $report['originals_count'] );
		$this->assertSame( 2, $report['requests'] );
		$this->assertSame( $this->iso( 1 ), $report['first'] );
		$this->assertSame( $this->iso( 7 ), $report['last'] );
		$this->assertSame( array( 'en' => 1 ), $report['languages'] );
		$this->assertCount( 1, $report['notes'] );
	}

	public function test_run_imports_onto_the_wall_then_finds_duplicates(): void {
		$account = $this->account( 'bluesky', 'bluesky' );
		$path    = $this->file( $this->car( $this->records() ) );
		$this->answer_network();

		$id = $this->job( Bluesky_Runner::prepare( $path, $account ) );

		// When the first entry (the post with the picture) is written, the job's file already knows the picture.
		$known = null;
		$watch = function ( int $post_id, WP_Post $post ) use ( $id, &$known ): void {
			if ( null === $known && Wall::post_type() === $post->post_type ) {
				$known = (array) ( Job::read( $id, 'state' )['attachments'] ?? array() );
			}
		};
		add_action( 'wp_insert_post', $watch, 10, 2 );
		$summary = Bluesky_Runner::run( $id );
		remove_action( 'wp_insert_post', $watch, 10 );

		$this->assertSame( 'done', $summary['status'] );
		$this->assertSame( 7, $summary['stats']['imported'] );
		$this->assertSame( 0, $summary['stats']['failed'] );
		$this->assertSame( 1, $summary['stats']['skipped'] );
		$this->assertSame( 1, $summary['stats']['pictures'] );
		$this->assertSame( 1, $summary['stats']['by_kind']['thread'] );

		$kinds = array(
			1 => 'post',
			2 => 'post',
			3 => 'reply',
			4 => 'quote',
			5 => 'post',
			7 => 'post',
		);
		foreach ( $kinds as $day => $kind ) {
			$post_id = Wall::find( 'bluesky', $this->at_uri( self::DID, $this->tid( $this->time( $day ) ) ) );
			$this->assertGreaterThan( 0, $post_id, "Post of day $day" );
			$this->assertSame( $account, Taxonomies::account_id( $post_id ) );
			$this->assertSame( $kind, Taxonomies::get_kind( $post_id ), "Kind of day $day" );
		}
		$repost = Wall::find( 'bluesky', $this->at_uri( self::DID, $this->tid( $this->time( 6 ) ), 'app.bsky.feed.repost' ) );
		$this->assertSame( 'repost', Taxonomies::get_kind( $repost ) );
		$this->assertTrue( ! empty( Wall::quoted( $repost )['unavailable'] ) );

		$quote = Wall::find( 'bluesky', $this->at_uri( self::DID, $this->tid( $this->time( 4 ) ) ) );
		$this->assertSame( 'other.example', Wall::quoted( $quote )['author_handle'] );

		// The picture: checked, stored once, marked as an import copy.
		$first = Wall::find( 'bluesky', $this->at_uri( self::DID, $this->tid( $this->time( 1 ) ) ) );
		$media = Entry::media_ids( $first );
		$this->assertCount( 1, $media );
		$this->assertSame( Wall::COPIED, get_post_meta( $media[0], Entry::META_COPIED, true ) );
		$this->assertSame( (string) Cid::of_raw( $this->png() ), get_post_meta( $media[0], Bluesky_Resolver::BLOB_META, true ) );
		$this->assertSame( 'A dot', get_post_meta( $media[0], '_wp_attachment_image_alt', true ) );
		$this->assertSame( array( $media[0] ), $known );

		// Only public lookups: the account's identity document, its own pictures on its own server, other people's posts.
		$hosts = array_unique( array_map( static fn( array $r ): string => (string) wp_parse_url( $r['url'], PHP_URL_HOST ), $this->requests ) );
		$this->assertEqualsCanonicalizing( array( 'plc.directory', 'pds.example', 'public.api.bsky.app' ), $hosts );
		$this->assertCount( 3, $this->requests );
		foreach ( $this->requests as $request ) {
			$this->assertSame( 'GET', $request['args']['method'] ?? 'GET' );
			if ( str_contains( $request['url'], 'getPosts' ) ) {
				$this->assertStringNotContainsString( rawurlencode( self::DID ), $request['url'], 'Own posts are never looked up.' );
			}
		}

		// A second job on the same export: everything is a duplicate, nothing is downloaded.
		$again          = $this->job( Bluesky_Runner::prepare( $path, $account ) );
		$this->requests = array();
		$this->assertSame( 7, Bluesky_Runner::dry_run( $again )['duplicates'] );
		$second = Bluesky_Runner::run( $again );
		$this->assertSame( 'done', $second['status'] );
		$this->assertSame( 0, $second['stats']['imported'] );
		$this->assertSame( 7, $second['stats']['duplicate'] );
		$this->assertSame( array(), $this->requests );
	}

	public function test_a_blob_whose_cid_does_not_match_is_refused(): void {
		$cid = (string) Cid::of_raw( $this->png() );
		$this->http[ self::PDS . '/xrpc/com.atproto.sync.getBlob*' ] = array( 200, $this->png() . 'tampered' );
		$result = Bluesky_Resolver::fetch_blob( self::PDS, self::DID, $cid );
		$this->assertWPError( $result );
		$this->assertSame( 'flaghoist_log_import_corrupt', $result->get_error_code() );

		$this->assertSame( 'flaghoist_log_import_cid', Bluesky_Resolver::fetch_blob( self::PDS, self::DID, 'not-a-cid' )->get_error_code() );

		// In a run: the post comes in without the picture, the reason is listed, nothing is stored.
		$account = $this->account( 'bluesky', 'bluesky' );
		$records = $this->records();
		$rkey    = $this->tid( $this->time( 1 ) );
		$this->answer_network( $this->png() . 'tampered' );
		$id      = $this->job( Bluesky_Runner::prepare( $this->file( $this->car( array( 'app.bsky.feed.post/' . $rkey => $records[ 'app.bsky.feed.post/' . $rkey ] ) ) ), $account ) );
		$summary = Bluesky_Runner::run( $id );

		$this->assertSame( 1, $summary['stats']['imported'] );
		$this->assertSame( 0, $summary['stats']['pictures'] );
		$this->assertSame( array(), Entry::media_ids( Wall::find( 'bluesky', $this->at_uri( self::DID, $rkey ) ) ) );
		$this->assertSame( 0, Bluesky_Resolver::existing_image( $cid ) );
		$this->assertStringContainsString( 'fingerprint', implode( ' ', array_column( $summary['notes'], 'text' ) ) );
	}

	public function test_cbor_accepts_a_large_but_reasonable_block(): void {
		$list = Cbor::decode( "\x99\x27\x0f" . str_repeat( "\x00", 9999 ) );
		$this->assertCount( 9999, $list );
		$this->assertInstanceOf( Cid::class, Cbor::decode( "\xd8\x2a\x58\x25\x00" . Cid::of_raw( 'x' )->binary() ) );
	}

	public function test_mapper_reads_early_pictures_and_notes_unreadable_ones(): void {
		$png = $this->png();
		$m   = Bluesky_Mapper::map_post(
			$this->tid( $this->time( 9 ) ),
			array(
				'$type'     => 'app.bsky.feed.post',
				'text'      => 'Early days',
				'createdAt' => $this->iso( 9 ),
				'embed'     => array(
					'$type'  => 'app.bsky.embed.images',
					'images' => array(
						array(
							'image' => array(
								'cid'      => (string) Cid::of_raw( $png ),
								'mimeType' => 'image/png',
							),
							'alt'   => 'Early',
						),
						array( 'image' => array( 'cid' => 'not-a-cid' ) ),
					),
				),
			),
			$this->context()
		);
		$this->assertCount( 1, $m['blobs'] );
		$this->assertSame( (string) Cid::of_raw( $png ), $m['blobs']['image-0']['cid'] );
		$this->assertStringContainsString( 'Only 1 of the 2', implode( ' ', $m['notes'] ) );
	}

	public function test_prepare_refuses_an_export_of_another_account(): void {
		$account = $this->account( 'bluesky', 'bluesky' );
		$this->answer_network( '', 'someone-else.example' );
		$result = Bluesky_Runner::prepare( $this->file( $this->car( $this->records() ) ), $account );
		$this->assertWPError( $result );
		$this->assertSame( 'flaghoist_log_import_wrong_account', $result->get_error_code() );
		$this->assertStringContainsString( 'someone-else.example', $result->get_error_message() );
	}

	public function test_a_deleted_account_is_imported_without_pictures(): void {
		$account = $this->account( 'bluesky', 'bluesky' );
		$this->answer_network();
		$this->http[ Bluesky_Resolver::DIRECTORY . self::DID ] = array( 410, '' );
		$id      = $this->job( Bluesky_Runner::prepare( $this->file( $this->car( $this->records() ) ), $account ) );
		$summary = Bluesky_Runner::run( $id );

		$this->assertSame( 'done', $summary['status'] );
		$this->assertSame( 7, $summary['stats']['imported'] );
		$this->assertSame( 0, $summary['stats']['pictures'] );
		$this->assertSame( array(), array_filter( $this->requests, static fn( array $r ): bool => str_contains( $r['url'], 'getBlob' ) ) );
		$notes = implode( ' ', array_column( $summary['notes'], 'text' ) );
		$this->assertStringContainsString( 'may have been deleted', $notes );
		$this->assertStringContainsString( 'data server is not known', $notes );
	}

	public function test_a_refused_picture_is_noted_and_its_post_imported(): void {
		$account = $this->account( 'bluesky', 'bluesky' );
		$this->answer_network();
		$this->http[ self::PDS . '/xrpc/com.atproto.sync.getBlob*' ] = array( 400, '{"error":"RepoDeactivated"}' );
		$id      = $this->job( Bluesky_Runner::prepare( $this->file( $this->car( $this->records() ) ), $account ) );
		$summary = Bluesky_Runner::run( $id );

		$this->assertSame( 'done', $summary['status'] );
		$this->assertSame( 7, $summary['stats']['imported'] );
		$this->assertSame( 0, $summary['stats']['failed'] );
		$this->assertStringContainsString( 'HTTP 400', implode( ' ', array_column( $summary['notes'], 'text' ) ) );
	}

	public function test_a_server_error_holds_its_post_back_without_blocking_the_rest(): void {
		$account = $this->account( 'bluesky', 'bluesky' );
		$this->answer_network();
		$this->http[ self::PDS . '/xrpc/com.atproto.sync.getBlob*' ] = array( 503, '' );
		$id      = $this->job( Bluesky_Runner::prepare( $this->file( $this->car( $this->records() ) ), $account ) );
		$summary = Bluesky_Runner::run( $id );

		$this->assertSame( 'done', $summary['status'] );
		$this->assertSame( 6, $summary['stats']['imported'] );
		$this->assertSame( 1, $summary['stats']['failed'] );
		$this->assertSame( 0, Wall::find( 'bluesky', $this->at_uri( self::DID, $this->tid( $this->time( 1 ) ) ) ) );
		$this->assertSame( 'failed', $summary['problems'][ count( $summary['problems'] ) - 1 ]['kind'] );
	}

	public function test_a_refused_lookup_batch_is_asked_address_by_address(): void {
		$account = $this->account( 'bluesky', 'bluesky' );
		$this->answer_network();
		$single = Bluesky_Resolver::API . '/xrpc/app.bsky.feed.getPosts?uris=';
		$this->http[ $single . rawurlencode( $this->at_uri( self::OTHER, 'yyyyyyyyyyyyy' ) ) ] = array(
			200,
			(string) wp_json_encode( array( 'posts' => array( $this->post_view( 'yyyyyyyyyyyyy', 'The post I quoted' ) ) ) ),
		);
		$this->http[ Bluesky_Resolver::API . '/xrpc/app.bsky.feed.getPosts*' ]                 = array( 400, '{"error":"InvalidRequest"}' );
		$id      = $this->job( Bluesky_Runner::prepare( $this->file( $this->car( $this->records() ) ), $account ) );
		$summary = Bluesky_Runner::run( $id );

		$this->assertSame( 'done', $summary['status'] );
		$this->assertSame( 7, $summary['stats']['imported'] );
		$quote = Wall::find( 'bluesky', $this->at_uri( self::DID, $this->tid( $this->time( 4 ) ) ) );
		$this->assertSame( 'other.example', Wall::quoted( $quote )['author_handle'] );
	}

	public function test_an_unreachable_lookup_service_pauses_then_gives_up(): void {
		$account = $this->account( 'bluesky', 'bluesky' );
		$this->answer_network();
		$this->http[ Bluesky_Resolver::API . '/xrpc/app.bsky.feed.getPosts*' ] = array( 503, '' );
		$id = $this->job( Bluesky_Runner::prepare( $this->file( $this->car( $this->records() ) ), $account ) );

		for ( $try = 1; $try < Bluesky_Runner::MAX_TRIES; $try++ ) {
			$summary = Bluesky_Runner::run( $id );
			$this->assertSame( 'paused', $summary['status'], "Try $try" );
			$this->assertSame( 0, $summary['cursor'] );
			$state                 = Job::read( $id, 'state' );
			$state['paused_until'] = 0;
			Job::write( $id, 'state', $state );
		}
		$summary = Bluesky_Runner::run( $id );
		$this->assertSame( 'done', $summary['status'] );
		$this->assertSame( 7, $summary['stats']['imported'] );
		$this->assertStringContainsString( 'could not be reached', implode( ' ', array_column( $summary['notes'], 'text' ) ) );
	}

	public function test_a_step_stops_after_the_post_during_which_its_time_runs_out(): void {
		remove_filter( 'flaghoist_log_import_retry_delays', '__return_empty_array' );
		$one_second = static fn(): array => array( 1 );
		add_filter( 'flaghoist_log_import_retry_delays', $one_second );
		$account    = $this->account( 'bluesky', 'bluesky' );
		$this->answer_network();
		$this->http[ self::PDS . '/xrpc/com.atproto.sync.getBlob*' ] = array( 503, '' );
		$id = $this->job( Bluesky_Runner::prepare( $this->file( $this->car( $this->records() ) ), $account ) );

		// The first post waits a second before its picture's second try: a 1 s step ends right after it.
		$first = Bluesky_Runner::run( $id, 1 );
		remove_filter( 'flaghoist_log_import_retry_delays', $one_second );
		$this->assertSame( 1, $first['cursor'] );
		$this->assertSame( 'running', $first['status'] );

		$rest = Bluesky_Runner::run( $id );
		$this->assertSame( 'done', $rest['status'] );
		$this->assertSame( 7, $rest['cursor'] );
	}

	public function test_authors_hidden_from_logged_out_visitors_keep_only_the_address(): void {
		$account = $this->account( 'bluesky', 'bluesky' );
		$this->answer_network();
		$hidden                      = $this->post_view( 'xxxxxxxxxxxxx', 'Words not to copy' );
		$hidden['author']['labels']  = array(
			array(
				'src' => self::OTHER,
				'val' => Bluesky_Resolver::NO_UNAUTHENTICATED,
			),
		);
		$negated                     = $this->post_view( 'yyyyyyyyyyyyy', 'The post I quoted' );
		$negated['author']['labels'] = array(
			array(
				'val' => Bluesky_Resolver::NO_UNAUTHENTICATED,
				'neg' => true,
			),
		);
		$this->http[ Bluesky_Resolver::API . '/xrpc/app.bsky.feed.getPosts*' ] = array( 200, (string) wp_json_encode( array( 'posts' => array( $hidden, $negated ) ) ) );
		$id      = $this->job( Bluesky_Runner::prepare( $this->file( $this->car( $this->records() ) ), $account ) );
		$summary = Bluesky_Runner::run( $id );

		$reply  = Wall::find( 'bluesky', $this->at_uri( self::DID, $this->tid( $this->time( 3 ) ) ) );
		$quoted = Wall::quoted( $reply );
		$this->assertTrue( ! empty( $quoted['unavailable'] ) );
		$this->assertSame( '', (string) ( $quoted['author_handle'] ?? '' ) );
		$this->assertStringNotContainsString( 'Words not to copy', (string) wp_json_encode( $quoted ) );
		$this->assertStringContainsString( 'logged-out visitors', implode( ' ', array_column( $summary['notes'], 'text' ) ) );

		$quote = Wall::find( 'bluesky', $this->at_uri( self::DID, $this->tid( $this->time( 4 ) ) ) );
		$this->assertSame( 'other.example', Wall::quoted( $quote )['author_handle'] );
	}

	public function test_pictures_of_a_post_that_is_not_inserted_are_removed(): void {
		$account = $this->account( 'bluesky', 'bluesky' );
		$this->answer_network();
		$id = $this->job( Bluesky_Runner::prepare( $this->file( $this->car( $this->records() ) ), $account ) );
		$this->assertTrue( Accounts::delete( $account ) );
		$summary = Bluesky_Runner::run( $id );

		$this->assertSame( 0, $summary['stats']['imported'] );
		$this->assertSame( 7, $summary['stats']['failed'] );
		$this->assertSame( 0, Bluesky_Resolver::existing_image( (string) Cid::of_raw( $this->png() ) ) );
	}

	public function test_records_are_read_at_their_position_and_checked(): void {
		$account = $this->account( 'bluesky', 'bluesky' );
		$this->answer_network();
		$path  = $this->file( $this->car( $this->records() ) );
		$id    = $this->job( Bluesky_Runner::prepare( $path, $account ) );
		$queue = Job::read( $id, 'queue' );
		$rkey  = $this->tid( $this->time( 5 ) );
		$entry = current( array_filter( $queue['items'], static fn( array $e ): bool => $rkey === $e[1] ) );
		$this->assertCount( 6, $entry );

		// The record changes after the job was prepared (same length): it no longer matches its CID and is skipped.
		$bytes                  = (string) file_get_contents( $path );
		$bytes[ $entry[4] + 3 ] = chr( ord( $bytes[ $entry[4] + 3 ] ) ^ 1 );
		file_put_contents( $path, $bytes );

		$summary = Bluesky_Runner::run( $id );
		$this->assertSame( 'done', $summary['status'] );
		$this->assertSame( 6, $summary['stats']['imported'] );
		$this->assertSame( 2, $summary['stats']['skipped'] );
		$this->assertSame( 0, Wall::find( 'bluesky', $this->at_uri( self::DID, $rkey ) ) );
	}

	public function test_prepare_refuses_an_account_on_another_protocol(): void {
		$account = $this->account( 'mastodon-test', 'fediverse' );
		$result  = Bluesky_Runner::prepare( $this->file( $this->car( $this->records() ) ), $account );
		$this->assertWPError( $result );
		$this->assertSame( 'flaghoist_log_import_account', $result->get_error_code() );
		$this->assertSame( array(), $this->requests );
	}
}
