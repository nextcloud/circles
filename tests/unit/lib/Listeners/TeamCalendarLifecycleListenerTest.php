<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Unit\Listeners;

use OCA\Circles\Events\CircleCreatedEvent;
use OCA\Circles\Events\DestroyingCircleEvent;
use OCA\Circles\Listeners\TeamCalendarLifecycleListener;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\Federated\FederatedEvent;
use OCA\Circles\Service\TeamCalendarService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TeamCalendarLifecycleListenerTest extends TestCase {
	private TeamCalendarLifecycleListener $listener;
	private TeamCalendarService&MockObject $service;
	private LoggerInterface&MockObject $logger;
	private Circle&MockObject $circle;

	protected function setUp(): void {
		parent::setUp();

		$this->service = $this->createMock(TeamCalendarService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->circle = $this->createMock(Circle::class);
		$this->circle->method('getSingleId')->willReturn('team1');

		$this->listener = new TeamCalendarLifecycleListener($this->service, $this->logger);
	}

	public function testDeletesCalendarWhenTeamIsDestroyed(): void {
		$this->service->expects($this->once())->method('deleteCalendar')->with('team1');

		$this->listener->handle(new DestroyingCircleEvent($this->federatedEvent()));
	}

	public function testDeleteFailureIsLogged(): void {
		$this->service->method('deleteCalendar')->willThrowException(new \RuntimeException('boom'));
		$this->logger->expects($this->once())->method('error');

		$this->listener->handle(new DestroyingCircleEvent($this->federatedEvent()));
	}

	public function testDoesNotCreateCalendarWhenTeamIsCreated(): void {
		$this->service->expects($this->never())->method('createCalendar');
		$this->service->expects($this->never())->method('deleteCalendar');

		$this->listener->handle(new CircleCreatedEvent($this->federatedEvent(), []));
	}

	private function federatedEvent(): FederatedEvent {
		$federatedEvent = new FederatedEvent();
		$federatedEvent->setCircle($this->circle);

		return $federatedEvent;
	}
}
