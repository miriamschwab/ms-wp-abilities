<?php
/**
 * One-time upload links for media files on the agent's own machine.
 *
 * An ability runs on the WordPress server, so it cannot read a file on the
 * computer the agent is working from. Passing the file inside the ability call
 * (base64) would put every byte of it through the model's context: slow, costly,
 * and impossible for anything but tiny images. So the upload is split in two:
 *
 * 1. The `request-media-upload` ability issues single-use tokens, each valid for
 *    ten minutes and bound to the user who asked for it.
 * 2. The agent sends the raw file to the REST route below with that token in a
 *    header, from its own shell (curl). The bytes never pass through the chat.
 *
 * The same design Elementor 4.4 ships as `elementor/request-media-upload`; this
 * is the upload part alone, without the rest of Elementor's MCP abilities.
 *
 * This file holds the pure parts (token format, limits, header cleaning, the
 * example command) so they can be unit-tested. The REST route and the ability,
 * which need WordPress, are in ms-wp-abilities.php. See tests/MediaUploadTest.php.
 *
 * @package MS_WP_Abilities
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Seconds an upload token stays valid. */
const MSWPA_UPLOAD_TOKEN_TTL = 600;

/** Most tokens one request-media-upload call may issue. */
const MSWPA_UPLOAD_MAX_PER_REQUEST = 10;

/** Largest file accepted, before the site's own upload limit is applied (10 MB). */
const MSWPA_UPLOAD_MAX_BYTES = 10485760;

/** Longest title, alt text or filename kept from the upload headers. */
const MSWPA_UPLOAD_MAX_TEXT = 255;

/** REST namespace and route the files are sent to. */
const MSWPA_UPLOAD_REST_NAMESPACE = 'ms-wp-abilities/v1';
const MSWPA_UPLOAD_REST_ROUTE     = '/upload';

/** Request headers the upload route reads. */
const MSWPA_UPLOAD_TOKEN_HEADER    = 'X-MSWPA-Upload-Token';
const MSWPA_UPLOAD_FILENAME_HEADER = 'X-MSWPA-Filename';
const MSWPA_UPLOAD_TITLE_HEADER    = 'X-MSWPA-Title';
const MSWPA_UPLOAD_ALT_HEADER      = 'X-MSWPA-Alt';

/** Prefix of the transients that hold issued tokens. */
const MSWPA_UPLOAD_TRANSIENT_PREFIX = 'mswpa_upload_';

/**
 * Image types the route accepts, in the shape wp_check_filetype_and_ext() takes.
 *
 * SVG is left out on purpose: it is a document that can carry script, and
 * WordPress itself refuses it by default.
 *
 * @return array<string, string> Extension pattern => MIME type.
 */
function mswpa_upload_allowed_mimes(): array {
	return array(
		'jpg|jpeg|jpe' => 'image/jpeg',
		'png'          => 'image/png',
		'gif'          => 'image/gif',
		'webp'         => 'image/webp',
		'avif'         => 'image/avif',
	);
}

/**
 * Whether a string has the shape of a token this plugin issues.
 *
 * Tokens are 32 random bytes as lowercase hex. Checking the shape first means a
 * malformed header never reaches a database lookup.
 *
 * @param mixed $token Value from the token header.
 * @return bool
 */
function mswpa_upload_token_is_wellformed( $token ): bool {
	// \z, not $: in PCRE `$` also matches before a trailing newline.
	return is_string( $token ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/', $token );
}

/**
 * Transient name a token is stored under.
 *
 * The token itself is never stored, only its SHA-256 hash, so reading the
 * options table does not hand out working upload links.
 *
 * @param string $token Token as issued.
 * @return string Transient name (77 characters, inside the 172 limit).
 */
function mswpa_upload_token_key( string $token ): string {
	return MSWPA_UPLOAD_TRANSIENT_PREFIX . hash( 'sha256', $token );
}

/**
 * Check a stored token record.
 *
 * The transient's own expiry is a backstop. The expiry stored in the record is
 * what counts, because a transient can outlive its timeout on sites with an
 * object cache that ignores it.
 *
 * @param mixed $record Value read from the transient (false when missing).
 * @param int   $now    Current Unix time.
 * @return int|string User ID the token was issued to, or 'invalid_token' / 'expired_token'.
 */
function mswpa_upload_check_record( $record, int $now ) {
	if ( ! is_array( $record ) || ! isset( $record['user_id'], $record['expires'] ) ) {
		return 'invalid_token';
	}

	$user_id = is_numeric( $record['user_id'] ) ? (int) $record['user_id'] : 0;
	$expires = is_numeric( $record['expires'] ) ? (int) $record['expires'] : 0;

	if ( $user_id <= 0 ) {
		return 'invalid_token';
	}

	return $now < $expires ? $user_id : 'expired_token';
}

/**
 * Largest upload accepted: the site's own limit, capped at 10 MB.
 *
 * @param int $site_limit wp_max_upload_size(), or 0 when unknown.
 * @return int Bytes.
 */
function mswpa_upload_size_limit( int $site_limit ): int {
	return $site_limit > 0 ? min( $site_limit, MSWPA_UPLOAD_MAX_BYTES ) : MSWPA_UPLOAD_MAX_BYTES;
}

/**
 * Read a text header (title, alt text, filename).
 *
 * HTTP headers are ASCII, so callers percent-encode anything else and this
 * decodes it. Control characters are dropped and the result is capped. Callers
 * still run WordPress's own sanitizing on the result.
 *
 * @param mixed $raw Header value, or null when absent.
 * @return string Decoded, trimmed text; '' when absent.
 */
function mswpa_upload_header_text( $raw ): string {
	if ( ! is_string( $raw ) || '' === $raw ) {
		return '';
	}

	$text = rawurldecode( $raw );
	if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $text, 'UTF-8' ) ) {
		return '';
	}

	$text = trim( (string) preg_replace( '/[\x00-\x1F\x7F]/u', '', $text ) );

	return function_exists( 'mb_substr' )
		? mb_substr( $text, 0, MSWPA_UPLOAD_MAX_TEXT )
		: substr( $text, 0, MSWPA_UPLOAD_MAX_TEXT );
}

/**
 * The command an agent runs to send one file.
 *
 * Returned with every token so the client never has to guess the header names.
 * The path is a placeholder for the agent to fill in.
 *
 * @param string $upload_url Full URL of the upload route.
 * @param string $token      Token as issued.
 * @return string A curl command.
 */
function mswpa_upload_example_command( string $upload_url, string $token ): string {
	return sprintf(
		"curl -sS -X POST '%s' -H '%s: %s' -H '%s: <percent-encoded file name>' -H '%s: <percent-encoded alt text>' -H 'Content-Type: application/octet-stream' --data-binary @'<absolute path to the file>'",
		$upload_url,
		MSWPA_UPLOAD_TOKEN_HEADER,
		$token,
		MSWPA_UPLOAD_FILENAME_HEADER,
		MSWPA_UPLOAD_ALT_HEADER
	);
}
