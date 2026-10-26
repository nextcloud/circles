<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Controller;

use OCA\Circles\Controller\TeamTabsController;
use OCA\Circles\Db\CircleRequest;
use OCA\Circles\Exceptions\InsufficientPermissionException;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\Member;
use OCA\Circles\Service\CircleService;
use OCA\Circles\Service\FederatedUserService;
use OCA\Circles\Service\PermissionService;
use OCA\Circles\Service\TeamNavigationOrder;
use OCA\Circles\Service\TeamOwnedResourceProviderRegistry;
use OCP\AppFramework\OCS\OCSException;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Teams\ITeamManager;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\ITeamResourceProvider;
use OCP\Teams\Team;
use OCP\Teams\TeamResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class TeamTabsControllerTest extends TestCase {
	private CircleRequest&MockObject $circles;
	private Circle $circle;
	private CircleService&MockObject $service;
	private PermissionService&MockObject $permissions;
	private FederatedUserService&MockObject $federatedUserService;
	private IUserSession&MockObject $session;
	private TeamOwnedResourceProviderRegistry&MockObject $registry;
	private TeamTabsController $controller;
	private ITeamOwnedResourceProvider&MockObject $provider;
	private ITeamManager&MockObject $teams;
	private IUser&MockObject $user;
	private LoggerInterface&MockObject $logger;
	/** @var array<string, ITeamOwnedResourceProvider> */
	private array $providers;
	/** @var list<string> */
	private array $registrationErrors = [];
	private Member $member;
	private bool $authenticated = true;

	protected function setUp(): void {
		$this->circles = $this->createMock(CircleRequest::class);
		$this->circle = new Circle();
		$this->circles->method('getCircle')->with('team')->willReturnCallback(fn () => $this->circle);
		$this->service = $this->createMock(CircleService::class);
		$this->permissions = $this->createMock(PermissionService::class);
		$this->member = (new Member())->setLevel(Member::LEVEL_ADMIN);
		$this->permissions->method('userMustBeMember')->willReturn($this->member);
		$this->session = $this->createMock(IUserSession::class);
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('member');
		$this->session->method('getUser')->willReturnCallback(fn () => $this->authenticated ? $this->user : null);
		$this->registry = $this->createMock(TeamOwnedResourceProviderRegistry::class);
		$this->provider = $this->provider('whiteboard');
		$this->provider->method('getCreateActions')->willReturn([['id' => 'default', 'label' => 'Add resource']]);
		$this->providers = ['whiteboard' => $this->provider];
		$this->registry->method('getProviders')->willReturnCallback(fn () => [
			'providers' => $this->providers,
			'errors' => $this->registrationErrors,
		]);
		$this->teams = $this->createMock(ITeamManager::class);
		$this->federatedUserService = $this->createMock(FederatedUserService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->teams->method('getTeam')->with('team', 'member')->willReturn(new Team('team', 'Server team', null));
		$this->controller = new TeamTabsController(
			'circles', $this->createMock(IRequest::class), $this->circles, $this->service,
			$this->federatedUserService, $this->permissions, $this->session, $this->registry, $this->teams, $this->logger,
		);
	}

	private function resource(string $id, string $label, bool $canRename = false, bool $canDelete = false): TeamResource {
		return new TeamResource($this->createMock(ITeamResourceProvider::class), $id, $label, '/resource/' . $id, canRename: $canRename, canDelete: $canDelete);
	}

	private function provider(string $name): ITeamOwnedResourceProvider&MockObject {
		$provider = $this->createMock(ITeamOwnedResourceProvider::class);
		$provider->method('getName')->willReturn($name);
		return $provider;
	}

	private function whiteboardProvider(): ITeamOwnedResourceProvider&MockObject {
		return $this->providers['whiteboard'] = $this->provider('whiteboard');
	}

	private function expectSettingsReadOnce(array $settings): void {
		$circle = $this->createMock(Circle::class);
		$circle->expects($this->once())->method('getSettings')->willReturn($settings);
		$this->circle = $circle;
		$this->circles->expects($this->once())->method('getCircle');
	}

	public function testRenameOwnedResource(): void {
		$resource = $this->resource('7', 'Old', true);
		$renamed = $this->resource('7', 'New', true);
		$this->permissions->expects($this->once())->method('memberMustBeAtLeastAdmin')->with($this->member);
		$this->provider->expects($this->once())->method('getOwnedByTeam')->with('team', ['7'])->willReturn([$resource]);
		$this->provider->expects($this->once())->method('renameResource')->with('team', '7', 'member', 'New')->willReturn($renamed);
		$this->assertSame($renamed, $this->controller->renameResource('team', 'whiteboard', '7', 'New')->getData());
	}

	public function testDeleteOwnedResourceRemovesOnlyItsNavigationEntry(): void {
		$this->permissions->expects($this->once())->method('memberMustBeAtLeastAdmin')->with($this->member);
		$this->provider->method('getOwnedByTeam')->with('team', ['7'])->willReturn([$this->resource('7', 'Board', false, true)]);
		$this->provider->expects($this->once())->method('deleteResource')->with('team', '7', 'member');
		$this->circle->setSettings(['teamsNavigation' => '["home","whiteboard-7","whiteboard-70","team-folder"]']);
		$this->service->expects($this->once())->method('updateSetting')->with('team', TeamNavigationOrder::SETTING, '["home","whiteboard-70","team-folder"]');
		$this->controller->deleteResource('team', 'whiteboard', '7');
	}

	#[DataProvider('resourceMutationMethods')]
	public function testUnsupportedOrMissingResourceCannotBeMutated(string $method, bool $missing): void {
		$this->provider->method('getOwnedByTeam')->willReturn($missing ? [$this->resource('other', 'Other', true, true)] : [$this->resource('7', 'Board')]);
		$this->provider->expects($this->never())->method('renameResource');
		$this->provider->expects($this->never())->method('deleteResource');
		$this->expectException(OCSException::class);
		if ($method === 'rename') {
			$this->controller->renameResource('team', 'whiteboard', '7', 'New');
		} else {
			$this->controller->deleteResource('team', 'whiteboard', '7');
		}
	}

	public static function resourceMutationMethods(): array {
		return [
			'rename unsupported' => ['rename', false],
			'delete unsupported' => ['delete', false],
			'rename missing' => ['rename', true],
			'delete missing' => ['delete', true],
		];
	}

	#[DataProvider('providerMutationErrors')]
	public function testResourceMutationReportsProviderErrors(string $method, \Exception $error, int $status): void {
		$this->provider->method('getOwnedByTeam')->willReturn([$this->resource('7', 'Board', true, true)]);
		$this->provider->method($method . 'Resource')->willThrowException($error);
		$this->expectException(OCSException::class);
		$this->expectExceptionCode($status);
		if ($method === 'rename') {
			$this->controller->renameResource('team', 'whiteboard', '7', 'New');
		} else {
			$this->controller->deleteResource('team', 'whiteboard', '7');
		}
	}

	public static function providerMutationErrors(): array {
		return [
			'invalid rename' => ['rename', new \InvalidArgumentException('Invalid name'), 400],
			'forbidden rename' => ['rename', new \OCP\Common\Exception\NotPermittedException('Not permitted'), 403],
			'forbidden delete' => ['delete', new \OCP\Common\Exception\NotPermittedException('Not permitted'), 403],
		];
	}

	#[DataProvider('mutationTypes')]
	public function testResourceMutationsRequireAdmin(string $method): void {
		$this->permissions->method('memberMustBeAtLeastAdmin')->willThrowException(new InsufficientPermissionException());
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$this->expectException(OCSException::class);
		if ($method === 'rename') {
			$this->controller->renameResource('team', 'whiteboard', '7', 'New');
		} else {
			$this->controller->deleteResource('team', 'whiteboard', '7');
		}
	}

	public static function mutationTypes(): array {
		return [['rename'], ['delete']];
	}

	#[DataProvider('tabOrderData')]
	public function testNavigationResponseUsesSavedPinsAndOrder(array $settings, array $expected): void {
		$this->member->setLevel(Member::LEVEL_MEMBER);
		$this->expectSettingsReadOnce($settings);
		$this->providers = [];
		foreach (['files' => ['42'], 'deck' => ['7', '8'], 'collectives' => ['9'], 'whiteboard' => ['5']] as $providerId => $ids) {
			$provider = $this->provider($providerId);
			$provider->expects($this->once())->method('getOwnedByTeam')
				->willReturn(array_map(fn (string $id): TeamResource => $this->resource($id, 'Resource'), $ids));
			$this->providers[$providerId] = $provider;
		}
		$this->service->expects($this->never())->method('updateSetting');
		$this->teams->expects($this->never())->method('getSharedWith');
		$result = $this->controller->getTabOrder('team')->getData();
		$order = json_decode($settings['teamsNavigation'] ?? '[]', true);
		$this->assertSame(TeamNavigationOrder::sanitizeIds($order), $result['order']);
		$this->assertSame($expected, array_column($result['entries'], 'id'));
		$this->assertSame([], $result['errors']);
	}

	public static function tabOrderData(): array {
		$default = ['team-folder', 'home', 'files-42', 'deck-7', 'deck-8', 'collectives-9', 'whiteboard-5'];
		return [
			'never reordered' => [[], $default],
			'legacy order is ignored' => [['teamsTabOrder' => '["home"]'], $default],
			'migrated Circles tabs' => [['teamsNavigation' => '["page-42","team-folder","deck-7","home"]'], ['page-42', 'team-folder', 'deck-7', 'home', 'files-42', 'deck-8', 'collectives-9', 'whiteboard-5']],
			'canonical tabs' => [['teamsNavigation' => '["files-42","deck-7","collectives-9","whiteboard-5","home"]'], ['files-42', 'deck-7', 'collectives-9', 'whiteboard-5', 'home', 'team-folder', 'deck-8']],
			'duplicate tabs' => [['teamsNavigation' => '["deck-7","home","deck-7","page-42","files-42"]'], ['deck-7', 'home', 'page-42', 'files-42', 'team-folder', 'deck-8', 'collectives-9', 'whiteboard-5']],
			'unknown tabs' => [['teamsNavigation' => '["other-5","board-invalid","page-","home"]'], ['home', 'team-folder', 'files-42', 'deck-7', 'deck-8', 'collectives-9', 'whiteboard-5']],
			'migrated collective' => [['teamsNavigation' => '["collectives-9","home"]'], ['collectives-9', 'home', 'team-folder', 'files-42', 'deck-7', 'deck-8', 'whiteboard-5']],
			'partial order' => [['teamsNavigation' => '["page-42","home","deck-7"]'], ['page-42', 'home', 'deck-7', 'team-folder', 'files-42', 'deck-8', 'collectives-9', 'whiteboard-5']],
			'missing built-ins' => [['teamsNavigation' => '["page-42"]'], ['page-42', 'team-folder', 'home', 'files-42', 'deck-7', 'deck-8', 'collectives-9', 'whiteboard-5']],
			'saved order overrides legacy' => [['teamsNavigation' => '["home","deck-8"]', 'teamsTabOrder' => '["page-42","board-7"]'], ['home', 'deck-8', 'team-folder', 'files-42', 'deck-7', 'collectives-9', 'whiteboard-5']],
			'empty order overrides legacy' => [['teamsNavigation' => '[]', 'teamsTabOrder' => '["page-42","board-7"]'], $default],
		];
	}

	#[DataProvider('navigationSettingsData')]
	public function testBatchNavigationLoadsSharedContextAndSettingsOnce(array $settings, array $entries): void {
		$spreed = $this->provider('spreed');
		$text = $this->provider('text');
		$this->providers['spreed'] = $spreed;
		$this->providers['text'] = $text;
		$this->member->setLevel(Member::LEVEL_MEMBER);
		$this->permissions->expects($this->once())->method('userMustBeMember')->with('member', 'team');
		$this->permissions->expects($this->never())->method('memberMustBeAtLeastAdmin');
		$this->teams->expects($this->never())->method('getTeam');
		$this->teams->expects($this->once())->method('getTeamFolderProvider');
		$this->expectSettingsReadOnce($settings);
		$providerBoards = [$this->resource('42', 'Board')];
		$providerConversations = [$this->resource('8', 'Conversation')];
		$providerPages = [$this->resource('7', 'Page')];
		foreach ([
			'whiteboard' => [$this->provider, $providerBoards],
			'spreed' => [$spreed, $providerConversations],
			'text' => [$text, $providerPages],
		] as $providerId => [$provider, $navigation]) {
			$provider->expects($this->never())->method('getCreateActions');
			$provider->expects($this->once())->method('getOwnedByTeam')->willReturnCallback(function (string $teamId, array $resourceIds) use ($navigation, $providerId, $settings): array {
				$this->assertSame('team', $teamId);
				$storedIds = json_decode($settings['teamsNavigation'] ?? '[]', true) ?: [];
				$prefix = $providerId . '-';
				$expectedIds = array_values(array_map(
					static fn (string $id): string => substr($id, strlen($prefix)),
					array_filter($storedIds, static fn (mixed $id): bool => is_string($id) && str_starts_with($id, $prefix)),
				));
				$this->assertSame($expectedIds, $resourceIds);
				return array_values(array_filter($navigation, static fn (TeamResource $entry): bool => in_array($entry->getId(), $resourceIds, true)));
			});
		}
		$this->service->expects($this->never())->method('updateSetting');
		$storedIds = json_decode($settings['teamsNavigation'] ?? '[]', true) ?: [];
		$expectedBoards = in_array('whiteboard-42', $storedIds, true) ? $providerBoards : [];
		$expectedConversations = in_array('spreed-8', $storedIds, true) ? $providerConversations : [];
		$expectedPages = in_array('text-7', $storedIds, true) ? $providerPages : [];
		$this->assertEquals([
			'order' => $storedIds,
			'entries' => $entries,
			'providers' => [
				'whiteboard' => ['entries' => $expectedBoards, 'createActions' => []],
				'spreed' => ['entries' => $expectedConversations, 'createActions' => []],
				'text' => ['entries' => $expectedPages, 'createActions' => []],
			],
			'providerInfo' => [['id' => 'whiteboard', 'name' => 'whiteboard'], ['id' => 'spreed', 'name' => 'spreed'], ['id' => 'text', 'name' => 'text']],
			'errors' => [],
		], $this->controller->getTabOrder('team')->getData());
	}

	public static function navigationSettingsData(): array {
		return [
			'no saved navigation' => [[], [
				['id' => 'team-folder'],
				['id' => 'home'],
			]],
			'canonical selection and order' => [[
				'teamsNavigation' => '["text-7","whiteboard-42","spreed-8","home"]',
			], [
				['id' => 'text-7', 'providerId' => 'text', 'entryId' => '7'],
				['id' => 'whiteboard-42', 'providerId' => 'whiteboard', 'entryId' => '42'],
				['id' => 'spreed-8', 'providerId' => 'spreed', 'entryId' => '8'],
				['id' => 'home'],
				['id' => 'team-folder'],
			]],
		];
	}

	public function testReturnedResourcesFollowSavedOrderWithoutDuplicates(): void {
		$this->circle->setSettings([
			'teamsNavigation' => '["whiteboard-2","home","whiteboard-1","team-folder"]',
		]);
		$this->provider->expects($this->once())->method('getOwnedByTeam')->with('team', ['2', '1'])->willReturn([
			$this->resource('3', 'New'),
			$this->resource('1', 'Saved first'),
			$this->resource('2', 'Saved second'),
			$this->resource('3', 'Duplicate'),
			$this->resource('', 'Invalid'),
		]);
		$this->service->expects($this->never())->method('updateSetting');

		$result = $this->controller->getTabOrder('team')->getData();

		$this->assertSame(['whiteboard-2', 'home', 'whiteboard-1', 'team-folder', 'whiteboard-3'], array_column($result['entries'], 'id'));
		$this->assertCount(4, $result['providers']['whiteboard']['entries']);
	}

	public function testOnlyNativePagesKeepTheirSavedOrderWithoutProviders(): void {
		$this->providers = [];
		$this->circle->setSettings([
			'teamsNavigation' => '["page-42","home","files-43","team-folder"]',
		]);

		$entries = $this->controller->getTabOrder('team')->getData()['entries'];

		$this->assertSame([
			['id' => 'page-42'],
			['id' => 'home'],
			['id' => 'team-folder'],
		], $entries);
	}

	public function testSavingNavigationUpdatesPinnedResources(): void {
		$circle = $this->circle->setSettings(['teamsNavigation' => '["home","deck-7"]']);
		$this->providers = ['deck' => $this->provider];
		$entries = [$this->resource('7', 'Old board'), $this->resource('8', 'New board')];
		$this->provider->method('getOwnedByTeam')->willReturnCallback(static function () use (&$entries): array {
			return $entries;
		});
		$this->service->expects($this->once())->method('updateSetting')
			->with('team', 'teamsNavigation', '["deck-8","home","team-folder"]')
			->willReturnCallback(static function (string $circleId, string $setting, string $value) use ($circle): array {
				$circle->setSettings([$setting => $value] + $circle->getSettings());
				return [];
			});
		$this->assertSame(['home', 'deck-7', 'team-folder', 'deck-8'], array_column($this->controller->getTabOrder('team')->getData()['entries'], 'id'));

		$this->controller->setTabOrder('team', ['deck-8', 'home', 'team-folder']);

		$this->assertSame('["deck-8","home","team-folder"]', $circle->getSettings()['teamsNavigation']);
		$this->assertSame(['deck-8', 'home', 'team-folder', 'deck-7'], array_column($this->controller->getTabOrder('team')->getData()['entries'], 'id'));
		$entries[] = $this->resource('9', 'Later board');
		$this->assertSame(['deck-8', 'home', 'team-folder', 'deck-7', 'deck-9'], array_column($this->controller->getTabOrder('team')->getData()['entries'], 'id'));
	}

	public function testBatchNavigationLogsAndIsolatesProviderFailures(): void {
		$failure = new \RuntimeException('Provider unavailable');
		$this->provider->method('getOwnedByTeam')->willThrowException($failure);
		$text = $this->provider('text');
		$this->providers['text'] = $text;
		$pages = [];
		$text->expects($this->once())->method('getOwnedByTeam')->willReturn($pages);
		$this->logger->expects($this->once())->method('error')->with('Could not load Teams app navigation', [
			'provider' => 'whiteboard', 'teamId' => 'team', 'exception' => $failure,
		]);
		$this->assertSame([
			'order' => [],
			'entries' => [['id' => 'team-folder'], ['id' => 'home']],
			'providers' => ['text' => ['entries' => [], 'createActions' => []]],
			'providerInfo' => [['id' => 'whiteboard', 'name' => 'whiteboard'], ['id' => 'text', 'name' => 'text']],
			'errors' => ['whiteboard'],
		], $this->controller->getTabOrder('team')->getData());
	}

	#[DataProvider('missingNavigationSettings')]
	public function testBatchNavigationReturnsProviderMetadataAndResourcesWithoutSavedOrder(array $settings): void {
		$this->circle->setSettings($settings);
		$navigation = [$this->resource('42', 'Pinned'), $this->resource('43', 'Unpinned')];
		$this->provider->method('getOwnedByTeam')->willReturn($navigation);
		$this->provider->method('getIconSvg')->willReturn('<svg />');
		$this->provider->expects($this->never())->method('getId');
		$this->providers['text'] = $this->provider('Text');

		$result = $this->controller->getTabOrder('team')->getData();

		$this->assertSame([
			['id' => 'whiteboard', 'name' => 'whiteboard', 'iconSvg' => '<svg />'],
			['id' => 'text', 'name' => 'Text'],
		], $result['providerInfo']);
		$this->assertSame(['team-folder', 'home', 'whiteboard-42', 'whiteboard-43'], array_column($result['entries'], 'id'));
		$this->assertSame($navigation, $result['providers']['whiteboard']['entries']);
		$this->assertSame([['id' => 'default', 'label' => 'Add resource']], $result['providers']['whiteboard']['createActions']);
		$this->assertSame([], $result['errors']);
	}

	#[DataProvider('invalidProviderMetadata')]
	public function testBatchNavigationReportsMetadataErrorsWithoutDroppingNavigation(bool $emptyName): void {
		$failure = new \RuntimeException('Icon unavailable');
		$provider = $this->createMock(ITeamOwnedResourceProvider::class);
		$provider->method('getName')->willReturn($emptyName ? ' ' : 'Broken');
		if (!$emptyName) {
			$provider->method('getIconSvg')->willThrowException($failure);
		}
		$provider->expects($this->once())->method('getOwnedByTeam')->willReturn([$this->resource('42', 'Board')]);
		$this->providers['broken'] = $provider;
		$this->circle->setSettings(['teamsNavigation' => '["broken-42","home"]']);
		$this->logger->expects($this->once())->method('error');

		$result = $this->controller->getTabOrder('team')->getData();

		$this->assertSame(['broken'], $result['errors']);
		$this->assertSame([['id' => 'whiteboard', 'name' => 'whiteboard']], $result['providerInfo']);
		$this->assertCount(1, $result['providers']['broken']['entries']);
		$this->assertSame(['broken-42', 'home', 'team-folder'], array_column($result['entries'], 'id'));
	}

	public static function invalidProviderMetadata(): array {
		return ['empty name' => [true], 'icon failure' => [false]];
	}

	public function testBatchNavigationIncludesRegistrationErrorsWithoutProviders(): void {
		$this->circle->setSettings([
			'teamsNavigation' => '["home","broken-42","team-folder"]',
		]);
		$this->providers = [];
		$this->registrationErrors = ['broken'];
		$result = $this->controller->getTabOrder('team')->getData();
		$this->assertSame([], $result['providerInfo']);
		$this->assertSame(['broken'], $result['errors']);
		$this->assertSame(['home', 'broken-42', 'team-folder'], array_column($result['entries'], 'id'));
	}

	public static function missingNavigationSettings(): array {
		return [
			'no settings' => [[]],
			'empty canonical order overrides legacy settings' => [[
				'teamsNavigation' => '[]',
				'teamsTabOrder' => '["whiteboard-42","home"]',
			]],
		];
	}

	public function testNavigationRetainsSavedEntriesOfUnavailableProviders(): void {
		$this->circle->setSettings([
			'teamsNavigation' => '["home","whiteboard-draft-7","team-folder"]',
		]);
		$this->provider->method('getOwnedByTeam')->willThrowException(new \RuntimeException('Unavailable'));
		$this->logger->expects($this->once())->method('error');

		$result = $this->controller->getTabOrder('team')->getData();

		$this->assertSame([
			['id' => 'home'],
			['id' => 'whiteboard-draft-7', 'providerId' => 'whiteboard', 'entryId' => 'draft-7'],
			['id' => 'team-folder'],
		], $result['entries']);
		$this->assertSame(['whiteboard'], $result['errors']);
		$this->assertSame([], $result['providers']);
	}

	public function testNavigationSkipsUnresolvablePinsWithoutCleaningSettings(): void {
		$settings = ['teamsNavigation' => '["whiteboard-deleted","home"]'];
		$this->circle->setSettings($settings);
		$this->provider->expects($this->once())->method('getOwnedByTeam')
			->with('team', ['deleted'])
			->willReturn([]);
		$this->service->expects($this->never())->method('updateSetting');

		$result = $this->controller->getTabOrder('team')->getData();

		$this->assertSame(['home', 'team-folder'], array_column($result['entries'], 'id'));
	}

	public function testNonmembersCannotReadBatchNavigation(): void {
		$this->permissions->method('userMustBeMember')->willThrowException(new InsufficientPermissionException());
		$this->teams->expects($this->never())->method('getTeam');
		$this->circles->expects($this->never())->method('getCircle');
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$this->expectExceptionCode(403);
		$this->controller->getTabOrder('team');
	}

	public function testAnonymousUsersCannotReadBatchNavigation(): void {
		$this->authenticated = false;
		$this->permissions->expects($this->never())->method('userMustBeMember');
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$this->expectExceptionCode(401);
		$this->controller->getTabOrder('team');
	}

	public function testNavigationReturnsActionsForEachProviderSeparately(): void {
		$this->circle->setSettings(['teamsNavigation' => '["whiteboard-42"]']);
		$first = $this->provider('whiteboard');
		$second = $this->provider('other');
		$this->providers = ['whiteboard' => $first, 'other' => $second];
		$first->expects($this->once())->method('getOwnedByTeam')->with('team', ['42'])
			->willReturn([$this->resource('42', 'Board')]);
		$first->expects($this->once())->method('getCreateActions')->with('team', 'member', null)->willReturn([
			['id' => 'new', 'label' => 'New board'],
			['id' => "template\nnew", 'label' => 'New from template'],
		]);
		$second->method('getOwnedByTeam')->willReturn([]);
		$second->method('getCreateActions')->willReturn([['id' => 'new', 'label' => 'New page']]);

		$result = $this->controller->getTabOrder('team')->getData();

		$this->assertSame(['42'], array_map(static fn (TeamResource $resource): string => $resource->getId(), $result['providers']['whiteboard']['entries']));
		$this->assertSame([['id' => 'new', 'label' => 'New board'], ['id' => "template\nnew", 'label' => 'New from template']], $result['providers']['whiteboard']['createActions']);
		$this->assertSame([['id' => 'new', 'label' => 'New page']], $result['providers']['other']['createActions']);
		$this->assertSame([], $result['errors']);
	}

	#[DataProvider('invalidCreateActions')]
	public function testInvalidCreateActionsAreIsolated(array $actions): void {
		$provider = $this->provider('whiteboard');
		$provider->method('getOwnedByTeam')->willReturn([]);
		$provider->method('getCreateActions')->willReturn($actions);
		$this->providers = ['whiteboard' => $provider, 'other' => $this->provider('other')];
		$this->logger->expects($this->once())->method('error');

		$result = $this->controller->getTabOrder('team')->getData();

		$this->assertSame(['whiteboard'], $result['errors']);
		$this->assertArrayNotHasKey('whiteboard', $result['providers']);
		$this->assertArrayHasKey('other', $result['providers']);
	}

	public static function invalidCreateActions(): array {
		return [
			'duplicate ids' => [[['id' => 'new', 'label' => 'First'], ['id' => 'new', 'label' => 'Second']]],
			'empty id' => [[['id' => ' ', 'label' => 'New']]],
			'empty label' => [[['id' => 'new', 'label' => ' ']]],
		];
	}

	#[DataProvider('defaultNavigationSettings')]
	public function testSelectedActionIsRecheckedAndCreatesTheRequestedResource(array $settings): void {
		$this->expectSettingsReadOnce($settings);
		$provider = $this->whiteboardProvider();
		$provider->expects($this->never())->method('getOwnedByTeam');
		$deck = $this->provider('deck');
		$deck->expects($this->never())->method('getOwnedByTeam');
		$this->providers['deck'] = $deck;
		$provider->expects($this->once())->method('getCreateActions')->with('team', 'member', null)->willReturn([
			['id' => 'board', 'label' => 'New board'],
			['id' => "template\nnew", 'label' => 'New from template'],
		]);
		$provider->expects($this->once())->method('createResourceForAction')
			->with("template\nnew", 'team', 'Server team', 'member', null)
			->willReturn($this->resource('42', 'Board'));
		$this->service->expects($this->once())->method('updateSetting')->with('team', 'teamsNavigation', '["whiteboard-42","team-folder","home"]');

		$this->assertSame('42', $this->controller->createResource('team', 'whiteboard', null, "template\nnew")->getData());
	}

	public function testUnavailableActionCannotCreateResource(): void {
		$provider = $this->whiteboardProvider();
		$provider->method('getCreateActions')->willReturn([]);
		$provider->expects($this->never())->method('getOwnedByTeam');
		$provider->expects($this->never())->method('createResourceForAction');
		$this->service->expects($this->never())->method('updateSetting');
		$this->expectExceptionCode(403);

		$this->controller->createResource('team', 'whiteboard', null, 'removed');
	}

	public function testMissingActionIsRejected(): void {
		$this->provider->expects($this->never())->method('createResourceForAction');
		$this->expectExceptionCode(400);

		$this->controller->createResource('team', 'whiteboard');
	}

	public function testProviderCanRejectAnActionAfterAvailabilityWasChecked(): void {
		$provider = $this->whiteboardProvider();
		$provider->method('getCreateActions')->willReturn([['id' => 'new', 'label' => 'New']]);
		$provider->method('createResourceForAction')->willThrowException(new \OCP\Common\Exception\NotPermittedException('Permission changed'));
		$this->service->expects($this->never())->method('updateSetting');
		$this->expectExceptionCode(403);

		$this->controller->createResource('team', 'whiteboard', null, 'new');
	}

	public function testProviderCanRejectActionAvailability(): void {
		$provider = $this->whiteboardProvider();
		$provider->method('getCreateActions')->willThrowException(new \OCP\Common\Exception\NotPermittedException('Permission changed'));
		$provider->expects($this->never())->method('createResourceForAction');
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(403);

		$this->controller->createResource('team', 'whiteboard', null, 'new');
	}

	public function testMembersCannotCreateUsingAnAction(): void {
		$this->permissions->method('memberMustBeAtLeastAdmin')->willThrowException(new InsufficientPermissionException());
		$provider = $this->whiteboardProvider();
		$provider->expects($this->never())->method('getCreateActions');
		$provider->expects($this->never())->method('createResourceForAction');
		$this->expectExceptionCode(403);

		$this->controller->createResource('team', 'whiteboard', null, 'new');
	}

	public function testMalformedActionsCannotBeUsedToCreateResources(): void {
		$provider = $this->whiteboardProvider();
		$provider->method('getCreateActions')->willReturn([['id' => 'new', 'label' => 'One'], ['id' => 'new', 'label' => 'Two']]);
		$provider->expects($this->never())->method('createResourceForAction');
		$this->logger->expects($this->once())->method('error');
		$this->expectExceptionCode(500);

		$this->controller->createResource('team', 'whiteboard', null, 'new');
	}

	public static function defaultNavigationSettings(): array {
		return [
			'no saved order' => [[]],
			'empty saved order' => [['teamsNavigation' => '[]']],
		];
	}

	public function testCreateActionSavesTheSubmittedOrderWithTheNewEntry(): void {
		$this->circles->expects($this->never())->method('getCircle');
		$this->teams->expects($this->never())->method('getSharedWith');
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$this->provider->expects($this->once())->method('createResourceForAction')->willReturn($this->resource('42', 'Board'));
		$this->service->expects($this->once())->method('updateSetting')
			->with('team', 'teamsNavigation', '["whiteboard-42","team-folder","home","board-7"]');

		$result = $this->controller->createResource('team', 'whiteboard', ['team-folder', 'home', 'board-7'], 'default');

		$this->assertSame('42', $result->getData());
	}

	public function testCreateActionPreservesMigratedOrderBeforeSaving(): void {
		$this->circle->setSettings(['teamsNavigation' => '["home","deck-7"]']);
		$this->providers = ['deck' => $this->provider];
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$this->provider->expects($this->once())->method('createResourceForAction')->willReturn($this->resource('9', 'Board'));
		$this->service->expects($this->once())->method('updateSetting')
			->with('team', 'teamsNavigation', '["deck-9","home","deck-7"]');

		$this->assertSame('9', $this->controller->createResource('team', 'deck', null, 'default')->getData());
	}

	public function testInvalidResourceIdDoesNotUpdateNavigation(): void {
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$this->provider->method('createResourceForAction')->willReturn($this->resource('', 'Invalid'));
		$this->service->expects($this->never())->method('updateSetting');
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(400);

		$this->controller->createResource('team', 'whiteboard', null, 'default');
	}

	public function testCreatingAResourceCannotExceedNavigationEntryLimit(): void {
		$ids = array_map(static fn (int $id): string => (string)$id, range(1, 100));
		$this->circle->setSettings(['teamsNavigation' => json_encode($ids, JSON_THROW_ON_ERROR)]);
		$this->provider->method('getOwnedByTeam')->willReturn([]);
		$this->provider->expects($this->never())->method('createResourceForAction');
		$this->service->expects($this->never())->method('updateSetting');
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(400);

		$this->controller->createResource('team', 'whiteboard', null, 'default');
	}

	public function testSetNavigationSanitizesInvalidAndDuplicateIds(): void {
		$longId = str_repeat('x', 65);
		$this->permissions->expects($this->once())->method('memberMustBeAtLeastAdmin')->with($this->member);
		$this->federatedUserService->expects($this->once())->method('setLocalCurrentUser')->with($this->user);
		$this->teams->expects($this->never())->method('getSharedWith');
		$this->service->expects($this->once())->method('updateSetting')
			->with('team', 'teamsNavigation', json_encode(['team-folder', 'whiteboard-42', 'home', $longId, "invalid\nid", 'board-7', 'page-42', 'collective'], JSON_THROW_ON_ERROR));

		$response = $this->controller->setTabOrder('team', [
			'team-folder', 'whiteboard-42', 'home', '', $longId, "invalid\nid", 'whiteboard-42', 42,
			'board-7', 'page-42', 'collective',
		]);

		$this->assertSame([], $response->getData());
	}

	public function testMemberCannotSetNavigation(): void {
		$this->permissions->method('memberMustBeAtLeastAdmin')->willThrowException(new InsufficientPermissionException());
		$this->service->expects($this->never())->method('updateSetting');
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(403);
		$this->controller->setTabOrder('team', ['whiteboard-42']);
	}

	public function testUnknownProviderIsRejected(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(404);
		$this->controller->createResource('team', '../invalid');
	}

}
