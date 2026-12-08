<?php

/**
 * @file plugins/generic/integraciones/classes/lib/IntegracionesDoi.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesDoi
 * @ingroup plugins_generic_integraciones
 *
 * @brief Normalize and validate DOIs. Part of the common library: each
 *        plugin keeps its own prefixed copy so two plugins never declare the
 *        same class.
 */

class IntegracionesDoi {

	/** Prefixes people paste in front of a DOI. */
	const URL_PREFIX = '#^(?:https?://(?:dx\.)?doi\.org/|doi:\s*)#i';

	/** A DOI: "10." + registrant code + "/" + suffix. */
	const PATTERN = '#^10\.\d{4,9}/\S+$#';

	/**
	 * Trim and strip URL or "doi:" prefixes.
	 *
	 * @param string|null $doi
	 * @return string|null  null when empty
	 */
	public static function normalize($doi) {
		if ($doi === null) {
			return null;
		}
		$doi = preg_replace(self::URL_PREFIX, '', trim((string) $doi));
		return $doi === '' ? null : $doi;
	}

	/**
	 * Whether the value is a well-formed DOI once normalized.
	 */
	public static function isValid($doi) {
		$doi = self::normalize($doi);
		return $doi !== null && (bool) preg_match(self::PATTERN, $doi);
	}

	/**
	 * Resolver URL of a valid DOI, or null.
	 */
	public static function url($doi) {
		return self::isValid($doi) ? 'https://doi.org/' . self::normalize($doi) : null;
	}
}
