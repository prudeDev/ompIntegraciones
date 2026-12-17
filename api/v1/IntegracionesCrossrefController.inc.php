<?php

/**
 * @file plugins/generic/integraciones/api/v1/IntegracionesCrossrefController.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesCrossrefController
 * @ingroup plugins_generic_integraciones
 *
 * @brief Crossref routes: deposit XML, deposit, status and Cited-by.
 */

import('plugins.generic.integraciones.api.v1.IntegracionesBaseController');
import('plugins.generic.integraciones.classes.IntegracionesEnvioDAO');
import('plugins.generic.integraciones.classes.crossref.IntegracionesCrossrefService');
import('plugins.generic.integraciones.classes.lib.IntegracionesDoi');
import('plugins.generic.integraciones.classes.lib.IntegracionesLog');

class IntegracionesCrossrefController extends IntegracionesBaseController {

	/**
	 * GET /submissions/integraciones/crossref/books/{submissionId}/xml
	 *
	 * The deposit XML, without sending it. `?format=json` returns it with
	 * the warnings (data left out) instead of as an XML file.
	 */
	public function integracionesCrossrefXml($slimRequest, $response, $args) {
		$context = $this->context();
		$submission = $this->book($args['submissionId'], $context);
		if (!$submission) return $this->notFound($response);

		$service = new IntegracionesCrossrefService($this->plugin, $context->getId());
		list($xml, $warnings, $data) = $service->buildXml($submission, $context);
		try {
			IntegracionesCrossrefService::requireDoi($data);
			IntegracionesCrossrefService::requirePdfUrls($data);
		} catch (IntegracionesServiceException $e) {
			return $this->fromException($response, 'crossref', $e);
		}

		if ($slimRequest->getQueryParam('format') === 'json') {
			return $response->withJson(array(
				'submissionId' => (int) $submission->getId(),
				'doi' => IntegracionesDoi::normalize($data['book']['doi']),
				'warnings' => $warnings,
				'xml' => $xml,
			), 200);
		}
		$response->getBody()->write($xml);
		return $response->withHeader('Content-Type', 'application/xml; charset=utf-8')->withStatus(200);
	}

	/**
	 * POST /submissions/integraciones/crossref/books/{submissionId}/deposit
	 *
	 * Deposit the book with its chapters. Answers 202: Crossref processes it
	 * later; follow it with /status.
	 */
	public function integracionesCrossrefDeposit($slimRequest, $response, $args) {
		$context = $this->context();
		$submission = $this->book($args['submissionId'], $context);
		if (!$submission) return $this->notFound($response);

		$service = new IntegracionesCrossrefService($this->plugin, $context->getId());
		if (!$service->isConfigured()) return $this->notConfigured($response, 'crossref');

		try {
			$envio = $service->deposit($submission, $context);
		} catch (IntegracionesServiceException $e) {
			return $this->fromException($response, 'crossref', $e);
		}
		return $response->withJson($envio, 202);
	}

	/**
	 * GET /submissions/integraciones/crossref/books/{submissionId}/status
	 *
	 * Latest deposit of the book, asking Crossref for the result when it is
	 * still pending. `?log=1` adds the call log.
	 */
	public function integracionesCrossrefStatus($slimRequest, $response, $args) {
		$context = $this->context();
		$submission = $this->book($args['submissionId'], $context);
		if (!$submission) return $this->notFound($response);

		$envio = IntegracionesEnvioDAO::latest($context->getId(), 'crossref', ASSOC_TYPE_SUBMISSION, $submission->getId());
		if (!$envio) {
			return $response->withJson(array('submissionId' => (int) $submission->getId(), 'status' => null, 'envio' => null), 200);
		}

		$service = new IntegracionesCrossrefService($this->plugin, $context->getId());
		if ($service->isConfigured()) {
			$envio = $service->refresh($envio);
		}
		$answer = array('submissionId' => (int) $submission->getId(), 'status' => $envio['status'], 'envio' => $envio);
		if ($slimRequest->getQueryParam('log')) {
			$answer['log'] = IntegracionesLog::forEnvio($envio['id']);
		}
		return $response->withJson($answer, 200);
	}

	/**
	 * GET /submissions/integraciones/crossref/citedby?doi=...&fresh=1
	 *
	 * Works that cite the DOI (cached for 24 h unless `fresh=1`).
	 */
	public function integracionesCrossrefCitedBy($slimRequest, $response, $args) {
		$context = $this->context();
		$doi = $slimRequest->getQueryParam('doi');
		if (!IntegracionesDoi::isValid($doi)) {
			return IntegracionesApiResponse::validation($response, array('doi' => array(__('plugins.generic.integraciones.config.invalid.doi'))));
		}

		$service = new IntegracionesCrossrefService($this->plugin, $context->getId());
		if (!$service->isConfigured()) return $this->notConfigured($response, 'crossref');

		try {
			$answer = $service->citedBy($doi, (bool) $slimRequest->getQueryParam('fresh'));
		} catch (IntegracionesServiceException $e) {
			return $this->fromException($response, 'crossref', $e);
		}
		$answer['count'] = count($answer['items']);
		return $response->withJson($answer, 200);
	}
}
