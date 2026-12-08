<?php

/**
 * @file plugins/generic/integraciones/classes/IntegracionesSchema.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesSchema
 * @ingroup plugins_generic_integraciones
 *
 * @brief Properties ECORFAN adds to OMP objects, stored in OMP's own
 *        *_settings tables. ompApiWrite writes them; this plugin and the
 *        theme read them. Every plugin that uses them registers the same
 *        definitions, and a property already added by another plugin is left
 *        untouched, so the load order does not matter.
 *
 *        author:      rorId, creditRoles, orcidAuthenticated
 *        publication: funders, crossmarkUpdates
 */

class IntegracionesSchema {

	/** The 14 CRediT roles, as Crossref names them. */
	const CREDIT_ROLES = array(
		'conceptualization', 'data-curation', 'formal-analysis', 'funding-acquisition',
		'investigation', 'methodology', 'project-administration', 'resources', 'software',
		'supervision', 'validation', 'visualization', 'writing-original-draft', 'writing-review-editing',
	);

	/** Crossmark update types accepted by Crossref. */
	const CROSSMARK_UPDATE_TYPES = array(
		'addendum', 'clarification', 'correction', 'corrigendum', 'erratum', 'expression_of_concern',
		'new_edition', 'new_version', 'partial_retraction', 'removal', 'retraction', 'withdrawal',
	);

	/**
	 * Register the schema hooks.
	 */
	public static function register() {
		HookRegistry::register('Schema::get::author', array('IntegracionesSchema', 'author'));
		HookRegistry::register('Schema::get::publication', array('IntegracionesSchema', 'publication'));
	}

	/**
	 * Hook callback for 'Schema::get::author'.
	 */
	public static function author($hookName, $args) {
		$schema = $args[0];
		self::add($schema, 'rorId', array(
			'type' => 'string',
			'description' => 'ROR of the affiliation, as https://ror.org/xxxxxxxxx',
			'validation' => array('nullable'),
		));
		self::add($schema, 'creditRoles', array(
			'type' => 'array',
			'description' => 'CRediT roles of the author',
			'items' => array('type' => 'string'),
		));
		self::add($schema, 'orcidAuthenticated', array(
			'type' => 'boolean',
			'description' => 'The ORCID iD was confirmed by the author through ORCID OAuth',
			'validation' => array('nullable'),
		));
		return false;
	}

	/**
	 * Hook callback for 'Schema::get::publication'.
	 */
	public static function publication($hookName, $args) {
		$schema = $args[0];
		self::add($schema, 'funders', array(
			'type' => 'array',
			'description' => 'Funders: name, Funder Registry DOI and award numbers',
			'items' => array(
				'type' => 'object',
				'properties' => array(
					'name' => array('type' => 'string'),
					'funderId' => array('type' => 'string'),
					'awards' => array('type' => 'array', 'items' => array('type' => 'string')),
				),
			),
		));
		self::add($schema, 'crossmarkUpdates', array(
			'type' => 'array',
			'description' => 'Crossmark updates (erratum, retraction…) that this publication applies to other DOIs',
			'items' => array(
				'type' => 'object',
				'properties' => array(
					'type' => array('type' => 'string'),
					'doi' => array('type' => 'string'),
					'date' => array('type' => 'string'),
				),
			),
		));
		return false;
	}

	/**
	 * Add a property unless another plugin already did.
	 */
	protected static function add($schema, $name, $definition) {
		if (!isset($schema->properties->{$name})) {
			$schema->properties->{$name} = json_decode(json_encode($definition));
		}
	}
}
