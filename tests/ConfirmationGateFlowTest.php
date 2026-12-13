<?php
/**
 * The confirmation gate end to end: the real tool handler and execute-ability
 * block from ms-wp-abilities.php, against WordPress and MCP Adapter spies.
 *
 * Follows the test plan in spec-elicitation-confirmation.md.
 *
 * @package MS_WP_Abilities
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class ConfirmationGateFlowTest extends TestCase {

	private const TAGGED   = 'ms-wp-abilities/trash-post';
	private const UNTAGGED = 'ms-wp-abilities/create-post';

	protected function setUp(): void {
		require __DIR__ . '/gate-wordpress-stubs.php';
		require __DIR__ . '/../ms-wp-abilities/ms-wp-abilities.php';

		$tagged_meta = array(
			'mcp'          => array( 'public' => true ),
			'confirmation' => array(
				'message' => static fn( array $input ): string => 'Move post ' . ( $input['post_id'] ?? '?' ) . ' to the trash?',
			),
		);
		$this->add( self::TAGGED, $tagged_meta );
		$this->add( 'miriamschwab/trash-post', $tagged_meta );
		$this->add( self::UNTAGGED, array( 'mcp' => array( 'public' => true ) ) );
		$this->add(
			'other-plugin/hidden-tagged',
			array(
				'mcp'          => array( 'public' => false ),
				'confirmation' => array( 'message' => static fn(): string => 'x' ),
			)
		);
		$this->add(
			'other-plugin/delete-endpoint',
			array(
				'mcp'          => array( 'public' => true ),
				'confirmation' => array(
					'message'      => static fn(): string => 'Delete it?',
					'irreversible' => true,
				),
			)
		);
		$this->add(
			'other-plugin/broken-builder',
			array(
				'mcp'          => array( 'public' => true ),
				'confirmation' => array( 'message' => 'no_such_function_anywhere' ),
			)
		);
	}

	private function add( string $name, array $meta ): void {
		$GLOBALS['mswpa_gate_test']['abilities'][ $name ] = new Mswpa_Test_Gate_Ability( $name, $meta );
	}

	private function ability( string $name = self::TAGGED ): Mswpa_Test_Gate_Ability {
		return $GLOBALS['mswpa_gate_test']['abilities'][ $name ];
	}

	/**
	 * @param array<string, mixed> $parameters Parameters.
	 * @param mixed                $context    Call context.
	 * @param string               $name       Ability name.
	 * @return mixed
	 */
	private function call( array $parameters, $context, string $name = self::TAGGED ) {
		return mswpa_confirmation_tool_handler(
			array(
				'ability_name' => $name,
				'parameters'   => $parameters,
			),
			$context
		);
	}

	/**
	 * First round on a client with forms: returns the question and its approval ID.
	 */
	private function ask( array $parameters = array( 'post_id' => 12 ), string $name = self::TAGGED ): string {
		$result = $this->call( $parameters, new Mswpa_Test_Call_Context( true ), $name );
		$this->assertInstanceOf( \WP\MCP\Domain\Tools\McpInputRequired::class, $result );
		return (string) $result->state;
	}

	private function answer( string $id, $content, string $action = 'accept', array $parameters = array( 'post_id' => 12 ), string $name = self::TAGGED ) {
		$response = array( 'action' => $action );
		if ( null !== $content ) {
			$response['content'] = $content;
		}
		return $this->call( $parameters, new Mswpa_Test_Call_Context( true, $id, array( 'confirm' => $response ) ), $name );
	}

	private function approvals(): array {
		return array_filter(
			$GLOBALS['mswpa_gate_test']['options'],
			static fn( $key ) => 0 === strpos( $key, MSWPA_CONFIRM_OPTION_PREFIX ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/** @return string[] Confirmation outcomes in the audit log, oldest first. */
	private function outcomes(): array {
		$log = array_reverse( $GLOBALS['mswpa_gate_test']['options'][ MSWPA_AUDIT_LOG_OPTION ] ?? array() );
		return array_map( static fn( $entry ) => $entry['confirmation'] ?? '', $log );
	}

	public function testFirstRoundStoresABoundApprovalAndAsksWithoutRunning(): void {
		$result = $this->call( array( 'post_id' => 12 ), new Mswpa_Test_Call_Context( true ) );

		$this->assertInstanceOf( \WP\MCP\Domain\Tools\McpInputRequired::class, $result );
		$this->assertMatchesRegularExpression( '/\A[a-f0-9]{32}\z/', (string) $result->state );
		$request = $result->requests['confirm'];
		$this->assertSame( 'elicitation/create', $request['method'] );
		$this->assertSame( 'form', $request['params']['mode'] );
		$this->assertSame( 'Move post 12 to the trash?', $request['params']['message'] );
		$this->assertSame( 'boolean', $request['params']['requestedSchema']['properties']['allow']['type'] );
		$this->assertSame( array( 'allow' ), $request['params']['requestedSchema']['required'] );

		$stored = $GLOBALS['mswpa_gate_test']['options'][ MSWPA_CONFIRM_OPTION_PREFIX . $result->state ];
		$this->assertSame( 5, $stored['binding']['user'] );
		$this->assertSame( 1, $stored['binding']['blog'] );
		$this->assertSame( 'aaaaaaaa-0000-4000-8000-000000000001', $stored['binding']['app_password'] );
		$this->assertSame( MSWPA_CONFIRM_TOOL_NAME, $stored['binding']['tool'] );
		$this->assertSame( self::TAGGED, $stored['binding']['ability'] );
		$this->assertSame( hash( 'sha256', '{"post_id":12}' ), $stored['binding']['input_hash'] );
		$this->assertEqualsWithDelta( time() + 600, $stored['expires'], 2 );
		$this->assertFalse( $GLOBALS['mswpa_gate_test']['autoload'][ MSWPA_CONFIRM_OPTION_PREFIX . $result->state ], 'Approvals are not autoloaded.' );
		$this->assertSame( 0, $this->ability()->runs );
	}

	public function testAllowRunsTheAbilityOnceAndUsesUpTheApproval(): void {
		$id     = $this->ask();
		$result = $this->answer( $id, array( 'allow' => true ) );

		$this->assertSame( array( 'ran' => self::TAGGED ), $result );
		$this->assertSame( 1, $this->ability()->runs );
		$this->assertSame( array(), $this->approvals() );
		$this->assertSame( array( MSWPA_CONFIRMATION_CONFIRMED ), $this->outcomes() );
	}

	public function testASecondRetryWithTheSameApprovalIsRefused(): void {
		$id = $this->ask();
		$this->answer( $id, array( 'allow' => true ) );
		$again = $this->answer( $id, array( 'allow' => true ) );

		$this->assertInstanceOf( WP_Error::class, $again );
		$this->assertSame( 'confirmation_refused', $again->get_error_code() );
		$this->assertSame( 1, $this->ability()->runs );
		$this->assertSame( array( MSWPA_CONFIRMATION_CONFIRMED, 'refused:missing' ), $this->outcomes() );
	}

	public function testALostDeleteRaceDoesNotRun(): void {
		$id                                        = $this->ask();
		$GLOBALS['mswpa_gate_test']['fail_delete'] = true;
		$result                                    = $this->answer( $id, array( 'allow' => true ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 0, $this->ability()->runs );
		$this->assertSame( array( 'refused:already-used' ), $this->outcomes() );
	}

	public function testAnotherUserCannotUseTheApproval(): void {
		$id                                 = $this->ask();
		$GLOBALS['mswpa_gate_test']['user'] = 6;
		$this->assertInstanceOf( WP_Error::class, $this->answer( $id, array( 'allow' => true ) ) );
		$this->assertSame( 0, $this->ability()->runs );
		$this->assertSame( array( 'refused:mismatch' ), $this->outcomes() );
		$this->assertCount( 1, $this->approvals(), 'A mismatch leaves the real owner\'s approval alone.' );
	}

	public function testAnotherApplicationPasswordCannotUseTheApproval(): void {
		$id = $this->ask();
		$GLOBALS['mswpa_gate_test']['app_password'] = 'bbbbbbbb-0000-4000-8000-000000000002';
		$this->assertInstanceOf( WP_Error::class, $this->answer( $id, array( 'allow' => true ) ) );
		$this->assertSame( 0, $this->ability()->runs );
	}

	public function testAnotherBlogCannotUseTheApproval(): void {
		$id                                 = $this->ask();
		$GLOBALS['mswpa_gate_test']['blog'] = 2;
		$this->assertInstanceOf( WP_Error::class, $this->answer( $id, array( 'allow' => true ) ) );
		$this->assertSame( 0, $this->ability()->runs );
	}

	public function testChangedParametersCannotUseTheApproval(): void {
		$id     = $this->ask( array( 'post_id' => 12 ) );
		$result = $this->answer( $id, array( 'allow' => true ), 'accept', array( 'post_id' => 13 ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 0, $this->ability()->runs );
	}

	public function testAnApprovalForOneAbilityCannotRunAnother(): void {
		$id     = $this->ask( array( 'post_id' => 12 ) );
		$result = $this->answer( $id, array( 'allow' => true ), 'accept', array( 'post_id' => 12 ), 'other-plugin/delete-endpoint' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 0, $this->ability( 'other-plugin/delete-endpoint' )->runs );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function malformedStates(): array {
		return array(
			'uppercase'        => array( str_repeat( 'A', 32 ) ),
			'short'            => array( str_repeat( 'a', 31 ) ),
			'trailing newline' => array( str_repeat( 'a', 32 ) . "\n" ),
			'option injection' => array( '../mswpa_write_log' ),
			'none'             => array( null ),
		);
	}

	#[DataProvider( 'malformedStates' )]
	public function testAMalformedApprovalIdIsRefused( $state ): void {
		$this->ask();
		$context = new Mswpa_Test_Call_Context( true, $state, array( 'confirm' => array( 'action' => 'accept', 'content' => array( 'allow' => true ) ) ), true );
		$result  = $this->call( array( 'post_id' => 12 ), $context );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 0, $this->ability()->runs );
		$this->assertSame( array( 'refused:bad-state' ), $this->outcomes() );
	}

	public function testAnExpiredApprovalIsRefusedAndDeleted(): void {
		$id = $this->ask();
		$GLOBALS['mswpa_gate_test']['options'][ MSWPA_CONFIRM_OPTION_PREFIX . $id ]['expires'] = time() - 1;
		$result = $this->answer( $id, array( 'allow' => true ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertStringContainsString( 'expired', $result->get_error_message() );
		$this->assertSame( 0, $this->ability()->runs );
		$this->assertSame( array(), $this->approvals() );
		$this->assertSame( array( 'refused:expired' ), $this->outcomes() );
	}

	public function testAllowAsTheStringTrueIsRefused(): void {
		$id     = $this->ask();
		$result = $this->answer( $id, array( 'allow' => 'true' ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 0, $this->ability()->runs );
		$this->assertSame( array(), $this->approvals() );
		$this->assertSame( array( 'refused:invalid-answer' ), $this->outcomes() );
	}

	/**
	 * @return array<string, array{0: string, 1: mixed}>
	 */
	public static function noAnswers(): array {
		return array(
			'decline'     => array( 'decline', null ),
			'cancel'      => array( 'cancel', null ),
			'allow false' => array( 'accept', array( 'allow' => false ) ),
		);
	}

	#[DataProvider( 'noAnswers' )]
	public function testDeclineCancelAndAllowFalseRunNothing( string $action, $content ): void {
		$id     = $this->ask();
		$result = $this->answer( $id, $content, $action );
		$this->assertSame( true, $result['declined'] );
		$this->assertStringContainsString( 'Don\'t retry', $result['message'] );
		$this->assertSame( 0, $this->ability()->runs );
		$this->assertSame( array(), $this->approvals() );
		$this->assertSame( array( MSWPA_CONFIRMATION_DECLINED ), $this->outcomes() );
	}

	public function testAMissingAnswerAsksTheSameQuestionAgain(): void {
		$id      = $this->ask();
		$context = new Mswpa_Test_Call_Context( true, $id, array() );
		$result  = $this->call( array( 'post_id' => 12 ), $context );
		$this->assertInstanceOf( \WP\MCP\Domain\Tools\McpInputRequired::class, $result );
		$this->assertSame( $id, $result->state );
		$this->assertCount( 1, $this->approvals() );
		$this->assertSame( 0, $this->ability()->runs );
	}

	public function testAFailedPermissionCheckOnALaterRoundLeavesTheApprovalUnused(): void {
		$id                          = $this->ask();
		$this->ability()->permitted = false;
		$result                      = $this->answer( $id, array( 'allow' => true ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
		$this->assertCount( 1, $this->approvals() );
		$this->assertSame( 0, $this->ability()->runs );
	}

	public function testInvalidInputIsRefusedBeforeAsking(): void {
		$this->ability()->invalid = 'Writes to /wp/v2/users are blocked.';
		$result                   = $this->call( array( 'post_id' => 12 ), new Mswpa_Test_Call_Context( true ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'Writes to /wp/v2/users are blocked.', $result->get_error_message() );
		$this->assertSame( array(), $this->approvals() );
	}

	public function testAClientWithoutFormsGetsTodaysBehaviorLoggedUnconfirmed(): void {
		$result = $this->call( array( 'post_id' => 12 ), new Mswpa_Test_Call_Context( false ) );
		$this->assertSame( array( 'ran' => self::TAGGED ), $result );
		$this->assertSame( 1, $this->ability()->runs );
		$this->assertSame( array(), $this->approvals() );
		$this->assertSame( array( MSWPA_CONFIRMATION_UNCONFIRMED ), $this->outcomes() );
	}

	public function testWithoutTheInvokedHookTheGateWritesTheEntryItselfOnce(): void {
		$GLOBALS['mswpa_gate_test']['invoked_hook'] = false;
		$this->call( array( 'post_id' => 12 ), null );
		$id = $this->ask();
		$this->answer( $id, array( 'allow' => true ) );
		$this->assertSame( array( MSWPA_CONFIRMATION_UNCONFIRMED, MSWPA_CONFIRMATION_CONFIRMED ), $this->outcomes() );
	}

	public function testAnotherPluginsTaggedAbilityIsLoggedThoughNotInThePolicyTable(): void {
		$id = $this->ask( array(), 'other-plugin/delete-endpoint' );
		$this->answer( $id, array( 'allow' => true ), 'accept', array(), 'other-plugin/delete-endpoint' );
		$this->assertSame( 1, $this->ability( 'other-plugin/delete-endpoint' )->runs );
		$this->assertSame( array( MSWPA_CONFIRMATION_CONFIRMED ), $this->outcomes() );
	}

	public function testIrreversibleAbilitiesSaySo(): void {
		$result = $this->call( array(), new Mswpa_Test_Call_Context( true ), 'other-plugin/delete-endpoint' );
		$this->assertSame( 'Delete it? This can\'t be undone.', $result->requests['confirm']['params']['message'] );
	}

	public function testAnAliasRunsThroughTheGateAsItsCanonicalAbility(): void {
		$id = $this->ask( array( 'post_id' => 12 ), 'miriamschwab/trash-post' );
		$this->answer( $id, array( 'allow' => true ), 'accept', array( 'post_id' => 12 ), 'miriamschwab/trash-post' );
		$this->assertSame( 1, $this->ability()->runs, 'The canonical ability ran.' );
		$this->assertSame( 0, $this->ability( 'miriamschwab/trash-post' )->runs );
	}

	public function testTheGateRefusesUntaggedUnknownAndHiddenAbilities(): void {
		$untagged = $this->call( array(), new Mswpa_Test_Call_Context( true ), self::UNTAGGED );
		$this->assertSame( 'confirmation_not_needed', $untagged->get_error_code() );
		$unknown = $this->call( array(), new Mswpa_Test_Call_Context( true ), 'nope/nothing' );
		$this->assertSame( 'ability_not_found', $unknown->get_error_code() );
		$hidden = $this->call( array(), new Mswpa_Test_Call_Context( true ), 'other-plugin/hidden-tagged' );
		$this->assertSame( 'ability_not_found', $hidden->get_error_code() );
		$this->assertSame( 0, $this->ability( self::UNTAGGED )->runs );
		$this->assertSame( array(), $this->approvals() );
	}

	public function testABuilderThatCannotBeCalledRefusesInsteadOfAskingBlank(): void {
		$result = $this->call( array(), new Mswpa_Test_Call_Context( true ), 'other-plugin/broken-builder' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( array(), $this->approvals() );
		$this->assertSame( array( 'refused:no-message' ), $this->outcomes() );
	}

	// ---------------------------------------------------------------------
	// The execute-ability block.
	// ---------------------------------------------------------------------

	private function through_execute_ability( string $name, array $parameters = array( 'post_id' => 12 ) ) {
		return mswpa_confirmation_block_bypass(
			array(
				'ability_name' => $name,
				'parameters'   => $parameters,
			),
			'mcp-adapter-execute-ability',
			new Mswpa_Test_Backed_Tool( 'mcp-adapter/execute-ability' )
		);
	}

	public function testATaggedAbilityThroughExecuteAbilityIsRedirected(): void {
		$result = $this->through_execute_ability( self::TAGGED );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'confirmation_required', $result->get_error_code() );
		$this->assertStringContainsString( MSWPA_CONFIRM_TOOL_NAME, $result->get_error_message() );
		$this->assertSame( array( MSWPA_CONFIRMATION_REDIRECTED ), $this->outcomes() );
	}

	public function testTheAliasCannotWalkAroundTheBlock(): void {
		$result = $this->through_execute_ability( 'miriamschwab/trash-post' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertStringContainsString( self::TAGGED, $result->get_error_message(), 'Reported under its canonical name.' );
	}

	public function testTheAliasIsBlockedEvenIfItsOwnRegistrationLostTheTag(): void {
		// The lookup canonicalizes first, so an alias registered without the tag is still caught.
		$this->ability( 'miriamschwab/trash-post' )->meta = array( 'mcp' => array( 'public' => true ) );
		$this->assertInstanceOf( WP_Error::class, $this->through_execute_ability( 'miriamschwab/trash-post' ) );
	}

	public function testAnUntaggedAbilityPassesUntouched(): void {
		$args = array(
			'ability_name' => self::UNTAGGED,
			'parameters'   => array( 'title' => 'x' ),
		);
		$this->assertSame( $args, mswpa_confirmation_block_bypass( $args, 'mcp-adapter-execute-ability', new Mswpa_Test_Backed_Tool( 'mcp-adapter/execute-ability' ) ) );
		$this->assertSame( array(), $this->outcomes() );
	}

	public function testExecuteAbilityWrappedInItselfIsLookedThrough(): void {
		$result = $this->through_execute_ability(
			'mcp-adapter/execute-ability',
			array(
				'ability_name' => 'miriamschwab/trash-post',
				'parameters'   => array( 'post_id' => 12 ),
			)
		);
		$this->assertInstanceOf( WP_Error::class, $result );
	}

	public function testATaggedAbilityExposedAsItsOwnToolIsBlocked(): void {
		$result = mswpa_confirmation_block_bypass( array( 'post_id' => 12 ), 'some-server-trash-post', new Mswpa_Test_Backed_Tool( self::TAGGED ) );
		$this->assertInstanceOf( WP_Error::class, $result );
	}

	public function testDirectToolsIncludingTheGateAreNeverBlocked(): void {
		$args = array(
			'ability_name' => self::TAGGED,
			'parameters'   => array( 'post_id' => 12 ),
		);
		$this->assertSame( $args, mswpa_confirmation_block_bypass( $args, MSWPA_CONFIRM_TOOL_NAME, new Mswpa_Test_Backed_Tool( null ) ) );
	}

	public function testAnEarlierFiltersErrorIsKept(): void {
		$error = new WP_Error( 'earlier', 'stop' );
		$this->assertSame( $error, mswpa_confirmation_block_bypass( $error, 'mcp-adapter-execute-ability', new Mswpa_Test_Backed_Tool( 'mcp-adapter/execute-ability' ) ) );
	}

	public function testTheToolIsAddedToTheDefaultServer(): void {
		$config = mswpa_confirmation_server_config( array( 'tools' => array( 'mcp-adapter/execute-ability' ) ) );
		$this->assertCount( 2, $config['tools'] );
		$tool = $config['tools'][1];
		$this->assertInstanceOf( \WP\MCP\Domain\Tools\McpTool::class, $tool );
		$this->assertSame( MSWPA_CONFIRM_TOOL_NAME, $tool->config['name'] );
		$this->assertSame( 'mswpa_confirmation_tool_handler', $tool->config['handler'] );
		$this->assertSame( array( 'ability_name', 'parameters' ), $tool->config['inputSchema']['required'] );
	}

	public function testTaggedDescriptionsTellAgentsToUseTheGate(): void {
		$args = mswpa_confirmation_describe_ability(
			array(
				'description' => 'Move a post to the trash.',
				'meta'        => array( 'confirmation' => array( 'message' => 'strlen' ) ),
			),
			self::TAGGED
		);
		$this->assertStringStartsWith( 'Move a post to the trash. Call through ' . MSWPA_CONFIRM_TOOL_NAME, $args['description'] );
		$this->assertSame( $args, mswpa_confirmation_describe_ability( $args, self::TAGGED ), 'Applied once only.' );
		$plain = array( 'description' => 'Get posts.' );
		$this->assertSame( $plain, mswpa_confirmation_describe_ability( $plain, 'ms-wp-abilities/get-posts' ) );
	}
}
