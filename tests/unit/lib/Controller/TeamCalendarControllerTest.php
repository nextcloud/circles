<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Unit\Controller;

use OCA\Circles\Controller\TeamCalendarController;
use OCA\Circles\Db\CircleRequest;
use OCA\Circles\Exceptions\CircleNotFoundException;
use OCA\Circles\Exceptions\InsufficientPermissionException;
use OCA\Circles\Model\Circle;
use OCA\Circles\Service\PermissionService;
use OCA\Circles\Service\TeamCalendarService;
use OCP\AppFramework\Http;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TeamCalendarControllerTest extends TestCase {
	private TeamCalendarController $controller;
	private TeamCalendarService&MockObject $service;
	private CircleRequest&MockObject $circleRequest;
	private PermissionService&MockObject $permissionService;
	private IUserSession&MockObject $userSession;

	protected function setUp(): void {
		parent::setUp();

		$this->service = $this->createMock(TeamCalendarService::class);
		$this->circleRequest = $this->createMock(CircleRequest::class);
		$this->permissionService = $this->createMock(PermissionService::class);
		$this->userSession = $this->createMock(IUserSession::class);

		$this->controller = new TeamCalendarController(
			'circles',
			$this->createMock(IRequest::class),
			$this->service,
			$this->circleRequest,
			$this->permissionService,
			$this->userSession,
		);
	}

	public function testRequiresAuthentication(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->service->expects($this->never())->method('getCalendar');

		$this->expectException(OCSException::class);
		$this->expectExceptionCode(Http::STATUS_UNAUTHORIZED);

		$this->controller->getTeamCalendar('team1');
	}

	public function testGetForbiddenForNonMember(): void {
		$this->loginAs('alice');
		$this->permissionService->method('userMustBeMember')
			->with('alice', 'team1')
			->willThrowException(new InsufficientPermissionException('not a member'));
		$this->service->expects($this->never())->method('getCalendar');

		$this->expectException(OCSException::class);
		$this->expectExceptionCode(Http::STATUS_FORBIDDEN);

		$this->controller->getTeamCalendar('team1');
	}

	public function testGetNotFoundWithoutCalendar(): void {
		$this->loginAs('alice');
		$this->service->method('getCalendar')->willReturn(null);

		$this->expectException(OCSNotFoundException::class);

		$this->controller->getTeamCalendar('team1');
	}

	public function testGetReturnsCalendar(): void {
		$this->loginAs('alice');
		$this->service->method('getCalendar')->with('team1')->willReturn(['{DAV:}displayname' => 'Design']);

		$this->assertSame(
			['circleId' => 'team1', 'uri' => 'app-generated--circles--team1', 'displayName' => 'Design'],
			$this->controller->getTeamCalendar('team1')->getData(),
		);
	}

	public function testCreateForbiddenForNonOwner(): void {
		$this->loginAs('alice');
		$this->permissionService->method('userMustBeTeamOwnerOrServerAdmin')
			->with('alice', 'team1')
			->willThrowException(new InsufficientPermissionException('not the owner'));
		$this->circleRequest->expects($this->never())->method('getCircle');
		$this->service->expects($this->never())->method('createCalendar');

		$this->expectException(OCSException::class);
		$this->expectExceptionCode(Http::STATUS_FORBIDDEN);

		$this->controller->createTeamCalendar('team1');
	}

	public function testCreateNotFoundForUnknownTeam(): void {
		$this->loginAs('owner');
		$this->circleRequest->method('getCircle')->willThrowException(new CircleNotFoundException());

		$this->expectException(OCSNotFoundException::class);

		$this->controller->createTeamCalendar('team1');
	}

	public function testCreateForbiddenForIneligibleTeam(): void {
		$this->loginAs('owner');
		$this->circleRequest->method('getCircle')->willReturn($this->createMock(Circle::class));
		$this->service->method('isEligibleCircle')->willReturn(false);
		$this->service->expects($this->never())->method('createCalendar');

		$this->expectException(OCSException::class);
		$this->expectExceptionCode(Http::STATUS_FORBIDDEN);

		$this->controller->createTeamCalendar('team1');
	}

	public function testCreateReturnsCalendar(): void {
		$this->loginAs('owner');
		$circle = $this->createMock(Circle::class);
		$this->circleRequest->method('getCircle')->with('team1')->willReturn($circle);
		$this->service->method('isEligibleCircle')->willReturn(true);
		$this->service->expects($this->once())
			->method('createCalendar')
			->with($circle)
			->willReturn(['{DAV:}displayname' => 'Design']);

		$this->assertSame(
			['circleId' => 'team1', 'uri' => 'app-generated--circles--team1', 'displayName' => 'Design'],
			$this->controller->createTeamCalendar('team1')->getData(),
		);
	}

	public function testDeleteForbiddenForNonOwner(): void {
		$this->loginAs('alice');
		$this->permissionService->method('userMustBeTeamOwnerOrServerAdmin')
			->willThrowException(new InsufficientPermissionException('not the owner'));
		$this->service->expects($this->never())->method('deleteCalendar');

		$this->expectException(OCSException::class);
		$this->expectExceptionCode(Http::STATUS_FORBIDDEN);

		$this->controller->deleteTeamCalendar('team1');
	}

	public function testDeleteNotFoundWithoutCalendar(): void {
		$this->loginAs('owner');
		$this->service->method('deleteCalendar')->with('team1')->willReturn(false);

		$this->expectException(OCSNotFoundException::class);

		$this->controller->deleteTeamCalendar('team1');
	}

	public function testDeleteRemovesCalendar(): void {
		$this->loginAs('owner');
		$this->service->expects($this->once())->method('deleteCalendar')->with('team1')->willReturn(true);

		$this->assertSame(['success' => true], $this->controller->deleteTeamCalendar('team1')->getData());
	}

	private function loginAs(string $userId): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($userId);
		$this->userSession->method('getUser')->willReturn($user);
	}
}
