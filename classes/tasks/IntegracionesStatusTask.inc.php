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
 *        reports still waiting for the service. Run by the Acron plugin or
 *        by cron with tools/runScheduledTasks.php.
 */

import('lib.pkp.classes.scheduledTask.ScheduledTask');
import('plugins.generic.integraciones.classes.IntegracionesEnvioDAO');
import('plugins.generic.integraciones.classes.IntegracionesSchemaMigration');
import('plugins.generic.integraciones.classes.crossref.IntegracionesCrossrefService');
import('plugins.generic.integraciones.classes.similarity.IntegracionesSimilarityService');

class IntegracionesStatusTask extends ScheduledTask {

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
		return true;
	}
}
