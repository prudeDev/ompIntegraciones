<?php

/**
 * @file plugins/generic/integraciones/api/v1/IntegracionesConfigController.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesConfigController
 * @ingroup plugins_generic_integraciones
 *
 * @brief Plugin status and per-service settings of the current press.
 *
 *        Authorization (manager role + press) is enforced by the core
 *        PKPSubmissionHandler before these methods run.
 */

import('plugins.generic.integraciones.classes.IntegracionesConfig');
import('plugins.generic.integraciones.classes.IntegracionesSchemaMigration');
import('plugins.generic.integraciones.classes.lib.IntegracionesApiResponse');

class IntegracionesConfigController {

	/** @var IntegracionesPlugin */
	protected $plugin;

	public function __construct($plugin) {
		$this->plugin = $plugin;
	}

	/**
	 * GET /submissions/integraciones/status
	 *
	 * Plugin version, whether the server can store credentials, and the
	 * status of every service.
	 */
	public function integracionesStatus($slimRequest, $response, $args) {
		$context = Application::get()->getRequest()->getContext();
		IntegracionesSchemaMigration::ensure();

		$config = new IntegracionesConfig($this->plugin, $context->getId());
		$services = array();
		foreach (IntegracionesConfig::services() as $service) {
			$view = $config->publicView($service);
			$services[$service] = array(
				'configured' => $view['configured'],
				'mode' => isset($view['values']['mode']) ? $view['values']['mode'] : null,
			);
		}

		$version = DAORegistry::getDAO('VersionDAO')->getCurrentVersion('plugins.generic', 'integraciones', true);

		return $response->withJson(array(
			'plugin' => 'integraciones',
			'version' => $version ? $version->getVersionString() : null,
			'secretsReady' => (string) Config::getVar('security', 'api_key_secret', '') !== '',
			'services' => $services,
		), 200);
	}

	/**
	 * GET /submissions/integraciones/{service}/config
	 */
	public function integracionesGetConfig($slimRequest, $response, $args) {
		$context = Application::get()->getRequest()->getContext();
		$config = new IntegracionesConfig($this->plugin, $context->getId());
		return $response->withJson($config->publicView($args['service']), 200);
	}

	/**
	 * PUT /submissions/integraciones/{service}/config
	 *
	 * Body (JSON): any subset of the service's fields (see
	 * IntegracionesConfig::FIELDS). null or "" clears a field. Secrets are
	 * write-only.
	 */
	public function integracionesEditConfig($slimRequest, $response, $args) {
		$context = Application::get()->getRequest()->getContext();
		$service = $args['service'];
		$params = (array) $slimRequest->getParsedBody();

		if (empty($params)) {
			return IntegracionesApiResponse::validation($response, array(
				'body' => array(__('plugins.generic.integraciones.config.empty')),
			));
		}

		$config = new IntegracionesConfig($this->plugin, $context->getId());
		$errors = $config->validate($service, $params);
		if (!empty($errors)) {
			return IntegracionesApiResponse::validation($response, $errors);
		}

		try {
			$config->save($service, $params);
		} catch (Exception $e) {
			error_log('[integraciones] ' . $e->getMessage());
			return IntegracionesApiResponse::error($response, 500, 'plugins.generic.integraciones.secrets.unavailable');
		}

		return $response->withJson($config->publicView($service), 200);
	}
}
