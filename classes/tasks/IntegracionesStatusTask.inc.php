<?php

/**
 * @file plugins/generic/integraciones/classes/tasks/IntegracionesStatusTask.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesStatusTask
 * @ingroup plugins_generic_integraciones
 *
 * @brief Scheduled task: follow the Crossref deposits and Similarity Check
 *        reports still waiting for the service, and refresh the Cited-by
 *        cache of the deposited books. Run by the Acron plugin or
 *        by cron with tools/runScheduledTasks.php.
 */

import('lib.pkp.classes.scheduledTask.ScheduledTask');
import('plugins.generic.integraciones.classes.IntegracionesEnvioDAO');
import('plugins.generic.integraciones.classes.IntegracionesSchemaMigration');
import('plugins.generic.integraciones.classes.crossref.IntegracionesCrossrefService');
import('plugins.generic.integraciones.classes.similarity.IntegracionesSimilarityService');

class IntegracionesStatusTask extends ScheduledTask {

	/** Most Cited-by lists asked to Crossref in one run. */
	const MAX_CITEDBY = 50;

	/**
	 * @copydoc ScheduledTask::getName()
	 */
	public function getName() {
		return __('plugins.generic.integraciones.task.name');
	}

	/**
	 * @copydoc ScheduledTask::executeActions()
	 */
	protected function executeActions() {
		$plugin = PluginRegistry::getPlugin('generic', 'integracionesplugin');
		if (!$plugin) {
			$plugin = PluginRegistry::loadPlugin('generic', 'integraciones');
		}
		if (!$plugin) {
			return false;
		}
		IntegracionesSchemaMigration::ensure();

		$services = array(
			'crossref' => 'IntegracionesCrossrefService',
			'similarity' => 'IntegracionesSimilarityService',
		);
		$done = 0;
		foreach ($services as $service => $class) {
			foreach (IntegracionesEnvioDAO::waiting($service) as $envio) {
				$handler = new $class($plugin, $envio['contextId']);
				if (!$plugin->getEnabled($envio['contextId']) || !$handler->isConfigured()) continue;
				$after = $handler->refresh($envio);
				if ($after['status'] !== $envio['status']) $done++;
			}
		}
		$this->addExecutionLogEntry('Integraciones: ' . $done . ' envios updated.', SCHEDULED_TASK_MESSAGE_TYPE_NOTICE);

		$cited = $this->refreshCitedBy($plugin);
		$this->addExecutionLogEntry('Integraciones: ' . $cited . ' Cited-by lists refreshed.', SCHEDULED_TASK_MESSAGE_TYPE_NOTICE);
		return true;
	}

	/**
	 * Refresh the Cited-by cache of the books with an accepted deposit, so
	 * the public theme shows it without the backoffice asking. citedBy()
	 * keeps a cache younger than CITEDBY_TTL, so each book is asked to
	 * Crossref at most once a day; at most MAX_CITEDBY calls per run.
	 *
	 * @return int lists asked to Crossref
	 */
	protected function refreshCitedBy($plugin) {
		$submissionDao = DAORegistry::getDAO('SubmissionDAO');
		$services = array();
		$asked = 0;
		foreach (IntegracionesEnvioDAO::acceptedObjects('crossref', ASSOC_TYPE_SUBMISSION) as list($contextId, $submissionId)) {
			if ($asked >= self::MAX_CITEDBY) break;
			if (!isset($services[$contextId])) {
				$service = new IntegracionesCrossrefService($plugin, $contextId);
				$services[$contextId] = $plugin->getEnabled($contextId) && $service->isConfigured() ? $service : false;
			}
			if (!$services[$contextId]) continue;

			$submission = $submissionDao->getById($submissionId);
			$publication = $submission ? $submission->getCurrentPublication() : null;
			$doi = $publication ? $publication->getStoredPubId('doi') : null;
			if (!$doi || $services[$contextId]->citedByIsFresh($doi)) continue;

			$asked++;
			try {
				$services[$contextId]->citedBy($doi);
			} catch (IntegracionesServiceException $e) {
				$this->addExecutionLogEntry('Integraciones: Cited-by ' . $doi . ': ' . $e->getMessage(), SCHEDULED_TASK_MESSAGE_TYPE_WARNING);
			}
		}
		return $asked;
	}
}
