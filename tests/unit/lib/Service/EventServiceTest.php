<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Service;

use OCA\Circles\Events\CircleDestroyedEvent;
use OCA\Circles\FederatedItems\CircleDestroy;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\Federated\FederatedEvent;
use OCA\Circles\Service\ActivityService;
use OCA\Circles\Service\EventService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Teams\Events\TeamDeletedEvent;
use PHPUnit\Framework\TestCase;

final class EventServiceTest extends TestCase {
	public function testCircleDestroyedDispatchesPublicTeamDeletedEvent(): void {
		$circle = new Circle();
		$circle->setSingleId('team1');
		$federatedEvent = new FederatedEvent(CircleDestroy::class);
		$federatedEvent->setCircle($circle);

		/** @var list<Event> $dispatched */
		$dispatched = [];
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(function (Event $event) use (&$dispatched): void {
			$dispatched[] = $event;
		});

		$service = new EventService($dispatcher, $this->createMock(ActivityService::class));
		$service->circleDestroyed($federatedEvent, []);

		$this->assertCount(2, $dispatched);
		$this->assertInstanceOf(CircleDestroyedEvent::class, $dispatched[0]);
		$this->assertInstanceOf(TeamDeletedEvent::class, $dispatched[1]);
		$this->assertSame('team1', $dispatched[1]->getTeamId());
	}
}
