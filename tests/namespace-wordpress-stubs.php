<?php
/**
 * WordPress spies loaded only in the namespace tests' isolated PHP processes.
 *
 * @package MS_WP_Abilities
 */

$GLOBALS['mswpa_namespace_test'] = array( 'abilities' => array(), 'caps' => array(), 'options' => array() );

function plugin_dir_path( $file ) {
	return dirname( $file ) . '/';
}

function plugin_basename( $file ) {
	return basename( dirname( $file ) ) . '/' . basename( $file );
}

function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function register_deactivation_hook( $file, $callback ) {}

function wp_register_ability( $name, $args ) {
	$GLOBALS['mswpa_namespace_test']['abilities'][ $name ] = $args;
}

function current_user_can( $cap, ...$args ) {
	return ! empty( $GLOBALS['mswpa_namespace_test']['caps'][ $cap ] );
}

function sanitize_text_field( $text ) {
	return trim( strip_tags( $text ) );
}

class WP_Error {
	private string $code;
	private string $message;
	/** @var mixed */
	private $data;

	public function __construct( $code, $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	public function get_error_message() {
		return $this->message;
	}

	public function get_error_data() {
		return $this->data;
	}

	public function get_error_code() {
		return $this->code;
	}
}

/**
 * Stand-in for WP_Ability: the capability floor receives the instance but never reads it.
 *
 * Aliased at runtime rather than declared as WP_Ability, because the audit's PHPStan code pass
 * scans tests/ for symbols, and a second, empty WP_Ability would hide the real class's methods.
 */
final class Mswpa_Test_Ability_Stand_In {}
class_alias( 'Mswpa_Test_Ability_Stand_In', 'WP_Ability' );

function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

function get_option( $name, $default = false ) {
	return $GLOBALS['mswpa_namespace_test']['options'][ $name ] ?? $default;
}

function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['mswpa_namespace_test']['options'][ $name ] = $value;
}

function get_current_user_id() {
	return 3;
}
