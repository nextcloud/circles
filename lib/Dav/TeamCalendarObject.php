<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Dav;

use Sabre\CalDAV\ICalendarObject;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAVACL\IACL;

class TeamCalendarObject implements ICalendarObject, IACL {
	public function __construct(
		private readonly TeamCalendar $calendar,
		private array $objectData,
	) {
	}

	#[\Override]
	public function getOwner(): ?string {
		return $this->calendar->getOwner();
	}

	#[\Override]
	public function getGroup(): ?string {
		return null;
	}

	#[\Override]
	public function getACL(): array {
		return $this->calendar->getChildACL();
	}

	#[\Override]
	public function setACL(array $acl): void {
		throw new Forbidden('Setting ACL is not supported on team calendar objects');
	}

	#[\Override]
	public function getSupportedPrivilegeSet(): ?array {
		return null;
	}

	/**
	 * Object listings come without calendar data, so it is loaded on demand.
	 */
	#[\Override]
	public function get(): string {
		if (!isset($this->objectData['calendardata'])) {
			$objectData = $this->calendar->getObjectData($this->getName());
			if ($objectData === null) {
				throw new NotFound('Calendar object not found');
			}
			$this->objectData = $objectData;
		}

		return $this->objectData['calendardata'];
	}

	#[\Override]
	public function put($data): ?string {
		return $this->calendar->updateObject($this->getName(), $data);
	}

	#[\Override]
	public function delete(): void {
		$this->calendar->deleteObject($this->getName());
	}

	#[\Override]
	public function getContentType(): string {
		$contentType = 'text/calendar; charset=utf-8';
		if (isset($this->objectData['component'])) {
			$contentType .= '; component=' . $this->objectData['component'];
		}

		return $contentType;
	}

	#[\Override]
	public function getETag(): ?string {
		return $this->objectData['etag'] ?? null;
	}

	#[\Override]
	public function getSize(): int {
		return (int)($this->objectData['size'] ?? 0);
	}

	#[\Override]
	public function getName(): string {
		return $this->objectData['uri'];
	}

	#[\Override]
	public function setName($name): void {
		throw new Forbidden('Renaming team calendar objects is not supported');
	}

	#[\Override]
	public function getLastModified(): ?int {
		return isset($this->objectData['lastmodified']) ? (int)$this->objectData['lastmodified'] : null;
	}
}
