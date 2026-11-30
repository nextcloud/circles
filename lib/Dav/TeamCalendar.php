<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Dav;

use OCA\Circles\AppInfo\Application;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Integration\ExternalCalendar;
use OCA\DAV\Exception\UnsupportedLimitOnInitialSyncException;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\IMultiGet;
use Sabre\DAV\PropPatch;
use Sabre\DAV\Sync\ISyncCollection;

/**
 * A team calendar as seen from the calendar home of one member.
 *
 * Every member gets their own node for the same stored calendar, with
 * privileges derived from their membership level. All members share the
 * calendar as equals, so object classification does not hide events.
 */
class TeamCalendar extends ExternalCalendar implements IMultiGet, ISyncCollection {
	/**
	 * Owner properties of the stored calendar point at the team principal,
	 * which clients cannot resolve, so they are not exposed.
	 */
	private const HIDDEN_PROPERTIES = [
		'{http://owncloud.org/ns}owner-principal',
		'{http://nextcloud.com/ns}owner-displayname',
	];

	public function __construct(
		private readonly CalDavBackend $backend,
		private readonly array $calendarInfo,
		private readonly string $principalUri,
		string $circleId,
		private readonly bool $canWrite,
	) {
		parent::__construct(Application::APP_ID, $circleId);
	}

	public function canWrite(): bool {
		return $this->canWrite;
	}

	#[\Override]
	public function getOwner(): ?string {
		return $this->principalUri;
	}

	#[\Override]
	public function getGroup(): ?string {
		return null;
	}

	/**
	 * Called by the DAV scheduling plugin. The calendar belongs to the
	 * member whose home it is in, so scheduling uses that member's addresses.
	 */
	public function isShared(): bool {
		return false;
	}

	#[\Override]
	public function getACL(): array {
		$acl = $this->getChildACL();
		$acl[] = [
			'privilege' => '{DAV:}write-properties',
			'principal' => $this->principalUri,
			'protected' => true,
		];

		return $acl;
	}

	public function getChildACL(): array {
		$acl = [
			[
				'privilege' => '{DAV:}read',
				'principal' => $this->principalUri,
				'protected' => true,
			],
		];
		if ($this->canWrite) {
			$acl[] = [
				'privilege' => '{DAV:}write',
				'principal' => $this->principalUri,
				'protected' => true,
			];
		}

		return $acl;
	}

	#[\Override]
	public function setACL(array $acl): void {
		throw new Forbidden('Setting ACL is not supported on team calendars');
	}

	#[\Override]
	public function getSupportedPrivilegeSet(): ?array {
		return null;
	}

	#[\Override]
	public function getLastModified(): ?int {
		return null;
	}

	#[\Override]
	public function delete(): void {
		throw new Forbidden('Team calendars are deleted together with their team');
	}

	#[\Override]
	public function getProperties($properties): array {
		$response = [];
		foreach ($this->calendarInfo as $name => $value) {
			if ($value === null || !is_string($name) || !str_starts_with($name, '{')) {
				continue;
			}
			if (in_array($name, self::HIDDEN_PROPERTIES, true)) {
				continue;
			}
			$response[$name] = $value;
		}

		return $response;
	}

	/**
	 * Calendar properties are not changed on the team calendar itself. They
	 * stay unhandled here so the DAV property storage keeps them per member.
	 */
	#[\Override]
	public function propPatch(PropPatch $propPatch): void {
	}

	#[\Override]
	public function calendarQuery(array $filters): array {
		return $this->backend->calendarQuery($this->getCalendarId(), $filters);
	}

	#[\Override]
	public function getChild($name): TeamCalendarObject {
		$object = $this->backend->getCalendarObject($this->getCalendarId(), $name);
		if ($object === null) {
			throw new NotFound('Calendar object not found');
		}

		return new TeamCalendarObject($this, $object);
	}

	/**
	 * @return list<TeamCalendarObject>
	 */
	#[\Override]
	public function getChildren(): array {
		$children = [];
		foreach ($this->backend->getCalendarObjects($this->getCalendarId()) as $object) {
			$children[] = new TeamCalendarObject($this, $object);
		}

		return $children;
	}

	/**
	 * @return list<TeamCalendarObject>
	 */
	#[\Override]
	public function getMultipleChildren(array $paths): array {
		$children = [];
		foreach ($this->backend->getMultipleCalendarObjects($this->getCalendarId(), $paths) as $object) {
			$children[] = new TeamCalendarObject($this, $object);
		}

		return $children;
	}

	#[\Override]
	public function childExists($name): bool {
		return $this->backend->getCalendarObject($this->getCalendarId(), $name) !== null;
	}

	#[\Override]
	public function createFile($name, $data = null): ?string {
		if (!$this->canWrite) {
			throw new Forbidden('Creating calendar objects in this team calendar is not allowed');
		}

		return $this->backend->createCalendarObject($this->getCalendarId(), $name, $this->readData($data));
	}

	public function getObjectData(string $objectUri): ?array {
		return $this->backend->getCalendarObject($this->getCalendarId(), $objectUri);
	}

	/**
	 * @param string|resource $data
	 */
	public function updateObject(string $objectUri, $data): ?string {
		if (!$this->canWrite) {
			throw new Forbidden('Modifying calendar objects in this team calendar is not allowed');
		}

		return $this->backend->updateCalendarObject($this->getCalendarId(), $objectUri, $this->readData($data));
	}

	public function deleteObject(string $objectUri): void {
		if (!$this->canWrite) {
			throw new Forbidden('Deleting calendar objects in this team calendar is not allowed');
		}

		$this->backend->deleteCalendarObject($this->getCalendarId(), $objectUri);
	}

	#[\Override]
	public function getSyncToken(): ?string {
		$token = $this->calendarInfo['{http://sabredav.org/ns}sync-token'] ?? null;
		return $token === null ? null : (string)$token;
	}

	#[\Override]
	public function getChanges($syncToken, $syncLevel, $limit = null): ?array {
		if (!$syncToken && $limit) {
			throw new UnsupportedLimitOnInitialSyncException();
		}

		return $this->backend->getChangesForCalendar($this->getCalendarId(), $syncToken, $syncLevel, $limit);
	}

	private function getCalendarId(): int {
		return (int)$this->calendarInfo['id'];
	}

	/**
	 * @param string|resource|null $data
	 */
	private function readData($data): string {
		if (is_resource($data)) {
			$data = stream_get_contents($data);
		}

		return is_string($data) ? $data : '';
	}
}
