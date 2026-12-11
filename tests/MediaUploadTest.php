<?php
/**
 * Tests for the one-time media upload helpers.
 *
 * @package MS_WP_Abilities
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers includes/media-upload.php.
 */
class MediaUploadTest extends TestCase {

	public function testIssuedTokenShapeIsWellformed(): void {
		$this->assertTrue( mswpa_upload_token_is_wellformed( bin2hex( random_bytes( 32 ) ) ) );
	}

	/**
	 * Values that must never be treated as a token.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function malformedTokens(): array {
		return array(
			'empty'        => array( '' ),
			'null'         => array( null ),
			'array'        => array( array( 'a' ) ),
			'too short'    => array( str_repeat( 'a', 63 ) ),
			'too long'     => array( str_repeat( 'a', 65 ) ),
			'uppercase'    => array( str_repeat( 'A', 64 ) ),
			'non-hex'      => array( str_repeat( 'g', 64 ) ),
			'trailing nl'  => array( str_repeat( 'a', 64 ) . "\n" ),
			'sql-ish'      => array( str_repeat( 'a', 60 ) . "' OR" ),
		);
	}

	/**
	 * @param mixed $token Candidate token.
	 */
	#[DataProvider( 'malformedTokens' )]
	public function testMalformedTokensAreRejected( $token ): void {
		$this->assertFalse( mswpa_upload_token_is_wellformed( $token ) );
	}

	public function testTokenIsStoredHashedNotInTheClear(): void {
		$token = str_repeat( 'ab', 32 );
		$key   = mswpa_upload_token_key( $token );

		$this->assertStringStartsWith( MSWPA_UPLOAD_TRANSIENT_PREFIX, $key );
		$this->assertStringNotContainsString( $token, $key );
		$this->assertSame( MSWPA_UPLOAD_TRANSIENT_PREFIX . hash( 'sha256', $token ), $key );
		$this->assertLessThanOrEqual( 172, strlen( $key ) );
	}

	public function testLiveRecordReturnsItsUser(): void {
		$this->assertSame(
			5,
			mswpa_upload_check_record(
				array(
					'user_id' => 5,
					'expires' => 1000,
				),
				999
			)
		);
	}

	public function testRecordPastItsExpiryIsExpired(): void {
		$record = array(
			'user_id' => 5,
			'expires' => 1000,
		);
		$this->assertSame( 'expired_token', mswpa_upload_check_record( $record, 1000 ) );
		$this->assertSame( 'expired_token', mswpa_upload_check_record( $record, 5000 ) );
	}

	/**
	 * Stored values that must not unlock an upload.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function invalidRecords(): array {
		return array(
			'missing'    => array( false ),
			'string'     => array( 'yes' ),
			'no user'    => array( array( 'expires' => 9999 ) ),
			'no expiry'  => array( array( 'user_id' => 5 ) ),
			'user zero'  => array(
				array(
					'user_id' => 0,
					'expires' => 9999,
				),
			),
			'user text'  => array(
				array(
					'user_id' => 'admin',
					'expires' => 9999,
				),
			),
		);
	}

	/**
	 * @param mixed $record Stored record.
	 */
	#[DataProvider( 'invalidRecords' )]
	public function testInvalidRecordsAreRejected( $record ): void {
		$this->assertSame( 'invalid_token', mswpa_upload_check_record( $record, 100 ) );
	}

	public function testSizeLimitIsTheSmallerOfSiteAndCap(): void {
		$this->assertSame( 2097152, mswpa_upload_size_limit( 2097152 ) );
		$this->assertSame( MSWPA_UPLOAD_MAX_BYTES, mswpa_upload_size_limit( 64 * 1048576 ) );
		$this->assertSame( MSWPA_UPLOAD_MAX_BYTES, mswpa_upload_size_limit( 0 ) );
	}

	public function testHeaderTextDecodesPercentEncoding(): void {
		$this->assertSame( 'Miriam’s headshot, 2026', mswpa_upload_header_text( rawurlencode( 'Miriam’s headshot, 2026' ) ) );
		$this->assertSame( 'plain text', mswpa_upload_header_text( 'plain text' ) );
	}

	public function testHeaderTextDropsControlCharactersAndTrims(): void {
		$this->assertSame( 'ab', mswpa_upload_header_text( rawurlencode( " a\nb\r\x00 " ) ) );
	}

	public function testHeaderTextIsCapped(): void {
		$this->assertSame( MSWPA_UPLOAD_MAX_TEXT, mb_strlen( mswpa_upload_header_text( str_repeat( 'é', 400 ) ) ) );
	}

	public function testHeaderTextRejectsInvalidUtf8(): void {
		$this->assertSame( '', mswpa_upload_header_text( '%FF%FE' ) );
	}

	public function testAbsentHeaderIsEmpty(): void {
		$this->assertSame( '', mswpa_upload_header_text( null ) );
		$this->assertSame( '', mswpa_upload_header_text( '' ) );
	}

	public function testOnlyRasterImageTypesAreAllowed(): void {
		$mimes = array_values( mswpa_upload_allowed_mimes() );
		$this->assertSame( array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif' ), $mimes );
		$this->assertNotContains( 'image/svg+xml', $mimes );
	}

	public function testExampleCommandCarriesUrlTokenAndHeaderNames(): void {
		$token   = str_repeat( 'c', 64 );
		$command = mswpa_upload_example_command( 'https://example.com/wp-json/ms-wp-abilities/v1/upload', $token );

		$this->assertStringContainsString( "'https://example.com/wp-json/ms-wp-abilities/v1/upload'", $command );
		$this->assertStringContainsString( MSWPA_UPLOAD_TOKEN_HEADER . ': ' . $token, $command );
		$this->assertStringContainsString( MSWPA_UPLOAD_FILENAME_HEADER . ':', $command );
		$this->assertStringContainsString( MSWPA_UPLOAD_ALT_HEADER . ':', $command );
		$this->assertStringContainsString( '--data-binary @', $command );
	}
}
