<?php

/**
 * @file plugins/generic/integraciones/pages/IntegracionesHandler.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesHandler
 * @ingroup plugins_generic_integraciones
 *
 * @brief Public page ORCID sends the author back to after the authorization:
 *        /index.php/<press>/integraciones/orcidCallback
 */

import('classes.handler.Handler');
import('plugins.generic.integraciones.classes.IntegracionesSchemaMigration');
import('plugins.generic.integraciones.classes.orcid.IntegracionesOrcidService');

class IntegracionesHandler extends Handler {

	/** @var IntegracionesPlugin set by the plugin before dispatch */
	public static $plugin;

	/**
	 * Complete the ORCID authorization and show the result.
	 */
	public function orcidCallback($args, $request) {
		$context = $request->getContext();
		if (!$context || !self::$plugin) {
			$request->getDispatcher()->handle404();
		}
		IntegracionesSchemaMigration::ensure();

		$service = new IntegracionesOrcidService(self::$plugin, $context->getId());
		$result = $service->handleCallback($context, array(
			'code' => $request->getUserVar('code'),
			'state' => $request->getUserVar('state'),
			'error' => $request->getUserVar('error'),
		));

		$this->setupTemplate($request);
		$templateMgr = TemplateManager::getManager($request);
		$templateMgr->assign(array(
			'orcidStatus' => $result['status'],
			'orcidUrl' => isset($result['orcid']) ? $result['orcid'] : null,
			'pageTitle' => 'plugins.generic.integraciones.orcid.page.title',
		));
		$templateMgr->display(self::$plugin->getTemplateResource('orcidResult.tpl'));
	}
}
