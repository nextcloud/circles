<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Unit\Listeners;

use OCA\Circles\Db\ShareWrapperRequest;
use OCA\Circles\Listeners\NodeEventListener;
use OCA\Circles\Model\ShareWrapper;
use OCA\Circles\Service\ShareWrapperService;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;
use OCP\Files\Folder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class NodeEventListenerTest extends TestCase {
	private ShareWrapperService&MockObject $shareWrapperService;
	private ShareWrapperRequest&MockObject $shareWrapperRequest;
	private NodeEventListener $listener;

	protected function setUp(): void {
		parent::setUp();

		$this->shareWrapperService = $this->createMock(ShareWrapperService::class);
		$this->shareWrapperRequest = $this->createMock(ShareWrapperRequest::class);
		$this->listener = new NodeEventListener(
			$this->shareWrapperService,
			$this->shareWrapperRequest,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function mockNode(string $class, int $id, string $path): (File&MockObject)|(Folder&MockObject) {
		$node = $this->createMock($class);
		$node->method('getId')->willReturn($id);
		$node->method('getPath')->willReturn($path);
		return $node;
	}

	public function testChecksParentsBelowUserFilesFolderInOneQuery(): void {
		$topFolder = $this->mockNode(Folder::class, 1, '/alice/files/a');
		$topFolder->expects($this->never())->method('getParent');
		$folder = $this->mockNode(Folder::class, 2, '/alice/files/a/b');
		$folder->method('getParent')->willReturn($topFolder);
		$file = $this->mockNode(File::class, 3, '/alice/files/a/b/f.txt');
		$file->method('getParent')->willReturn($folder);

		$share = $this->createMock(ShareWrapper::class);
		$share->method('getSharedWith')->willReturn('circle1');
		$this->shareWrapperRequest->expects($this->once())
			->method('getSharesByFileIds')
			->with([3, 2, 1], false, true)
			->willReturn([$share, $share]);
		$this->shareWrapperService->expects($this->once())
			->method('clearCacheForCircle')
			->with('circle1');

		$this->listener->handle(new NodeWrittenEvent($file));
	}

	public function testFileInUserFilesFolderChecksNoParent(): void {
		$file = $this->mockNode(File::class, 5, '/alice/files/f.txt');
		$file->expects($this->never())->method('getParent');

		$this->shareWrapperRequest->expects($this->once())
			->method('getSharesByFileIds')
			->with([5], false, true)
			->willReturn([]);
		$this->shareWrapperService->expects($this->never())
			->method('clearCacheForCircle');

		$this->listener->handle(new NodeWrittenEvent($file));
	}

	public function testIgnoresCreatedEvent(): void {
		$this->shareWrapperRequest->expects($this->never())
			->method('getSharesByFileIds');
		$this->shareWrapperRequest->expects($this->never())
			->method('getSharesByFileId');

		$this->listener->handle(new NodeCreatedEvent($this->mockNode(File::class, 5, '/alice/files/f.txt')));
	}
}
