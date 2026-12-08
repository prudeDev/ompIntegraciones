<?php

/**
 * @file plugins/generic/integraciones/classes/lib/IntegracionesApiResponse.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesApiResponse
 * @ingroup plugins_generic_integraciones
 *
 * @brief Uniform JSON responses, following the PKP API conventions:
 *        400 { field: [messages] }, 404/409 { error, errorMessage },
 *        502 when an external service fails.
 */

class IntegracionesApiResponse {

	/**
	 * 400 with per-field validation messages.
	 *
	 * @param array $errors  field => array of messages
	 */
	public static function validation($response, $errors) {
		return $response->withStatus(400)->withJson($errors);
	}

	/**
	 * Error with a locale key, e.g. 404 api.404.resourceNotFound.
	 */
	public static function error($response, $status, $localeKey, $params = array()) {
		return $response->withStatus($status)->withJson(array(
			'error' => $localeKey,
			'errorMessage' => __($localeKey, $params),
		));
	}

	/**
	 * 502: the external service failed or could not be reached.
	 *
	 * @param string $service crossref|orcid|similarity
	 * @param string $detail  message safe to show (no credentials)
	 */
	public static function serviceError($response, $service, $detail) {
		return $response->withStatus(502)->withJson(array(
			'error' => 'plugins.generic.integraciones.service.failed',
			'errorMessage' => __('plugins.generic.integraciones.service.failed', array('service' => $service)),
			'service' => $service,
			'detail' => $detail,
		));
	}
}
