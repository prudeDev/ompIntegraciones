<?php

/**
 * @file plugins/generic/integraciones/classes/crossref/IntegracionesCrossrefXml.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesCrossrefXml
 * @ingroup plugins_generic_integraciones
 *
 * @brief Builds a Crossref deposit (schema 5.5.0) for a book and its
 *        chapters from a plain array, so it can be tested without OMP.
 *        IntegracionesCrossrefCollector produces that array from OMP.
 *
 *        Schema 5.5.0 is the first one with CRediT roles (<role vocab="credit">);
 *        ROR goes in <affiliations><institution><institution_id type="ror">.
 *
 *        Input:
 *          batchId, timestamp, depositor{name,email}, registrant,
 *          book{type, language, title, subtitle, abstract, contributors[],
 *               edition, publicationDate, isbns[{value,type}], publisher{name,place},
 *               doi, url, funders[], license, citations[], crossmark{policy,updates[]}},
 *          chapters[{title, subtitle, abstract, contributors[], publicationDate,
 *               pages{first,last}, doi, url, funders[], license, citations[], crossmark}]
 *        contributor: given, family, role (author|editor), orcid, orcidAuthenticated,
 *               affiliation, ror, credit[]
 *        funder: name, funderId, awards[]
 */

class IntegracionesCrossrefXml {

	const VERSION = '5.5.0';
	const NS = 'http://www.crossref.org/schema/5.5.0';
	const NS_JATS = 'http://www.ncbi.nlm.nih.gov/JATS1';
	const NS_FR = 'http://www.crossref.org/fundref.xsd';
	const NS_AI = 'http://www.crossref.org/AccessIndicators.xsd';
	const NS_XSI = 'http://www.w3.org/2001/XMLSchema-instance';
	const SCHEMA_LOCATION = 'http://www.crossref.org/schema/5.5.0 https://www.crossref.org/schemas/crossref5.5.0.xsd';

	/** Languages Crossref accepts in the `language` attribute (ISO 639-1). */
	const LANGUAGES = array('af','am','ar','as','az','ba','be','bg','bn','bo','br','bs','ca','cs','cy','da','de','el','en','eo','es','et','eu','fa','fi','fo','fr','fy','ga','gd','gl','gu','he','hi','hr','ht','hu','hy','id','is','it','ja','jv','ka','kk','km','kn','ko','la','lb','ln','lo','lt','lv','mg','mi','mk','ml','mn','mr','ms','mt','my','ne','nl','nn','no','oc','pa','pl','ps','pt','ro','ru','sa','sd','si','sk','sl','sn','so','sq','sr','su','sv','sw','ta','te','tg','th','tk','tl','tr','tt','uk','ur','uz','vi','yi','yo','zh');

	/** @var DOMDocument */
	protected $doc;

	/** @var array messages about data left out of the deposit */
	protected $warnings = array();

	/**
	 * @param array $data see the class doc
	 * @return string the XML
	 */
	public function build($data) {
		$this->warnings = array();
		$this->doc = new DOMDocument('1.0', 'UTF-8');
		$this->doc->formatOutput = true;

		$root = $this->doc->createElementNS(self::NS, 'doi_batch');
		$root->setAttribute('version', self::VERSION);
		$root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', self::NS_XSI);
		$root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:jats', self::NS_JATS);
		$root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:fr', self::NS_FR);
		$root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:ai', self::NS_AI);
		$root->setAttributeNS(self::NS_XSI, 'xsi:schemaLocation', self::SCHEMA_LOCATION);
		$this->doc->appendChild($root);

		$root->appendChild($this->head($data));
		$body = $this->el('body');
		$body->appendChild($this->book($data['book'], isset($data['chapters']) ? $data['chapters'] : array()));
		$root->appendChild($body);

		return $this->doc->saveXML();
	}

	/**
	 * Data that could not be included (invalid ORCID, chapter without DOI…).
	 */
	public function getWarnings() {
		return $this->warnings;
	}

	protected function head($data) {
		$head = $this->el('head');
		$head->appendChild($this->el('doi_batch_id', $data['batchId']));
		$head->appendChild($this->el('timestamp', $data['timestamp']));
		$depositor = $this->el('depositor');
		$depositor->appendChild($this->el('depositor_name', $data['depositor']['name']));
		$depositor->appendChild($this->el('email_address', $data['depositor']['email']));
		$head->appendChild($depositor);
		$head->appendChild($this->el('registrant', $data['registrant']));
		return $head;
	}

	protected function book($book, $chapters) {
		$node = $this->el('book');
		$node->setAttribute('book_type', $book['type'] === 'edited_book' ? 'edited_book' : 'monograph');

		$meta = $this->el('book_metadata');
		$language = $this->language(isset($book['language']) ? $book['language'] : null);
		if ($language) $meta->setAttribute('language', $language);

		$this->appendContributors($meta, $book['contributors']);
		$meta->appendChild($this->titles($book['title'], $this->value($book, 'subtitle')));
		$this->appendAbstract($meta, $this->value($book, 'abstract'), $language);
		if ($this->value($book, 'edition')) {
			$meta->appendChild($this->el('edition_number', (string) $book['edition']));
		}
		$meta->appendChild($this->publicationDate($book['publicationDate']));

		$isbns = $this->isbns(isset($book['isbns']) ? $book['isbns'] : array());
		if ($isbns) {
			foreach ($isbns as $isbn) $meta->appendChild($isbn);
		} else {
			$noisbn = $this->el('noisbn');
			$noisbn->setAttribute('reason', 'monograph');
			$meta->appendChild($noisbn);
		}

		$publisher = $this->el('publisher');
		$publisher->appendChild($this->el('publisher_name', $book['publisher']['name']));
		if ($this->value($book['publisher'], 'place')) {
			$publisher->appendChild($this->el('publisher_place', $book['publisher']['place']));
		}
		$meta->appendChild($publisher);

		$this->appendPrograms($meta, $book);
		$meta->appendChild($this->doiData($book['doi'], $book['url']));
		$this->appendCitations($meta, isset($book['citations']) ? $book['citations'] : array(), 'b');
		$node->appendChild($meta);

		foreach ($chapters as $index => $chapter) {
			if (!$this->value($chapter, 'doi')) {
				$this->warnings[] = 'Chapter "' . $this->value($chapter, 'title') . '" has no DOI and was left out.';
				continue;
			}
			$node->appendChild($this->chapter($chapter, $language, $book, $index + 1));
		}
		return $node;
	}

	protected function chapter($chapter, $language, $book, $number) {
		$item = $this->el('content_item');
		$item->setAttribute('component_type', 'chapter');
		if ($language) $item->setAttribute('language', $language);

		$this->appendContributors($item, isset($chapter['contributors']) ? $chapter['contributors'] : array());
		$item->appendChild($this->titles($chapter['title'], $this->value($chapter, 'subtitle')));
		$this->appendAbstract($item, $this->value($chapter, 'abstract'), $language);

		$date = $this->value($chapter, 'publicationDate') ?: $book['publicationDate'];
		$item->appendChild($this->publicationDate($date));

		$pages = isset($chapter['pages']) ? $chapter['pages'] : null;
		if ($pages && $this->value($pages, 'first')) {
			$node = $this->el('pages');
			$node->appendChild($this->el('first_page', (string) $pages['first']));
			if ($this->value($pages, 'last')) $node->appendChild($this->el('last_page', (string) $pages['last']));
			$item->appendChild($node);
		}

		// Chapters inherit license, funders and Crossmark policy from the book
		foreach (array('license', 'funders', 'crossmark') as $key) {
			if (!isset($chapter[$key]) && isset($book[$key])) $chapter[$key] = $book[$key];
		}
		$this->appendPrograms($item, $chapter);
		$item->appendChild($this->doiData($chapter['doi'], $chapter['url']));
		$this->appendCitations($item, isset($chapter['citations']) ? $chapter['citations'] : array(), 'c' . $number . '-');
		return $item;
	}

	protected function appendContributors($parent, $contributors) {
		$people = array();
		foreach ((array) $contributors as $contributor) {
			$person = $this->person($contributor, empty($people));
			if ($person) $people[] = $person;
		}
		if (!$people) {
			return;
		}
		$node = $this->el('contributors');
		foreach ($people as $person) $node->appendChild($person);
		$parent->appendChild($node);
	}

	protected function person($c, $first) {
		$family = trim((string) $this->value($c, 'family'));
		$given = trim((string) $this->value($c, 'given'));
		if ($family === '') {
			// Crossref requires a surname; a single name goes there
			if ($given === '') return null;
			$family = $given;
			$given = '';
		}
		$person = $this->el('person_name');
		$person->setAttribute('sequence', $first ? 'first' : 'additional');
		$person->setAttribute('contributor_role', $this->value($c, 'role') === 'editor' ? 'editor' : 'author');
		if ($given !== '') $person->appendChild($this->el('given_name', $given));
		$person->appendChild($this->el('surname', $family));

		foreach ((array) $this->value($c, 'credit') as $role) {
			if (!in_array($role, IntegracionesCrossrefXml::creditRoles(), true)) {
				$this->warnings[] = 'Unknown CRediT role "' . $role . '" for ' . $family . ' was left out.';
				continue;
			}
			$node = $this->el('role');
			$node->setAttribute('vocab', 'credit');
			$node->setAttribute('type', $role);
			$person->appendChild($node);
		}

		$affiliation = trim((string) $this->value($c, 'affiliation'));
		$ror = $this->ror($this->value($c, 'ror'));
		if ($affiliation !== '' || $ror) {
			$institution = $this->el('institution');
			if ($affiliation !== '') $institution->appendChild($this->el('institution_name', mb_substr($affiliation, 0, 1024)));
			if ($ror) {
				$id = $this->el('institution_id', $ror);
				$id->setAttribute('type', 'ror');
				$institution->appendChild($id);
			}
			$affiliations = $this->el('affiliations');
			$affiliations->appendChild($institution);
			$person->appendChild($affiliations);
		}

		$orcid = $this->orcid($this->value($c, 'orcid'));
		if ($orcid) {
			$node = $this->el('ORCID', $orcid);
			if ($this->value($c, 'orcidAuthenticated')) $node->setAttribute('authenticated', 'true');
			$person->appendChild($node);
		} elseif ($this->value($c, 'orcid')) {
			$this->warnings[] = 'Invalid ORCID for ' . $family . ' was left out.';
		}
		return $person;
	}

	protected function titles($title, $subtitle) {
		$titles = $this->el('titles');
		$titles->appendChild($this->el('title', $this->text($title)));
		if ($subtitle && $this->text($subtitle) !== '') $titles->appendChild($this->el('subtitle', $this->text($subtitle)));
		return $titles;
	}

	protected function appendAbstract($parent, $abstract, $language) {
		$paragraphs = $this->paragraphs($abstract);
		if (!$paragraphs) {
			return;
		}
		$node = $this->doc->createElementNS(self::NS_JATS, 'jats:abstract');
		if ($language) $node->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:lang', $language);
		foreach ($paragraphs as $paragraph) {
			$p = $this->doc->createElementNS(self::NS_JATS, 'jats:p');
			$p->appendChild($this->doc->createTextNode($paragraph));
			$node->appendChild($p);
		}
		$parent->appendChild($node);
	}

	protected function publicationDate($date) {
		$node = $this->el('publication_date');
		$node->setAttribute('media_type', 'online');
		$parts = preg_match('#^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?#', (string) $date, $m) ? $m : array(null, date('Y'));
		if (!empty($parts[2])) $node->appendChild($this->el('month', $parts[2]));
		if (!empty($parts[3])) $node->appendChild($this->el('day', $parts[3]));
		$node->appendChild($this->el('year', $parts[1]));
		return $node;
	}

	/**
	 * <crossmark> when there is a policy; otherwise funders and license go
	 * straight into the metadata (the schema allows one or the other).
	 */
	protected function appendPrograms($parent, $item) {
		$funders = $this->fundref(isset($item['funders']) ? $item['funders'] : array());
		$license = $this->accessIndicators($this->value($item, 'license'));
		$crossmark = isset($item['crossmark']) ? $item['crossmark'] : null;

		if ($crossmark && $this->value($crossmark, 'policy')) {
			$node = $this->el('crossmark');
			$node->appendChild($this->el('crossmark_policy', $crossmark['policy']));
			$updates = $this->updates(isset($crossmark['updates']) ? $crossmark['updates'] : array());
			if ($updates) $node->appendChild($updates);
			if ($funders || $license) {
				$custom = $this->el('custom_metadata');
				if ($funders) $custom->appendChild($funders);
				if ($license) $custom->appendChild($license);
				$node->appendChild($custom);
			}
			$parent->appendChild($node);
			return;
		}
		if ($funders) $parent->appendChild($funders);
		if ($license) $parent->appendChild($license);
	}

	protected function updates($updates) {
		$valid = array();
		foreach ((array) $updates as $update) {
			$doi = $this->doi($this->value($update, 'doi'));
			$type = $this->value($update, 'type');
			$date = $this->value($update, 'date');
			if (!$doi || !in_array($type, self::updateTypes(), true) || !preg_match('#^\d{4}-\d{2}-\d{2}$#', (string) $date)) {
				$this->warnings[] = 'Invalid Crossmark update was left out.';
				continue;
			}
			$node = $this->el('update', $doi);
			$node->setAttribute('type', $type);
			$node->setAttribute('date', $date);
			$valid[] = $node;
		}
		if (!$valid) {
			return null;
		}
		$node = $this->el('updates');
		foreach ($valid as $update) $node->appendChild($update);
		return $node;
	}

	protected function fundref($funders) {
		$groups = array();
		foreach ((array) $funders as $funder) {
			$name = trim((string) $this->value($funder, 'name'));
			if ($name === '') continue;
			$group = $this->doc->createElementNS(self::NS_FR, 'fr:assertion');
			$group->setAttribute('name', 'fundgroup');
			$nameNode = $this->doc->createElementNS(self::NS_FR, 'fr:assertion');
			$nameNode->setAttribute('name', 'funder_name');
			$nameNode->appendChild($this->doc->createTextNode($name));
			$funderDoi = $this->doi($this->value($funder, 'funderId'));
			if ($funderDoi) {
				$id = $this->doc->createElementNS(self::NS_FR, 'fr:assertion', 'https://doi.org/' . $funderDoi);
				$id->setAttribute('name', 'funder_identifier');
				$nameNode->appendChild($id);
			}
			$group->appendChild($nameNode);
			foreach ((array) $this->value($funder, 'awards') as $award) {
				$award = trim((string) $award);
				if ($award === '') continue;
				$awardNode = $this->doc->createElementNS(self::NS_FR, 'fr:assertion');
				$awardNode->setAttribute('name', 'award_number');
				$awardNode->appendChild($this->doc->createTextNode($award));
				$group->appendChild($awardNode);
			}
			$groups[] = $group;
		}
		if (!$groups) {
			return null;
		}
		$program = $this->doc->createElementNS(self::NS_FR, 'fr:program');
		$program->setAttribute('name', 'fundref');
		foreach ($groups as $group) $program->appendChild($group);
		return $program;
	}

	protected function accessIndicators($license) {
		$license = trim((string) $license);
		if (!preg_match('#^https?://#i', $license)) {
			return null;
		}
		$program = $this->doc->createElementNS(self::NS_AI, 'ai:program');
		$program->setAttribute('name', 'AccessIndicators');
		$program->appendChild($this->doc->createElementNS(self::NS_AI, 'ai:free_to_read'));
		$ref = $this->doc->createElementNS(self::NS_AI, 'ai:license_ref');
		$ref->appendChild($this->doc->createTextNode($license));
		$ref->setAttribute('applies_to', 'vor');
		$program->appendChild($ref);
		return $program;
	}

	protected function doiData($doi, $url) {
		$node = $this->el('doi_data');
		$node->appendChild($this->el('doi', $this->doi($doi)));
		$node->appendChild($this->el('resource', $url));
		return $node;
	}

	/**
	 * References as unstructured citations; a DOI found in the text is sent
	 * on its own so Crossref can link it.
	 */
	protected function appendCitations($parent, $citations, $keyPrefix) {
		$items = array();
		foreach ((array) $citations as $citation) {
			$citation = trim(preg_replace('/\s+/u', ' ', $this->text($citation)));
			if ($citation !== '') $items[] = $citation;
		}
		if (!$items) {
			return;
		}
		$list = $this->el('citation_list');
		foreach ($items as $i => $text) {
			$citation = $this->el('citation');
			$citation->setAttribute('key', 'ref' . $keyPrefix . ($i + 1));
			if (preg_match('#\b(10\.\d{4,9}/[^\s"<>]+[^\s"<>.,;)])#', $text, $m)) {
				$citation->appendChild($this->el('doi', $m[1]));
			}
			$citation->appendChild($this->el('unstructured_citation', $text));
			$list->appendChild($citation);
		}
		$parent->appendChild($list);
	}

	/**
	 * ISBN elements; values that are not ISBNs are skipped.
	 */
	protected function isbns($isbns) {
		$nodes = array();
		foreach ((array) $isbns as $isbn) {
			$digits = strtoupper(preg_replace('/[^0-9Xx]/', '', (string) $this->value($isbn, 'value')));
			if (strlen($digits) === 13 && preg_match('/^97[89]\d{10}$/', $digits)) {
				$value = substr($digits, 0, 3) . '-' . substr($digits, 3);
			} elseif (strlen($digits) === 10 && preg_match('/^\d{9}[\dX]$/', $digits)) {
				$value = $digits;
			} else {
				$this->warnings[] = 'Invalid ISBN "' . $this->value($isbn, 'value') . '" was left out.';
				continue;
			}
			$node = $this->el('isbn', $value);
			$node->setAttribute('media_type', $this->value($isbn, 'type') === 'print' ? 'print' : 'electronic');
			$nodes[] = $node;
		}
		return $nodes;
	}

	// Value helpers

	public static function creditRoles() {
		return array(
			'conceptualization', 'data-curation', 'formal-analysis', 'funding-acquisition',
			'investigation', 'methodology', 'project-administration', 'resources', 'software',
			'supervision', 'validation', 'visualization', 'writing-original-draft', 'writing-review-editing',
		);
	}

	public static function updateTypes() {
		return array(
			'addendum', 'clarification', 'correction', 'corrigendum', 'erratum', 'expression_of_concern',
			'new_edition', 'new_version', 'partial_retraction', 'removal', 'retraction', 'withdrawal',
		);
	}

	protected function language($locale) {
		$code = strtolower(substr((string) $locale, 0, 2));
		return in_array($code, self::LANGUAGES, true) ? $code : null;
	}

	protected function doi($doi) {
		$doi = preg_replace('#^(?:https?://(?:dx\.)?doi\.org/|doi:\s*)#i', '', trim((string) $doi));
		return preg_match('#^10\.\d{4,9}/\S+$#', $doi) ? $doi : null;
	}

	protected function orcid($orcid) {
		return preg_match('#(\d{4}-\d{4}-\d{4}-\d{3}[\dX])#', strtoupper((string) $orcid), $m) ? 'https://orcid.org/' . $m[1] : null;
	}

	protected function ror($ror) {
		return preg_match('#^(?:https?://ror\.org/)?(0[a-z0-9]{8})$#i', trim((string) $ror), $m) ? 'https://ror.org/' . strtolower($m[1]) : null;
	}

	/**
	 * Plain text from a value that may hold HTML.
	 */
	protected function text($value) {
		$text = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		return trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $text));
	}

	/**
	 * Paragraphs of an HTML or plain-text abstract.
	 */
	protected function paragraphs($html) {
		$html = preg_replace('#</p>|<br\s*/?>#i', "\n", (string) $html);
		$items = array();
		foreach (preg_split('/\n+/', $this->text($html)) as $line) {
			$line = trim($line);
			if ($line !== '') $items[] = $line;
		}
		return $items;
	}

	protected function value($array, $key) {
		return is_array($array) && isset($array[$key]) ? $array[$key] : null;
	}

	/**
	 * Element in the Crossref namespace, with optional text.
	 */
	protected function el($name, $text = null) {
		$node = $this->doc->createElementNS(self::NS, $name);
		if ($text !== null) {
			$node->appendChild($this->doc->createTextNode((string) $text));
		}
		return $node;
	}
}
