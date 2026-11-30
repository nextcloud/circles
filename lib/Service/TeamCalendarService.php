<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Service;

use OCA\Circles\Db\CircleRequest;
use OCA\Circles\Db\MembershipRequest;
use OCA\Circles\Exceptions\CircleNotFoundException;
use OCA\Circles\Exceptions\MembershipNotFoundException;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\Member;
use OCA\DAV\CalDAV\CalDavBackend;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Sabre\CalDAV\Xml\Property\ScheduleCalendarTransp;

/**
 * Team calendars are stored by the DAV app as regular calendars owned by the
 * team principal (principals/circles/{singleId}). Members reach them through
 * the calendar plugin registered in appinfo/info.xml.
 */
class TeamCalendarService {
	public const PRINCIPAL_PREFIX = 'principals/circles/';
	public const CALENDAR_URI = 'team';
	public const MEMBER_ACCESS_READ = 'read';

	public function __construct(
		private readonly CalDavBackend $calDavBackend,
		private readonly IDBConnection $connection,
		private readonly TeamFolderPolicy $teamFolderPolicy,
		private readonly FederatedUserService $federatedUserService,
		private readonly MembershipRequest $membershipRequest,
		private readonly CircleRequest $circleRequest,
	) {
	}

	/**
	 * Team calendars follow the same eligibility rules as team folders.
	 */
	public function isEligibleCircle(Circle $circle): bool {
		return $this->teamFolderPolicy->isEligibleCircle($circle);
	}

	public function getPrincipalUri(string $circleId): string {
		return self::PRINCIPAL_PREFIX . $circleId;
	}

	public function getCalendar(string $circleId): ?array {
		return $this->calDavBackend->getCalendarByUri($this->getPrincipalUri($circleId), self::CALENDAR_URI);
	}

	public function createCalendar(Circle $circle): array {
		$calendar = $this->getCalendar($circle->getSingleId());
		if ($calendar !== null) {
			return $calendar;
		}

		$calendarId = $this->calDavBackend->createCalendar(
			$this->getPrincipalUri($circle->getSingleId()),
			self::CALENDAR_URI,
			[
				'{DAV:}displayname' => $circle->getDisplayName(),
				'components' => 'VEVENT,VTODO',
				'{urn:ietf:params:xml:ns:caldav}schedule-calendar-transp' => new ScheduleCalendarTransp(ScheduleCalendarTransp::TRANSPARENT),
			],
		);

		$calendar = $this->calDavBackend->getCalendarById($calendarId);
		if ($calendar === null) {
			throw new \RuntimeException('Created team calendar could not be found');
		}

		return $calendar;
	}

	public function deleteCalendar(string $circleId): bool {
		$calendar = $this->getCalendar($circleId);
		if ($calendar === null) {
			return false;
		}

		$this->calDavBackend->deleteCalendar((int)$calendar['id'], true);
		return true;
	}

	/**
	 * Team calendars of all teams the user is a member of, including
	 * memberships inherited through nested teams.
	 *
	 * @return list<array{circleId: string, level: int, calendar: array}>
	 */
	public function getCalendarsForUser(string $userId): array {
		$levels = [];
		foreach ($this->membershipRequest->getMemberships($this->getUserSingleId($userId)) as $membership) {
			$levels[$this->getPrincipalUri($membership->getCircleId())] = $membership->getLevel();
		}

		$entries = [];
		foreach ($this->findCalendarIds(array_keys($levels)) as $principalUri => $calendarId) {
			$calendar = $this->calDavBackend->getCalendarById($calendarId);
			if ($calendar === null) {
				continue;
			}
			$entries[] = [
				'circleId' => substr($principalUri, strlen(self::PRINCIPAL_PREFIX)),
				'level' => $levels[$principalUri],
				'calendar' => $calendar,
			];
		}

		return $entries;
	}

	/**
	 * @return array{circleId: string, level: int, calendar: array}|null
	 */
	public function getCalendarForUser(string $userId, string $circleId): ?array {
		try {
			$membership = $this->membershipRequest->getMembership($circleId, $this->getUserSingleId($userId));
		} catch (MembershipNotFoundException) {
			return null;
		}

		$calendar = $this->getCalendar($circleId);
		if ($calendar === null) {
			return null;
		}

		return [
			'circleId' => $circleId,
			'level' => $membership->getLevel(),
			'calendar' => $calendar,
		];
	}

	/**
	 * Moderators and above can always modify calendar objects; plain members
	 * can unless the team restricts them to read access.
	 */
	public function canWrite(string $circleId, int $level): bool {
		if ($level >= Member::LEVEL_MODERATOR) {
			return true;
		}

		if ($level < Member::LEVEL_MEMBER) {
			return false;
		}

		try {
			$circle = $this->circleRequest->getCircle($circleId);
		} catch (CircleNotFoundException) {
			return false;
		}

		$access = $circle->getSettings()[Circle::SETTING_TEAM_CALENDAR_MEMBER_ACCESS] ?? null;
		return $access !== self::MEMBER_ACCESS_READ;
	}

	private function getUserSingleId(string $userId): string {
		return $this->federatedUserService->getLocalFederatedUser($userId)->getSingleId();
	}

	/**
	 * Looks up the team calendar ids for many team principals at once.
	 *
	 * @param list<string> $principalUris
	 * @return array<string, int> calendar id by principal uri
	 */
	private function findCalendarIds(array $principalUris): array {
		$calendarIds = [];
		foreach (array_chunk($principalUris, 1000) as $chunk) {
			$query = $this->connection->getQueryBuilder();
			$query->select('id', 'principaluri')
				->from('calendars')
				->where($query->expr()->in('principaluri', $query->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))
				->andWhere($query->expr()->eq('uri', $query->createNamedParameter(self::CALENDAR_URI)));
			$result = $query->executeQuery();
			while ($row = $result->fetchAssociative()) {
				$calendarIds[(string)$row['principaluri']] = (int)$row['id'];
			}
			$result->closeCursor();
		}

		return $calendarIds;
	}
}
