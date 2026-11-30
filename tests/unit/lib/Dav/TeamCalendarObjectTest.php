<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Unit\Dav;

use OCA\Circles\Dav\TeamCalendar;
use OCA\Circles\Dav\TeamCalendarObject;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;

class TeamCalendarObjectTest extends TestCase {
	private TeamCalendar&MockObject $calendar;

	protected function setUp(): void {
		parent::setUp();

		$this->calendar = $this->createMock(TeamCalendar::class);
	}

	public function testAccessIsInheritedFromCalendar(): void {
		$acl = [['privilege' => '{DAV:}read', 'principal' => 'principals/users/alice', 'protected' => true]];
		$this->calendar->method('getChildACL')->willReturn($acl);
		$this->calendar->method('getOwner')->willReturn('principals/users/alice');
		$object = new TeamCalendarObject($this->calendar, ['uri' => 'a.ics']);

		$this->assertSame($acl, $object->getACL());
		$this->assertSame('principals/users/alice', $object->getOwner());
	}

	public function testGetReturnsLoadedData(): void {
		$this->calendar->expects($this->never())->method('getObjectData');
		$object = new TeamCalendarObject($this->calendar, ['uri' => 'a.ics', 'calendardata' => 'BEGIN:VCALENDAR']);

		$this->assertSame('BEGIN:VCALENDAR', $object->get());
	}

	public function testGetLoadsMissingData(): void {
		$this->calendar->expects($this->once())
			->method('getObjectData')
			->with('a.ics')
			->willReturn(['uri' => 'a.ics', 'calendardata' => 'BEGIN:VCALENDAR']);
		$object = new TeamCalendarObject($this->calendar, ['uri' => 'a.ics']);

		$this->assertSame('BEGIN:VCALENDAR', $object->get());
		$this->assertSame('BEGIN:VCALENDAR', $object->get());
	}

	public function testGetThrowsWhenObjectVanished(): void {
		$this->calendar->method('getObjectData')->willReturn(null);
		$this->expectException(NotFound::class);

		(new TeamCalendarObject($this->calendar, ['uri' => 'a.ics']))->get();
	}

	public function testPutAndDeleteDelegateToCalendar(): void {
		$this->calendar->expects($this->once())
			->method('updateObject')
			->with('a.ics', 'BEGIN:VCALENDAR')
			->willReturn('"etag"');
		$this->calendar->expects($this->once())
			->method('deleteObject')
			->with('a.ics');
		$object = new TeamCalendarObject($this->calendar, ['uri' => 'a.ics']);

		$this->assertSame('"etag"', $object->put('BEGIN:VCALENDAR'));
		$object->delete();
	}

	public function testMetadata(): void {
		$object = new TeamCalendarObject($this->calendar, [
			'uri' => 'a.ics',
			'etag' => '"abc"',
			'size' => '42',
			'lastmodified' => '1700000000',
			'component' => 'vevent',
		]);

		$this->assertSame('text/calendar; charset=utf-8; component=vevent', $object->getContentType());
		$this->assertSame('"abc"', $object->getETag());
		$this->assertSame(42, $object->getSize());
		$this->assertSame(1700000000, $object->getLastModified());
	}

	public function testRenameIsForbidden(): void {
		$this->expectException(Forbidden::class);

		(new TeamCalendarObject($this->calendar, ['uri' => 'a.ics']))->setName('b.ics');
	}
}
