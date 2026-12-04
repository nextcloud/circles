<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Unit\Service;

use OCA\Circles\Db\CircleRequest;
use OCA\Circles\Db\MembershipRequest;
use OCA\Circles\Exceptions\CircleNotFoundException;
use OCA\Circles\Exceptions\MembershipNotFoundException;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\FederatedUser;
use OCA\Circles\Model\Member;
use OCA\Circles\Model\Membership;
use OCA\Circles\Service\FederatedUserService;
use OCA\Circles\Service\TeamCalendarService;
use OCA\Circles\Service\TeamFolderPolicy;
use OCA\DAV\CalDAV\CalDavBackend;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sabre\CalDAV\Xml\Property\ScheduleCalendarTransp;

class TeamCalendarServiceTest extends TestCase {
	private TeamCalendarService $service;
	private CalDavBackend&MockObject $backend;
	private IDBConnection&MockObject $connection;
	private TeamFolderPolicy&MockObject $teamFolderPolicy;
	private FederatedUserService&MockObject $federatedUserService;
	private MembershipRequest&MockObject $membershipRequest;
	private CircleRequest&MockObject $circleRequest;

	protected function setUp(): void {
		parent::setUp();

		$this->backend = $this->createMock(CalDavBackend::class);
		$this->connection = $this->createMock(IDBConnection::class);
		$this->teamFolderPolicy = $this->createMock(TeamFolderPolicy::class);
		$this->federatedUserService = $this->createMock(FederatedUserService::class);
		$this->membershipRequest = $this->createMock(MembershipRequest::class);
		$this->circleRequest = $this->createMock(CircleRequest::class);

		$this->service = new TeamCalendarService(
			$this->backend,
			$this->connection,
			$this->teamFolderPolicy,
			$this->federatedUserService,
			$this->membershipRequest,
			$this->circleRequest,
		);
	}

	public function testIsEligibleCircleUsesTeamFolderRules(): void {
		$circle = $this->createMock(Circle::class);
		$this->teamFolderPolicy->expects($this->once())
			->method('isEligibleCircle')
			->with($circle)
			->willReturn(true);

		$this->assertTrue($this->service->isEligibleCircle($circle));
	}

	public function testCreateCalendarReturnsExistingCalendar(): void {
		$existing = ['id' => 7, 'uri' => TeamCalendarService::CALENDAR_URI];
		$this->backend->method('getCalendarByUri')
			->with('principals/circles/team1', TeamCalendarService::CALENDAR_URI)
			->willReturn($existing);
		$this->backend->expects($this->never())->method('createCalendar');

		$this->assertSame($existing, $this->service->createCalendar($this->circle('team1', 'Design')));
	}

	public function testCreateCalendarCreatesTransparentCalendarForTeamPrincipal(): void {
		$created = ['id' => 7, 'uri' => TeamCalendarService::CALENDAR_URI];
		$this->backend->method('getCalendarByUri')->willReturn(null);
		$this->backend->expects($this->once())
			->method('createCalendar')
			->with(
				'principals/circles/team1',
				TeamCalendarService::CALENDAR_URI,
				$this->callback(function (array $properties): bool {
					$transp = $properties['{urn:ietf:params:xml:ns:caldav}schedule-calendar-transp'] ?? null;
					return $properties['{DAV:}displayname'] === 'Design'
						&& $properties['components'] === 'VEVENT,VTODO'
						&& $transp instanceof ScheduleCalendarTransp
						&& $transp->getValue() === ScheduleCalendarTransp::TRANSPARENT;
				}),
			)
			->willReturn(7);
		$this->backend->method('getCalendarById')->with(7)->willReturn($created);

		$this->assertSame($created, $this->service->createCalendar($this->circle('team1', 'Design')));
	}

	public function testDeleteCalendarDeletesPermanently(): void {
		$this->backend->method('getCalendarByUri')->willReturn(['id' => '7']);
		$this->backend->expects($this->once())
			->method('deleteCalendar')
			->with(7, true);

		$this->assertTrue($this->service->deleteCalendar('team1'));
	}

	public function testDeleteCalendarReturnsFalseWithoutCalendar(): void {
		$this->backend->method('getCalendarByUri')->willReturn(null);
		$this->backend->expects($this->never())->method('deleteCalendar');

		$this->assertFalse($this->service->deleteCalendar('team1'));
	}

	public function testGetCalendarForUserReturnsNullForNonMember(): void {
		$this->mockSingleId('alice', 'alice-single');
		$this->membershipRequest->method('getMembership')
			->with('team1', 'alice-single')
			->willThrowException(new MembershipNotFoundException());
		$this->backend->expects($this->never())->method('getCalendarByUri');

		$this->assertNull($this->service->getCalendarForUser('alice', 'team1'));
	}

	public function testGetCalendarForUserReturnsNullWithoutCalendar(): void {
		$this->mockSingleId('alice', 'alice-single');
		$this->membershipRequest->method('getMembership')->willReturn($this->membership('team1', Member::LEVEL_MEMBER));
		$this->backend->method('getCalendarByUri')->willReturn(null);

		$this->assertNull($this->service->getCalendarForUser('alice', 'team1'));
	}

	public function testGetCalendarForUserReturnsCalendarWithLevel(): void {
		$calendar = ['id' => 7];
		$this->mockSingleId('alice', 'alice-single');
		$this->membershipRequest->method('getMembership')->willReturn($this->membership('team1', Member::LEVEL_MODERATOR));
		$this->backend->method('getCalendarByUri')->willReturn($calendar);

		$this->assertSame(
			['circleId' => 'team1', 'level' => Member::LEVEL_MODERATOR, 'calendar' => $calendar],
			$this->service->getCalendarForUser('alice', 'team1'),
		);
	}

	public function testGetCalendarsForUserReturnsOnlyTeamsWithCalendars(): void {
		$this->mockSingleId('alice', 'alice-single');
		$this->membershipRequest->method('getMemberships')
			->with('alice-single')
			->willReturn([
				$this->membership('team1', Member::LEVEL_MEMBER),
				$this->membership('team2', Member::LEVEL_ADMIN),
			]);
		$this->mockCalendarRows(['principals/circles/team1', 'principals/circles/team2'], [
			['id' => '11', 'principaluri' => 'principals/circles/team2'],
		]);
		$this->backend->method('getCalendarById')->with(11)->willReturn(['id' => 11]);

		$this->assertSame(
			[['circleId' => 'team2', 'level' => Member::LEVEL_ADMIN, 'calendar' => ['id' => 11]]],
			$this->service->getCalendarsForUser('alice'),
		);
	}

	public function testCanWriteForModeratorWithoutLookingUpTeam(): void {
		$this->circleRequest->expects($this->never())->method('getCircle');

		$this->assertTrue($this->service->canWrite('team1', Member::LEVEL_MODERATOR));
	}

	public function testCanWriteDeniedBelowMemberLevel(): void {
		$this->circleRequest->expects($this->never())->method('getCircle');

		$this->assertFalse($this->service->canWrite('team1', Member::LEVEL_NONE));
	}

	public function testCanWriteForMemberByDefault(): void {
		$this->mockCircleSettings('team1', []);

		$this->assertTrue($this->service->canWrite('team1', Member::LEVEL_MEMBER));
	}

	public function testCanWriteDeniedForMemberWhenTeamRestrictsToRead(): void {
		$this->mockCircleSettings('team1', [Circle::SETTING_TEAM_CALENDAR_MEMBER_ACCESS => TeamCalendarService::MEMBER_ACCESS_READ]);

		$this->assertFalse($this->service->canWrite('team1', Member::LEVEL_MEMBER));
	}

	public function testCanWriteDeniedWhenTeamIsMissing(): void {
		$this->circleRequest->method('getCircle')->willThrowException(new CircleNotFoundException());

		$this->assertFalse($this->service->canWrite('team1', Member::LEVEL_MEMBER));
	}

	private function circle(string $singleId, string $displayName): Circle&MockObject {
		$circle = $this->createMock(Circle::class);
		$circle->method('getSingleId')->willReturn($singleId);
		$circle->method('getDisplayName')->willReturn($displayName);

		return $circle;
	}

	private function membership(string $circleId, int $level): Membership&MockObject {
		$membership = $this->createMock(Membership::class);
		$membership->method('getCircleId')->willReturn($circleId);
		$membership->method('getLevel')->willReturn($level);

		return $membership;
	}

	private function mockSingleId(string $userId, string $singleId): void {
		$federatedUser = $this->createMock(FederatedUser::class);
		$federatedUser->method('getSingleId')->willReturn($singleId);
		$this->federatedUserService->method('getLocalFederatedUser')
			->with($userId)
			->willReturn($federatedUser);
	}

	private function mockCircleSettings(string $circleId, array $settings): void {
		$circle = $this->createMock(Circle::class);
		$circle->method('getSettings')->willReturn($settings);
		$this->circleRequest->method('getCircle')->with($circleId)->willReturn($circle);
	}

	/**
	 * @param list<string> $principalUris
	 * @param list<array<string, string>> $rows
	 */
	private function mockCalendarRows(array $principalUris, array $rows): void {
		$result = $this->createMock(IResult::class);
		$result->method('fetchAssociative')->willReturnOnConsecutiveCalls(...[...$rows, false]);

		$query = $this->createMock(IQueryBuilder::class);
		$query->method('expr')->willReturn($this->createMock(IExpressionBuilder::class));
		$query->method('select')->willReturnSelf();
		$query->method('from')->with('calendars')->willReturnSelf();
		$query->method('where')->willReturnSelf();
		$query->method('andWhere')->willReturnSelf();
		$query->method('createNamedParameter')
			->willReturnCallback(function (mixed $value) use ($principalUris): string {
				if (is_array($value)) {
					$this->assertSame($principalUris, $value);
				}
				return ':param';
			});
		$query->method('executeQuery')->willReturn($result);

		$this->connection->method('getQueryBuilder')->willReturn($query);
	}
}
