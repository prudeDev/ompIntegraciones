<?php

/**
 * @file plugins/generic/integraciones/classes/IntegracionesConfig.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesConfig
 * @ingroup plugins_generic_integraciones
 *
 * @brief Per-press settings of each service, stored in plugin_settings as
 *        "<service>_<field>". Secret fields are stored encrypted and never
 *        returned: the API only says whether they are set.
 */

import('plugins.generic.integraciones.classes.lib.IntegracionesDoi');
import('plugins.generic.integraciones.classes.lib.IntegracionesSecrets');

class IntegracionesConfig {

	/**
	 * Fields of each service.
	 *   type      text | secret | email | url | doi | enum
	 *   values    allowed values (enum)
	 *   default   value when never saved
	 *   required  needed for the service to count as configured
	 */
	const FIELDS = array(
		'crossref' => array(
			'mode' => array('type' => 'enum', 'values' => array('test', 'production'), 'default' => 'test'),
			'username' => array('type' => 'text', 'required' => true),
			'password' => array('type' => 'secret', 'required' => true),
			'depositorName' => array('type' => 'text', 'required' => true),
			'depositorEmail' => array('type' => 'email', 'required' => true),
			'crossmarkPolicyDoi' => array('type' => 'doi'),
		),
		'orcid' => array(
			'mode' => array('type' => 'enum', 'values' => array('sandbox', 'production'), 'default' => 'sandbox'),
			'clientId' => array('type' => 'text', 'required' => true),
			'clientSecret' => array('type' => 'secret', 'required' => true),
		),
		'similarity' => array(
			'apiUrl' => array('type' => 'url', 'required' => true),
			'apiKey' => array('type' => 'secret', 'required' => true),
		),
	);

	/** @var Plugin */
	protected $plugin;

	/** @var int */
	protected $contextId;

	public function __construct($plugin, $contextId) {
		$this->plugin = $plugin;
		$this->contextId = (int) $contextId;
	}

	/**
	 * Services the plugin knows.
	 */
	public static function services() {
		return array_keys(self::FIELDS);
	}

	/**
	 * Value of one field; secrets come back decrypted (internal use only).
	 */
	public function get($service, $field) {
		$spec = self::FIELDS[$service][$field];
		$value = $this->plugin->getSetting($this->contextId, $service . '_' . $field);
		if ($spec['type'] === 'secret') {
			return IntegracionesSecrets::decrypt($value);
		}
		if ($value === null || $value === '') {
			return isset($spec['default']) ? $spec['default'] : null;
		}
		return $value;
	}

	/**
	 * Whether every required field has a value.
	 */
	public function isConfigured($service) {
		foreach (self::FIELDS[$service] as $field => $spec) {
			if (!empty($spec['required']) && !$this->hasValue($service, $field)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Settings safe to return through the API: secrets replaced by
	 * `secretsSet: { field: bool }`.
	 */
	public function publicView($service) {
		$values = array();
		$secrets = array();
		foreach (self::FIELDS[$service] as $field => $spec) {
			if ($spec['type'] === 'secret') {
				$secrets[$field] = $this->hasValue($service, $field);
			} else {
				$values[$field] = $this->get($service, $field);
			}
		}
		return array(
			'service' => $service,
			'configured' => $this->isConfigured($service),
			'values' => $values,
			'secretsSet' => $secrets,
		);
	}

	/**
	 * Validate a partial update. Only the keys sent are checked; null or ""
	 * clears a field.
	 *
	 * @return array field => array of messages (empty when valid)
	 */
	public function validate($service, $params) {
		$errors = array();
		foreach ($params as $field => $value) {
			if (!isset(self::FIELDS[$service][$field])) {
				$errors[$field] = array(__('plugins.generic.integraciones.config.unknownField'));
				continue;
			}
			if ($value === null || $value === '') {
				continue;
			}
			if (!is_scalar($value)) {
				$errors[$field] = array(__('plugins.generic.integraciones.config.invalid'));
				continue;
			}
			$spec = self::FIELDS[$service][$field];
			$value = trim((string) $value);
			$valid = true;
			switch ($spec['type']) {
				case 'enum':
					$valid = in_array($value, $spec['values'], true);
					break;
				case 'email':
					$valid = (bool) filter_var($value, FILTER_VALIDATE_EMAIL);
					break;
				case 'url':
					$valid = (bool) filter_var($value, FILTER_VALIDATE_URL) && preg_match('#^https://#i', $value);
					break;
				case 'doi':
					$valid = IntegracionesDoi::isValid($value);
					break;
			}
			if (!$valid) {
				$errors[$field] = array(__('plugins.generic.integraciones.config.invalid.' . $spec['type']));
			}
		}
		return $errors;
	}

	/**
	 * Store a validated partial update.
	 */
	public function save($service, $params) {
		foreach ($params as $field => $value) {
			$spec = self::FIELDS[$service][$field];
			$value = $value === null ? '' : trim((string) $value);
			if ($value !== '') {
				if ($spec['type'] === 'secret') {
					$value = IntegracionesSecrets::encrypt($value);
				} elseif ($spec['type'] === 'doi') {
					$value = IntegracionesDoi::normalize($value);
				}
			}
			$this->plugin->updateSetting($this->contextId, $service . '_' . $field, $value, 'string');
		}
	}

	/**
	 * Whether a field has a stored value (secrets: a readable one).
	 */
	protected function hasValue($service, $field) {
		$value = $this->get($service, $field);
		return $value !== null && $value !== '';
	}
}
