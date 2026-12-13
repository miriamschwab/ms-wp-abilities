<?php
/**
 * Tests for the ability policy table and the REST exposure filter.
 *
 * The drift tests here are the reason the policy table is worth having. Three
 * behaviors read from it — REST exposure, the capability floor, and which
 * invocations reach the audit log — and all three fail silently and invisibly if
 * an ability is added to ms-wp-abilities.php without a matching entry. So these
 * tests parse the registrations out of the plugin file and compare them against
 * the table, and fail the build on any mismatch in either direction.
 *
 * @package MS_WP_Abilities
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers mswpa_ability_policy() and mswpa_force_no_rest_exposure().
 */
class AbilityPolicyTest extends TestCase {

	/**
	 * Ability name => capability, parsed out of the plugin's registrations.
	 *
	 * Parsing lives in mswpa_test_parse_registrations() (tests/bootstrap.php) so
	 * this test and AbilityAuditLogTest read the registrations through one
	 * parser rather than two.
	 *
	 * @return array<string, string> Registered ability name => capability checked.
	 */
	private function registeredAbilities(): array {
		$parsed = mswpa_test_parse_registrations();
		$this->assertNotEmpty( $parsed, 'Parsed no abilities out of the plugin file — the parser has drifted.' );

		$caps = array();
		foreach ( $parsed as $name => $info ) {
			$this->assertNotSame(
				'',
				$info['cap'],
				sprintf( 'Could not parse a permission_callback for %s.', $name )
			);
			$caps[ $name ] = $info['cap'];
		}
		return $caps;
	}

	/**
	 * Every registered ability must be classified in the policy table.
	 *
	 * An unclassified ability is denied by the capability floor, so this failing
	 * means the ability is broken in production, not merely undocumented.
	 *
	 * @return void
	 */
	public function testEveryRegisteredAbilityIsInThePolicyTable(): void {
		$missing = array_diff_key( $this->registeredAbilities(), mswpa_ability_policy() );
		$this->assertSame(
			array(),
			$missing,
			'Abilities registered but absent from mswpa_ability_policy(): ' . implode( ', ', array_keys( $missing ) )
		);
	}

	/**
	 * The policy table must not name abilities that no longer exist.
	 *
	 * @return void
	 */
	public function testPolicyTableHasNoStaleEntries(): void {
		$stale = array_diff_key( mswpa_ability_policy(), $this->registeredAbilities() );
		$this->assertSame(
			array(),
			$stale,
			'Abilities in mswpa_ability_policy() that are not registered: ' . implode( ', ', array_keys( $stale ) )
		);
	}

	/**
	 * The capability in the table must match the one the ability actually checks.
	 *
	 * If these diverge, the floor either blocks a legitimate call or fails to
	 * catch a weakened permission_callback — the two failure modes it exists to
	 * prevent.
	 *
	 * @return void
	 */
	public function testPolicyCapabilitiesMatchTheRegistrations(): void {
		$policy = mswpa_ability_policy();
		foreach ( $this->registeredAbilities() as $name => $cap ) {
			$this->assertArrayHasKey( $name, $policy, sprintf( '%s is not in the policy table.', $name ) );
			$this->assertSame(
				$cap,
				$policy[ $name ]['cap'],
				sprintf( '%s checks "%s" but the policy table says "%s".', $name, $cap, $policy[ $name ]['cap'] )
			);
		}
	}

	/**
	 * Every policy entry must declare both keys, with the right types.
	 *
	 * @return void
	 */
	public function testPolicyEntriesAreWellFormed(): void {
		foreach ( mswpa_ability_policy() as $name => $entry ) {
			$this->assertArrayHasKey( 'cap', $entry, sprintf( '%s has no cap.', $name ) );
			$this->assertArrayHasKey( 'write', $entry, sprintf( '%s has no write flag.', $name ) );
			$this->assertIsString( $entry['cap'], sprintf( '%s cap must be a string.', $name ) );
			$this->assertIsBool( $entry['write'], sprintf( '%s write flag must be a bool.', $name ) );
			$this->assertNotSame( '', $entry['cap'], sprintf( '%s cap must not be empty.', $name ) );
			$this->assertArrayHasKey( 'confirm', $entry, sprintf( '%s has no confirm decision.', $name ) );
			$this->assertIsBool( $entry['confirm'], sprintf( '%s confirm must be a bool.', $name ) );
		}
	}

	/**
	 * The abilities that need the user's confirmation, spelled out.
	 *
	 * The spec's table plus update-custom-css (Decision 30). patch-post-content is
	 * deliberately not here (Decision 28, choice 2), nor are the other writes,
	 * which create drafts or change things that are easy to put back. Changing
	 * this list has to be a deliberate edit.
	 *
	 * @return void
	 */
	public function testConfirmedAbilitiesAreExactlyTheDecidedOnes(): void {
		$expected = array(
			'ms-wp-abilities/activate-plugin',
			'ms-wp-abilities/apply-post-update',
			'ms-wp-abilities/install-plugin',
			'ms-wp-abilities/rest-write',
			'ms-wp-abilities/trash-post',
			'ms-wp-abilities/update-custom-css',
			'ms-wp-abilities/update-plugin',
			'ms-wp-abilities/update-theme',
		);
		$actual   = array_keys( array_filter( mswpa_ability_policy(), static fn( $entry ) => true === $entry['confirm'] ) );
		sort( $actual );
		$this->assertSame( $expected, $actual );
		$this->assertFalse( mswpa_policy_requires_confirmation( 'ms-wp-abilities/patch-post-content' ) );
		$this->assertTrue( mswpa_policy_requires_confirmation( 'miriamschwab/trash-post' ), 'An alias answers as its canonical name.' );
		$this->assertFalse( mswpa_policy_requires_confirmation( 'ms-wp-abilities/no-such-ability' ) );
	}

	/**
	 * Only a write can need confirmation: a read changes nothing to agree to.
	 *
	 * @return void
	 */
	public function testOnlyWritesNeedConfirmation(): void {
		foreach ( mswpa_ability_policy() as $name => $entry ) {
			if ( $entry['confirm'] ) {
				$this->assertTrue( $entry['write'], sprintf( '%s needs confirmation but is not a write.', $name ) );
			}
		}
	}

	/**
	 * The table's confirm flags and the registrations' `confirmation` tags agree.
	 *
	 * The tag is what the gate reads at runtime; the table is the reviewed
	 * decision. Either one changing alone fails here, in both directions.
	 *
	 * @return void
	 */
	public function testConfirmFlagsMatchTheRegistrationTags(): void {
		$source = (string) file_get_contents( __DIR__ . '/../ms-wp-abilities/ms-wp-abilities.php' );
		foreach ( mswpa_test_parse_registrations() as $name => $registration ) {
			$this->assertSame(
				mswpa_policy_requires_confirmation( $name ),
				$registration['confirmation'],
				sprintf( '%s: the policy table and the registration disagree about confirmation.', $name )
			);
			if ( $registration['confirmation'] ) {
				$this->assertMatchesRegularExpression(
					'/^function ' . preg_quote( $registration['confirm_builder'], '/' ) . '\( array \$input \): string \{/m',
					$source,
					sprintf( '%s names a message builder, %s, that is not defined.', $name, $registration['confirm_builder'] )
				);
			}
		}
	}

	/**
	 * The abilities that change site state must be flagged as writes.
	 *
	 * Spelled out rather than derived, so that reclassifying an ability — which
	 * silently drops it from the audit log — has to be a deliberate edit here.
	 *
	 * @return void
	 */
	public function testKnownWriteAbilitiesAreFlagged(): void {
		$writes = array(
			'ms-wp-abilities/update-custom-css',
			'ms-wp-abilities/create-post',
			'ms-wp-abilities/patch-post-content',
			'ms-wp-abilities/apply-post-update',
			'ms-wp-abilities/trash-post',
			'ms-wp-abilities/create-term',
			'ms-wp-abilities/update-media-meta',
			'ms-wp-abilities/install-plugin',
			'ms-wp-abilities/activate-plugin',
			'ms-wp-abilities/update-plugin',
			'ms-wp-abilities/update-theme',
			'ms-wp-abilities/rest-write',
		);
		foreach ( $writes as $name ) {
			$this->assertTrue( mswpa_is_write_ability( $name ), sprintf( '%s should be a write.', $name ) );
		}
	}

	/**
	 * Read abilities must not be flagged as writes.
	 *
	 * preview-post-update is included deliberately: it stages into user meta but
	 * changes nothing about the post, and apply-post-update is the mutation.
	 *
	 * @return void
	 */
	public function testReadAbilitiesAreNotFlaggedAsWrites(): void {
		$reads = array(
			'ms-wp-abilities/get-custom-css',
			'ms-wp-abilities/get-posts',
			'ms-wp-abilities/get-pages',
			'ms-wp-abilities/preview-post-update',
			'ms-wp-abilities/get-media',
			'ms-wp-abilities/get-users',
			'ms-wp-abilities/rest-get',
		);
		foreach ( $reads as $name ) {
			$this->assertFalse( mswpa_is_write_ability( $name ), sprintf( '%s should not be a write.', $name ) );
		}
	}

	/**
	 * An unknown ability is neither a write nor holder of a required capability.
	 *
	 * @return void
	 */
	public function testUnknownAbilityIsNotAWriteAndHasNoCapability(): void {
		$this->assertFalse( mswpa_is_write_ability( 'ms-wp-abilities/not-a-real-ability' ) );
		$this->assertNull( mswpa_required_capability_for( 'ms-wp-abilities/not-a-real-ability' ) );
	}

	/**
	 * Every ability must be exposed to MCP.
	 *
	 * MCP is the only channel these abilities are reachable through — they are
	 * deliberately kept out of the REST API — so an ability registered without
	 * `meta.mcp.public` is invisible to every client and fails silently. This was
	 * a session-opener checklist line before it was a test; a checklist does not
	 * fail a build.
	 *
	 * @return void
	 */
	public function testEveryAbilityIsExposedToMcp(): void {
		foreach ( mswpa_test_parse_registrations() as $name => $info ) {
			$this->assertTrue(
				$info['mcp_public'],
				sprintf( '%s does not set meta.mcp.public and would be invisible to MCP.', $name )
			);
		}
	}

	/**
	 * Every ability must be registered under this plugin's category.
	 *
	 * @return void
	 */
	public function testEveryAbilityUsesThePluginCategory(): void {
		foreach ( mswpa_test_parse_registrations() as $name => $info ) {
			$this->assertSame(
				'miriamschwab',
				$info['category'],
				sprintf( '%s is registered under the wrong category.', $name )
			);
		}
	}

	// ---------------------------------------------------------------------
	// REST exposure.
	// ---------------------------------------------------------------------

	/**
	 * Every ability in this plugin's namespace is forced out of the REST API.
	 *
	 * @return void
	 */
	public function testOwnAbilitiesAreForcedOutOfRest(): void {
		foreach ( array_keys( mswpa_ability_policy() ) as $name ) {
			$args = mswpa_force_no_rest_exposure( array( 'meta' => array( 'mcp' => array( 'public' => true ) ) ), $name );
			$this->assertFalse( $args['meta']['show_in_rest'], sprintf( '%s must not be exposed to REST.', $name ) );
		}
	}

	/**
	 * A `meta.public` flag must not open REST exposure for this plugin's abilities.
	 *
	 * This is the regression the filter exists for: on WordPress 7.1 core resolves
	 * show_in_rest from meta.public, so adding that flag for MCP reasons would
	 * otherwise publish write abilities to the REST run endpoint as a side effect.
	 *
	 * @return void
	 */
	public function testPublicMetaDoesNotOpenRestExposure(): void {
		$args = mswpa_force_no_rest_exposure(
			array( 'meta' => array( 'public' => true ) ),
			'ms-wp-abilities/rest-write'
		);
		$this->assertFalse( $args['meta']['show_in_rest'] );
		$this->assertTrue( $args['meta']['public'], 'The public flag itself must be left alone for MCP.' );
	}

	/**
	 * An explicit show_in_rest => true is overridden, not honored.
	 *
	 * @return void
	 */
	public function testExplicitShowInRestIsOverridden(): void {
		$args = mswpa_force_no_rest_exposure(
			array( 'meta' => array( 'show_in_rest' => true ) ),
			'ms-wp-abilities/get-posts'
		);
		$this->assertFalse( $args['meta']['show_in_rest'] );
	}

	/**
	 * Registration args with no meta key at all are handled.
	 *
	 * @return void
	 */
	public function testMissingMetaIsCreated(): void {
		$args = mswpa_force_no_rest_exposure( array( 'label' => 'X' ), 'ms-wp-abilities/get-posts' );
		$this->assertFalse( $args['meta']['show_in_rest'] );
		$this->assertSame( 'X', $args['label'], 'Other args must be preserved.' );
	}

	/**
	 * Abilities outside this plugin's namespace are left untouched.
	 *
	 * Whether the core abilities appear in REST is core's decision, not this
	 * plugin's, and another plugin's abilities are not ours to reach into.
	 *
	 * @param string $name Ability name outside this plugin's namespace.
	 * @return void
	 */
	#[DataProvider( 'foreignAbilityNames' )]
	public function testForeignAbilitiesAreUntouched( string $name ): void {
		$args = array( 'meta' => array( 'public' => true ) );
		$this->assertSame( $args, mswpa_force_no_rest_exposure( $args, $name ) );
	}

	/**
	 * Ability names belonging to core or other plugins.
	 *
	 * @return array<string, string[]>
	 */
	public static function foreignAbilityNames(): array {
		return array(
			'core site info'    => array( 'core/get-site-info' ),
			'core user info'    => array( 'core/get-user-info' ),
			'another plugin'    => array( 'woocommerce/get-orders' ),
			'similar prefix'    => array( 'miriamschwab-other/get-posts' ),
		);
	}

	/**
	 * Namespace membership is decided by prefix, not by substring.
	 *
	 * @return void
	 */
	public function testOwnAbilityDetection(): void {
		$this->assertTrue( mswpa_is_own_ability( 'ms-wp-abilities/get-posts' ) );
		$this->assertFalse( mswpa_is_own_ability( 'other/ms-wp-abilities/get-posts' ) );
		$this->assertFalse( mswpa_is_own_ability( 'miriamschwab-other/get-posts' ) );
	}

	// ---------------------------------------------------------------------
	// required_capabilities (WordPress 7.2+).
	// ---------------------------------------------------------------------

	/**
	 * On 7.2+, every ability declares exactly the capability its callback checks.
	 *
	 * Compared against the parsed registrations, not just the table, so a drift
	 * between the two shows up here as well as in the policy tests above.
	 *
	 * @return void
	 */
	public function testEveryAbilityDeclaresItsCapabilityWhenSupported(): void {
		foreach ( $this->registeredAbilities() as $name => $cap ) {
			$args = mswpa_add_required_capabilities( array( 'label' => 'X' ), $name, true );
			$this->assertSame( array( $cap ), $args['required_capabilities'] ?? null, sprintf( '%s should declare only "%s".', $name, $cap ) );
			$this->assertSame( 'X', $args['label'], 'Other args must be preserved.' );
		}
	}

	/**
	 * Before 7.2 the args pass through untouched.
	 *
	 * This is the guard that matters most: on 6.9-7.1 an unknown registration key
	 * raises _doing_it_wrong() for every ability on every request.
	 *
	 * @return void
	 */
	public function testNothingIsAddedWhenUnsupported(): void {
		foreach ( array_keys( mswpa_ability_policy() ) as $name ) {
			$args = array( 'meta' => array( 'mcp' => array( 'public' => true ) ) );
			$this->assertSame( $args, mswpa_add_required_capabilities( $args, $name, false ), sprintf( '%s must be untouched before 7.2.', $name ) );
		}
	}

	/**
	 * Abilities outside this plugin's namespace are never given capabilities.
	 *
	 * @param string $name Ability name outside this plugin's namespace.
	 * @return void
	 */
	#[DataProvider( 'foreignAbilityNames' )]
	public function testForeignAbilitiesGetNoRequiredCapabilities( string $name ): void {
		$args = array( 'meta' => array( 'public' => true ) );
		$this->assertSame( $args, mswpa_add_required_capabilities( $args, $name, true ) );
	}

	/**
	 * An own-namespace ability missing from the table is left alone.
	 *
	 * There is no reviewed capability to declare, and the floor denies it anyway.
	 *
	 * @return void
	 */
	public function testUnclassifiedAbilityIsLeftAlone(): void {
		$args = array( 'label' => 'X' );
		$this->assertSame( $args, mswpa_add_required_capabilities( $args, 'miriamschwab/not-a-real-ability', true ) );
	}

	/**
	 * Capabilities a registration already declares are kept, without duplicates.
	 *
	 * @return void
	 */
	public function testExistingRequiredCapabilitiesAreKept(): void {
		$args = mswpa_add_required_capabilities(
			array( 'required_capabilities' => array( 'upload_files' ) ),
			'miriamschwab/get-posts',
			true
		);
		$this->assertSame( array( 'upload_files', 'edit_posts' ), $args['required_capabilities'] );

		$args = mswpa_add_required_capabilities(
			array( 'required_capabilities' => array( 'edit_posts' ) ),
			'miriamschwab/get-posts',
			true
		);
		$this->assertSame( array( 'edit_posts' ), $args['required_capabilities'], 'The policy capability must not be listed twice.' );
	}
}
