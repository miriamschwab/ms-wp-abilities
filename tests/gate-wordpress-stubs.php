<?php
/**
 * WordPress and MCP Adapter spies, loaded only in ConfirmationGateFlowTest's isolated processes.
 *
 * The adapter classes are declared under their real names so the plugin's
 * class_exists() checks see an adapter that can host the gate. The plugin only
 * reaches them through strings, so these never stand in for the real classes
 * when the audit's PHPStan pass checks plugin code.
 *
 * @package MS_WP_Abilities
 */

namespace WP\MCP\Domain\Tools {

	/**
	 * Stand-in for the adapter's direct-tool factory: keeps the config it was given.
	 */
	final class McpTool {
		/** @var array<string, mixed> */
		public array $config;

		/**
		 * @param array<string, mixed> $config Tool config.
		 */
		private function __construct( array $config ) {
			$this->config = $config;
		}

		/**
		 * @param array<string, mixed> $config Tool config.
		 * @return self
		 */
		public static function fromArray( array $config ) {
			return new self( $config );
		}
	}

	/**
	 * Stand-in for the adapter's input-required result.
	 */
	final class McpInputRequired {
		/** @var array<string, mixed> */
		public array $requests;
		/** @var string|null */
		public $state;

		/**
		 * @param array<string, mixed> $input_requests Input requests.
		 * @param string|null          $request_state  Request state.
		 */
		public function __construct( array $input_requests = array(), ?string $request_state = null ) {
			$this->requests = $input_requests;
			$this->state    = $request_state;
		}
	}

	/**
	 * Present only so the plugin's class_exists() check passes; the tests pass
	 * Mswpa_Test_Call_Context instead, which has the same methods.
	 */
	final class McpToolCallContext {}
}

namespace {

	$GLOBALS['mswpa_gate_test'] = array(
		'abilities'    => array(),
		'options'      => array(),
		'user'         => 5,
		'blog'         => 1,
		'app_password' => 'aaaaaaaa-0000-4000-8000-000000000001',
		'invoked_hook' => true,
		'fail_delete'  => false,
	);

	function plugin_dir_path( $file ) {
		return dirname( $file ) . '/';
	}

	function plugin_basename( $file ) {
		return basename( dirname( $file ) ) . '/' . basename( $file );
	}

	function add_action( ...$args ) {}
	function add_filter( ...$args ) {}
	function register_deactivation_hook( $file, $callback ) {}

	function current_user_can( $capability, ...$args ) {
		return true;
	}

	function get_current_user_id() {
		return $GLOBALS['mswpa_gate_test']['user'];
	}

	function get_current_blog_id() {
		return $GLOBALS['mswpa_gate_test']['blog'];
	}

	function rest_get_authenticated_app_password() {
		return $GLOBALS['mswpa_gate_test']['app_password'];
	}

	function get_option( $option, $default_value = false ) {
		return array_key_exists( $option, $GLOBALS['mswpa_gate_test']['options'] ) ? $GLOBALS['mswpa_gate_test']['options'][ $option ] : $default_value;
	}

	function add_option( $option, $value = '', $deprecated = '', $autoload = null ) {
		if ( array_key_exists( $option, $GLOBALS['mswpa_gate_test']['options'] ) ) {
			return false;
		}
		$GLOBALS['mswpa_gate_test']['options'][ $option ]  = $value;
		$GLOBALS['mswpa_gate_test']['autoload'][ $option ] = $autoload;
		return true;
	}

	function update_option( $option, $value, $autoload = null ) {
		$GLOBALS['mswpa_gate_test']['options'][ $option ] = $value;
		return true;
	}

	function delete_option( $option ) {
		if ( $GLOBALS['mswpa_gate_test']['fail_delete'] || ! array_key_exists( $option, $GLOBALS['mswpa_gate_test']['options'] ) ) {
			return false;
		}
		unset( $GLOBALS['mswpa_gate_test']['options'][ $option ] );
		return true;
	}

	function wp_has_ability( string $name ): bool {
		return isset( $GLOBALS['mswpa_gate_test']['abilities'][ $name ] );
	}

	function wp_get_ability( string $name ): ?WP_Ability {
		return $GLOBALS['mswpa_gate_test']['abilities'][ $name ] ?? null;
	}

	function get_bloginfo( $show = '', $filter = 'raw' ) {
		return '7.1.5';
	}

	/**
	 * Declared without the 7.1 `$args` parameter, as the audit's WordPress stubs
	 * still declare it; PHP passes the extra argument through regardless.
	 *
	 * @return array<string, WP_Ability>
	 */
	function wp_get_abilities(): array {
		return $GLOBALS['mswpa_gate_test']['abilities'];
	}

	class WP_Error {
		private string $code;
		private string $message;
		/** @var mixed */
		private $data;

		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_message( $code = '' ) {
			return $this->message;
		}

		public function get_error_data( $code = '' ) {
			return $this->data;
		}

		public function get_error_code() {
			return $this->code;
		}
	}

	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}

	/**
	 * Stand-in for WP_Ability with the methods the gate calls, counting executions.
	 *
	 * Aliased to WP_Ability at runtime (see namespace-wordpress-stubs.php for why
	 * it isn't declared under that name).
	 */
	final class Mswpa_Test_Gate_Ability {
		public string $name;
		/** @var array<string, mixed> */
		public array $meta;
		public bool $permitted = true;
		/** @var mixed */
		public $invalid    = null;
		public int $runs   = 0;

		/**
		 * @param string               $name Ability name.
		 * @param array<string, mixed> $meta Ability meta.
		 */
		public function __construct( string $name, array $meta ) {
			$this->name = $name;
			$this->meta = $meta;
		}

		public function get_name(): string {
			return $this->name;
		}

		/**
		 * @return array<string, mixed>
		 */
		public function get_meta(): array {
			return $this->meta;
		}

		/**
		 * @param mixed $input Input.
		 * @return mixed
		 */
		public function normalize_input( $input = null ) {
			return null === $input ? array() : $input;
		}

		/**
		 * @param mixed $input Input.
		 * @return true|WP_Error
		 */
		public function validate_input( $input = null ) {
			return null === $this->invalid ? true : new WP_Error( 'invalid', (string) $this->invalid );
		}

		/**
		 * @param mixed $input Input.
		 * @return bool
		 */
		public function check_permissions( $input = null ) {
			return $this->permitted;
		}

		/**
		 * Mirrors WP_Ability::execute(): the invoked hook, then the checks, then the callback.
		 *
		 * @param mixed $input Input.
		 * @return mixed
		 */
		public function execute( $input = null ) {
			if ( $GLOBALS['mswpa_gate_test']['invoked_hook'] ) {
				mswpa_record_ability_invocation( $this->name, $input );
			}
			if ( ! $this->permitted ) {
				return new WP_Error( 'ability_invalid_permissions', 'denied' );
			}
			++$this->runs;
			return array( 'ran' => $this->name );
		}
	}
	class_alias( 'Mswpa_Test_Gate_Ability', 'WP_Ability' );

	/**
	 * Stand-in for McpToolCallContext: what the client declared and answered.
	 */
	final class Mswpa_Test_Call_Context {
		public bool $form;
		public bool $continuation;
		/** @var string|null */
		public $state;
		/** @var \stdClass */
		public $responses;

		/**
		 * @param bool        $form         Whether the client can show a form.
		 * @param string|null $state        requestState sent back, or null.
		 * @param mixed       $responses    inputResponses, or null.
		 * @param bool|null   $continuation Override for is_continuation().
		 */
		public function __construct( bool $form, $state = null, $responses = null, $continuation = null ) {
			$this->form         = $form;
			$this->state        = $state;
			$decoded            = null === $responses ? null : json_decode( (string) json_encode( $responses ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test stand-in; reproduces the adapter's decoded objects.
			$this->responses    = $decoded instanceof \stdClass ? $decoded : new \stdClass();
			$this->continuation = null === $continuation ? ( null !== $state || null !== $responses ) : $continuation;
		}

		public function client_supports_elicitation( string $mode = 'form' ): bool {
			return 'form' === $mode && $this->form;
		}

		public function is_continuation(): bool {
			return $this->continuation;
		}

		public function request_state(): ?string {
			return $this->state;
		}

		public function input_responses(): \stdClass {
			return $this->responses;
		}
	}

	/**
	 * Stand-in for an ability-backed McpTool, as the block sees it.
	 */
	final class Mswpa_Test_Backed_Tool {
		/** @var string|null */
		public $ability;

		/**
		 * @param string|null $ability Backing ability, or null for a direct tool.
		 */
		public function __construct( $ability ) {
			$this->ability = $ability;
		}

		public function is_ability_backed(): bool {
			return null !== $this->ability;
		}

		/**
		 * @return array<string, mixed>
		 */
		public function get_observability_context(): array {
			return null === $this->ability ? array() : array( 'ability_name' => $this->ability );
		}
	}
}
