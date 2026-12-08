<?php

/**
 * @file plugins/generic/integraciones/classes/lib/IntegracionesSecrets.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesSecrets
 * @ingroup plugins_generic_integraciones
 *
 * @brief Encrypt credentials before storing them in plugin_settings.
 *
 *        AES-256-GCM with a key derived from `api_key_secret` in
 *        config.inc.php (the same secret OMP requires for API tokens).
 *        Stored format: "v1:" + base64(iv . tag . ciphertext).
 *
 *        Changing `api_key_secret` makes stored credentials unreadable: they
 *        must be saved again.
 */

class IntegracionesSecrets {

	const VERSION = 'v1:';
	const CIPHER = 'aes-256-gcm';
	const IV_LENGTH = 12;
	const TAG_LENGTH = 16;

	/**
	 * @param string $plain
	 * @return string
	 * @throws Exception when the server is not configured for encryption
	 */
	public static function encrypt($plain) {
		$iv = random_bytes(self::IV_LENGTH);
		$tag = '';
		$cipher = openssl_encrypt((string) $plain, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LENGTH);
		if ($cipher === false) {
			throw new Exception('Integraciones: encryption failed.');
		}
		return self::VERSION . base64_encode($iv . $tag . $cipher);
	}

	/**
	 * @param string|null $stored
	 * @return string|null  null when empty or unreadable
	 */
	public static function decrypt($stored) {
		if (!is_string($stored) || strpos($stored, self::VERSION) !== 0) {
			return null;
		}
		$raw = base64_decode(substr($stored, strlen(self::VERSION)), true);
		if ($raw === false || strlen($raw) <= self::IV_LENGTH + self::TAG_LENGTH) {
			return null;
		}
		$iv = substr($raw, 0, self::IV_LENGTH);
		$tag = substr($raw, self::IV_LENGTH, self::TAG_LENGTH);
		$cipher = substr($raw, self::IV_LENGTH + self::TAG_LENGTH);
		try {
			$plain = openssl_decrypt($cipher, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag);
		} catch (Exception $e) {
			return null;
		}
		return $plain === false ? null : $plain;
	}

	/**
	 * 256-bit key derived from api_key_secret.
	 */
	protected static function key() {
		$secret = (string) Config::getVar('security', 'api_key_secret', '');
		if ($secret === '') {
			throw new Exception('Integraciones: api_key_secret is not set in config.inc.php.');
		}
		return hash('sha256', 'integraciones|' . $secret, true);
	}
}
