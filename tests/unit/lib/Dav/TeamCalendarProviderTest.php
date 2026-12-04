<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Unit\Dav;

use OCA\Circles\Dav\TeamCalendar;
use OCA\Circles\Dav\TeamCalendarProvider;
use OCA\Circles\Model\Member;
use OCA\Circles\Service\TeamCalendarService;
use OCA\DAV\CalDAV\CalDavBackend;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TeamCalendarProviderTest extends TestCase {
	private TeamCalendarProvider $provider;
	private TeamCalendarService&MockObject $service;
	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		parent::setUp();

		$this->service = $this->createMock(TeamCalendarService::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->provider = new TeamCalendarProvider(
			$this->service,
			$this->createMock(CalDavBackend::class),
			$this->logger,
		);
	}

	public function testAppId(): void {
		$this->assertSame('circles', $this->provider->getAppId());
	}

	public function testIgnoresNonUserPrincipals(): void {
		$this->service->expects($this->never())->method('getCalendarsForUser');
		$this->service->expects($this->never())->method('getCalendarForUser');

		$this->assertSame([], $this->provider->fetchAllForCalendarHome('principals/calendar-rooms/room1'));
		$this->assertNull($this->provider->getCalendarInCalendarHome('principals/calendar-rooms/room1', 'team1'));
	}

	public function testFetchAllBuildsCalendarsWithAccess(): void {
		$this->service->method('getCalendarsForUser')
			->with('alice')
			->willReturn([
				['circleId' => 'team1', 'level' => Member::LEVEL_MEMBER, 'calendar' => ['id' => 1]],
				['circleId' => 'team2', 'level' => Member::LEVEL_OWNER, 'calendar' => ['id' => 2]],
			]);
		$this->service->method('canWrite')->willReturnMap([
			['team1', Member::LEVEL_MEMBER, false],
			['team2', Member::LEVEL_OWNER, true],
		]);

		$calendars = $this->provider->fetchAllForCalendarHome('principals/users/alice');

		$this->assertSame(
			['app-generated--circles--team1', 'app-generated--circles--team2'],
			array_map(static fn (TeamCalendar $c): string => $c->getName(), $calendars),
		);
		$this->assertFalse($calendars[0]->canWrite());
		$this->assertTrue($calendars[1]->canWrite());
		$this->assertSame('principals/users/alice', $calendars[0]->getOwner());
	}

	public function testFetchAllLogsAndReturnsEmptyOnFailure(): void {
		$this->service->method('getCalendarsForUser')->willThrowException(new \RuntimeException('boom'));
		$this->logger->expects($this->once())->method('error');

		$this->assertSame([], $this->provider->fetchAllForCalendarHome('principals/users/alice'));
	}

	public function testFetchAllPopulatesLookupCache(): void {
		$this->service->method('getCalendarsForUser')->willReturn([
			['circleId' => 'team1', 'level' => Member::LEVEL_MEMBER, 'calendar' => ['id' => 1]],
		]);
		$this->service->expects($this->never())->method('getCalendarForUser');

		$calendars = $this->provider->fetchAllForCalendarHome('principals/users/alice');

		$this->assertSame($calendars[0], $this->provider->getCalendarInCalendarHome('principals/users/alice', 'team1'));
	}

	public function testLookupIsCachedIncludingMisses(): void {
		$this->service->expects($this->exactly(2))
			->method('getCalendarForUser')
			->willReturnMap([
				['alice', 'team1', ['circleId' => 'team1', 'level' => Member::LEVEL_MEMBER, 'calendar' => ['id' => 1]]],
				['alice', 'team2', null],
			]);
		$this->service->method('canWrite')->willReturn(true);

		$this->assertTrue($this->provider->hasCalendarInCalendarHome('principals/users/alice', 'team1'));
		$calendar = $this->provider->getCalendarInCalendarHome('principals/users/alice', 'team1');
		$this->assertInstanceOf(TeamCalendar::class, $calendar);
		$this->assertFalse($this->provider->hasCalendarInCalendarHome('principals/users/alice', 'team2'));
		$this->assertNull($this->provider->getCalendarInCalendarHome('principals/users/alice', 'team2'));
	}

	public function testLookupLogsAndReturnsNullOnFailure(): void {
		$this->service->method('getCalendarForUser')->willThrowException(new \RuntimeException('boom'));
		$this->logger->expects($this->once())->method('error');

		$this->assertNull($this->provider->getCalendarInCalendarHome('principals/users/alice', 'team1'));
	}
}
