<?php

/**
 * @file plugins/generic/integraciones/classes/similarity/IntegracionesSimilarityService.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesSimilarityService
 * @ingroup plugins_generic_integraciones
 *
 * @brief Similarity Check through the iThenticate v2 (TCA) API.
 *
 *        check(): accepts the EULA once, creates the iThenticate submission
 *        and uploads the PDF (envio "enviado", step "uploaded").
 *        refresh() (on demand or from the scheduled task) advances it:
 *          uploaded   → when iThenticate finished reading the file, asks for
 *                       the similarity report (step "requested")
 *          requested  → when the report is ready, stores the percentage
 *                       (envio "aceptado")
 */

import('classes.core.Services');
import('plugins.generic.integraciones.classes.IntegracionesConfig');
import('plugins.generic.integraciones.classes.IntegracionesEnvioDAO');
import('plugins.generic.integraciones.classes.lib.IntegracionesHttpClient');
import('plugins.generic.integraciones.classes.lib.IntegracionesLog');
import('plugins.generic.integraciones.classes.lib.IntegracionesServiceException');

class IntegracionesSimilarityService {

	const SERVICE = 'similarity';
	const INTEGRATION_NAME = 'ECORFAN OMP Integraciones';
	const INTEGRATION_VERSION = '0.1.0';

	/** iThenticate rejects files above 100 MB. */
	const MAX_BYTES = 104857600;

	/** Repositories compared against. */
	const REPOSITORIES = array('INTERNET', 'PUBLICATION', 'CROSSREF', 'CROSSREF_POSTED_CONTENT', 'SUBMITTED_WORK');

	/** @var IntegracionesPlugin */
	protected $plugin;

	/** @var int */
	protected $contextId;

	/** @var IntegracionesConfig */
	protected $config;

	/** @var IntegracionesHttpClient */
	protected $http;

	public function __construct($plugin, $contextId, $http = null) {
		$this->plugin = $plugin;
		$this->contextId = (int) $contextId;
		$this->config = new IntegracionesConfig($plugin, $contextId);
		$this->http = $http ?: new IntegracionesHttpClient(120, 1);
	}

	public function isConfigured() {
		return $this->config->isConfigured(self::SERVICE);
	}

	/**
	 * Send the PDF of a book (or of one of its chapters) to iThenticate.
	 *
	 * @param Submission $submission
	 * @param int|null $submissionFileId a specific file; otherwise the first
	 *   PDF of the book (or of the chapter)
	 * @param int|null $chapterId
	 * @return array the envio
	 * @throws IntegracionesServiceException
	 */
	public function check($submission, $submissionFileId = null, $chapterId = null) {
		list($bytes, $filename, $source) = $this->pdf($submission, $submissionFileId, $chapterId);
		$owner = $this->owner();
		$this->acceptEula($owner);

		$title = $submission->getCurrentPublication()->getLocalizedTitle();
		$response = $this->call('POST', '/submissions', array('json' => array(
			'owner' => $owner,
			'submitter' => $owner,
			'title' => mb_substr($title ?: $filename, 0, 500),
			'owner_default_permission_set' => 'ADMINISTRATOR',
			'submitter_default_permission_set' => 'ADMINISTRATOR',
			'metadata' => array('group' => array('id' => 'press-' . $this->contextId, 'name' => 'OMP press ' . $this->contextId, 'type' => 'FOLDER')),
		)), 'create');
		$created = json_decode((string) $response->getBody(), true);
		if ($response->getStatusCode() !== 201 || empty($created['id'])) {
			throw new IntegracionesServiceException('plugins.generic.integraciones.similarity.failed', 502, $this->detail($response));
		}

		$envioId = IntegracionesEnvioDAO::create($this->contextId, self::SERVICE, ASSOC_TYPE_SUBMISSION, $submission->getId(),
			IntegracionesEnvioDAO::STATUS_PENDING, $created['id'], array('step' => 'created', 'source' => $source, 'chapterId' => $chapterId));

		$response = $this->call('PUT', '/submissions/' . rawurlencode($created['id']) . '/original', array(
			'headers' => array(
				'Content-Type' => 'binary/octet-stream',
				'Content-Disposition' => 'inline; filename="' . str_replace('"', '', $filename) . '"',
			),
			'body' => $bytes,
		), 'upload', $envioId);
		if (!in_array($response->getStatusCode(), array(200, 202), true)) {
			IntegracionesEnvioDAO::update($envioId, array('status' => IntegracionesEnvioDAO::STATUS_ERROR, 'data' => array('error' => $this->detail($response))));
			throw new IntegracionesServiceException('plugins.generic.integraciones.similarity.failed', 502, $this->detail($response));
		}

		IntegracionesEnvioDAO::update($envioId, array('status' => IntegracionesEnvioDAO::STATUS_SENT, 'data' => array('step' => 'uploaded')));
		return IntegracionesEnvioDAO::get($envioId);
	}

	/**
	 * Move an envio forward when iThenticate is ready.
	 */
	public function refresh($envio) {
		if ($envio['status'] !== IntegracionesEnvioDAO::STATUS_SENT || !$envio['externalId']) {
			return $envio;
		}
		$id = rawurlencode($envio['externalId']);
		$step = isset($envio['data']['step']) ? $envio['data']['step'] : 'uploaded';

		try {
			if ($step === 'uploaded') {
				$info = $this->json($this->call('GET', '/submissions/' . $id, array(), 'status', $envio['id']));
				$status = isset($info['status']) ? $info['status'] : '';
				if ($status === 'ERROR') {
					IntegracionesEnvioDAO::update($envio['id'], array('status' => IntegracionesEnvioDAO::STATUS_ERROR, 'data' => array('error' => isset($info['error_code']) ? $info['error_code'] : 'ERROR')));
				} elseif ($status === 'COMPLETE') {
					$response = $this->call('PUT', '/submissions/' . $id . '/similarity', array('json' => array(
						'generation_settings' => array('search_repositories' => self::REPOSITORIES, 'auto_exclude_self_matching_scope' => 'ALL'),
					)), 'similarity', $envio['id']);
					if (in_array($response->getStatusCode(), array(200, 202), true)) {
						IntegracionesEnvioDAO::update($envio['id'], array('data' => array('step' => 'requested')));
					}
				}
			} elseif ($step === 'requested') {
				$report = $this->json($this->call('GET', '/submissions/' . $id . '/similarity', array(), 'report', $envio['id']));
				if (isset($report['status']) && $report['status'] === 'COMPLETE') {
					IntegracionesEnvioDAO::update($envio['id'], array(
						'status' => IntegracionesEnvioDAO::STATUS_ACCEPTED,
						'data' => array('step' => 'complete', 'percentage' => isset($report['overall_match_percentage']) ? (int) $report['overall_match_percentage'] : null),
					));
				}
			}
		} catch (IntegracionesServiceException $e) {
			// Unreachable now; the next refresh tries again
		}
		return IntegracionesEnvioDAO::get($envio['id']);
	}

	/**
	 * Short-lived link to the report in the iThenticate viewer.
	 *
	 * @throws IntegracionesServiceException
	 */
	public function viewerUrl($envio, $locale = 'es') {
		$response = $this->call('POST', '/submissions/' . rawurlencode($envio['externalId']) . '/viewer-url', array('json' => array(
			'viewer_user_id' => $this->owner(),
			'locale' => $locale,
			'viewer_default_permission_set' => 'ADMINISTRATOR',
		)), 'viewer', $envio['id']);
		$data = $this->json($response);
		if (empty($data['viewer_url'])) {
			throw new IntegracionesServiceException('plugins.generic.integraciones.similarity.failed', 502, $this->detail($response));
		}
		return $data['viewer_url'];
	}

	/**
	 * Accept the latest EULA once for the press owner.
	 */
	protected function acceptEula($owner) {
		$latest = $this->json($this->call('GET', '/eula/latest', array(), 'eula'));
		$version = isset($latest['version']) ? $latest['version'] : null;
		if (!$version || $this->plugin->getSetting($this->contextId, 'similarity_eulaAccepted') === $version) {
			return;
		}
		$response = $this->call('POST', '/eula/' . rawurlencode($version) . '/accept', array('json' => array(
			'user_id' => $owner,
			'accepted_timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
			'language' => 'en-US',
		)), 'eula');
		if (in_array($response->getStatusCode(), array(200, 201), true)) {
			$this->plugin->updateSetting($this->contextId, 'similarity_eulaAccepted', $version, 'string');
		}
	}

	/**
	 * Bytes and name of the PDF to check.
	 *
	 * @return array [bytes, filename, source]
	 * @throws IntegracionesServiceException
	 */
	protected function pdf($submission, $submissionFileId, $chapterId) {
		$publication = $submission->getCurrentPublication();
		$formats = (array) $publication->getData('publicationFormats');
		$formatIds = array();
		foreach ($formats as $format) $formatIds[] = $format->getId();

		if ($formatIds) {
			$files = Services::get('submissionFile')->getMany(array(
				'submissionIds' => array($submission->getId()),
				'assocTypes' => array(ASSOC_TYPE_REPRESENTATION),
				'assocIds' => $formatIds,
				'fileStages' => array(SUBMISSION_FILE_PROOF),
			));
			foreach ($files as $file) {
				if ($submissionFileId && (int) $file->getId() !== (int) $submissionFileId) continue;
				if (!$submissionFileId) {
					if ($file->getData('mimetype') !== 'application/pdf') continue;
					if ((int) $file->getData('chapterId') !== (int) $chapterId) continue;
				}
				$path = $file->getData('path');
				$bytes = Services::get('file')->fs->read($path);
				if ($bytes === false) break;
				$this->checkSize(strlen($bytes));
				return array($bytes, basename($path), 'file:' . $file->getId());
			}
		}

		// PDF hosted elsewhere (remoteUrl of a format)
		if (!$submissionFileId && !$chapterId) {
			foreach ($formats as $format) {
				$url = $format->getRemoteURL();
				if (!$url) continue;
				$response = $this->http->request('GET', $url);
				$type = strtolower($response->getHeaderLine('Content-Type'));
				$bytes = (string) $response->getBody();
				if ($response->getStatusCode() === 200 && (strpos($type, 'pdf') !== false || strpos($bytes, '%PDF') === 0)) {
					$this->checkSize(strlen($bytes));
					$name = basename(parse_url($url, PHP_URL_PATH)) ?: ('book-' . $submission->getId() . '.pdf');
					return array($bytes, $name, 'url:' . $url);
				}
			}
		}

		throw new IntegracionesServiceException('plugins.generic.integraciones.similarity.noPdf', 409);
	}

	protected function checkSize($bytes) {
		if ($bytes > self::MAX_BYTES) {
			throw new IntegracionesServiceException('plugins.generic.integraciones.similarity.tooLarge', 409);
		}
	}

	/**
	 * iThenticate user that owns the press's submissions.
	 */
	protected function owner() {
		return 'omp-press-' . $this->contextId;
	}

	/**
	 * Authenticated call to the TCA API.
	 *
	 * @throws IntegracionesServiceException when it cannot connect
	 */
	protected function call($method, $path, $options, $action, $envioId = null) {
		$base = rtrim((string) $this->config->get(self::SERVICE, 'apiUrl'), '/') . '/api/v1';
		$options['headers'] = array_merge(array(
			'Authorization' => 'Bearer ' . $this->config->get(self::SERVICE, 'apiKey'),
			'X-Turnitin-Integration-Name' => self::INTEGRATION_NAME,
			'X-Turnitin-Integration-Version' => self::INTEGRATION_VERSION,
			'Accept' => 'application/json',
		), isset($options['headers']) ? $options['headers'] : array());
		try {
			$response = $this->http->request($method, $base . $path, $options);
		} catch (Exception $e) {
			IntegracionesLog::write($this->contextId, self::SERVICE, $action, null, $method . ' ' . $path, $e->getMessage(), $envioId);
			throw new IntegracionesServiceException('plugins.generic.integraciones.service.unreachable', 502, $e->getMessage());
		}
		IntegracionesLog::write($this->contextId, self::SERVICE, $action, $response->getStatusCode(), $method . ' ' . $path,
			$action === 'upload' ? null : (string) $response->getBody(), $envioId);
		if (in_array($response->getStatusCode(), array(401, 403), true)) {
			throw new IntegracionesServiceException('plugins.generic.integraciones.similarity.credentials', 502, $this->detail($response));
		}
		return $response;
	}

	protected function json($response) {
		$data = json_decode((string) $response->getBody(), true);
		return is_array($data) ? $data : array();
	}

	protected function detail($response) {
		$data = $this->json($response);
		if (isset($data['message'])) return (string) $data['message'];
		return 'HTTP ' . $response->getStatusCode();
	}
}
