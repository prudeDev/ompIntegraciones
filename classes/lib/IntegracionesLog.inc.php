<?php

/**
 * @file plugins/generic/integraciones/classes/lib/IntegracionesLog.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesLog
 * @ingroup plugins_generic_integraciones
 *
 * @brief Call log (integraciones_bitacora). Requests and responses are
 *        truncated and stripped of credentials before being stored.
 */

use Illuminate\Database\Capsule\Manager as Capsule;

class IntegracionesLog {

	const TABLE = 'integraciones_bitacora';
	const MAX_LENGTH = 4000;

	/**
	 * @param string|null $request  summary of what was sent
	 * @param string|null $response summary of what came back
	 */
	public static function write($contextId, $service, $action, $httpStatus = null, $request = null, $response = null, $envioId = null) {
		try {
			Capsule::table(self::TABLE)->insert(array(
				'context_id' => (int) $contextId,
				'service' => $service,
				'envio_id' => $envioId ? (int) $envioId : null,
				'action' => substr((string) $action, 0, 64),
				'http_status' => $httpStatus === null ? null : (int) $httpStatus,
				'request' => self::clean($request),
				'response' => self::clean($response),
				'date_logged' => Core::getCurrentDate(),
			));
		} catch (Exception $e) {
			// The log must never break the operation being logged
			error_log('[integraciones] log failed: ' . $e->getMessage());
		}
	}

	/**
	 * Entries of an envio, newest first.
	 */
	public static function forEnvio($envioId, $limit = 20) {
		$rows = Capsule::table(self::TABLE)->where('envio_id', (int) $envioId)
			->orderBy('bitacora_id', 'desc')->limit((int) $limit)->get();
		$items = array();
		foreach ($rows as $row) {
			$row = (array) $row;
			$items[] = array(
				'action' => $row['action'],
				'httpStatus' => $row['http_status'] === null ? null : (int) $row['http_status'],
				'response' => $row['response'],
				'date' => $row['date_logged'],
			);
		}
		return $items;
	}

	/**
	 * Remove credentials and cut to MAX_LENGTH.
	 */
	public static function clean($text) {
		if ($text === null) {
			return null;
		}
		$text = is_string($text) ? $text : json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		$text = preg_replace(
			'#((?:login_passwd|login_id|pwd|usr|password|client_secret|access_token|refresh_token|code)["\']?\s*[=:]\s*["\']?)[^&"\'\s,}]+#i',
			'$1***',
			$text
		);
		$text = preg_replace('#(Bearer\s+)[A-Za-z0-9._\-]+#', '$1***', $text);
		return strlen($text) > self::MAX_LENGTH ? substr($text, 0, self::MAX_LENGTH) . '…' : $text;
	}
}
