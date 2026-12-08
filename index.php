<?php

/**
 * @defgroup plugins_generic_integraciones Integraciones Plugin
 */

/**
 * @file plugins/generic/integraciones/index.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @ingroup plugins_generic_integraciones
 * @brief Wrapper for the Integraciones plugin.
 */

require_once('IntegracionesPlugin.inc.php');

return new IntegracionesPlugin();
