<?php

/**
 * @file plugins/generic/integraciones/api/v1/IntegracionesOrcidController.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesOrcidController
 * @ingroup plugins_generic_integraciones
 *
 * @brief ORCID routes: request the author's authorization and read its state.
 */

import('plugins.generic.integraciones.api.v1.IntegracionesBaseController');
import('plugins.generic.integraciones.classes.orcid.IntegracionesOrcidService');

class IntegracionesOrcidController extends IntegracionesBaseController {

	/**
	 * POST /submissions/integraciones/orcid/authors/{authorId}/request
	 *
	 * Body (JSON, optional):
	 *   send  bool  email the link to the author (default true). With false,
	 *               only the link is returned, for the backoffice to send.
	 */
	public function integracionesOrcidRequest($slimRequest, $response, $args) {
		$context = $this->context();
		$found = $this->author($args['authorId'], $context);
		if (!$found) return $this->notFound($response);
		list($author, $publication) = $found;

		$service = new IntegracionesOrcidService($this->plugin, $context->getId());
		if (!$service->isConfigured()) return $this->notConfigured($response, 'orcid');

		$params = (array) $slimRequest->getParsedBody();
		$send = !array_key_exists('send', $params) || (bool) $params['send'];

		try {
			$result = $service->request($author, $context, $publication, $send);
		} catch (IntegracionesServiceException $e) {
			return $this->fromException($response, 'orcid', $e);
		}
		return $response->withJson($result, 201);
	}

	/**
	 * GET /submissions/integraciones/orcid/authors/{authorId}/status
	 */
	public function integracionesOrcidStatus($slimRequest, $response, $args) {
		$context = $this->context();
		$found = $this->author($args['authorId'], $context);
		if (!$found) return $this->notFound($response);

		$service = new IntegracionesOrcidService($this->plugin, $context->getId());
		return $response->withJson($service->status($found[0]), 200);
	}
}
