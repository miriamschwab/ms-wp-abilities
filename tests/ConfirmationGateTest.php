<?php
/**
 * The confirmation gate's pure logic (includes/confirmation-gate.php).
 *
 * @package MS_WP_Abilities
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConfirmationGateTest extends TestCase {

	public function testUntaggedMetaIsNotTagged(): void {
		$this->assertFalse( mswpa_confirmation_config( array( 'mcp' => array( 'public' => true ) ) )['tagged'] );
		$this->assertFalse( mswpa_confirmation_config( array( 'confirmation' => null ) )['tagged'] );
		$this->assertFalse( mswpa_confirmation_config( array( 'confirmation' => false ) )['tagged'] );
	}

	public function testAMalformedTagIsStillATagWithNoBuilder(): void {
		foreach ( array( true, 'yes', array(), array( 'message' => 'not_a_function_xyz' ), array( 'message' => 42 ) ) as $value ) {
			$config = mswpa_confirmation_config( array( 'confirmation' => $value ) );
			$this->assertTrue( $config['tagged'], wp_json_encode_compat( $value ) );
			$this->assertNull( $config['message'], wp_json_encode_compat( $value ) );
			$this->assertNull( mswpa_confirmation_message( $config, array() ), 'No message, so the call is refused.' );
		}
	}

	public function testClosuresAndNamedFunctionsAreBuilders(): void {
		$closure = mswpa_confirmation_config( array( 'confirmation' => array( 'message' => static fn( array $in ): string => 'Do ' . $in['x'] . '?' ) ) );
		$this->assertSame( 'Do 1?', mswpa_confirmation_message( $closure, array( 'x' => 1 ) ) );
		$named = mswpa_confirmation_config( array( 'confirmation' => array( 'message' => 'strtoupper' ) ) );
		$this->assertNotNull( $named['message'] );
	}

	public function testIrreversibleIsStrictAndAddsASentence(): void {
		$yes = mswpa_confirmation_config(
			array(
				'confirmation' => array(
					'message'      => static fn(): string => 'Reset?',
					'irreversible' => true,
				),
			)
		);
		$this->assertSame( 'Reset? This can\'t be undone.', mswpa_confirmation_message( $yes, array() ) );
		$truthy = mswpa_confirmation_config(
			array(
				'confirmation' => array(
					'message'      => static fn(): string => 'Reset?',
					'irreversible' => 'yes',
				),
			)
		);
		$this->assertFalse( $truthy['irreversible'] );
	}

	public function testABuilderThatFailsYieldsNoMessage(): void {
		$throws = mswpa_confirmation_config(
			array(
				'confirmation' => array(
					'message' => static function (): string {
						throw new RuntimeException( 'boom' );
					},
				),
			)
		);
		$this->assertNull( mswpa_confirmation_message( $throws, array() ) );
		$blank = mswpa_confirmation_config( array( 'confirmation' => array( 'message' => static fn(): string => "  \n " ) ) );
		$this->assertNull( mswpa_confirmation_message( $blank, array() ) );
		$not_string = mswpa_confirmation_config( array( 'confirmation' => array( 'message' => static fn() => 7 ) ) );
		$this->assertNull( mswpa_confirmation_message( $not_string, array() ) );
	}

	public function testLongMessagesAreCut(): void {
		$long    = mswpa_confirmation_config( array( 'confirmation' => array( 'message' => static fn(): string => str_repeat( 'é', 5000 ) ) ) );
		$message = (string) mswpa_confirmation_message( $long, array() );
		$this->assertSame( MSWPA_CONFIRM_MESSAGE_MAX, mb_strlen( $message ) );
		$this->assertStringEndsWith( '…', $message );
	}

	public function testCanonicalJsonIgnoresKeyOrderButNotListOrder(): void {
		$a = mswpa_confirmation_canonical_json(
			array(
				'b'    => 1,
				'a'    => array(
					'y' => 2,
					'x' => 1,
				),
				'tags' => array( 'one', 'two' ),
			)
		);
		$b = mswpa_confirmation_canonical_json(
			array(
				'tags' => array( 'one', 'two' ),
				'a'    => array(
					'x' => 1,
					'y' => 2,
				),
				'b'    => 1,
			)
		);
		$this->assertSame( $a, $b );
		$this->assertNotSame( mswpa_confirmation_canonical_json( array( 'tags' => array( 'one', 'two' ) ) ), mswpa_confirmation_canonical_json( array( 'tags' => array( 'two', 'one' ) ) ) );
		$this->assertSame( mswpa_confirmation_canonical_json( array( 'a' => 1 ) ), mswpa_confirmation_canonical_json( (object) array( 'a' => 1 ) ) );
		$this->assertNotSame( mswpa_confirmation_canonical_json( array( 'post_id' => 1 ) ), mswpa_confirmation_canonical_json( array( 'post_id' => '1' ) ), 'Types count.' );
	}

	public function testBindingCoversEveryField(): void {
		$base = mswpa_confirmation_binding( 5, 1, 'uuid-a', 'tool', 'ns/ability', array( 'post_id' => 1 ) );
		$this->assertSame( array( 'user', 'blog', 'app_password', 'tool', 'ability', 'input_hash' ), array_keys( $base ) );
		$variants = array(
			mswpa_confirmation_binding( 6, 1, 'uuid-a', 'tool', 'ns/ability', array( 'post_id' => 1 ) ),
			mswpa_confirmation_binding( 5, 2, 'uuid-a', 'tool', 'ns/ability', array( 'post_id' => 1 ) ),
			mswpa_confirmation_binding( 5, 1, 'uuid-b', 'tool', 'ns/ability', array( 'post_id' => 1 ) ),
			mswpa_confirmation_binding( 5, 1, 'uuid-a', 'other', 'ns/ability', array( 'post_id' => 1 ) ),
			mswpa_confirmation_binding( 5, 1, 'uuid-a', 'tool', 'ns/other', array( 'post_id' => 1 ) ),
			mswpa_confirmation_binding( 5, 1, 'uuid-a', 'tool', 'ns/ability', array( 'post_id' => 2 ) ),
		);
		$record = mswpa_confirmation_record( $base, 1000 );
		foreach ( $variants as $variant ) {
			$this->assertSame( 'mismatch', mswpa_confirmation_check_record( $record, $variant, 1000 ) );
		}
		$this->assertSame( '', mswpa_confirmation_check_record( $record, $base, 1000 ) );
	}

	public function testRecordChecks(): void {
		$binding = mswpa_confirmation_binding( 5, 1, '', 'tool', 'ns/a', array() );
		$record  = mswpa_confirmation_record( $binding, 1000 );
		$this->assertSame( 1600, $record['expires'], 'Ten minutes.' );
		$this->assertSame( '', mswpa_confirmation_check_record( $record, $binding, 1600 ) );
		$this->assertSame( 'expired', mswpa_confirmation_check_record( $record, $binding, 1601 ) );
		$this->assertSame( 'missing', mswpa_confirmation_check_record( false, $binding, 1000 ) );
		$this->assertSame( 'malformed', mswpa_confirmation_check_record( 'x', $binding, 1000 ) );
		$this->assertSame( 'malformed', mswpa_confirmation_check_record( array( 'binding' => $binding ), $binding, 1000 ) );
		$this->assertSame(
			'malformed',
			mswpa_confirmation_check_record(
				array(
					'binding' => $binding,
					'expires' => '1600',
				),
				$binding,
				1000
			)
		);
		$loose            = $record;
		$loose['binding'] = array_map( 'strval', $binding );
		$this->assertSame( 'mismatch', mswpa_confirmation_check_record( $loose, $binding, 1000 ), 'Compared strictly.' );
		$this->assertTrue( mswpa_confirmation_record_is_stale( $record, 1601 ) );
		$this->assertFalse( mswpa_confirmation_record_is_stale( $record, 1600 ) );
		$this->assertTrue( mswpa_confirmation_record_is_stale( 'junk', 0 ) );
	}

	/**
	 * @return array<string, array{0: mixed, 1: bool}>
	 */
	public static function ids(): array {
		return array(
			'valid'            => array( str_repeat( 'a1', 16 ), true ),
			'uppercase'        => array( str_repeat( 'A1', 16 ), false ),
			'31 chars'         => array( str_repeat( 'a', 31 ), false ),
			'33 chars'         => array( str_repeat( 'a', 33 ), false ),
			'trailing newline' => array( str_repeat( 'a', 32 ) . "\n", false ),
			'non-hex'          => array( str_repeat( 'g', 32 ), false ),
			'integer'          => array( 12345, false ),
			'null'             => array( null, false ),
		);
	}

	#[DataProvider( 'ids' )]
	public function testApprovalIdFormat( $id, bool $valid ): void {
		$this->assertSame( $valid, mswpa_confirmation_is_valid_id( $id ) );
	}

	/**
	 * @return array<string, array{0: mixed, 1: string}>
	 */
	public static function answers(): array {
		$accept = static fn( $content ): array => array(
			'confirm' => array(
				'action'  => 'accept',
				'content' => $content,
			),
		);
		return array(
			'allow true'         => array( $accept( array( 'allow' => true ) ), 'allow' ),
			'allow false'        => array( $accept( array( 'allow' => false ) ), 'decline' ),
			'allow "true"'       => array( $accept( array( 'allow' => 'true' ) ), 'invalid' ),
			'allow 1'            => array( $accept( array( 'allow' => 1 ) ), 'invalid' ),
			'accept, no allow'   => array( $accept( array() ), 'invalid' ),
			'accept, no content' => array( array( 'confirm' => array( 'action' => 'accept' ) ), 'invalid' ),
			'decline'            => array( array( 'confirm' => array( 'action' => 'decline' ) ), 'decline' ),
			'cancel'             => array( array( 'confirm' => array( 'action' => 'cancel' ) ), 'decline' ),
			'unknown action'     => array( array( 'confirm' => array( 'action' => 'maybe' ) ), 'invalid' ),
			'no action'          => array( array( 'confirm' => array() ), 'invalid' ),
			'other key only'     => array( array( 'other' => array( 'action' => 'accept' ) ), 'missing' ),
			'empty'              => array( array(), 'missing' ),
			'not an array'       => array( 'yes', 'missing' ),
		);
	}

	#[DataProvider( 'answers' )]
	public function testAnswersAreReadStrictly( $responses, string $expected ): void {
		$this->assertSame( $expected, mswpa_confirmation_read_answer( $responses ) );
		// The adapter hands responses over as decoded objects; same answer either way.
		$this->assertSame( $expected, mswpa_confirmation_read_answer( json_decode( (string) wp_json_encode_fallback( $responses ) ) ) );
	}

	public function testTheFormAsksOneRequiredBoolean(): void {
		$requests = mswpa_confirmation_input_requests( 'Trash it?' );
		$this->assertSame( array( MSWPA_CONFIRM_REQUEST_KEY ), array_keys( $requests ) );
		$params = $requests[ MSWPA_CONFIRM_REQUEST_KEY ]['params'];
		$this->assertSame( 'Trash it?', $params['message'] );
		$this->assertSame( array( 'allow' ), array_keys( $params['requestedSchema']['properties'] ) );
		$this->assertSame( 'Allow', $params['requestedSchema']['properties']['allow']['title'] );
	}

	public function testBlockLooksThroughExecuteAbilityAndCanonicalizes(): void {
		$seen      = array();
		$is_tagged = static function ( string $name ) use ( &$seen ): bool {
			$seen[] = $name;
			return 'ms-wp-abilities/trash-post' === $name;
		};
		$this->assertSame( 'ms-wp-abilities/trash-post', mswpa_confirmation_blocked_ability( 'mcp-adapter/execute-ability', array( 'ability_name' => 'miriamschwab/trash-post' ), $is_tagged ) );
		$this->assertSame( array( 'ms-wp-abilities/trash-post' ), $seen, 'Looked up by canonical name only.' );
		$this->assertNull( mswpa_confirmation_blocked_ability( 'mcp-adapter/execute-ability', array( 'ability_name' => 'ms-wp-abilities/get-posts' ), $is_tagged ) );
		$this->assertNull( mswpa_confirmation_blocked_ability( null, array( 'ability_name' => 'ms-wp-abilities/trash-post' ), $is_tagged ), 'Direct tools pass.' );
		$this->assertNull( mswpa_confirmation_blocked_ability( 'mcp-adapter/execute-ability', array(), $is_tagged ) );
		$this->assertSame( 'ms-wp-abilities/trash-post', mswpa_confirmation_blocked_ability( 'miriamschwab/trash-post', array(), $is_tagged ), 'A flat tool for the alias.' );
		$this->assertSame(
			'ms-wp-abilities/trash-post',
			mswpa_confirmation_blocked_ability(
				'mcp-adapter/execute-ability',
				(object) array(
					'ability_name' => 'mcp-adapter/execute-ability',
					'parameters'   => array( 'ability_name' => 'miriamschwab/trash-post' ),
				),
				$is_tagged
			)
		);
		$deep = array( 'ability_name' => 'ms-wp-abilities/trash-post' );
		for ( $i = 0; $i < 5; $i++ ) {
			$deep = array(
				'ability_name' => 'mcp-adapter/execute-ability',
				'parameters'   => $deep,
			);
		}
		$this->assertNull( mswpa_confirmation_blocked_ability( 'mcp-adapter/execute-ability', $deep, $is_tagged ), 'Nesting past the guard stops, and the adapter refuses execute-ability as a target anyway.' );
	}

	public function testToolDescriptionListsTheTaggedAbilitiesSorted(): void {
		$text = mswpa_confirmation_tool_description( array( 'b/two', 'a/one', 'b/two' ) );
		$this->assertStringEndsWith( 'Abilities that need it: a/one, b/two.', $text );
		$this->assertStringNotContainsString( 'Abilities that need it', mswpa_confirmation_tool_description( array() ) );
	}

	public function testFieldSummaryHidesSecretsAndShortensValues(): void {
		$summary = mswpa_confirmation_fields_summary(
			array(
				'status'   => 'approved',
				'api_key'  => 'sk-live-123',
				'password' => 'hunter2',
				'content'  => str_repeat( 'x', 200 ),
				'meta'     => array( 'a' => 1 ),
			)
		);
		$this->assertStringContainsString( 'status: approved', $summary );
		$this->assertStringNotContainsString( 'sk-live', $summary );
		$this->assertStringNotContainsString( 'hunter2', $summary );
		$this->assertStringContainsString( 'api_key: [hidden]', $summary );
		$this->assertStringContainsString( 'meta: {"a":1}', $summary );
		$this->assertLessThan( 80, strlen( (string) strstr( $summary, 'content: ' ) ) - strlen( (string) strstr( $summary, ', meta' ) ) );
		$this->assertSame( 'a: 1, b: 2, and 1 more', mswpa_confirmation_fields_summary( array( 'a' => 1, 'b' => 2, 'c' => 3 ), 2 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short fixture.
		$this->assertSame( '', mswpa_confirmation_fields_summary( array() ) );
	}

	public function testCatalogSentenceNamesTheAbilities(): void {
		$this->assertSame( '', mswpa_confirmation_catalog_sentence( array() ) );
		$this->assertStringEndsWith( 'execute-ability refuses them: a/one, b/two.', mswpa_confirmation_catalog_sentence( array( 'b/two', 'a/one' ) ) );
	}

	public function testRedirectMessageNamesTheTool(): void {
		$this->assertSame(
			'ms-wp-abilities/trash-post needs the user\'s confirmation. Call execute-ability-with-confirmation with the same ability_name and parameters.',
			mswpa_confirmation_redirect_message( 'ms-wp-abilities/trash-post' )
		);
	}

	public function testAuditEntriesCarryTheOutcomeOnlyWhenThereIsOne(): void {
		$plain = mswpa_audit_entry( 'ms-wp-abilities/create-post', array( 'title' => 'x' ), 5, 100 );
		$this->assertArrayNotHasKey( 'confirmation', $plain );
		$gated = mswpa_audit_entry( 'ms-wp-abilities/trash-post', array( 'post_id' => 9 ), 5, 100, 'confirmed' );
		$this->assertSame( 'confirmed', $gated['confirmation'] );
		$this->assertSame( array( 'post_id' => '9' ), $gated['values'] );
	}

	public function testCatalogCarriesTheGateSentenceOnlyWhenGiven(): void {
		$rows = array(
			array(
				'name'        => 'ms-wp-abilities/trash-post',
				'label'       => 'Trash Post',
				'description' => 'Trash a post.',
			),
		);
		$this->assertStringNotContainsString( 'confirmation', mswpa_build_ability_catalog( $rows ) );
		$this->assertStringContainsString( 'Use the gate.', strtok( mswpa_build_ability_catalog( $rows, 'Use the gate.' ), "\n" ) );
	}
}
