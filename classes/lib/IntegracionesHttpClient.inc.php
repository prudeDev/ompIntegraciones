<?php

/**
 * @file plugins/generic/integraciones/classes/lib/IntegracionesHttpClient.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesHttpClient
 * @ingroup plugins_generic_integraciones
 *
 * @brief HTTP calls to external services, on top of the Guzzle client OMP
 *        already ships. Adds a timeout and retries on connection errors,
 *        429 and 5xx, with exponential backoff.
 *
 *        HTTP error statuses are returned, not thrown: each module decides
 *        what a 4xx means for its service.
 */

class IntegracionesHttpClient {

	/** @var int seconds before a call is abandoned */
	protected $timeout;

	/** @var int extra attempts after the first one */
	protected $retries;

	public function __construct($timeout = 30, $retries = 2) {
		$this->timeout = (int) $timeout;
		$this->retries = (int) $retries;
	}

	/**
	 * @param string $method
	 * @param string $url
	 * @param array $options Guzzle request options (headers, query, json,
	 *   form_params, multipart, body…)
	 * @return \Psr\Http\Message\ResponseInterface
	 * @throws Exception when every attempt failed to connect
	 */
	public function request($method, $url, $options = array()) {
		$options = array_merge(array(
			'timeout' => $this->timeout,
			'connect_timeout' => min(10, $this->timeout),
			'http_errors' => false,
		), $options);

		$client = Application::get()->getHttpClient();
		$attempt = 0;
		while (true) {
			try {
				$response = $client->request($method, $url, $options);
				if (!$this->isRetryable($response->getStatusCode()) || $attempt >= $this->retries) {
					return $response;
				}
			} catch (\GuzzleHttp\Exception\ConnectException $e) {
				if ($attempt >= $this->retries) {
					throw new Exception('Integraciones: could not connect to ' . $this->host($url) . ': ' . $e->getMessage(), 0, $e);
				}
			}
			$attempt++;
			usleep((int) (pow(2, $attempt - 1) * 500000));
		}
	}

	/**
	 * Statuses worth another attempt.
	 */
	protected function isRetryable($status) {
		return $status === 429 || $status >= 500;
	}

	/**
	 * Host of a URL, for error messages without credentials or query.
	 */
	protected function host($url) {
		$host = parse_url($url, PHP_URL_HOST);
		return $host ? $host : 'the service';
	}
}
