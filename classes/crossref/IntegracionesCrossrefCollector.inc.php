<?php

/**
 * @file plugins/generic/integraciones/classes/crossref/IntegracionesCrossrefCollector.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IntegracionesCrossrefCollector
 * @ingroup plugins_generic_integraciones
 *
 * @brief Reads a book, its chapters and their contributors from OMP and
 *        returns the array IntegracionesCrossrefXml expects.
 */

import('classes.core.Services');

class IntegracionesCrossrefCollector {

	/** ONIX list 5 codes that hold an ISBN. */
	const ISBN_CODES = array('02', '15');

	/**
	 * @param Submission $submission
	 * @param Context $context
	 * @param array $depositor {name, email}
	 * @param string|null $crossmarkPolicy DOI of the Crossmark policy page
	 * @return array
	 */
	public function collect($submission, $context, $depositor, $crossmarkPolicy = null) {
		$publication = $submission->getCurrentPublication();
		$locale = $publication->getData('locale') ?: $submission->getData('locale') ?: $context->getPrimaryLocale();
		$url = $this->bookPdfUrl($publication);

		$isEdited = (int) $submission->getData('workType') === WORK_TYPE_EDITED_VOLUME;
		$authors = (array) $publication->getData('authors');
		$bookContributors = array();
		foreach ($authors as $author) {
			if ($isEdited && !$author->getIsVolumeEditor()) continue;
			$bookContributors[] = $this->contributor($author, $locale, $isEdited ? 'editor' : 'author');
		}

		$crossmark = $crossmarkPolicy ? array(
			'policy' => $crossmarkPolicy,
			'updates' => (array) $publication->getData('crossmarkUpdates'),
		) : null;

		$book = array(
			'type' => $isEdited ? 'edited_book' : 'monograph',
			'language' => $locale,
			'title' => trim($this->localized($publication, 'prefix', $locale) . ' ' . $this->localized($publication, 'title', $locale)),
			'subtitle' => $this->localized($publication, 'subtitle', $locale),
			'abstract' => $this->localized($publication, 'abstract', $locale),
			'contributors' => $bookContributors,
			'publicationDate' => $publication->getData('datePublished') ?: substr(Core::getCurrentDate(), 0, 10),
			'isbns' => $this->isbns($publication),
			'publisher' => array('name' => $context->getLocalizedName()),
			'doi' => $publication->getStoredPubId('doi'),
			'url' => $url,
			'funders' => (array) $publication->getData('funders'),
			'license' => $publication->getData('licenseUrl'),
			'citations' => $this->citations($publication->getData('citationsRaw')),
			'crossmark' => $crossmark,
		);

		$chapters = array();
		$result = DAORegistry::getDAO('ChapterDAO')->getByPublicationId($publication->getId());
		while ($chapter = $result->next()) {
			$contributors = array();
			$chapterAuthors = $chapter->getAuthors();
			while ($author = $chapterAuthors->next()) {
				$contributors[] = $this->contributor($author, $locale, 'author');
			}
			$chapters[] = array(
				'title' => $this->localized($chapter, 'title', $locale),
				'subtitle' => $this->localized($chapter, 'subtitle', $locale),
				'abstract' => $this->localized($chapter, 'abstract', $locale),
				'contributors' => $contributors,
				'publicationDate' => $chapter->getDatePublished() ?: null,
				'pages' => $this->pages($chapter->getPages()),
				'doi' => $chapter->getStoredPubId('doi'),
				'url' => (string) $chapter->getData('remoteUrl'),
			);
		}

		return array(
			'batchId' => 'omp-' . $context->getId() . '-' . $submission->getId() . '-' . time(),
			'timestamp' => date('YmdHis'),
			'depositor' => $depositor,
			'registrant' => $context->getLocalizedName(),
			'book' => $book,
			'chapters' => $chapters,
		);
	}

	/**
	 * URL of the book PDF: the DOI opens the file, not the OMP page.
	 */
	public function bookPdfUrl($publication) {
		foreach ((array) $publication->getData('publicationFormats') as $format) {
			if (!$format->getPhysicalFormat() && $format->getRemoteURL()) {
				return $format->getRemoteURL();
			}
		}
		return '';
	}

	protected function contributor($author, $locale, $role) {
		return array(
			'given' => $this->localized($author, 'givenName', $locale),
			'family' => $this->localized($author, 'familyName', $locale),
			'role' => $role,
			'orcid' => $author->getData('orcid'),
			'orcidAuthenticated' => (bool) $author->getData('orcidAuthenticated'),
			'affiliation' => $this->localized($author, 'affiliation', $locale),
			'ror' => $author->getData('rorId'),
			'credit' => (array) $author->getData('creditRoles'),
		);
	}

	/**
	 * Every ISBN of the publication formats, without repeats.
	 */
	protected function isbns($publication) {
		$isbns = array();
		foreach ((array) $publication->getData('publicationFormats') as $format) {
			$codes = $format->getIdentificationCodes();
			while ($code = $codes->next()) {
				if (!in_array($code->getCode(), self::ISBN_CODES, true)) continue;
				$value = preg_replace('/[^0-9X]/i', '', $code->getValue());
				$isbns[$value] = array('value' => $value, 'type' => $format->getPhysicalFormat() ? 'print' : 'electronic');
			}
		}
		return array_values($isbns);
	}

	/**
	 * "1-16" → {first: 1, last: 16}
	 */
	protected function pages($pages) {
		if (!preg_match('/^\s*(\w+)\s*(?:[-–—]\s*(\w+))?\s*$/u', (string) $pages, $m)) {
			return null;
		}
		return array('first' => $m[1], 'last' => isset($m[2]) ? $m[2] : null);
	}

	/**
	 * One reference per line.
	 */
	protected function citations($raw) {
		$lines = preg_split('/\r\n|\r|\n/', (string) $raw);
		return array_values(array_filter(array_map('trim', $lines), 'strlen'));
	}

	/**
	 * Localized value in the given locale, falling back to any locale.
	 */
	protected function localized($object, $key, $locale) {
		$value = $object->getData($key, $locale);
		if ($value === null || $value === '') {
			$value = $object->getData($key);
			if (is_array($value)) {
				$value = '';
				foreach ($object->getData($key) as $candidate) {
					if ($candidate !== null && $candidate !== '') {
						$value = $candidate;
						break;
					}
				}
			}
		}
		return is_string($value) ? $value : '';
	}
}
