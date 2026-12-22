<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Listeners;

use OCA\Circles\Db\ShareWrapperRequest;
use OCA\Circles\Service\ShareWrapperService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use Psr\Log\LoggerInterface;

/**
 * Event listener for file/folder operations to invalidate team share cache
 *
 * Creations are handled through the NodeWrittenEvent that always follows a NodeCreatedEvent.
 *
 * @template-implements IEventListener<NodeDeletedEvent|NodeRenamedEvent|NodeWrittenEvent>
 */
class NodeEventListener implements IEventListener {
	public function __construct(
		private readonly ShareWrapperService $shareWrapperService,
		private readonly ShareWrapperRequest $shareWrapperRequest,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof NodeDeletedEvent
			|| $event instanceof NodeRenamedEvent
			|| $event instanceof NodeWrittenEvent)) {
			return;
		}

		try {
			/** @var Node $node */
			$node = $event instanceof NodeRenamedEvent ? $event->getTarget() : $event->getNode();
			$this->invalidateCacheForNode($node);
		} catch (NotFoundException|NotPermittedException $e) {
			$this->logger->error('Failed to process node event: ' . $e->getMessage());
		}
	}

	/**
	 * Invalidate cache for a node and all its parent folders
	 * This ensures cache is cleared when files in team-shared folders are modified
	 */
	private function invalidateCacheForNode(Node $node): void {
		$fileIds = [$node->getId() => true];

		// Check parent folders (file might be inside a shared folder)
		try {
			$current = $node;
			while ($this->hasShareableParent($current)) {
				$parent = $current->getParent();

				// Detect infinite loop: if we've already visited this node ID, stop
				if (isset($fileIds[$parent->getId()])) {
					$this->logger->debug('Detected cycle in folder hierarchy at node ' . $parent->getId());
					break;
				}

				$fileIds[$parent->getId()] = true;
				$current = $parent;
			}
		} catch (NotFoundException|NotPermittedException $e) {
			$this->logger->debug('Stopped parent traversal: ' . $e->getMessage());
		}

		$affectedCircles = [];
		try {
			foreach ($this->shareWrapperRequest->getSharesByFileIds(array_keys($fileIds), false, true) as $share) {
				$affectedCircles[$share->getSharedWith()] = true;
			}
		} catch (\Exception $e) {
			$this->logger->error('Failed to get shares for node ' . $node->getId() . ': ' . $e->getMessage());
			return;
		}

		// Invalidate cache for all affected circles
		if ($affectedCircles !== []) {
			foreach (array_keys($affectedCircles) as $circleId) {
				$this->shareWrapperService->clearCacheForCircle($circleId);
			}

			$this->logger->debug(
				'Invalidated cache for node ' . $node->getId()
				. ' affecting ' . count($affectedCircles) . ' circle(s), '
				. 'traversed ' . count($fileIds) . ' level(s)'
			);
		}
	}

	/**
	 * Whether the parent of the node can be shared: a user's files folder and the folders above it cannot
	 */
	private function hasShareableParent(Node $node): bool {
		return preg_match('#^/[^/]+/files/[^/]+/#', $node->getPath()) === 1;
	}
}
