<?php

/**
 * @file plugins/generic/integraciones/classes/crossref/IntegracionesCrossrefService.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesCrossrefService
 * @ingroup plugins_generic_integraciones
 *
 * @brief Deposit books in Crossref, follow the result and read the
 *        citations they receive (Cited-by).
 *
 *        Crossref processes deposits asynchronously: deposit() leaves the
 *        envio "enviado"; refresh() (on demand or from the scheduled task)
 *        reads the result and moves it to "aceptado" or "error".
 */

import('plugins.generic.integraciones.classes.IntegracionesConfig');
import('plugins.generic.integraciones.classes.IntegracionesEnvioDAO');
import('plugins.generic.integraciones.classes.crossref.IntegracionesCrossrefCollector');
import('plugins.generic.integraciones.classes.crossref.IntegracionesCrossrefXml');
import('plugins.generic.integraciones.classes.lib.IntegracionesHttpClient');
import('plugins.generic.integraciones.classes.lib.IntegracionesLog');
import('plugins.generic.integraciones.classes.lib.IntegracionesDoi');
import('plugins.generic.integraciones.classes.lib.IntegracionesServiceException');

class IntegracionesCrossrefService {

	const SERVICE = 'crossref';

	const HOSTS = array(
		'test' => 'https://test.crossref.org',
		'production' => 'https://doi.crossref.org',
	);

	/** Hours a Cited-by answer is reused before asking Crossref again. */
	const CITEDBY_TTL = 24;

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
		$this->http = $http ?: new IntegracionesHttpClient(60, 2);
	}

	public function isConfigured() {
		return $this->config->isConfigured(self::SERVICE);
	}

	/**
	 * Deposit XML of a book and its chapters, without sending it.
	 *
	 * @return array [xml, warnings, data]
	 */
	public function buildXml($submission, $context) {
		$collector = new IntegracionesCrossrefCollector();
		$data = $collector->collect(
			$submission,
			$context,
			array(
				'name' => $this->config->get(self::SERVICE, 'depositorName') ?: $context->getLocalizedName(),
				'email' => $this->config->get(self::SERVICE, 'depositorEmail') ?: $context->getData('contactEmail'),
			),
			$this->config->get(self::SERVICE, 'crossmarkPolicyDoi')
		);
		$builder = new IntegracionesCrossrefXml();
		$xml = $builder->build($data);
		return array($xml, $builder->getWarnings(), $data);
	}

	/**
	 * Send a book with its chapters to Crossref.
	 *
	 * @return array the envio
	 * @throws IntegracionesServiceException
	 */
	public function deposit($submission, $context) {
		list($xml, $warnings, $data) = $this->buildXml($submission, $context);
		$dois = array(self::requireDoi($data));
		self::requirePdfUrls($data);
		foreach ($data['chapters'] as $chapter) {
			if (IntegracionesDoi::isValid($chapter['doi'])) $dois[] = IntegracionesDoi::normalize($chapter['doi']);
		}

		$envioId = IntegracionesEnvioDAO::create($this->contextId, self::SERVICE, ASSOC_TYPE_SUBMISSION, $submission->getId(),
			IntegracionesEnvioDAO::STATUS_PENDING, $data['batchId'], array(
				'mode' => $this->mode(),
				'dois' => $dois,
				'warnings' => $warnings,
			));

		try {
			$response = $this->http->request('POST', $this->host() . '/servlet/deposit', array(
				'multipart' => array(
					array('name' => 'operation', 'contents' => 'doMDUpload'),
					array('name' => 'login_id', 'contents' => $this->config->get(self::SERVICE, 'username')),
					array('name' => 'login_passwd', 'contents' => $this->config->get(self::SERVICE, 'password')),
					array('name' => 'fname', 'contents' => $xml, 'filename' => $data['batchId'] . '.xml'),
				),
			));
		} catch (Exception $e) {
			IntegracionesEnvioDAO::update($envioId, array('status' => IntegracionesEnvioDAO::STATUS_ERROR, 'data' => array('error' => $e->getMessage())));
			IntegracionesLog::write($this->contextId, self::SERVICE, 'deposit', null, $data['batchId'], $e->getMessage(), $envioId);
			throw new IntegracionesServiceException('plugins.generic.integraciones.service.unreachable', 502, $e->getMessage());
		}

		$status = $response->getStatusCode();
		$body = (string) $response->getBody();
		IntegracionesLog::write($this->contextId, self::SERVICE, 'deposit', $status, $data['batchId'], self::responseText($body), $envioId);

		if ($status !== 200 || stripos($body, 'FAILURE') !== false) {
			$detail = self::responseText($body);
			IntegracionesEnvioDAO::update($envioId, array('status' => IntegracionesEnvioDAO::STATUS_ERROR, 'data' => array('error' => $detail)));
			$key = in_array($status, array(401, 403)) ? 'plugins.generic.integraciones.crossref.credentials' : 'plugins.generic.integraciones.crossref.depositFailed';
			throw new IntegracionesServiceException($key, 502, $detail);
		}

		IntegracionesEnvioDAO::update($envioId, array('status' => IntegracionesEnvioDAO::STATUS_SENT));
		return IntegracionesEnvioDAO::get($envioId);
	}

	/**
	 * Ask Crossref for the result of a deposit and update the envio.
	 *
	 * @param array $envio
	 * @return array the updated envio
	 */
	public function refresh($envio) {
		if ($envio['status'] !== IntegracionesEnvioDAO::STATUS_SENT || !$envio['externalId']) {
			return $envio;
		}
		$mode = isset($envio['data']['mode']) ? $envio['data']['mode'] : $this->mode();
		try {
			$response = $this->http->request('GET', $this->host($mode) . '/servlet/submissionDownload', array(
				'query' => array(
					'usr' => $this->config->get(self::SERVICE, 'username'),
					'pwd' => $this->config->get(self::SERVICE, 'password'),
					'doi_batch_id' => $envio['externalId'],
					'type' => 'result',
				),
			));
		} catch (Exception $e) {
			IntegracionesLog::write($this->contextId, self::SERVICE, 'status', null, $envio['externalId'], $e->getMessage(), $envio['id']);
			return $envio;
		}

		$body = (string) $response->getBody();
		IntegracionesLog::write($this->contextId, self::SERVICE, 'status', $response->getStatusCode(), $envio['externalId'], $body, $envio['id']);
		$result = self::parseResult($body);
		if ($result === null || !$result['completed']) {
			return $envio;
		}

		IntegracionesEnvioDAO::update($envio['id'], array(
			'status' => $result['failures'] > 0 ? IntegracionesEnvioDAO::STATUS_ERROR : IntegracionesEnvioDAO::STATUS_ACCEPTED,
			'data' => array('result' => $result),
		));
		return IntegracionesEnvioDAO::get($envio['id']);
	}

	/**
	 * Readable text of a Crossref answer, for the log and the error detail.
	 * When the credentials are wrong Crossref answers with its login page:
	 * its scripts and styles are dropped, and the text is cut to 500
	 * characters.
	 */
	public static function responseText($body) {
		$text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', (string) $body);
		$text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(preg_replace('/<[^>]*>/', ' ', $text), ENT_QUOTES, 'UTF-8')));
		return function_exists('mb_substr') ? mb_substr($text, 0, 500) : substr($text, 0, 500);
	}

	/**
	 * DOI of the book in the data built by buildXml(), or a 409 when it has none.
	 *
	 * @throws IntegracionesServiceException
	 */
	public static function requireDoi($data) {
		if (!IntegracionesDoi::isValid($data['book']['doi'])) {
			throw new IntegracionesServiceException('plugins.generic.integraciones.crossref.noBookDoi', 409);
		}
		return IntegracionesDoi::normalize($data['book']['doi']);
	}

	/**
	 * Every DOI must open its PDF: a 409 naming what has no PDF URL.
	 *
	 * @throws IntegracionesServiceException
	 */
	public static function requirePdfUrls($data) {
		$missing = array();
		if (!$data['book']['url']) $missing[] = $data['book']['title'];
		foreach ($data['chapters'] as $chapter) {
			if (IntegracionesDoi::isValid($chapter['doi']) && !$chapter['url']) $missing[] = $chapter['title'];
		}
		if ($missing) {
			throw new IntegracionesServiceException('plugins.generic.integraciones.crossref.noPdfUrl', 409, implode('; ', $missing));
		}
	}

	/**
	 * Read a doi_batch_diagnostic answer.
	 *
	 * @return array|null {completed, status, successes, failures, warnings, records[{doi,status,message}]}
	 */
	public static function parseResult($xml) {
		$doc = self::loadXml($xml);
		if (!$doc) {
			return null;
		}
		$root = $doc->documentElement;
		if ($root->localName !== 'doi_batch_diagnostic') {
			return null;
		}
		$records = array();
		foreach ($root->getElementsByTagName('record_diagnostic') as $record) {
			$records[] = array(
				'doi' => self::childText($record, 'doi'),
				'status' => $record->getAttribute('status'),
				'message' => self::childText($record, 'msg'),
			);
		}
		$status = $root->getAttribute('status');
		return array(
			'completed' => $status === 'completed',
			'status' => $status,
			'successes' => (int) self::childText($root, 'success_count'),
			'failures' => (int) self::childText($root, 'failure_count'),
			'warnings' => (int) self::childText($root, 'warning_count'),
			'records' => $records,
		);
	}

	/**
	 * Works that cite a DOI, according to Crossref Cited-by.
	 *
	 * @return array {doi, items[{doi, title, container, year, authors}], cachedAt}
	 * @throws IntegracionesServiceException
	 */
	public function citedBy($doi, $fresh = false) {
		$doi = IntegracionesDoi::normalize($doi);
		$cacheKey = 'citedby_' . md5(strtolower($doi));
		$cached = $this->citedByCache($doi);
		if (!$fresh && self::isFresh($cached)) {
			return $cached;
		}

		try {
			// Cited-by only exists in production
			$response = $this->http->request('GET', self::HOSTS['production'] . '/servlet/getForwardLinks', array(
				'query' => array(
					'usr' => $this->config->get(self::SERVICE, 'username'),
					'pwd' => $this->config->get(self::SERVICE, 'password'),
					'doi' => $doi,
					'include_postedcontent' => 'true',
				),
			));
		} catch (Exception $e) {
			throw new IntegracionesServiceException('plugins.generic.integraciones.service.unreachable', 502, $e->getMessage());
		}

		$body = (string) $response->getBody();
		IntegracionesLog::write($this->contextId, self::SERVICE, 'citedby', $response->getStatusCode(), $doi, $body);
		if ($response->getStatusCode() !== 200) {
			throw new IntegracionesServiceException('plugins.generic.integraciones.crossref.citedbyFailed', 502, self::responseText($body));
		}

		$answer = array('doi' => $doi, 'items' => self::parseForwardLinks($body), 'cachedAt' => date('c'));
		$this->plugin->updateSetting($this->contextId, $cacheKey, json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'string');
		return $answer;
	}

	/**
	 * Whether the cached Cited-by list of a DOI is younger than CITEDBY_TTL.
	 */
	public function citedByIsFresh($doi) {
		return self::isFresh($this->citedByCache(IntegracionesDoi::normalize($doi)));
	}

	protected function citedByCache($doi) {
		return json_decode((string) $this->plugin->getSetting($this->contextId, 'citedby_' . md5(strtolower($doi))), true);
	}

	public static function isFresh($cached, $now = null) {
		return is_array($cached) && isset($cached['cachedAt'])
			&& strtotime($cached['cachedAt']) > ($now === null ? time() : $now) - self::CITEDBY_TTL * 3600;
	}

	/**
	 * Read a getForwardLinks answer.
	 */
	public static function parseForwardLinks($xml) {
		$doc = self::loadXml($xml);
		if (!$doc) {
			return array();
		}
		$items = array();
		foreach ($doc->getElementsByTagName('forward_link') as $link) {
			foreach ($link->childNodes as $cite) {
				if ($cite->nodeType !== XML_ELEMENT_NODE) continue;
				$authors = array();
				foreach ($cite->getElementsByTagName('contributor') as $contributor) {
					$name = trim(self::childText($contributor, 'given_name') . ' ' . self::childText($contributor, 'surname'));
					if ($name !== '') $authors[] = $name;
				}
				$title = '';
				foreach (array('article_title', 'chapter_title', 'title', 'volume_title') as $field) {
					$title = self::childText($cite, $field);
					if ($title !== '') break;
				}
				$container = '';
				foreach (array('journal_title', 'volume_title', 'proceedings_title', 'series_title') as $field) {
					$candidate = self::childText($cite, $field);
					if ($candidate !== '' && $candidate !== $title) {
						$container = $candidate;
						break;
					}
				}
				$items[] = array(
					'doi' => self::childText($cite, 'doi'),
					'type' => str_replace('_cite', '', $cite->localName),
					'title' => $title,
					'container' => $container,
					'year' => self::childText($cite, 'year'),
					'authors' => $authors,
				);
			}
		}
		return $items;
	}

	public function mode() {
		return $this->config->get(self::SERVICE, 'mode') === 'production' ? 'production' : 'test';
	}

	protected function host($mode = null) {
		return self::HOSTS[$mode ?: $this->mode()];
	}

	protected static function loadXml($xml) {
		if (trim((string) $xml) === '') {
			return null;
		}
		$previous = libxml_use_internal_errors(true);
		$doc = new DOMDocument();
		$ok = $doc->loadXML($xml, LIBXML_NONET);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		return $ok ? $doc : null;
	}

	/**
	 * Text of the first descendant with that local name.
	 */
	protected static function childText($node, $name) {
		$list = $node->getElementsByTagName($name);
		return $list->length ? trim($list->item(0)->textContent) : '';
	}
}
