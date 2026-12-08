<?php

/**
 * @file plugins/generic/integraciones/api/v1/IntegracionesSimilarityController.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesSimilarityController
 * @ingroup plugins_generic_integraciones
 *
 * @brief Similarity Check routes: send a PDF and read its report.
 */

import('plugins.generic.integraciones.api.v1.IntegracionesBaseController');
import('plugins.generic.integraciones.classes.IntegracionesEnvioDAO');
import('plugins.generic.integraciones.classes.similarity.IntegracionesSimilarityService');

class IntegracionesSimilarityController extends IntegracionesBaseController {

	/**
	 * POST /submissions/integraciones/similarity/books/{submissionId}/check
	 *
	 * Body (JSON, optional):
	 *   submissionFileId  int  a specific file of a publication format
	 *   chapterId         int  check the PDF of that chapter
	 * Without them, the PDF of the whole book (file, or remote URL) is used.
	 */
	public function integracionesSimilarityCheck($slimRequest, $response, $args) {
		$context = $this->context();
		$submission = $this->book($args['submissionId'], $context);
		if (!$submission) return $this->notFound($response);

		$service = new IntegracionesSimilarityService($this->plugin, $context->getId());
		if (!$service->isConfigured()) return $this->notConfigured($response, 'similarity');

		$params = (array) $slimRequest->getParsedBody();
		$fileId = !empty($params['submissionFileId']) ? (int) $params['submissionFileId'] : null;
		$chapterId = !empty($params['chapterId']) ? (int) $params['chapterId'] : null;

		try {
			$envio = $service->check($submission, $fileId, $chapterId);
		} catch (IntegracionesServiceException $e) {
			return $this->fromException($response, 'similarity', $e);
		}
		return $response->withJson($envio, 202);
	}

	/**
	 * GET /submissions/integraciones/similarity/books/{submissionId}/report
	 *
	 * Latest check of the book. When finished: `percentage`, and with
	 * `?viewer=1` a short-lived link to the report in iThenticate.
	 */
	public function integracionesSimilarityReport($slimRequest, $response, $args) {
		$context = $this->context();
		$submission = $this->book($args['submissionId'], $context);
		if (!$submission) return $this->notFound($response);

		$envio = IntegracionesEnvioDAO::latest($context->getId(), 'similarity', ASSOC_TYPE_SUBMISSION, $submission->getId());
		if (!$envio) {
			return $response->withJson(array('submissionId' => (int) $submission->getId(), 'status' => null, 'envio' => null), 200);
		}

		$service = new IntegracionesSimilarityService($this->plugin, $context->getId());
		if ($service->isConfigured()) {
			$envio = $service->refresh($envio);
		}

		$answer = array(
			'submissionId' => (int) $submission->getId(),
			'status' => $envio['status'],
			'percentage' => isset($envio['data']['percentage']) ? $envio['data']['percentage'] : null,
			'envio' => $envio,
		);
		if ($slimRequest->getQueryParam('viewer') && $envio['status'] === IntegracionesEnvioDAO::STATUS_ACCEPTED) {
			try {
				$answer['viewerUrl'] = $service->viewerUrl($envio, substr(AppLocale::getLocale(), 0, 2));
			} catch (IntegracionesServiceException $e) {
				return $this->fromException($response, 'similarity', $e);
			}
		}
		return $response->withJson($answer, 200);
	}
}
