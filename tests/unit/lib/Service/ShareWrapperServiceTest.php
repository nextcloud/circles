<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Unit\Service;

use OC\Memcache\ArrayCache;
use OCA\Circles\Db\ShareWrapperRequest;
use OCA\Circles\Model\FederatedUser;
use OCA\Circles\Model\FileCacheWrapper;
use OCA\Circles\Model\Probes\CircleProbe;
use OCA\Circles\Model\ShareWrapper;
use OCA\Circles\Service\ShareWrapperService;
use OCP\ICacheFactory;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ShareWrapperServiceTest extends TestCase {
	private ShareWrapperRequest&MockObject $shareWrapperRequest;
	private ShareWrapperService $service;
	/** @var list<string> single ids of the lookups that reached the database */
	private array $queried = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn(new ArrayCache());

		$this->shareWrapperRequest = $this->createMock(ShareWrapperRequest::class);
		$this->shareWrapperRequest->method('getSharedWithByPath')
			->willReturnCallback(function (FederatedUser $federatedUser): array {
				$this->queried[] = $federatedUser->getSingleId();
				return [];
			});

		$this->service = new ShareWrapperService(
			$cacheFactory,
			$this->shareWrapperRequest,
		);
	}

	private function lookUp(string $singleId): void {
		$federatedUser = new FederatedUser();
		$federatedUser->setSingleId($singleId);
		$this->service->getSharedWithByPath($federatedUser, '/folder', false, new CircleProbe());
	}

	public function testLookupsAreCached(): void {
		$this->lookUp('alice');
		$this->lookUp('alice');

		$this->assertSame(['alice'], $this->queried);
	}

	public function testSaveInvalidatesCachedLookups(): void {
		$share = $this->createMock(IShare::class);
		$share->method('getSharedWith')->willReturn('circle');

		$this->lookUp('alice');
		$this->lookUp('bob');
		$this->service->save($share);
		$this->lookUp('alice');
		$this->lookUp('bob');

		$this->assertSame(['alice', 'bob', 'alice', 'bob'], $this->queried);
	}

	public function testDeleteInvalidatesCachedLookups(): void {
		$shareWrapper = new ShareWrapper();
		$shareWrapper->setId('42');
		$shareWrapper->setSharedWith('circle');

		$this->lookUp('alice');
		$this->service->delete($shareWrapper);
		$this->lookUp('alice');

		$this->assertSame(['alice', 'alice'], $this->queried);
	}

	public function testClearCacheListInvalidatesOnlyListedUsers(): void {
		$this->lookUp('alice');
		$this->lookUp('bob');
		$this->service->clearCacheList(['alice']);
		$this->lookUp('alice');
		$this->lookUp('bob');

		$this->assertSame(['alice', 'bob', 'alice'], $this->queried);
	}

	public function testInvalidationDoesNotScanTheCache(): void {
		$cache = new class extends ArrayCache {
			#[\Override]
			public function clear($prefix = '') {
				throw new \LogicException('Clearing by prefix scans the whole distributed cache');
			}
		};
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);
		$service = new ShareWrapperService($cacheFactory, $this->shareWrapperRequest);
		$shareWrapper = new ShareWrapper();
		$shareWrapper->setId('42');
		$shareWrapper->setSharedWith('circle');

		$service->delete($shareWrapper);
		$service->clearCacheList(['alice']);
		$service->clearCacheForCircle('circle');

		$this->addToAssertionCount(1);
	}

	public function testFilterAccessibleSharesKeepsFileCache(): void {
		$fileCache = new FileCacheWrapper();
		$fileCache->setId(42)
			->setStorage('home::alice')
			->setPath('files/team-share');
		$this->shareWrapperRequest->method('getFileCaches')->with([42])->willReturn([42 => $fileCache]);

		$shareWrapper = new ShareWrapper();
		$shareWrapper->setFileSource(42);

		$shares = $this->service->filterAccessibleShares([$shareWrapper]);

		$this->assertSame([$shareWrapper], $shares);
		$this->assertSame($fileCache, $shares[0]->getFileCache());
	}
}
