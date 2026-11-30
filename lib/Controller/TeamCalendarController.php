<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Controller;

use OCA\Circles\AppInfo\Application;
use OCA\Circles\Db\CircleRequest;
use OCA\Circles\Exceptions\CircleNotFoundException;
use OCA\Circles\Exceptions\InsufficientPermissionException;
use OCA\Circles\Model\Circle;
use OCA\Circles\Service\PermissionService;
use OCA\Circles\Service\TeamCalendarService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

class TeamCalendarController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly TeamCalendarService $teamCalendarService,
		private readonly CircleRequest $circleRequest,
		private readonly PermissionService $permissionService,
		private readonly IUserSession $userSession,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	public function getTeamCalendar(string $circleId): DataResponse {
		$this->assertAuthenticatedUserIsMember($circleId);
		$calendar = $this->teamCalendarService->getCalendar($circleId);
		if ($calendar === null) {
			throw new OCSNotFoundException('No team calendar for this team');
		}

		return new DataResponse($this->serialize($circleId, $calendar));
	}

	#[NoAdminRequired]
	public function createTeamCalendar(string $circleId): DataResponse {
		$this->assertAuthenticatedUserIsTeamOwnerOrServerAdmin($circleId);
		$circle = $this->getCircle($circleId);
		if (!$this->teamCalendarService->isEligibleCircle($circle)) {
			throw new OCSException('This team cannot have a team calendar', Http::STATUS_FORBIDDEN);
		}

		$calendar = $this->teamCalendarService->createCalendar($circle);

		return new DataResponse($this->serialize($circleId, $calendar));
	}

	#[NoAdminRequired]
	public function deleteTeamCalendar(string $circleId): DataResponse {
		$this->assertAuthenticatedUserIsTeamOwnerOrServerAdmin($circleId);
		if (!$this->teamCalendarService->deleteCalendar($circleId)) {
			throw new OCSNotFoundException('No team calendar for this team');
		}

		return new DataResponse(['success' => true]);
	}

	/**
	 * @return array{circleId: string, uri: string, displayName: string}
	 */
	private function serialize(string $circleId, array $calendar): array {
		return [
			'circleId' => $circleId,
			'uri' => 'app-generated--' . Application::APP_ID . '--' . $circleId,
			'displayName' => (string)($calendar['{DAV:}displayname'] ?? ''),
		];
	}

	private function getCircle(string $circleId): Circle {
		try {
			return $this->circleRequest->getCircle($circleId);
		} catch (CircleNotFoundException) {
			throw new OCSNotFoundException('Team not found');
		}
	}

	private function assertAuthenticatedUserIsMember(string $circleId): void {
		try {
			$this->permissionService->userMustBeMember($this->getAuthenticatedUserId(), $circleId);
		} catch (InsufficientPermissionException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_FORBIDDEN);
		}
	}

	private function assertAuthenticatedUserIsTeamOwnerOrServerAdmin(string $circleId): void {
		try {
			$this->permissionService->userMustBeTeamOwnerOrServerAdmin($this->getAuthenticatedUserId(), $circleId);
		} catch (InsufficientPermissionException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_FORBIDDEN);
		}
	}

	private function getAuthenticatedUserId(): string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new OCSException('Authentication required', Http::STATUS_UNAUTHORIZED);
		}

		return $user->getUID();
	}
}
