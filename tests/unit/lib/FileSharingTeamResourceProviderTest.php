<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Unit;

use OCA\Circles\CirclesManager;
use OCA\Circles\FileSharingTeamResourceProvider;
use OCA\Circles\Model\FederatedUser;
use OCA\Circles\Model\FileCacheWrapper;
use OCA\Circles\Model\ShareWrapper;
use OCA\Circles\Service\FederatedUserService;
use OCA\Circles\Service\ShareWrapperService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class FileSharingTeamResourceProviderTest extends TestCase {
	private ShareWrapperService&MockObject $shareWrapperService;
	private IUserSession&MockObject $userSession;
	private FileSharingTeamResourceProvider $provider;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->shareWrapperService = $this->createMock(ShareWrapperService::class);
		$this->shareWrapperService->method('filterAccessibleShares')->willReturnArgument(0);

		$this->userSession = $this->createMock(IUserSession::class);

		$federatedUserService = $this->createMock(FederatedUserService::class);
		$federatedUserService->method('getLocalFederatedUser')
			->willReturnCallback(fn (string $userId): FederatedUser => (new FederatedUser())->setSingleId('single-' . $userId));

		$this->provider = new FileSharingTeamResourceProvider(
			$this->createMock(IL10N::class),
			$this->createMock(CirclesManager::class),
			$this->shareWrapperService,
			$this->createMock(IURLGenerator::class),
			$this->userSession,
			$federatedUserService,
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testOwnerSeesCurrentName(): void {
		$this->loginAs('alice');
		$share = $this->createShare('/team-share', 'home::alice', 'files/team-share-renamed');

		$this->assertSame(['team-share-renamed'], $this->getLabels([$share]));
	}

	public function testOwnerOutsideHomeStorageSeesShareTarget(): void {
		$this->loginAs('alice');
		$share = $this->createShare('/external', 'local::/mnt/external/', '');

		$this->assertSame(['external'], $this->getLabels([$share]));
	}

	public function testMemberSeesShareTarget(): void {
		$this->loginAs('bob');
		$share = $this->createShare('/team-share', 'home::alice', 'files/team-share-renamed');

		$this->assertSame(['team-share'], $this->getLabels([$share]));
	}

	public function testMemberSeesChildShareTarget(): void {
		$this->loginAs('bob');
		$share = $this->createShare('/team-share', 'home::alice', 'files/team-share-renamed');
		$this->shareWrapperService->method('getChildFileTargets')
			->with('single-bob', [1])
			->willReturn([1 => '/team-share-bob']);

		$this->assertSame(['team-share-bob'], $this->getLabels([$share]));
	}

	public function testNoSessionSeesShareTarget(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$share = $this->createShare('/team-share', 'home::alice', 'files/team-share-renamed');
		$this->shareWrapperService->expects($this->never())->method('getChildFileTargets');

		$this->assertSame(['team-share'], $this->getLabels([$share]));
	}

	private function loginAs(string $userId): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($userId);
		$this->userSession->method('getUser')->willReturn($user);
	}

	private function createShare(string $fileTarget, string $storage, string $path): ShareWrapper {
		$fileCache = new FileCacheWrapper();
		$fileCache->setId(42)
			->setStorage($storage)
			->setPath($path);

		$share = new ShareWrapper();
		$share->setId('1')
			->setItemType('folder')
			->setFileSource(42)
			->setFileTarget($fileTarget)
			->setShareOwner('alice')
			->setFileCache($fileCache);

		return $share;
	}

	/**
	 * @param ShareWrapper[] $shares
	 * @return string[]
	 */
	private function getLabels(array $shares): array {
		$this->shareWrapperService->method('getSharesToCircle')->willReturn($shares);

		return array_map(fn ($resource) => $resource->getLabel(), $this->provider->getSharedWith('team'));
	}
}
