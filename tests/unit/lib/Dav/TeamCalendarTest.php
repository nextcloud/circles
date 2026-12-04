<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Unit\Dav;

use OCA\Circles\Dav\TeamCalendar;
use OCA\Circles\Dav\TeamCalendarObject;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\Exception\UnsupportedLimitOnInitialSyncException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\PropPatch;

class TeamCalendarTest extends TestCase {
	private const PRINCIPAL = 'principals/users/alice';

	private CalDavBackend&MockObject $backend;

	protected function setUp(): void {
		parent::setUp();

		$this->backend = $this->createMock(CalDavBackend::class);
	}

	public function testNameIsAppGenerated(): void {
		$this->assertSame('app-generated--circles--team1', $this->calendar(true)->getName());
	}

	public function testOwnerIsTheMember(): void {
		$this->assertSame(self::PRINCIPAL, $this->calendar(true)->getOwner());
	}

	public function testIsNotSharedSoSchedulingUsesTheMember(): void {
		$this->assertFalse($this->calendar(true)->isShared());
	}

	public function testAclForWriter(): void {
		$this->assertSame(
			['{DAV:}read', '{DAV:}write', '{DAV:}write-properties'],
			array_column($this->calendar(true)->getACL(), 'privilege'),
		);
		$this->assertSame(
			[self::PRINCIPAL],
			array_values(array_unique(array_column($this->calendar(true)->getACL(), 'principal'))),
		);
	}

	public function testAclForReader(): void {
		$this->assertSame(
			['{DAV:}read', '{DAV:}write-properties'],
			array_column($this->calendar(false)->getACL(), 'privilege'),
		);
		$this->assertSame(['{DAV:}read'], array_column($this->calendar(false)->getChildACL(), 'privilege'));
	}

	public function testDeleteIsForbidden(): void {
		$this->backend->expects($this->never())->method('deleteCalendar');
		$this->expectException(Forbidden::class);

		$this->calendar(true)->delete();
	}

	public function testPropertiesHideTeamOwner(): void {
		$properties = $this->calendar(true, [
			'{DAV:}displayname' => 'Design',
			'{http://owncloud.org/ns}owner-principal' => 'principals/circles/team1',
			'{http://nextcloud.com/ns}owner-displayname' => 'Design',
			'{http://apple.com/ns/ical/}calendar-color' => null,
		])->getProperties([]);

		$this->assertSame(['{DAV:}displayname' => 'Design'], $properties);
	}

	public function testPropPatchLeavesPropertiesToPerUserStorage(): void {
		$propPatch = new PropPatch(['{DAV:}displayname' => 'Mine']);

		$this->calendar(true)->propPatch($propPatch);

		$this->assertSame(['{DAV:}displayname'], $propPatch->getRemainingMutations());
	}

	public function testCalendarQueryDelegatesToBackend(): void {
		$filters = ['comp-filters' => []];
		$this->backend->expects($this->once())
			->method('calendarQuery')
			->with(7, $filters)
			->willReturn(['a.ics']);

		$this->assertSame(['a.ics'], $this->calendar(true)->calendarQuery($filters));
	}

	public function testGetChildThrowsWhenMissing(): void {
		$this->backend->method('getCalendarObject')->with(7, 'a.ics')->willReturn(null);
		$this->expectException(NotFound::class);

		$this->calendar(true)->getChild('a.ics');
	}

	public function testGetChildReturnsObject(): void {
		$this->backend->method('getCalendarObject')->with(7, 'a.ics')->willReturn(['uri' => 'a.ics']);

		$child = $this->calendar(true)->getChild('a.ics');

		$this->assertInstanceOf(TeamCalendarObject::class, $child);
		$this->assertSame('a.ics', $child->getName());
	}

	public function testGetChildrenAndMultipleChildren(): void {
		$this->backend->method('getCalendarObjects')->with(7)->willReturn([['uri' => 'a.ics'], ['uri' => 'b.ics']]);
		$this->backend->method('getMultipleCalendarObjects')->with(7, ['b.ics'])->willReturn([['uri' => 'b.ics']]);
		$calendar = $this->calendar(true);

		$this->assertSame(['a.ics', 'b.ics'], array_map(static fn (TeamCalendarObject $o): string => $o->getName(), $calendar->getChildren()));
		$this->assertSame(['b.ics'], array_map(static fn (TeamCalendarObject $o): string => $o->getName(), $calendar->getMultipleChildren(['b.ics'])));
	}

	public function testChildExists(): void {
		$this->backend->method('getCalendarObject')->willReturnMap([
			[7, 'a.ics', CalDavBackend::CALENDAR_TYPE_CALENDAR, ['uri' => 'a.ics']],
			[7, 'b.ics', CalDavBackend::CALENDAR_TYPE_CALENDAR, null],
		]);
		$calendar = $this->calendar(true);

		$this->assertTrue($calendar->childExists('a.ics'));
		$this->assertFalse($calendar->childExists('b.ics'));
	}

	public function testCreateFileForWriterReadsStream(): void {
		$stream = fopen('php://memory', 'r+');
		fwrite($stream, 'BEGIN:VCALENDAR');
		rewind($stream);
		$this->backend->expects($this->once())
			->method('createCalendarObject')
			->with(7, 'a.ics', 'BEGIN:VCALENDAR')
			->willReturn('"etag"');

		$this->assertSame('"etag"', $this->calendar(true)->createFile('a.ics', $stream));
	}

	public function testCreateFileForbiddenForReader(): void {
		$this->backend->expects($this->never())->method('createCalendarObject');
		$this->expectException(Forbidden::class);

		$this->calendar(false)->createFile('a.ics', 'BEGIN:VCALENDAR');
	}

	public function testUpdateObjectForbiddenForReader(): void {
		$this->backend->expects($this->never())->method('updateCalendarObject');
		$this->expectException(Forbidden::class);

		$this->calendar(false)->updateObject('a.ics', 'BEGIN:VCALENDAR');
	}

	public function testDeleteObjectForbiddenForReader(): void {
		$this->backend->expects($this->never())->method('deleteCalendarObject');
		$this->expectException(Forbidden::class);

		$this->calendar(false)->deleteObject('a.ics');
	}

	public function testUpdateAndDeleteObjectForWriter(): void {
		$this->backend->expects($this->once())
			->method('updateCalendarObject')
			->with(7, 'a.ics', 'BEGIN:VCALENDAR')
			->willReturn('"etag"');
		$this->backend->expects($this->once())
			->method('deleteCalendarObject')
			->with(7, 'a.ics');
		$calendar = $this->calendar(true);

		$this->assertSame('"etag"', $calendar->updateObject('a.ics', 'BEGIN:VCALENDAR'));
		$calendar->deleteObject('a.ics');
	}

	public function testSyncTokenFromCalendarInfo(): void {
		$this->assertSame('5', $this->calendar(true, ['{http://sabredav.org/ns}sync-token' => 5])->getSyncToken());
		$this->assertNull($this->calendar(true)->getSyncToken());
	}

	public function testGetChangesDelegatesToBackend(): void {
		$changes = ['syncToken' => 6, 'added' => [], 'modified' => [], 'deleted' => []];
		$this->backend->expects($this->once())
			->method('getChangesForCalendar')
			->with(7, '5', 1, 10)
			->willReturn($changes);

		$this->assertSame($changes, $this->calendar(true)->getChanges('5', 1, 10));
	}

	public function testGetChangesRejectsLimitOnInitialSync(): void {
		$this->expectException(UnsupportedLimitOnInitialSyncException::class);

		$this->calendar(true)->getChanges(null, 1, 10);
	}

	private function calendar(bool $canWrite, array $properties = []): TeamCalendar {
		return new TeamCalendar($this->backend, ['id' => '7'] + $properties, self::PRINCIPAL, 'team1', $canWrite);
	}
}
