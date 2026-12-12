<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Unit\Service;

use OCA\Circles\ConfigLexicon;
use OCA\Circles\Db\CircleRequest;
use OCA\Circles\Db\MembershipRequest;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\Member;
use OCA\Circles\Model\Membership;
use OCA\Circles\Service\TeamFolderPolicy;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Teams\ITeamFolderPoolProvider;
use OCP\Teams\ITeamManager;
use OCP\Teams\Team;
use OCP\Teams\TeamFolderStoragePool;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TeamFolderPolicyTest extends TestCase {
	private TeamFolderPolicy $service;
	private IAppConfig&MockObject $appConfig;
	private MembershipRequest&MockObject $membershipRequest;
	private CircleRequest&MockObject $circleRequest;
	private IGroupManager&MockObject $groupManager;
	private IUserManager&MockObject $userManager;
	private ITeamManager&MockObject $teamManager;

	protected function setUp(): void {
		parent::setUp();

		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->membershipRequest = $this->createMock(MembershipRequest::class);
		$this->circleRequest = $this->createMock(CircleRequest::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->teamManager = $this->createMock(ITeamManager::class);
		$this->appConfig->method('getAppValueBool')
			->with(ConfigLexicon::TEAM_FOLDER_AUTO_CREATE, true)
			->willReturn(true);

		$this->service = new TeamFolderPolicy(
			$this->appConfig,
			$this->membershipRequest,
			$this->circleRequest,
			$this->groupManager,
			$this->userManager,
			$this->teamManager,
		);
	}

	public function testShouldCreateTeamFolderSkipsForPersonalCircle(): void {
		$circle = $this->createCircle(Circle::CFG_PERSONAL);

		$this->assertFalse($this->service->shouldCreateTeamFolder($circle));
	}

	public function testShouldCreateTeamFolderSkipsForHiddenCircle(): void {
		$circle = $this->createCircle(Circle::CFG_HIDDEN);

		$this->assertFalse($this->service->shouldCreateTeamFolder($circle));
	}

	public function testShouldCreateTeamFolderSkipsForSystemCircle(): void {
		$circle = $this->createCircle(Circle::CFG_SYSTEM);

		$this->assertFalse($this->service->shouldCreateTeamFolder($circle));
	}

	public function testShouldCreateTeamFolderSkipsForBackendCircle(): void {
		$circle = $this->createCircle(Circle::CFG_BACKEND);

		$this->assertFalse($this->service->shouldCreateTeamFolder($circle));
	}

	public function testShouldCreateTeamFolderSkipsWhenAppConfigDisabled(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueBool')
			->with(ConfigLexicon::TEAM_FOLDER_AUTO_CREATE, true)
			->willReturn(false);
		$service = new TeamFolderPolicy(
			$appConfig,
			$this->membershipRequest,
			$this->circleRequest,
			$this->groupManager,
			$this->userManager,
			$this->teamManager,
		);

		$this->assertFalse($service->isTeamFolderProvisioningEnabled());
		$this->assertFalse($service->shouldCreateTeamFolder($this->createCircle()));
	}

	public function testShouldCreateTeamFolderEnabledWhenAppConfigTrue(): void {
		$this->assertTrue($this->service->isTeamFolderProvisioningEnabled());
		$this->assertTrue($this->service->shouldCreateTeamFolder($this->createCircle()));
	}

	public function testShouldCreateTeamFolderDefaultsToEnabledWhenUnset(): void {
		$this->assertTrue($this->service->isTeamFolderProvisioningEnabled());
		$this->assertTrue($this->service->shouldCreateTeamFolder($this->createCircle()));
	}

	public function testIsEligibleCircleIndependentOfProvisioningFlag(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueBool')
			->with(ConfigLexicon::TEAM_FOLDER_AUTO_CREATE, true)
			->willReturn(false);
		$service = new TeamFolderPolicy(
			$appConfig,
			$this->membershipRequest,
			$this->circleRequest,
			$this->groupManager,
			$this->userManager,
			$this->teamManager,
		);

		$this->assertTrue($service->isEligibleCircle($this->createCircle()));
		$this->assertFalse($service->isEligibleCircle($this->createCircle(Circle::CFG_PERSONAL)));
	}

	public function testGetDefaultQuotaUsesConfiguredValue(): void {
		$this->appConfig->method('getAppValueInt')
			->with(ConfigLexicon::TEAM_FOLDER_DEFAULT_QUOTA, ConfigLexicon::DEFAULT_QUOTA)
			->willReturn(1073741824);

		$this->assertSame(1073741824, $this->service->getDefaultQuota());
	}

	public function testGetTeamFolderQuotaReadsValidSetting(): void {
		$circle = (new Circle())->setSettings([Circle::SETTING_TEAM_FOLDER_QUOTA => 5368709120]);

		$this->assertSame(5368709120, $this->service->getTeamFolderQuota($circle));
	}

	public function testGetTeamFolderQuotaIgnoresMissingOrInvalidSetting(): void {
		$this->assertNull($this->service->getTeamFolderQuota((new Circle())->setSettings([])));
		$this->assertNull($this->service->getTeamFolderQuota(
			(new Circle())->setSettings([Circle::SETTING_TEAM_FOLDER_QUOTA => -1]),
		));
	}

	public function testSetTeamFolderQuotaPreservesOtherSettings(): void {
		$circle = (new Circle())->setSettings(['population' => 10]);
		$this->circleRequest->expects($this->once())
			->method('updateSettings')
			->with($this->callback(static fn (Circle $updated): bool => $updated->getSettings() === [
				'population' => 10,
				Circle::SETTING_TEAM_FOLDER_QUOTA => 2147483648,
			]));

		$this->service->setTeamFolderQuota($circle, 2147483648);
	}

	public function testRemoveTeamFolderQuotaPreservesOtherSettings(): void {
		$circle = (new Circle())->setSettings([
			'population' => 10,
			Circle::SETTING_TEAM_FOLDER_QUOTA => 2147483648,
		]);
		$this->circleRequest->expects($this->once())
			->method('updateSettings')
			->with($this->callback(static fn (Circle $updated): bool => $updated->getSettings() === ['population' => 10]));

		$this->service->removeTeamFolderQuota($circle);
	}

	public function testGetQuotaForCircleUsesDefaultWithoutMatchingTeam(): void {
		$this->configureDefaultQuota(ConfigLexicon::DEFAULT_QUOTA);
		$this->configureMemberships('alice', ['support']);
		$this->configureMembershipCircles(['support' => null]);

		$this->assertSame(ConfigLexicon::DEFAULT_QUOTA, $this->service->getQuotaForCircle($this->createCircleWithOwner('alice')));
	}

	public function testGetQuotaForCircleUsesMatchingGroupQuota(): void {
		$this->configureDefaultQuota(ConfigLexicon::DEFAULT_QUOTA);
		$this->configureGroupQuotas(['marketing' => 2147483648]);
		$this->configureUserGroups('alice', ['marketing']);
		$this->configureMemberships('alice', []);

		$this->assertSame(2147483648, $this->service->getQuotaForCircle($this->createCircleWithOwner('alice')));
	}

	public function testGetQuotaForCircleUsesHighestMatchingTeamOrGroupQuota(): void {
		$this->configureDefaultQuota(ConfigLexicon::DEFAULT_QUOTA);
		$this->configureGroupQuotas(['marketing' => 2147483648, 'engineering' => 5368709120]);
		$this->configureUserGroups('bob', ['marketing', 'engineering']);
		$this->configureMemberships('bob', ['support']);
		$this->configureMembershipCircles(['support' => 3221225472]);

		$this->assertSame(5368709120, $this->service->getQuotaForCircle($this->createCircleWithOwner('bob')));
	}

	public function testGetQuotaForCircleTreatsUnlimitedGroupQuotaAsHighest(): void {
		$this->configureDefaultQuota(ConfigLexicon::DEFAULT_QUOTA);
		$this->configureGroupQuotas(['marketing' => 2147483648, 'engineering' => 0]);
		$this->configureUserGroups('bob', ['marketing', 'engineering']);
		$this->configureMemberships('bob', []);

		$this->assertSame(0, $this->service->getQuotaForCircle($this->createCircleWithOwner('bob')));
	}

	public function testGetQuotaForCircleUsesHighestMatchingQuota(): void {
		$this->configureDefaultQuota(ConfigLexicon::DEFAULT_QUOTA);
		$this->configureMemberships('bob', ['marketing', 'engineering']);
		$this->configureMembershipCircles([
			'marketing' => 2147483648,
			'engineering' => 5368709120,
		]);

		$this->assertSame(5368709120, $this->service->getQuotaForCircle($this->createCircleWithOwner('bob')));
	}

	public function testGetQuotaForCircleUsesTeamOverrideWhenNoHigherQuotaMatches(): void {
		$this->configureMemberships('alice', []);
		$circle = (new Circle())->setSettings([Circle::SETTING_TEAM_FOLDER_QUOTA => 2147483648]);
		$circle->setOwner($this->createOwner('alice'));

		$this->assertSame(2147483648, $this->service->getQuotaForCircle($circle));
	}

	public function testGetQuotaForCircleTreatsUnlimitedAsHighestQuota(): void {
		$this->configureDefaultQuota(ConfigLexicon::DEFAULT_QUOTA);
		$this->configureMemberships('bob', ['marketing', 'engineering']);
		$this->configureMembershipCircles([
			'marketing' => 2147483648,
			'engineering' => 0,
		]);

		$this->assertSame(0, $this->service->getQuotaForCircle($this->createCircleWithOwner('bob')));
	}

	public function testGetQuotaForCircleUsesDefaultForRemoteOwner(): void {
		$this->configureDefaultQuota(ConfigLexicon::DEFAULT_QUOTA);
		$this->membershipRequest->expects($this->never())->method('getMemberships');

		$this->assertSame(ConfigLexicon::DEFAULT_QUOTA, $this->service->getQuotaForCircle($this->createCircleWithOwner('remote-user', false)));
	}

	public function testSetTeamFolderQuotaRejectsNegativeQuota(): void {
		$this->circleRequest->expects($this->never())->method('updateSettings');
		$this->expectException(\InvalidArgumentException::class);

		$this->service->setTeamFolderQuota(new Circle(), -1);
	}

	/** @param array<string, int|null> $quotas */
	private function configureMembershipCircles(array $quotas): void {
		$circles = [];
		foreach ($quotas as $teamId => $quota) {
			$settings = $quota === null ? [] : [Circle::SETTING_TEAM_FOLDER_QUOTA => $quota];
			$circles[$teamId] = (new Circle())->setSingleId($teamId)->setSettings($settings);
		}

		$this->circleRequest->method('getCircle')
			->willReturnCallback(static fn (string $teamId): Circle => $circles[$teamId]);
	}

	public function testSelectStoragePoolUsesLargestPoolNotHighestFolderQuota(): void {
		$this->configureUserGroups('alice', ['sales', 'engineering']);
		$this->configureGroupQuotas(['sales' => 300, 'engineering' => 100]);
		$this->membershipRequest->expects($this->never())->method('getMemberships');

		$this->assertSame(['groupId' => 'engineering', 'teamId' => null], $this->selectStoragePool('alice', [
			'sales' => 536870912000,
			'engineering' => 1099511627776,
			'management' => 2199023255552,
		]));
	}

	public function testSelectStoragePoolUsesUnlimitedPool(): void {
		$this->configureUserGroups('alice', ['sales', 'engineering']);
		$this->configureGroupQuotas(['sales' => 0, 'engineering' => 100]);

		$this->assertSame(['groupId' => 'engineering', 'teamId' => null], $this->selectStoragePool('alice', [
			'sales' => 536870912000,
			'engineering' => null,
		]));
	}

	public function testSelectStoragePoolBreaksTiesBySourceId(): void {
		$this->configureUserGroups('alice', ['sales', 'engineering']);

		foreach ([0, 1099511627776, null] as $limit) {
			$this->assertSame(['groupId' => 'engineering', 'teamId' => null], $this->selectStoragePool('alice', [
				'sales' => $limit,
				'engineering' => $limit,
			]));
		}
	}

	public function testSelectStoragePoolUsesDefaultWithoutMatchingGroup(): void {
		$this->configureUserGroups('alice', ['sales']);

		$this->assertSame(['groupId' => null, 'teamId' => null], $this->selectStoragePool('alice', ['engineering' => 1099511627776]));
	}

	public function testSelectStoragePoolUsesDefaultForMissingUser(): void {
		$this->groupManager->expects($this->never())->method('getUserGroupIds');

		$this->assertSame(['groupId' => null, 'teamId' => null], $this->selectStoragePool('deleted-user', ['engineering' => null]));
	}

	public function testSelectStoragePoolRejectsNegativeLimit(): void {
		$this->configureUserGroups('alice', ['engineering']);
		$this->expectException(\InvalidArgumentException::class);

		$this->selectStoragePool('alice', ['engineering' => -1]);
	}

	public function testMemberTeamWithLargestPoolFinancesNewFolder(): void {
		$this->configureUserGroups('alice', ['engineering']);
		$this->configureGroupQuotas(['engineering' => 100]);
		$this->teamManager->method('getTeamsForUser')->with('alice')->willReturn([new Team('support', 'Support', null)]);
		$circle = (new Circle())->setSingleId('support')->setSettings([Circle::SETTING_TEAM_FOLDER_QUOTA => 300])->setOwner($this->createOwner('alice'));
		$this->circleRequest->method('getCircle')->with('support')->willReturn($circle);
		$this->assertSame(['groupId' => null, 'teamId' => 'support'], $this->selectStoragePool('alice', ['engineering' => 1000], ['support' => 2000]));
	}

	public function testNonMemberTeamCannotFinanceNewFolder(): void {
		$this->configureUserGroups('alice', []);
		$this->teamManager->method('getTeamsForUser')->willReturn([]);
		$this->circleRequest->expects($this->never())->method('getCircle');
		$this->assertSame(['groupId' => null, 'teamId' => null], $this->selectStoragePool('alice', [], ['support' => 400]));
	}

	public function testExistingAssignmentRemainsStable(): void {
		$provider = $this->createMock(ITeamFolderPoolProvider::class);
		$provider->method('getTeamStoragePoolAssignments')->willReturn(['existing' => 'default']);
		$provider->expects($this->never())->method('assignTeamStoragePool');
		$this->teamManager->expects($this->never())->method('getTeamsForUser');
		$this->service->assignStoragePoolForUser($provider, 'existing', 'alice');
	}

	public function testCreationOptionsOnlyIncludeEligiblePoolsAndSelectLargest(): void {
		$this->configureUserGroups('alice', ['sales', 'engineering']);
		$provider = $this->createMock(ITeamFolderPoolProvider::class);
		$provider->method('getStoragePoolLimits')->willReturn(['sales' => 500, 'engineering' => 1000, 'management' => 2000]);
		$this->teamManager->method('getTeamFolderProvider')->willReturn($provider);

		$this->assertSame([
			'defaultPoolId' => 'group:engineering',
			'pools' => [
				['id' => 'group:engineering', 'label' => 'engineering'],
				['id' => 'group:sales', 'label' => 'sales'],
			],
			'folderQuotaExceeded' => false,
		], $this->service->getCreationStoragePoolOptions('alice'));
	}

	/** @return list<array{int, int, bool}> */
	public static function poolCapacityProvider(): array {
		return [
			'fits exactly' => [900, 100, false],
			'exceeds' => [950, 100, true],
			'unlimited folder quota' => [0, 0, true],
		];
	}

	/** @dataProvider poolCapacityProvider */
	public function testCreationOptionsPredictWhetherTheNewFolderFitsThePool(int $allocated, int $groupQuota, bool $exceeded): void {
		$this->configureUserGroups('alice', ['engineering']);
		$this->configureGroupQuotas(['engineering' => $groupQuota]);
		$provider = $this->createMock(ITeamFolderPoolProvider::class);
		$provider->method('getStoragePoolLimits')->willReturn(['engineering' => 1000]);
		$provider->method('getStoragePools')->willReturn([
			new TeamFolderStoragePool('default', null, null, 0, false),
			new TeamFolderStoragePool('group:engineering', 'engineering', 1000, $allocated, false),
		]);
		$this->teamManager->method('getTeamFolderProvider')->willReturn($provider);

		$this->assertSame($exceeded, $this->service->getCreationStoragePoolOptions('alice')['folderQuotaExceeded']);
	}

	public function testCreationSwitchesToAnotherPoolWhenTheLargestIsFull(): void {
		$this->configureUserGroups('alice', ['sales', 'engineering']);
		$this->configureGroupQuotas(['engineering' => 100]);
		$provider = $this->createMock(ITeamFolderPoolProvider::class);
		$provider->method('getStoragePoolLimits')->willReturn(['engineering' => 1000, 'sales' => 1000]);
		$provider->method('getStoragePools')->willReturn([
			new TeamFolderStoragePool('group:engineering', 'engineering', 1000, 1000, false),
			new TeamFolderStoragePool('group:sales', 'sales', 1000, 0, false),
		]);
		$this->teamManager->method('getTeamFolderProvider')->willReturn($provider);

		$options = $this->service->getCreationStoragePoolOptions('alice');
		$this->assertSame('group:sales', $options['defaultPoolId']);
		$this->assertFalse($options['folderQuotaExceeded']);

		$provider->expects($this->once())->method('assignTeamStoragePool')->with('new', 'sales', true, null);
		$this->service->assignStoragePoolForUser($provider, 'new', 'alice', null, 100);
	}

	public function testCreationKeepsLargestPoolWhenNoPoolHasRoom(): void {
		$this->configureUserGroups('alice', ['sales', 'engineering']);
		$this->configureGroupQuotas(['engineering' => 100]);
		$provider = $this->createMock(ITeamFolderPoolProvider::class);
		$provider->method('getStoragePoolLimits')->willReturn(['engineering' => 1000, 'sales' => 500]);
		$provider->method('getStoragePools')->willReturn([
			new TeamFolderStoragePool('group:engineering', 'engineering', 1000, 1000, false),
			new TeamFolderStoragePool('group:sales', 'sales', 500, 450, false),
		]);
		$this->teamManager->method('getTeamFolderProvider')->willReturn($provider);

		$options = $this->service->getCreationStoragePoolOptions('alice');
		$this->assertSame('group:engineering', $options['defaultPoolId']);
		$this->assertTrue($options['folderQuotaExceeded']);
	}

	public function testCreationOptionsNeverWarnForUnlimitedPool(): void {
		$this->configureUserGroups('alice', []);
		$provider = $this->createMock(ITeamFolderPoolProvider::class);
		$provider->method('getStoragePools')->willReturn([new TeamFolderStoragePool('default', null, null, 5000, true)]);
		$this->teamManager->method('getTeamFolderProvider')->willReturn($provider);

		$this->assertFalse($this->service->getCreationStoragePoolOptions('alice')['folderQuotaExceeded']);
	}

	public function testCreationOptionsAreUnavailableWithoutPoolProvider(): void {
		$this->assertNull($this->service->getCreationStoragePoolOptions('alice'));
	}

	public function testEmptyPoolDoesNotTakePrecedenceOverUnlimitedPool(): void {
		$this->configureUserGroups('alice', ['sales', 'engineering']);
		$this->assertSame(['groupId' => 'engineering', 'teamId' => null], $this->selectStoragePool('alice', [
			'sales' => 0,
			'engineering' => null,
		]));
	}

	public function testUserCanChooseSmallerEligiblePool(): void {
		$this->configureUserGroups('alice', ['sales', 'engineering']);
		$provider = $this->createMock(ITeamFolderPoolProvider::class);
		$provider->method('getStoragePoolLimits')->willReturn(['sales' => 500, 'engineering' => 1000]);
		$provider->expects($this->once())->method('assignTeamStoragePool')->with('new', 'sales', true, null);

		$this->service->assignStoragePoolForUser($provider, 'new', 'alice', 'group:sales');
	}

	public function testUserWithoutMatchingPoolCanChooseDefaultPool(): void {
		$this->configureUserGroups('alice', ['sales']);
		$provider = $this->createMock(ITeamFolderPoolProvider::class);
		$provider->method('getStoragePoolLimits')->willReturn(['engineering' => 1000]);
		$provider->expects($this->once())->method('assignTeamStoragePool')->with('new', null, true, null);

		$this->service->assignStoragePoolForUser($provider, 'new', 'alice', 'default');
	}

	public function testUserCannotBypassGroupPoolThroughDefaultPool(): void {
		$this->configureUserGroups('alice', ['engineering']);
		$provider = $this->createMock(ITeamFolderPoolProvider::class);
		$provider->method('getStoragePoolLimits')->willReturn(['engineering' => 1000]);
		$provider->expects($this->never())->method('assignTeamStoragePool');
		$this->expectException(\InvalidArgumentException::class);

		$this->service->assignStoragePoolForUser($provider, 'new', 'alice', 'default');
	}

	public function testUserCannotAssignPoolOfAnotherGroup(): void {
		$this->configureUserGroups('alice', ['sales']);
		$provider = $this->createMock(ITeamFolderPoolProvider::class);
		$provider->method('getStoragePoolLimits')->willReturn(['sales' => 500, 'engineering' => 1000]);
		$provider->expects($this->never())->method('assignTeamStoragePool');
		$this->expectException(\InvalidArgumentException::class);

		$this->service->assignStoragePoolForUser($provider, 'new', 'alice', 'group:engineering');
	}

	public function testRequestedPoolIsRejectedBeforeCreationWhenNotEligible(): void {
		$this->configureUserGroups('alice', ['sales']);
		$provider = $this->createMock(ITeamFolderPoolProvider::class);
		$provider->method('getStoragePoolLimits')->willReturn(['engineering' => 1000]);
		$this->teamManager->method('getTeamFolderProvider')->willReturn($provider);
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionCode(403);

		$this->service->validateRequestedStoragePool('alice', 'group:engineering');
	}

	/**
	 * @param array<string, int|null> $groupLimits
	 * @param array<string, int|null> $teamLimits
	 * @return array{groupId: ?string, teamId: ?string}|null
	 */
	private function selectStoragePool(string $userId, array $groupLimits, array $teamLimits = []): ?array {
		$provider = $this->createMock(ITeamFolderPoolProvider::class);
		$provider->method('getTeamStoragePoolAssignments')->willReturn([]);
		$provider->method('getStoragePoolLimits')->willReturn($groupLimits);
		$provider->method('getTeamStoragePoolLimits')->willReturn($teamLimits);
		$selected = null;
		$provider->method('assignTeamStoragePool')->willReturnCallback(
			static function (string $teamId, ?string $groupId, bool $onlyIfUnassigned, ?string $sourceTeamId) use (&$selected): void {
				$selected = ['groupId' => $groupId, 'teamId' => $sourceTeamId];
			},
		);

		$this->service->assignStoragePoolForUser($provider, 'new', $userId);
		return $selected;
	}

	private function configureDefaultQuota(int $quota): void {
		$this->appConfig->method('getAppValueInt')->willReturn($quota);
	}

	/** @param array<string, int> $quotas */
	private function configureGroupQuotas(array $quotas): void {
		$this->appConfig->method('getAppValueArray')
			->with(ConfigLexicon::TEAM_FOLDER_GROUP_QUOTAS, [])
			->willReturn($quotas);
	}

	/** @param list<string> $groupIds */
	private function configureUserGroups(string $userId, array $groupIds): void {
		$user = $this->createMock(IUser::class);
		$this->userManager->method('get')->with($userId)->willReturn($user);
		$this->groupManager->method('getUserGroupIds')->with($user)->willReturn($groupIds);
	}

	/** @param list<string> $teamIds */
	private function configureMemberships(string $ownerSingleId, array $teamIds): void {
		$memberships = array_map(function (string $teamId): Membership&MockObject {
			$membership = $this->createMock(Membership::class);
			$membership->method('getCircleId')->willReturn($teamId);
			return $membership;
		}, $teamIds);
		$this->membershipRequest->method('getMemberships')->with($ownerSingleId)->willReturn($memberships);
	}

	private function createCircleWithOwner(string $userId, bool $local = true): Circle&MockObject {
		$owner = $this->createOwner($userId, $local);
		$circle = $this->createMock(Circle::class);
		$circle->method('getOwner')->willReturn($owner);

		return $circle;
	}

	private function createOwner(string $userId, bool $local = true): Member&MockObject {
		$owner = $this->createMock(Member::class);
		$owner->method('isLocal')->willReturn($local);
		$owner->method('getSingleId')->willReturn($userId);
		$owner->method('getUserId')->willReturn($userId);
		return $owner;
	}

	/**
	 * @param int $config bitwise circle config flags
	 */
	private function createCircle(int $config = Circle::CFG_CIRCLE): Circle&MockObject {
		$circle = $this->createMock(Circle::class);
		$circle->method('isConfig')
			->willReturnCallback(function (int $flag) use ($config): bool {
				return ($config & $flag) === $flag;
			});

		return $circle;
	}
}
