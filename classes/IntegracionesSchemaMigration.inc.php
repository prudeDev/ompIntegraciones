<?php

/**
 * @file plugins/generic/integraciones/classes/IntegracionesSchemaMigration.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesSchemaMigration
 * @ingroup plugins_generic_integraciones
 *
 * @brief Tables of the plugin. Only data that is not a work's metadata lives
 *        here (submissions to services, call log, ORCID tokens); metadata
 *        stays in OMP's own tables.
 *
 *        Every create is guarded by hasTable(), so up() can run more than
 *        once (install, upgrade, or ensure() on first use).
 */

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

class IntegracionesSchemaMigration extends Migration {

	/** Tables created by this migration, in creation order. */
	const TABLES = array('integraciones_envios', 'integraciones_bitacora', 'integraciones_orcid_tokens');

	/**
	 * Create the tables that are missing.
	 */
	public function up() {
		$schema = Capsule::schema();

		// One row per object sent to a service (a book deposit, a PDF check…)
		if (!$schema->hasTable('integraciones_envios')) {
			$schema->create('integraciones_envios', function (Blueprint $table) {
				$table->bigInteger('envio_id')->autoIncrement();
				$table->bigInteger('context_id');
				$table->string('service', 32);
				$table->bigInteger('assoc_type');
				$table->bigInteger('assoc_id');
				$table->string('status', 16);
				$table->string('external_id', 255)->nullable();
				$table->text('message')->nullable();
				$table->datetime('date_created');
				$table->datetime('date_updated')->nullable();
				$table->index(array('context_id', 'service', 'assoc_type', 'assoc_id'), 'integraciones_envios_object');
				$table->index(array('service', 'status'), 'integraciones_envios_status');
			});
		}

		// Summarized request/response of each call, for troubleshooting
		if (!$schema->hasTable('integraciones_bitacora')) {
			$schema->create('integraciones_bitacora', function (Blueprint $table) {
				$table->bigInteger('bitacora_id')->autoIncrement();
				$table->bigInteger('context_id');
				$table->string('service', 32);
				$table->bigInteger('envio_id')->nullable();
				$table->string('action', 64);
				$table->integer('http_status')->nullable();
				$table->text('request')->nullable();
				$table->text('response')->nullable();
				$table->datetime('date_logged');
				$table->index(array('context_id', 'service', 'date_logged'), 'integraciones_bitacora_service');
				$table->index(array('envio_id'), 'integraciones_bitacora_envio');
			});
		}

		// Authenticated ORCID iDs; the access token is stored encrypted
		if (!$schema->hasTable('integraciones_orcid_tokens')) {
			$schema->create('integraciones_orcid_tokens', function (Blueprint $table) {
				$table->bigInteger('token_id')->autoIncrement();
				$table->bigInteger('context_id');
				$table->bigInteger('author_id');
				$table->string('orcid', 64);
				$table->text('access_token');
				$table->string('scope', 255)->nullable();
				$table->datetime('date_authorized');
				$table->datetime('date_expires')->nullable();
				$table->unique(array('context_id', 'author_id'), 'integraciones_orcid_tokens_author');
			});
		}
	}

	/**
	 * Drop the tables (plugin removal).
	 */
	public function down() {
		foreach (array_reverse(self::TABLES) as $table) {
			Capsule::schema()->dropIfExists($table);
		}
	}

	/**
	 * Create the tables if any is missing. Called before the first use, in
	 * case the plugin was registered without running its install migration.
	 */
	public static function ensure() {
		foreach (self::TABLES as $table) {
			if (!Capsule::schema()->hasTable($table)) {
				(new self())->up();
				return;
			}
		}
	}
}
