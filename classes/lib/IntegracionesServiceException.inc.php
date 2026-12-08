<?php

/**
 * @file plugins/generic/integraciones/classes/lib/IntegracionesServiceException.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesServiceException
 * @ingroup plugins_generic_integraciones
 *
 * @brief A failed service call, carrying the locale key and HTTP status the
 *        API answers with.
 */

class IntegracionesServiceException extends Exception {

	/** @var string locale key */
	public $localeKey;

	/** @var int HTTP status for the API */
	public $httpStatus;

	/** @var string|null detail safe to show */
	public $detail;

	public function __construct($localeKey, $httpStatus = 502, $detail = null) {
		parent::__construct($localeKey);
		$this->localeKey = $localeKey;
		$this->httpStatus = (int) $httpStatus;
		$this->detail = $detail;
	}
}
