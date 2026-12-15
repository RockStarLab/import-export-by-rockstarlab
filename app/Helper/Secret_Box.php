<?php
/**
 * Encrypt short secrets (server passwords, header values) for the options table.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * One key per purpose, derived from the site's secret keys (wp_salt). The stored text starts
 * with the method: s1: libsodium secretbox, o1: AES-256-CBC with HMAC, p0: no crypto extension.
 */
class Secret_Box {

	/**
	 * Encryption key of one purpose.
	 *
	 * @param string $purpose For example rsl-ie-remote-servers.
	 * @return string
	 */
	private static function key( $purpose ) {
		return hash( 'sha256', wp_salt( 'auth' ) . '|' . $purpose, true );
	}

	/**
	 * Encrypt a secret.
	 *
	 * @param string $plain   Secret.
	 * @param string $purpose Key purpose.
	 * @return string
	 */
	public static function encrypt( $plain, $purpose ) {
		$plain = (string) $plain;
		$key   = self::key( $purpose );
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			return 's1:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, $key ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext.
		}
		if ( function_exists( 'openssl_encrypt' ) ) {
			$iv  = random_bytes( 16 );
			$enc = openssl_encrypt( $plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
			$mac = hash_hmac( 'sha256', $iv . $enc, $key, true );
			return 'o1:' . base64_encode( $iv . $mac . $enc ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext.
		}
		return 'p0:' . base64_encode( $plain ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- No crypto extension available.
	}

	/**
	 * Decrypt a stored secret; empty when it cannot be read (other site, changed keys).
	 *
	 * @param string $stored  Stored value.
	 * @param string $purpose Key purpose.
	 * @return string
	 */
	public static function decrypt( $stored, $purpose ) {
		$stored = (string) $stored;
		$data   = base64_decode( substr( $stored, 3 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary ciphertext.
		if ( false === $data ) {
			return '';
		}
		$key    = self::key( $purpose );
		$prefix = substr( $stored, 0, 3 );
		if ( 's1:' === $prefix && function_exists( 'sodium_crypto_secretbox_open' ) && strlen( $data ) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			$plain = sodium_crypto_secretbox_open( substr( $data, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $data, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $key );
			return false === $plain ? '' : $plain;
		}
		if ( 'o1:' === $prefix && function_exists( 'openssl_decrypt' ) && strlen( $data ) > 48 ) {
			$iv  = substr( $data, 0, 16 );
			$mac = substr( $data, 16, 32 );
			$enc = substr( $data, 48 );
			if ( ! hash_equals( $mac, hash_hmac( 'sha256', $iv . $enc, $key, true ) ) ) {
				return '';
			}
			$plain = openssl_decrypt( $enc, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
			return false === $plain ? '' : $plain;
		}
		return 'p0:' === $prefix ? $data : '';
	}
}
