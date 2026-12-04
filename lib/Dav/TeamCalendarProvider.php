<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Dav;

use OCA\Circles\AppInfo\Application;
use OCA\Circles\Service\TeamCalendarService;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Integration\ExternalCalendar;
use OCA\DAV\CalDAV\Integration\ICalendarProvider;
use Psr\Log\LoggerInterface;

/**
 * Exposes team calendars in the calendar home of every team member as
 * calendars/{userId}/app-generated--circles--{circleId}.
 */
class TeamCalendarProvider implements ICalendarProvider {
	private const USER_PRINCIPAL_PREFIX = 'principals/users/';

	/** @var array<string, array<string, TeamCalendar|null>> */
	private array $cache = [];

	public function __construct(
		private readonly TeamCalendarService $teamCalendarService,
		private readonly CalDavBackend $backend,
		private readonly LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function getAppId(): string {
		return Application::APP_ID;
	}

	/**
	 * @return list<TeamCalendar>
	 */
	#[\Override]
	public function fetchAllForCalendarHome(string $principalUri): array {
		$userId = $this->getUserId($principalUri);
		if ($userId === null) {
			return [];
		}

		try {
			$entries = $this->teamCalendarService->getCalendarsForUser($userId);
		} catch (\Exception $e) {
			$this->logger->error('Failed to list team calendars', ['userId' => $userId, 'exception' => $e]);
			return [];
		}

		$calendars = [];
		foreach ($entries as $entry) {
			$calendar = $this->createCalendar($principalUri, $entry);
			$this->cache[$principalUri][$entry['circleId']] = $calendar;
			$calendars[] = $calendar;
		}

		return $calendars;
	}

	#[\Override]
	public function hasCalendarInCalendarHome(string $principalUri, string $calendarUri): bool {
		return $this->getCalendarInCalendarHome($principalUri, $calendarUri) !== null;
	}

	#[\Override]
	public function getCalendarInCalendarHome(string $principalUri, string $calendarUri): ?ExternalCalendar {
		if (array_key_exists($calendarUri, $this->cache[$principalUri] ?? [])) {
			return $this->cache[$principalUri][$calendarUri];
		}

		$userId = $this->getUserId($principalUri);
		if ($userId === null) {
			return null;
		}

		try {
			$entry = $this->teamCalendarService->getCalendarForUser($userId, $calendarUri);
		} catch (\Exception $e) {
			$this->logger->error('Failed to load team calendar', ['userId' => $userId, 'circleId' => $calendarUri, 'exception' => $e]);
			return null;
		}

		$calendar = $entry === null ? null : $this->createCalendar($principalUri, $entry);
		$this->cache[$principalUri][$calendarUri] = $calendar;

		return $calendar;
	}

	/**
	 * @param array{circleId: string, level: int, calendar: array} $entry
	 */
	private function createCalendar(string $principalUri, array $entry): TeamCalendar {
		return new TeamCalendar(
			$this->backend,
			$entry['calendar'],
			$principalUri,
			$entry['circleId'],
			$this->teamCalendarService->canWrite($entry['circleId'], $entry['level']),
		);
	}

	private function getUserId(string $principalUri): ?string {
		if (!str_starts_with($principalUri, self::USER_PRINCIPAL_PREFIX)) {
			return null;
		}

		$userId = substr($principalUri, strlen(self::USER_PRINCIPAL_PREFIX));
		return $userId === '' ? null : $userId;
	}
}
