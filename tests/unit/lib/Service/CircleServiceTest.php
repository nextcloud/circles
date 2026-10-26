<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Service;

use OCA\Circles\Db\CircleRequest;
use OCA\Circles\Db\MemberRequest;
use OCA\Circles\Exceptions\CircleNotFoundException;
use OCA\Circles\Exceptions\InitiatorNotFoundException;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\FederatedUser;
use OCA\Circles\Model\Member;
use OCA\Circles\Service\CircleService;
use OCA\Circles\Service\ConfigService;
use OCA\Circles\Service\FederatedEventService;
use OCA\Circles\Service\FederatedUserService;
use OCA\Circles\Service\MemberService;
use OCA\Circles\Service\PermissionService;
use OCA\Circles\Service\RemoteStreamService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\ICacheFactory;
use OCP\IL10N;
use OCP\Security\IHasher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class CircleServiceTest extends TestCase {
	protected CircleService $circleService;
	protected ConfigService&MockObject $configService;
	protected MemberRequest&MockObject $memberRequest;
	private CircleRequest&MockObject $circleRequest;
	private FederatedUserService&MockObject $federatedUserService;
	private FederatedUser&MockObject $initiator;

	protected function setUp(): void {
		parent::setUp();

		$this->configService = $this->createMock(ConfigService::class);
		$this->memberRequest = $this->createMock(MemberRequest::class);
		$this->circleRequest = $this->createMock(CircleRequest::class);
		$this->federatedUserService = $this->createMock(FederatedUserService::class);
		$this->initiator = $this->createMock(FederatedUser::class);
		$this->federatedUserService->method('getCurrentEntity')->willReturn($this->initiator);

		$this->circleService = new CircleService(
			$this->createMock(IL10N::class),
			$this->createMock(IHasher::class),
			$this->createMock(ICacheFactory::class),
			$this->circleRequest,
			$this->memberRequest,
			$this->createMock(RemoteStreamService::class),
			$this->federatedUserService,
			$this->createMock(FederatedEventService::class),
			$this->createMock(MemberService::class),
			$this->createMock(PermissionService::class),
			$this->configService,
			$this->createMock(IEventDispatcher::class),
		);
	}

	private function circleFullDataProvider(): array {
		return [
			[-1, -1, [$this->createMock(Member::class)], false],
			[0, -1, [$this->createMock(Member::class)], true],
			[1, -1, [$this->createMock(Member::class)], true],
			[2, -1, [$this->createMock(Member::class)], false],
			[-1, 0, [$this->createMock(Member::class)], true],
			[-1, 1, [$this->createMock(Member::class)], true],
			[-1, 2, [$this->createMock(Member::class)], false],
			[0, 2, [$this->createMock(Member::class)], true],
			[1, 2, [$this->createMock(Member::class)], true],
			[2, 0, [$this->createMock(Member::class)], true],
			[2, 1, [$this->createMock(Member::class)], true],
			[2, 2, [$this->createMock(Member::class)], false],
		];
	}

	/**
	 * @dataProvider circleFullDataProvider
	 */
	public function testIsCircleFull(int $instanceLimit, int $circleLimit, array $members, bool $expectResult) {
		$circle = $this->createMock(Circle::class);
		$circle->method('getSettings')->willReturn(['members_limit' => $circleLimit]);

		$this->memberRequest->method('getMembers')->willReturn($members);

		$this->configService->method('getAppValueInt')->willReturn($instanceLimit);

		$this->assertSame($this->circleService->isCircleFull($circle), $expectResult);
	}

	#[DataProvider('pinnedResourceSettings')]
	public function testPinnedResourceLookupMatchesCanonicalNavigationOnly(array $settings, bool $expected): void {
		$this->federatedUserService->expects($this->once())->method('mustHaveCurrentUser');
		$this->circleRequest->expects($this->once())->method('getCircle')
			->with('team', $this->initiator, null)->willReturn((new Circle())->setSettings($settings));

		$this->assertSame($expected, $this->circleService->isResourceInTeamNavigation('team', 'deck', '7'));
	}

	public static function pinnedResourceSettings(): array {
		return [
			'pinned' => [['teamsNavigation' => '["home","deck-7"]'], true],
			'other-resource' => [['teamsNavigation' => '["deck-70"]'], false],
			'other-provider' => [['teamsNavigation' => '["other-7"]'], false],
			'legacy' => [['teamsTabOrder' => '["deck-7"]'], false],
			'truncated' => [['teamsNavigation' => json_encode([...array_map(static fn (int $id): string => 'other-' . $id, range(1, 100)), 'deck-7'], JSON_THROW_ON_ERROR)], false],
			'invalid-order' => [['teamsNavigation' => '{'], false],
			'no-settings' => [[], false],
		];
	}

	public function testPinnedResourceLookupHandlesEscapedResourceIds(): void {
		$resourceId = 'a%"\\ä' . str_repeat('x', 65) . "\n\0";
		$circle = (new Circle())->setSettings(['teamsNavigation' => json_encode(['deck-' . $resourceId], JSON_THROW_ON_ERROR)]);
		$this->circleRequest->method('getCircle')->willReturn($circle);
		$this->assertTrue($this->circleService->isResourceInTeamNavigation('team', 'deck', $resourceId));
	}

	public function testPinnedResourceLookupReturnsFalseForMissingTeam(): void {
		$this->circleRequest->method('getCircle')->willThrowException(new CircleNotFoundException());
		$this->assertFalse($this->circleService->isResourceInTeamNavigation('missing', 'deck', '7'));
	}

	public function testPinnedResourceLookupPropagatesOtherErrors(): void {
		$this->circleRequest->method('getCircle')->willThrowException(new \RuntimeException('Database error'));
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Database error');
		$this->circleService->isResourceInTeamNavigation('team', 'deck', '7');
	}

	#[DataProvider('invalidPinnedResourceIds')]
	public function testPinnedResourceLookupRejectsInvalidIds(string $providerId, string $resourceId): void {
		$this->circleRequest->expects($this->never())->method('getCircle');
		$this->expectException(\InvalidArgumentException::class);
		$this->circleService->isResourceInTeamNavigation('team', $providerId, $resourceId);
	}

	public static function invalidPinnedResourceIds(): array {
		return [
			'empty provider' => ['', '7'],
			'empty resource' => ['deck', ''],
		];
	}

	public function testPinnedResourceLookupRequiresAnInitiator(): void {
		$this->federatedUserService->expects($this->once())->method('mustHaveCurrentUser')
			->willThrowException(new InitiatorNotFoundException());
		$this->circleRequest->expects($this->never())->method('getCircle');
		$this->expectException(InitiatorNotFoundException::class);
		$this->circleService->isResourceInTeamNavigation('team', 'deck', '7');
	}
}
