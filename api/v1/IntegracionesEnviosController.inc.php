<?php

/**
 * @file plugins/generic/integraciones/api/v1/IntegracionesEnviosController.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesEnviosController
 * @ingroup plugins_generic_integraciones
 *
 * @brief List of everything sent to the services, with its log.
 */

import('plugins.generic.integraciones.api.v1.IntegracionesBaseController');
import('plugins.generic.integraciones.classes.IntegracionesConfig');
import('plugins.generic.integraciones.classes.IntegracionesEnvioDAO');
import('plugins.generic.integraciones.classes.lib.IntegracionesLog');

class IntegracionesEnviosController extends IntegracionesBaseController {

	/**
	 * GET /submissions/integraciones/envios?service=&status=&count=&offset=
	 */
	public function integracionesEnvios($slimRequest, $response, $args) {
		$context = $this->context();
		$service = $slimRequest->getQueryParam('service');
		$status = $slimRequest->getQueryParam('status');
		if ($service && !in_array($service, IntegracionesConfig::services(), true)) {
			return IntegracionesApiResponse::validation($response, array('service' => array(__('plugins.generic.integraciones.config.invalid.enum'))));
		}
		$count = min(100, max(1, (int) ($slimRequest->getQueryParam('count') ?: 20)));
		$offset = max(0, (int) $slimRequest->getQueryParam('offset'));

		list($items, $total) = IntegracionesEnvioDAO::search($context->getId(), $service, $status, $count, $offset);
		return $response->withJson(array('items' => $items, 'itemsMax' => $total), 200);
	}

	/**
	 * GET /submissions/integraciones/envios/{envioId}
	 */
	public function integracionesEnvio($slimRequest, $response, $args) {
		$context = $this->context();
		$envio = IntegracionesEnvioDAO::get($args['envioId']);
		if (!$envio || $envio['contextId'] !== (int) $context->getId()) return $this->notFound($response);
		$envio['log'] = IntegracionesLog::forEnvio($envio['id']);
		return $response->withJson($envio, 200);
	}
}
