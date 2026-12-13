<?php
/**
 * Server-side confirmation of risky abilities through MCP elicitation.
 *
 * An ability opts in with a `confirmation` entry in its `meta`:
 *
 *     'confirmation' => array(
 *         'message'      => static function ( array $input ): string { ... },
 *         'irreversible' => false, // optional
 *     ),
 *
 * Tagged abilities then run only through the `execute-ability-with-confirmation`
 * tool this plugin adds to the MCP Adapter's default server. On a client that can
 * show a form, that tool asks the user a yes/no question mid-call and runs the
 * ability only on a real yes. `execute-ability` refuses tagged abilities and
 * points the agent at the confirmation tool, so the form cannot be skipped.
 *
 * The confirmation logic is security code, so it lives once, here, and other
 * plugins opt in by tagging. On a site without this plugin the meta key does
 * nothing. Spec: spec-elicitation-confirmation.md; decisions-log Decision 28.
 *
 * Everything in this file is free of WordPress, so it is unit-tested on its own
 * (tests/ConfirmationGateTest.php). The parts that touch WordPress or the MCP
 * Adapter (options, the current user, the tool registration, the block) live in
 * ms-wp-abilities.php and call into these functions.
 *
 * @package MS_WP_Abilities
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Name of the confirmation tool on the default MCP server.
 */
const MSWPA_CONFIRM_TOOL_NAME = 'execute-ability-with-confirmation';

/**
 * How long an approval stays usable, in seconds (Decision 28: 10 minutes).
 */
const MSWPA_CONFIRM_TTL = 600;

/**
 * Prefix of the non-autoloaded option that holds one pending approval.
 */
const MSWPA_CONFIRM_OPTION_PREFIX = 'mswpa_confirm_';

/**
 * Key of the one elicitation request the tool sends, and of the answer it reads.
 */
const MSWPA_CONFIRM_REQUEST_KEY = 'confirm';

/**
 * Longest confirmation message shown in the form, in characters.
 */
const MSWPA_CONFIRM_MESSAGE_MAX = 1500;

/**
 * Audit-log outcome: the user said yes in a form.
 */
const MSWPA_CONFIRMATION_CONFIRMED = 'confirmed';

/**
 * Audit-log outcome: the user said no, or dismissed the form.
 */
const MSWPA_CONFIRMATION_DECLINED = 'declined';

/**
 * Audit-log outcome: the client can't show a form, so it ran without one (Decision 1).
 */
const MSWPA_CONFIRMATION_UNCONFIRMED = 'unconfirmed';

/**
 * Audit-log outcome prefix: a round refused before anything ran.
 */
const MSWPA_CONFIRMATION_REFUSED = 'refused';

/**
 * Audit-log outcome: a call through execute-ability was turned away.
 */
const MSWPA_CONFIRMATION_REDIRECTED = 'redirected';

/**
 * Read an ability's confirmation tag from its meta.
 *
 * The message builder may be a closure or a named function. Anything else, and
 * a missing `message`, makes the tag malformed. A malformed tag is still a tag:
 * the caller treats the ability as needing confirmation and then refuses it,
 * because a builder that can't be called can't say what the user is agreeing to.
 *
 * @param array $meta Ability meta, from WP_Ability::get_meta().
 * @return array{tagged: bool, message: callable|null, irreversible: bool} The tag.
 */
function mswpa_confirmation_config( array $meta ): array {
	if ( ! array_key_exists( 'confirmation', $meta ) || null === $meta['confirmation'] || false === $meta['confirmation'] ) {
		return array(
			'tagged'       => false,
			'message'      => null,
			'irreversible' => false,
		);
	}
	$config  = is_array( $meta['confirmation'] ) ? $meta['confirmation'] : array();
	$message = $config['message'] ?? null;
	return array(
		'tagged'       => true,
		'message'      => is_callable( $message ) ? $message : null,
		'irreversible' => true === ( $config['irreversible'] ?? false ),
	);
}

/**
 * Build the confirmation message shown to the user.
 *
 * Fails closed: a builder that throws, returns something other than a string,
 * or returns only whitespace yields null, and the caller refuses the call.
 *
 * @param array $config Tag from mswpa_confirmation_config().
 * @param array $input  Validated ability input.
 * @return string|null The message, or null when none could be built.
 */
function mswpa_confirmation_message( array $config, array $input ) {
	if ( empty( $config['message'] ) || ! is_callable( $config['message'] ) ) {
		return null;
	}
	try {
		$message = call_user_func( $config['message'], $input );
	} catch ( \Throwable $e ) {
		return null;
	}
	if ( ! is_string( $message ) || '' === trim( $message ) ) {
		return null;
	}
	$message = trim( $message );
	if ( ! empty( $config['irreversible'] ) ) {
		$message .= ' ' . __( 'This can\'t be undone.', 'ms-wp-abilities' );
	}
	if ( mb_strlen( $message ) > MSWPA_CONFIRM_MESSAGE_MAX ) {
		$message = mb_substr( $message, 0, MSWPA_CONFIRM_MESSAGE_MAX - 1 ) . '…';
	}
	return $message;
}

/**
 * Shorten a value for a confirmation message.
 *
 * @param mixed $value Any value.
 * @param int   $max   Maximum characters.
 * @return string A one-line string of at most $max characters.
 */
function mswpa_confirmation_short( $value, int $max = 60 ): string {
	if ( is_bool( $value ) ) {
		$text = $value ? 'true' : 'false';
	} elseif ( null === $value ) {
		$text = 'null';
	} elseif ( is_scalar( $value ) ) {
		$text = (string) $value;
	} else {
		$text = (string) json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Display only; this file stays free of WordPress so it can be unit-tested.
	}
	$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	if ( mb_strlen( $text ) > $max ) {
		$text = mb_substr( $text, 0, max( 1, $max - 1 ) ) . '…';
	}
	return $text;
}

/**
 * Whether a field name looks like it holds a secret.
 *
 * Confirmation messages are shown in the client, so they never carry keys,
 * passwords or tokens. Used by builders that list arbitrary fields (rest-write).
 *
 * @param string $key Field name.
 * @return bool True when the value should be hidden.
 */
function mswpa_confirmation_is_secret_key( string $key ): bool {
	return (bool) preg_match( '/pass|secret|token|key|auth|credential|nonce|cookie|session/i', $key );
}

/**
 * Summarize fields for a confirmation message: "a: 1, b: \"x\"", secrets hidden.
 *
 * @param array $fields   Field name => value.
 * @param int   $max_keys Most fields to list before "and N more".
 * @return string The summary, or '' when there are no fields.
 */
function mswpa_confirmation_fields_summary( array $fields, int $max_keys = 8 ): string {
	$parts = array();
	$shown = 0;
	foreach ( $fields as $key => $value ) {
		if ( $shown >= $max_keys ) {
			break;
		}
		$key     = (string) $key;
		$parts[] = $key . ': ' . ( mswpa_confirmation_is_secret_key( $key ) ? __( '[hidden]', 'ms-wp-abilities' ) : mswpa_confirmation_short( $value ) );
		++$shown;
	}
	$rest = count( $fields ) - $shown;
	if ( $rest > 0 ) {
		/* translators: %d: number of further fields not listed. */
		$parts[] = sprintf( __( 'and %d more', 'ms-wp-abilities' ), $rest );
	}
	return implode( ', ', $parts );
}

/**
 * Canonical JSON for an ability input, so equal inputs hash equally.
 *
 * Object keys are sorted at every depth; list order is kept, since it can carry
 * meaning (categories, tags).
 *
 * @param mixed $input Ability input.
 * @return string Canonical JSON.
 */
function mswpa_confirmation_canonical_json( $input ): string {
	$sort = static function ( $value ) use ( &$sort ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$is_list = array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
		if ( ! $is_list ) {
			ksort( $value, SORT_STRING );
		}
		return array_map( $sort, $value );
	};
	return (string) json_encode( $sort( $input ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Deterministic encoding for a hash; this file stays free of WordPress.
}

/**
 * The binding an approval is tied to.
 *
 * A later round must recompute exactly this from its own request, or it is
 * refused: another user, another blog, another Application Password (another
 * client of the same user), another tool, another ability or changed input.
 *
 * @param int    $user_id      Current user ID.
 * @param int    $blog_id      Current blog ID.
 * @param string $app_password UUID of the Application Password that authenticated
 *                             the request, or '' when it was authenticated otherwise.
 * @param string $tool         Tool name.
 * @param string $ability      Canonical ability name.
 * @param mixed  $input        Normalized ability input.
 * @return array<string, int|string> The binding.
 */
function mswpa_confirmation_binding( int $user_id, int $blog_id, string $app_password, string $tool, string $ability, $input ): array {
	return array(
		'user'         => $user_id,
		'blog'         => $blog_id,
		'app_password' => $app_password,
		'tool'         => $tool,
		'ability'      => $ability,
		'input_hash'   => hash( 'sha256', mswpa_confirmation_canonical_json( $input ) ),
	);
}

/**
 * Whether a string is a well-formed approval ID (32 lowercase hex characters).
 *
 * `\A...\z`, not `^...$`: `$` accepts a trailing newline (Decision 31's lesson).
 *
 * @param mixed $id Candidate ID, as the client sent it.
 * @return bool True when well-formed.
 */
function mswpa_confirmation_is_valid_id( $id ): bool {
	return is_string( $id ) && 1 === preg_match( '/\A[a-f0-9]{32}\z/', $id );
}

/**
 * The record stored for a new approval.
 *
 * @param array $binding From mswpa_confirmation_binding().
 * @param int   $now     Current Unix time.
 * @param int   $ttl     Lifetime in seconds.
 * @return array The record.
 */
function mswpa_confirmation_record( array $binding, int $now, int $ttl = MSWPA_CONFIRM_TTL ): array {
	return array(
		'binding' => $binding,
		'expires' => $now + $ttl,
	);
}

/**
 * Check a stored approval against the binding recomputed from this request.
 *
 * @param mixed $stored  The stored record, or false when the option is missing.
 * @param array $binding Binding recomputed from this request.
 * @param int   $now     Current Unix time.
 * @return string '' when it matches; otherwise the reason: `missing`,
 *                `malformed`, `expired` or `mismatch`.
 */
function mswpa_confirmation_check_record( $stored, array $binding, int $now ): string {
	if ( false === $stored || null === $stored ) {
		return 'missing';
	}
	if ( ! is_array( $stored ) || ! isset( $stored['binding'], $stored['expires'] ) || ! is_array( $stored['binding'] ) || ! is_int( $stored['expires'] ) ) {
		return 'malformed';
	}
	if ( $now > $stored['expires'] ) {
		return 'expired';
	}
	// Strict comparison: same keys, same order, same types and values.
	if ( $stored['binding'] !== $binding ) {
		return 'mismatch';
	}
	return '';
}

/**
 * Whether a stored approval record has expired (for the cleanup sweep).
 *
 * A record that isn't ours in shape counts as expired, so it gets removed.
 *
 * @param mixed $stored The stored record.
 * @param int   $now    Current Unix time.
 * @return bool True when it should be deleted.
 */
function mswpa_confirmation_record_is_stale( $stored, int $now ): bool {
	return ! is_array( $stored ) || ! isset( $stored['expires'] ) || ! is_int( $stored['expires'] ) || $now > $stored['expires'];
}

/**
 * The single form elicitation the tool sends: the message and a required "Allow" yes/no.
 *
 * @param string $message Confirmation message.
 * @return array<string, array> Input-request map for McpInputRequired.
 */
function mswpa_confirmation_input_requests( string $message ): array {
	return array(
		MSWPA_CONFIRM_REQUEST_KEY => array(
			'method' => 'elicitation/create',
			'params' => array(
				'mode'            => 'form',
				'message'         => $message,
				'requestedSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'allow' => array(
							'type'        => 'boolean',
							'title'       => __( 'Allow', 'ms-wp-abilities' ),
							'description' => __( 'Turn this on to let the action run.', 'ms-wp-abilities' ),
						),
					),
					'required'   => array( 'allow' ),
				),
			),
		),
	);
}

/**
 * Read the user's answer strictly.
 *
 * Only `accept` with `allow === true` (a real boolean) is a yes. `decline`,
 * `cancel` and `allow: false` are a no. No answer means ask again. Anything else
 * (an unknown action, `allow` as the string "true", accept with no content) is
 * invalid and refused.
 *
 * @param mixed $responses Client input responses, keyed by request ID (stdClass or array).
 * @return string `allow`, `decline`, `missing` or `invalid`.
 */
function mswpa_confirmation_read_answer( $responses ): string {
	if ( is_object( $responses ) ) {
		$responses = get_object_vars( $responses );
	}
	if ( ! is_array( $responses ) || ! array_key_exists( MSWPA_CONFIRM_REQUEST_KEY, $responses ) ) {
		return 'missing';
	}
	$answer = $responses[ MSWPA_CONFIRM_REQUEST_KEY ];
	if ( is_object( $answer ) ) {
		$answer = get_object_vars( $answer );
	}
	if ( ! is_array( $answer ) || ! isset( $answer['action'] ) || ! is_string( $answer['action'] ) ) {
		return 'invalid';
	}
	if ( in_array( $answer['action'], array( 'decline', 'cancel' ), true ) ) {
		return 'decline';
	}
	if ( 'accept' !== $answer['action'] ) {
		return 'invalid';
	}
	$content = $answer['content'] ?? null;
	if ( is_object( $content ) ) {
		$content = get_object_vars( $content );
	}
	if ( ! is_array( $content ) || ! array_key_exists( 'allow', $content ) ) {
		return 'invalid';
	}
	if ( true === $content['allow'] ) {
		return 'allow';
	}
	if ( false === $content['allow'] ) {
		return 'decline';
	}
	return 'invalid';
}

/**
 * Which tagged ability, if any, a tool call reaches without the confirmation tool.
 *
 * The block on `mcp_adapter_pre_tool_call` asks this. A direct tool (`$backing`
 * null), the confirmation tool among them, is never blocked. An ability-backed
 * tool is blocked when its ability is tagged. `mcp-adapter/execute-ability` is
 * looked through to the ability it would run, and so is a call that wraps
 * execute-ability in itself.
 *
 * Every name goes through mswpa_canonical_ability_name() before the tag lookup,
 * so a `miriamschwab/` alias cannot walk around the block (2026-12-05).
 *
 * @param string|null $backing   Ability behind the tool, or null for a direct tool.
 * @param mixed       $args      Tool arguments.
 * @param callable    $is_tagged fn( string $canonical_name ): bool.
 * @param int         $depth     Recursion guard; callers leave it at 0.
 * @return string|null The canonical name of the tagged ability reached, or null.
 */
function mswpa_confirmation_blocked_ability( $backing, $args, callable $is_tagged, int $depth = 0 ) {
	if ( ! is_string( $backing ) || '' === $backing || $depth > 3 ) {
		return null;
	}
	$name = mswpa_canonical_ability_name( $backing );
	if ( 'mcp-adapter/execute-ability' === $name ) {
		if ( is_object( $args ) ) {
			$args = get_object_vars( $args );
		}
		if ( ! is_array( $args ) || ! isset( $args['ability_name'] ) || ! is_string( $args['ability_name'] ) ) {
			return null;
		}
		return mswpa_confirmation_blocked_ability( $args['ability_name'], $args['parameters'] ?? null, $is_tagged, $depth + 1 );
	}
	return $is_tagged( $name ) ? $name : null;
}

/**
 * The refusal an agent gets when it calls a tagged ability the wrong way.
 *
 * @param string $ability Canonical ability name.
 * @return string The message.
 */
function mswpa_confirmation_redirect_message( string $ability ): string {
	return sprintf(
		/* translators: 1: ability name, 2: confirmation tool name. */
		__( '%1$s needs the user\'s confirmation. Call %2$s with the same ability_name and parameters.', 'ms-wp-abilities' ),
		$ability,
		MSWPA_CONFIRM_TOOL_NAME
	);
}

/**
 * Description of the confirmation tool, listing the abilities that need it.
 *
 * Built from the tags at runtime, so it can't fall out of date.
 *
 * @param string[] $abilities Canonical names of tagged abilities.
 * @return string The description.
 */
function mswpa_confirmation_tool_description( array $abilities ): string {
	$abilities = array_values( array_unique( $abilities ) );
	sort( $abilities, SORT_STRING );
	$text = __( 'Run an ability that needs the user\'s confirmation. Same inputs as execute-ability: ability_name and parameters. The client shows the user a form to allow or decline; the ability runs only if they allow it. If they decline, don\'t retry unless they ask again. If the client can\'t show a form, the ability runs without one, so state the exact change and get the user\'s explicit yes in conversation before calling.', 'ms-wp-abilities' );
	if ( $abilities ) {
		$text .= ' ' . sprintf(
			/* translators: %s: comma-separated ability names. */
			__( 'Abilities that need it: %s.', 'ms-wp-abilities' ),
			implode( ', ', $abilities )
		);
	}
	return $text;
}

/**
 * The sentence tagged abilities carry in their descriptions.
 *
 * @return string The sentence.
 */
function mswpa_confirmation_description_suffix(): string {
	return sprintf(
		/* translators: %s: confirmation tool name. */
		__( 'Call through %s; the user confirms in a form, or in conversation if the client can\'t show one.', 'ms-wp-abilities' ),
		MSWPA_CONFIRM_TOOL_NAME
	);
}

/**
 * The sentence the catalog in the server instructions carries about the gate.
 *
 * Names the abilities, rather than pointing at their descriptions, because the
 * catalog drops descriptions when it runs over its budget.
 *
 * @param string[] $abilities Canonical names of tagged abilities.
 * @return string The sentence, or '' when no ability needs confirmation.
 */
function mswpa_confirmation_catalog_sentence( array $abilities ): string {
	$abilities = array_values( array_unique( $abilities ) );
	if ( ! $abilities ) {
		return '';
	}
	sort( $abilities, SORT_STRING );
	return sprintf(
		/* translators: 1: confirmation tool name, 2: comma-separated ability names. */
		__( 'Call these with %1$s instead, which asks the user in a form; execute-ability refuses them: %2$s.', 'ms-wp-abilities' ),
		MSWPA_CONFIRM_TOOL_NAME,
		implode( ', ', $abilities )
	);
}
