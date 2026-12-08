<?php

/**
 * @file plugins/generic/integraciones/classes/orcid/IntegracionesOrcidService.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesOrcidService
 * @ingroup plugins_generic_integraciones
 *
 * @brief Authenticated ORCID iDs through ORCID OAuth (scope /authenticate).
 *
 *        1. request(): builds a signed authorization link and emails it to
 *           the author (envio "enviado").
 *        2. The author signs in to ORCID and accepts; ORCID sends the browser
 *           to the plugin page integraciones/orcidCallback.
 *        3. handleCallback(): exchanges the code for the iD and token, stores
 *           them and marks the author as authenticated (envio "aceptado"), or
 *           records the refusal ("rechazado").
 */

import('classes.core.Services');
import('lib.pkp.classes.mail.Mail');
import('plugins.generic.integraciones.classes.IntegracionesConfig');
import('plugins.generic.integraciones.classes.IntegracionesEnvioDAO');
import('plugins.generic.integraciones.classes.lib.IntegracionesHttpClient');
import('plugins.generic.integraciones.classes.lib.IntegracionesLog');
import('plugins.generic.integraciones.classes.lib.IntegracionesSecrets');
import('plugins.generic.integraciones.classes.lib.IntegracionesServiceException');

use Illuminate\Database\Capsule\Manager as Capsule;

class IntegracionesOrcidService {

	const SERVICE = 'orcid';

	const HOSTS = array(
		'sandbox' => 'https://sandbox.orcid.org',
		'production' => 'https://orcid.org',
	);

	/** Days an authorization link stays valid. */
	const LINK_DAYS = 30;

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
		$this->http = $http ?: new IntegracionesHttpClient(30, 1);
	}

	public function isConfigured() {
		return $this->config->isConfigured(self::SERVICE);
	}

	/**
	 * Create the authorization link and, unless $send is false, email it.
	 *
	 * @param Author $author
	 * @param Context $context
	 * @param Publication $publication
	 * @param bool $send
	 * @return array {envio, authorizeUrl, emailSent}
	 * @throws IntegracionesServiceException
	 */
	public function request($author, $context, $publication, $send = true) {
		$email = trim((string) $author->getEmail());
		if ($send && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			throw new IntegracionesServiceException('plugins.generic.integraciones.orcid.noEmail', 409);
		}

		$envioId = IntegracionesEnvioDAO::create($this->contextId, self::SERVICE, ASSOC_TYPE_AUTHOR, $author->getId(),
			IntegracionesEnvioDAO::STATUS_PENDING, null, array('mode' => $this->mode(), 'email' => $email));
		$url = $this->authorizeUrl($context, $author->getId(), $envioId);

		$emailSent = false;
		if ($send) {
			$mail = new Mail();
			$mail->setFrom($context->getData('contactEmail'), $context->getData('contactName'));
			$mail->addRecipient($email, $author->getFullName());
			$params = array(
				'authorName' => htmlspecialchars($author->getFullName()),
				'bookTitle' => htmlspecialchars($publication->getLocalizedTitle()),
				'pressName' => htmlspecialchars($context->getLocalizedName()),
				'authorizeUrl' => htmlspecialchars($url),
			);
			$mail->setSubject(__('plugins.generic.integraciones.orcid.email.subject', $params));
			$mail->setBody(__('plugins.generic.integraciones.orcid.email.body', $params));
			$emailSent = (bool) $mail->send();
			if (!$emailSent) {
				IntegracionesEnvioDAO::update($envioId, array('status' => IntegracionesEnvioDAO::STATUS_ERROR, 'data' => array('error' => 'mail')));
				throw new IntegracionesServiceException('plugins.generic.integraciones.orcid.mailFailed', 502);
			}
		}

		IntegracionesEnvioDAO::update($envioId, array('status' => IntegracionesEnvioDAO::STATUS_SENT, 'data' => array('emailSent' => $emailSent)));
		IntegracionesLog::write($this->contextId, self::SERVICE, 'request', null, 'author ' . $author->getId(), $emailSent ? 'email sent' : 'link only', $envioId);

		return array('envio' => IntegracionesEnvioDAO::get($envioId), 'authorizeUrl' => $url, 'emailSent' => $emailSent);
	}

	/**
	 * ORCID authorization URL with a signed state.
	 */
	public function authorizeUrl($context, $authorId, $envioId) {
		return $this->host() . '/oauth/authorize?' . http_build_query(array(
			'client_id' => $this->config->get(self::SERVICE, 'clientId'),
			'response_type' => 'code',
			'scope' => '/authenticate',
			'redirect_uri' => $this->redirectUri($context),
			'state' => self::signState(array('c' => $this->contextId, 'a' => (int) $authorId, 'e' => (int) $envioId, 'x' => time() + self::LINK_DAYS * 86400)),
		), '', '&', PHP_QUERY_RFC3986);
	}

	/**
	 * Complete the authorization when ORCID sends the author back.
	 *
	 * @param array $query the callback query (code, state, error)
	 * @return array {status: aceptado|rechazado|error, orcid?, reason?}
	 */
	public function handleCallback($context, $query) {
		$state = self::readState(isset($query['state']) ? $query['state'] : '');
		if (!$state || (int) $state['c'] !== $this->contextId) {
			return array('status' => IntegracionesEnvioDAO::STATUS_ERROR, 'reason' => 'state');
		}
		if ($state['x'] < time()) {
			return array('status' => IntegracionesEnvioDAO::STATUS_ERROR, 'reason' => 'expired');
		}
		$envio = IntegracionesEnvioDAO::get($state['e']);
		if (!$envio || $envio['assocId'] !== (int) $state['a'] || $envio['service'] !== self::SERVICE) {
			return array('status' => IntegracionesEnvioDAO::STATUS_ERROR, 'reason' => 'state');
		}

		if (!empty($query['error'])) {
			IntegracionesEnvioDAO::update($envio['id'], array('status' => IntegracionesEnvioDAO::STATUS_REJECTED, 'data' => array('error' => (string) $query['error'])));
			IntegracionesLog::write($this->contextId, self::SERVICE, 'callback', null, null, (string) $query['error'], $envio['id']);
			return array('status' => IntegracionesEnvioDAO::STATUS_REJECTED, 'reason' => (string) $query['error']);
		}
		if (empty($query['code'])) {
			return array('status' => IntegracionesEnvioDAO::STATUS_ERROR, 'reason' => 'code');
		}

		try {
			$response = $this->http->request('POST', $this->host() . '/oauth/token', array(
				'headers' => array('Accept' => 'application/json'),
				'form_params' => array(
					'client_id' => $this->config->get(self::SERVICE, 'clientId'),
					'client_secret' => $this->config->get(self::SERVICE, 'clientSecret'),
					'grant_type' => 'authorization_code',
					'code' => (string) $query['code'],
					'redirect_uri' => $this->redirectUri($context),
				),
			));
		} catch (Exception $e) {
			IntegracionesLog::write($this->contextId, self::SERVICE, 'token', null, null, $e->getMessage(), $envio['id']);
			return array('status' => IntegracionesEnvioDAO::STATUS_ERROR, 'reason' => 'unreachable');
		}

		$body = (string) $response->getBody();
		IntegracionesLog::write($this->contextId, self::SERVICE, 'token', $response->getStatusCode(), null, $body, $envio['id']);
		$token = json_decode($body, true);
		if ($response->getStatusCode() !== 200 || empty($token['orcid'])) {
			IntegracionesEnvioDAO::update($envio['id'], array('status' => IntegracionesEnvioDAO::STATUS_ERROR, 'data' => array('error' => 'token')));
			return array('status' => IntegracionesEnvioDAO::STATUS_ERROR, 'reason' => 'token');
		}

		$orcidUrl = $this->profileBase() . '/' . $token['orcid'];
		$this->storeToken((int) $state['a'], $token);

		$author = Services::get('author')->get((int) $state['a']);
		if ($author) {
			Services::get('author')->edit($author, array('orcid' => $orcidUrl, 'orcidAuthenticated' => true), Application::get()->getRequest());
		}

		IntegracionesEnvioDAO::update($envio['id'], array('status' => IntegracionesEnvioDAO::STATUS_ACCEPTED, 'externalId' => $token['orcid'], 'data' => array('orcid' => $orcidUrl)));
		return array('status' => IntegracionesEnvioDAO::STATUS_ACCEPTED, 'orcid' => $orcidUrl);
	}

	/**
	 * Authorization state of an author.
	 *
	 * @return array {status, orcid, authenticated, envio}
	 */
	public function status($author) {
		$envio = IntegracionesEnvioDAO::latest($this->contextId, self::SERVICE, ASSOC_TYPE_AUTHOR, $author->getId());
		return array(
			'authorId' => (int) $author->getId(),
			'orcid' => $author->getData('orcid') ?: null,
			'authenticated' => (bool) $author->getData('orcidAuthenticated'),
			'status' => $envio ? $envio['status'] : null,
			'envio' => $envio,
		);
	}

	public function mode() {
		return $this->config->get(self::SERVICE, 'mode') === 'production' ? 'production' : 'sandbox';
	}

	public function redirectUri($context) {
		$request = Application::get()->getRequest();
		return $request->getDispatcher()->url($request, ROUTE_PAGE, $context->getPath(), 'integraciones', 'orcidCallback');
	}

	protected function host() {
		return self::HOSTS[$this->mode()];
	}

	/**
	 * ORCID profile URLs: sandbox iDs live under sandbox.orcid.org.
	 */
	protected function profileBase() {
		return $this->mode() === 'production' ? 'https://orcid.org' : 'https://sandbox.orcid.org';
	}

	protected function storeToken($authorId, $token) {
		$values = array(
			'orcid' => (string) $token['orcid'],
			'access_token' => IntegracionesSecrets::encrypt(isset($token['access_token']) ? $token['access_token'] : ''),
			'scope' => isset($token['scope']) ? substr((string) $token['scope'], 0, 255) : null,
			'date_authorized' => Core::getCurrentDate(),
			'date_expires' => isset($token['expires_in']) ? date('Y-m-d H:i:s', time() + (int) $token['expires_in']) : null,
		);
		$where = array('context_id' => $this->contextId, 'author_id' => (int) $authorId);
		if (Capsule::table('integraciones_orcid_tokens')->where($where)->exists()) {
			Capsule::table('integraciones_orcid_tokens')->where($where)->update($values);
		} else {
			Capsule::table('integraciones_orcid_tokens')->insert(array_merge($where, $values));
		}
	}

	// Signed state: base64url(json) . "." . base64url(hmac)

	public static function signState($payload) {
		$json = self::b64(json_encode($payload));
		return $json . '.' . self::b64(hash_hmac('sha256', $json, self::stateKey(), true));
	}

	/**
	 * @return array|null the payload when the signature is valid
	 */
	public static function readState($state) {
		$parts = explode('.', (string) $state);
		if (count($parts) !== 2) {
			return null;
		}
		$expected = self::b64(hash_hmac('sha256', $parts[0], self::stateKey(), true));
		if (!hash_equals($expected, $parts[1])) {
			return null;
		}
		$payload = json_decode(base64_decode(strtr($parts[0], '-_', '+/')), true);
		return is_array($payload) && isset($payload['c'], $payload['a'], $payload['e'], $payload['x']) ? $payload : null;
	}

	protected static function stateKey() {
		return hash('sha256', 'integraciones-orcid|' . Config::getVar('security', 'api_key_secret', ''), true);
	}

	protected static function b64($bytes) {
		return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
	}
}
