<?php
/**
 * Tests for the default-author setting.
 *
 * @package MS_WP_Abilities
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers mswpa_normalize_default_author_setting() and mswpa_default_author_for().
 */
class DefaultAuthorTest extends TestCase {

	/** The agent's own login. */
	private const AGENT = 5;

	/** The person content should be credited to. */
	private const OWNER = 3;

	/** Someone else entirely. */
	private const OTHER = 9;

	/**
	 * The setting as the site owner saves it.
	 *
	 * @return array{from: int, to: int}
	 */
	private function setting(): array {
		return array(
			'from' => self::AGENT,
			'to'   => self::OWNER,
		);
	}

	/**
	 * A row the agent is inserting as itself.
	 *
	 * @param string $post_type Post type.
	 * @return array<string, mixed>
	 */
	private function row( string $post_type = 'post' ): array {
		return array(
			'post_author' => self::AGENT,
			'post_type'   => $post_type,
		);
	}

	/**
	 * A can_author lookup that allows everything.
	 *
	 * @return callable
	 */
	private function allow(): callable {
		return static fn( int $user_id, string $post_type ): bool => true;
	}

	public function testAgentPostIsCreditedToOwner(): void {
		$this->assertSame( self::OWNER, mswpa_default_author_for( $this->row(), false, self::AGENT, $this->setting(), $this->allow() ) );
	}

	public function testAgentUploadIsCreditedToOwner(): void {
		$this->assertSame( self::OWNER, mswpa_default_author_for( $this->row( 'attachment' ), false, self::AGENT, $this->setting(), $this->allow() ) );
	}

	public function testCustomPostTypeIsCreditedToOwner(): void {
		$this->assertSame( self::OWNER, mswpa_default_author_for( $this->row( 'ms_media' ), false, self::AGENT, $this->setting(), $this->allow() ) );
	}

	public function testUpdatesAreNeverChanged(): void {
		$this->assertNull( mswpa_default_author_for( $this->row(), true, self::AGENT, $this->setting(), $this->allow() ) );
	}

	public function testRevisionsKeepTheAgent(): void {
		$this->assertNull( mswpa_default_author_for( $this->row( 'revision' ), false, self::AGENT, $this->setting(), $this->allow() ) );
	}

	public function testOtherUsersContentIsLeftAlone(): void {
		$row                = $this->row();
		$row['post_author'] = self::OTHER;
		$this->assertNull( mswpa_default_author_for( $row, false, self::OTHER, $this->setting(), $this->allow() ) );
	}

	public function testAgentNamingAnotherAuthorExplicitlyIsRespected(): void {
		$row                = $this->row();
		$row['post_author'] = self::OTHER;
		$this->assertNull( mswpa_default_author_for( $row, false, self::AGENT, $this->setting(), $this->allow() ) );
	}

	public function testSomeoneElseCreatingARowAuthoredByTheAgentIsLeftAlone(): void {
		$this->assertNull( mswpa_default_author_for( $this->row(), false, self::OWNER, $this->setting(), $this->allow() ) );
	}

	public function testOwnerWhoCannotAuthorTheTypeIsNotAssigned(): void {
		$deny = static fn( int $user_id, string $post_type ): bool => false;
		$this->assertNull( mswpa_default_author_for( $this->row(), false, self::AGENT, $this->setting(), $deny ) );
	}

	public function testCanAuthorIsAskedAboutTheOwnerAndTheRowsType(): void {
		$asked = array();
		$spy   = static function ( int $user_id, string $post_type ) use ( &$asked ): bool {
			$asked[] = array( $user_id, $post_type );
			return true;
		};
		mswpa_default_author_for( $this->row( 'page' ), false, self::AGENT, $this->setting(), $spy );
		$this->assertSame( array( array( self::OWNER, 'page' ) ), $asked );
	}

	public function testMissingPostTypeIsLeftAlone(): void {
		$this->assertNull( mswpa_default_author_for( array( 'post_author' => self::AGENT ), false, self::AGENT, $this->setting(), $this->allow() ) );
	}

	/**
	 * Values that must all read as "off".
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function offSettings(): array {
		return array(
			'not stored'    => array( false ),
			'empty array'   => array( array() ),
			'string'        => array( 'cloudagent' ),
			'from only'     => array( array( 'from' => self::AGENT ) ),
			'to zero'       => array(
				array(
					'from' => self::AGENT,
					'to'   => 0,
				),
			),
			'same user'     => array(
				array(
					'from' => self::AGENT,
					'to'   => self::AGENT,
				),
			),
			'negative'      => array(
				array(
					'from' => -5,
					'to'   => self::OWNER,
				),
			),
			'non-numeric'   => array(
				array(
					'from' => 'agent',
					'to'   => self::OWNER,
				),
			),
		);
	}

	/**
	 * @param mixed $setting Stored setting.
	 */
	#[DataProvider( 'offSettings' )]
	public function testOffSettingsChangeNothing( $setting ): void {
		$this->assertSame(
			array(
				'from' => 0,
				'to'   => 0,
			),
			mswpa_normalize_default_author_setting( $setting )
		);
		$this->assertNull( mswpa_default_author_for( $this->row(), false, self::AGENT, $setting, $this->allow() ) );
	}

	public function testFormStringsAreReadAsIds(): void {
		$this->assertSame(
			$this->setting(),
			mswpa_normalize_default_author_setting(
				array(
					'from' => '5',
					'to'   => '3',
				)
			)
		);
	}

	public function testSkippedTypesIncludeRevisions(): void {
		$this->assertContains( 'revision', mswpa_default_author_skipped_types() );
		$this->assertNotContains( 'attachment', mswpa_default_author_skipped_types() );
		$this->assertNotContains( 'post', mswpa_default_author_skipped_types() );
	}
}
