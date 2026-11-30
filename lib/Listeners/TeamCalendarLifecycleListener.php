<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Listeners;

use OCA\Circles\Events\DestroyingCircleEvent;
use OCA\Circles\Service\TeamCalendarService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Removes the team calendar together with its team.
 *
 * @template-implements IEventListener<DestroyingCircleEvent>
 */
class TeamCalendarLifecycleListener implements IEventListener {
	public function __construct(
		private readonly TeamCalendarService $teamCalendarService,
		private readonly LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof DestroyingCircleEvent) {
			return;
		}

		$circleId = $event->getCircle()->getSingleId();
		try {
			$this->teamCalendarService->deleteCalendar($circleId);
		} catch (\Throwable $e) {
			$this->logger->error('Failed to delete team calendar', ['teamId' => $circleId, 'exception' => $e]);
		}
	}
}
