<?php

/**
 * @file plugins/generic/integraciones/classes/IntegracionesEnvioDAO.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesEnvioDAO
 * @ingroup plugins_generic_integraciones
 *
 * @brief Rows of integraciones_envios: one per object sent to a service.
 *
 *        status: pendiente → enviado → aceptado | error | rechazado
 *        `data` (JSON, in `message`) keeps service-specific details.
 */

use Illuminate\Database\Capsule\Manager as Capsule;

class IntegracionesEnvioDAO {

	const TABLE = 'integraciones_envios';

	const STATUS_PENDING = 'pendiente';
	const STATUS_SENT = 'enviado';
	const STATUS_ACCEPTED = 'aceptado';
	const STATUS_ERROR = 'error';
	const STATUS_REJECTED = 'rechazado';

	/**
	 * @return int the new envio_id
	 */
	public static function create($contextId, $service, $assocType, $assocId, $status, $externalId = null, $data = array()) {
		return (int) Capsule::table(self::TABLE)->insertGetId(array(
			'context_id' => (int) $contextId,
			'service' => $service,
			'assoc_type' => (int) $assocType,
			'assoc_id' => (int) $assocId,
			'status' => $status,
			'external_id' => $externalId,
			'message' => self::encode($data),
			'date_created' => Core::getCurrentDate(),
		), 'envio_id');
	}

	/**
	 * Change status, external id and/or data of an envio.
	 *
	 * @param array $changes keys: status, externalId, data (merged)
	 */
	public static function update($envioId, $changes) {
		$row = self::get($envioId);
		if (!$row) {
			return;
		}
		$values = array('date_updated' => Core::getCurrentDate());
		if (array_key_exists('status', $changes)) $values['status'] = $changes['status'];
		if (array_key_exists('externalId', $changes)) $values['external_id'] = $changes['externalId'];
		if (array_key_exists('data', $changes)) $values['message'] = self::encode(array_merge($row['data'], (array) $changes['data']));
		Capsule::table(self::TABLE)->where('envio_id', (int) $envioId)->update($values);
	}

	/**
	 * @return array|null
	 */
	public static function get($envioId) {
		$row = Capsule::table(self::TABLE)->where('envio_id', (int) $envioId)->first();
		return $row ? self::toArray($row) : null;
	}

	/**
	 * Most recent envio of an object to a service.
	 *
	 * @return array|null
	 */
	public static function latest($contextId, $service, $assocType, $assocId) {
		$row = Capsule::table(self::TABLE)
			->where('context_id', (int) $contextId)
			->where('service', $service)
			->where('assoc_type', (int) $assocType)
			->where('assoc_id', (int) $assocId)
			->orderBy('envio_id', 'desc')
			->first();
		return $row ? self::toArray($row) : null;
	}

	/**
	 * Envios still waiting for the service (for the scheduled task).
	 *
	 * @return array
	 */
	public static function waiting($service, $limit = 50) {
		$rows = Capsule::table(self::TABLE)
			->where('service', $service)
			->where('status', self::STATUS_SENT)
			->orderBy('envio_id')
			->limit((int) $limit)
			->get();
		$items = array();
		foreach ($rows as $row) {
			$items[] = self::toArray($row);
		}
		return $items;
	}

	/**
	 * Books of each press with an accepted Crossref deposit (distinct),
	 * for the Cited-by refresh of the scheduled task.
	 *
	 * @return array [[contextId, submissionId], ...]
	 */
	public static function acceptedObjects($service, $assocType, $limit = 200) {
		$rows = Capsule::table(self::TABLE)
			->where('service', $service)
			->where('status', self::STATUS_ACCEPTED)
			->where('assoc_type', (int) $assocType)
			->select('context_id', 'assoc_id')
			->distinct()
			->orderBy('assoc_id')
			->limit((int) $limit)
			->get();
		$items = array();
		foreach ($rows as $row) {
			$items[] = array((int) $row->context_id, (int) $row->assoc_id);
		}
		return $items;
	}

	/**
	 * Page through the envios of a press.
	 *
	 * @return array [items, itemsMax]
	 */
	public static function search($contextId, $service = null, $status = null, $count = 20, $offset = 0) {
		$query = Capsule::table(self::TABLE)->where('context_id', (int) $contextId);
		if ($service) $query->where('service', $service);
		if ($status) $query->where('status', $status);
		$total = (clone $query)->count();
		$rows = $query->orderBy('envio_id', 'desc')->offset((int) $offset)->limit((int) $count)->get();
		$items = array();
		foreach ($rows as $row) {
			$items[] = self::toArray($row);
		}
		return array($items, $total);
	}

	/**
	 * Row as the API returns it.
	 */
	public static function toArray($row) {
		$row = (array) $row;
		return array(
			'id' => (int) $row['envio_id'],
			'contextId' => (int) $row['context_id'],
			'service' => $row['service'],
			'assocType' => (int) $row['assoc_type'],
			'assocId' => (int) $row['assoc_id'],
			'status' => $row['status'],
			'externalId' => $row['external_id'],
			'data' => self::decode($row['message']),
			'dateCreated' => $row['date_created'],
			'dateUpdated' => $row['date_updated'],
		);
	}

	protected static function encode($data) {
		return empty($data) ? null : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}

	protected static function decode($json) {
		$data = $json ? json_decode($json, true) : null;
		return is_array($data) ? $data : array();
	}
}
