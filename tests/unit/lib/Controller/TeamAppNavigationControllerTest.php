<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Controller;

use OCA\Circles\Controller\TeamAppNavigationController;
use OCA\Circles\Db\CircleRequest;
use OCA\Circles\Db\CoreQueryBuilder;
use OCA\Circles\Exceptions\InsufficientPermissionException;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\Member;
use OCA\Circles\Service\CircleService;
use OCA\Circles\Service\FederatedUserService;
use OCA\Circles\Service\PermissionService;
use OCA\Circles\Service\TeamNavigationOrder;
use OCA\Circles\Service\TeamOwnedResourceProviderRegistry;
use OCA\Circles\Service\TeamResourceFavorites;
use OCP\AppFramework\OCS\OCSException;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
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

final class TeamAppNavigationControllerTest extends TestCase {
	private CircleRequest&MockObject $circles;
	private CircleService&MockObject $service;
	private PermissionService&MockObject $permissions;
	private FederatedUserService&MockObject $federatedUserService;
	private IUserSession&MockObject $session;
	private TeamOwnedResourceProviderRegistry&MockObject $registry;
	private TeamAppNavigationController $controller;
	private ITeamOwnedResourceProvider&MockObject $provider;
	private ITeamManager&MockObject $teams;
	private IUser&MockObject $user;
	private LoggerInterface&MockObject $logger;
	/** @var list<string> */
	private array $storedFavorites = [];
	/** @var array<string, ITeamOwnedResourceProvider> */
	private array $providers;
	/** @var list<string> */
	private array $registrationErrors = [];
	private Member $member;
	private bool $authenticated = true;

	protected function setUp(): void {
		$this->circles = $this->createMock(CircleRequest::class);
		$this->service = $this->createMock(CircleService::class);
		$this->permissions = $this->createMock(PermissionService::class);
		$this->member = (new Member())->setLevel(Member::LEVEL_ADMIN);
		$this->permissions->method('userMustBeMember')->willReturn($this->member);
		$this->session = $this->createMock(IUserSession::class);
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('member');
		$this->session->method('getUser')->willReturnCallback(fn () => $this->authenticated ? $this->user : null);
		$this->registry = $this->createMock(TeamOwnedResourceProviderRegistry::class);
		$this->provider = $this->createMock(ITeamOwnedResourceProvider::class);
		$this->provider->method('getCreateActions')->willReturnCallback(fn (): array => $this->canCreateResource ? [['id' => 'default', 'label' => 'Add resource']] : []);
		$this->providers = ['whiteboard' => $this->provider];
		$this->registry->method('getProviders')->willReturnCallback(fn () => $this->providers);
		$this->registry->method('load')->willReturnCallback(fn () => [
			'providers' => array_map(static fn (string $id): array => ['id' => $id, 'name' => $id], array_values(array_diff(array_keys($this->providers), $this->registrationErrors))),
			'errors' => $this->registrationErrors,
		]);
		$this->teams = $this->createMock(ITeamManager::class);
		$this->federatedUserService = $this->createMock(FederatedUserService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->teams->method('getTeam')->with('team', 'member')->willReturn(new Team('team', 'Server team', null));
		$favorites = $this->createMock(TeamResourceFavorites::class);
		$favorites->method('get')->with('member', 'team')->willReturnCallback(fn (): array => $this->storedFavorites);
		$this->controller = new TeamAppNavigationController(
			'circles', $this->createMock(IRequest::class), $this->circles, $this->permissions,
			$this->session, $this->registry, $this->teams, $this->service, $this->federatedUserService, $favorites, $this->logger,
		);
	}

	private function resource(string $id, string $label, bool $canRename = false, bool $canDelete = false): TeamResource {
		return new TeamResource($this->createMock(ITeamResourceProvider::class), $id, $label, '/resource/' . $id, canRename: $canRename, canDelete: $canDelete);
	}

	private bool $canCreateResource = true;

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
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings(['teamsNavigation' => '["home","whiteboard-7","whiteboard-70","team-folder"]']));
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
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([]));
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

	#[DataProvider('resourceMutationMethods')]
	public function testResourceMutationsRequireAdmin(string $method, bool $missing): void {
		$this->permissions->method('memberMustBeAtLeastAdmin')->willThrowException(new InsufficientPermissionException());
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$this->expectException(OCSException::class);
		if ($method === 'rename') {
			$this->controller->renameResource('team', 'whiteboard', '7', 'New');
		} else {
			$this->controller->deleteResource('team', 'whiteboard', '7');
		}
	}

	public function testPinnedResourceLookupMatchesCanonicalNavigationOnly(): void {
		$rows = [];
		foreach ([
			'first' => ['teamsNavigation' => '["home","deck-7"]'],
			'second' => ['teamsNavigation' => '["deck-7","team-folder"]'],
			'other-resource' => ['teamsNavigation' => '["deck-70"]'],
			'other-provider' => ['teamsNavigation' => '["other-7"]'],
			'legacy' => ['teamsTabOrder' => '["deck-7"]'],
			'truncated' => ['teamsNavigation' => json_encode([...array_map(static fn (int $id): string => 'other-' . $id, range(1, 100)), 'deck-7'], JSON_THROW_ON_ERROR)],
			'invalid-order' => ['teamsNavigation' => '{'],
		] as $id => $settings) {
			$rows[] = ['unique_id' => $id, 'settings' => json_encode($settings, JSON_THROW_ON_ERROR)];
		}
		$request = $this->pinnedResourceRequest($rows);

		$this->assertSame(['first', 'second'], $request->getTeamIdsWithResourceInNavigation('deck', '7'));
	}

	public function testPinnedResourceLookupHandlesEscapedResourceIds(): void {
		$resourceId = 'a%"\\ä' . str_repeat('x', 65) . "\n\0";
		$request = $this->pinnedResourceRequest([[
			'unique_id' => 'team',
			'settings' => json_encode(['teamsNavigation' => json_encode(['deck-' . $resourceId], JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR),
		]]);
		$this->assertSame(['team'], $request->getTeamIdsWithResourceInNavigation('deck', $resourceId));
	}

	public function testPinnedResourceLookupReturnsNoTeamsWithoutMatchingPins(): void {
		$request = $this->pinnedResourceRequest([[
			'unique_id' => 'team',
			'settings' => json_encode(['teamsNavigation' => '["deck-70"]'], JSON_THROW_ON_ERROR),
		]]);
		$this->assertSame([], $request->getTeamIdsWithResourceInNavigation('deck', '7'));
	}

	public function testPinnedResourceLookupReportsMalformedSettings(): void {
		$request = $this->pinnedResourceRequest([['unique_id' => 'team', 'settings' => '{"teamsNavigation":']]);
		$this->expectException(\UnexpectedValueException::class);
		$this->expectExceptionMessage('Invalid settings for team team');
		$request->getTeamIdsWithResourceInNavigation('deck', '7');
	}

	#[DataProvider('invalidPinnedResourceIds')]
	public function testPinnedResourceLookupRejectsInvalidIds(string $providerId, string $resourceId): void {
		$request = $this->getMockBuilder(CircleRequest::class)->disableOriginalConstructor()->onlyMethods(['getQueryBuilder'])->getMock();
		$request->expects($this->never())->method('getQueryBuilder');
		$this->expectException(\InvalidArgumentException::class);
		$request->getTeamIdsWithResourceInNavigation($providerId, $resourceId);
	}

	public static function invalidPinnedResourceIds(): array {
		return [
			'empty provider' => ['', '7'],
			'empty resource' => ['deck', ''],
		];
	}

	private function pinnedResourceRequest(array $rows): CircleRequest {
		$result = $this->createMock(IResult::class);
		$result->method('iterateAssociative')->willReturn(new \ArrayIterator($rows));
		$result->expects($this->once())->method('closeCursor');
		$expression = $this->createMock(IExpressionBuilder::class);
		$expression->method('like')->willReturn('settings LIKE :settings');
		$query = $this->getMockBuilder(CoreQueryBuilder::class)->disableOriginalConstructor()->getMock();
		$query->method('select')->willReturnSelf();
		$query->method('from')->willReturnSelf();
		$query->method('where')->willReturnSelf();
		$query->method('expr')->willReturn($expression);
		$query->method('createNamedParameter')->willReturn(':settings');
		$query->method('executeQuery')->willReturn($result);
		$request = $this->getMockBuilder(CircleRequest::class)->disableOriginalConstructor()->onlyMethods(['getQueryBuilder'])->getMock();
		$request->method('getQueryBuilder')->willReturn($query);
		return $request;
	}

	#[DataProvider('tabOrderData')]
	public function testNavigationResponseUsesSavedPinsAndOrder(array $order, array $expected): void {
		$this->member->setLevel(Member::LEVEL_MEMBER);
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings(['teamsNavigation' => json_encode($order)]));
		$this->providers = [];
		foreach (['files' => '42', 'deck' => '7', 'collectives' => '9', 'whiteboard' => '5'] as $providerId => $entryId) {
			$provider = $this->createMock(ITeamOwnedResourceProvider::class);
			$provider->method('getOwnedByTeam')->willReturn([$this->resource($entryId, 'Resource')]);
			$this->providers[$providerId] = $provider;
		}
		$this->service->expects($this->never())->method('updateSetting');
		$this->teams->expects($this->never())->method('getSharedWith');
		$result = $this->controller->getNavigation('team')->getData();
		$this->assertArrayNotHasKey('order', $result);
		$this->assertSame($expected, array_column($result['entries'], 'id'));
		$this->assertSame($expected, array_column($this->controller->getNavigation('team')->getData()['entries'], 'id'));
	}

	public static function tabOrderData(): array {
		return [
			'empty' => [[], ['home', 'team-folder']],
			'migrated Circles tabs' => [['page-42', 'team-folder', 'deck-7', 'home'], ['page-42', 'team-folder', 'deck-7', 'home']],
			'canonical tabs' => [['files-42', 'deck-7', 'collectives-9', 'whiteboard-5', 'home'], ['files-42', 'deck-7', 'collectives-9', 'whiteboard-5', 'home', 'team-folder']],
			'duplicate tabs' => [['deck-7', 'home', 'deck-7', 'page-42', 'files-42'], ['deck-7', 'home', 'page-42', 'files-42', 'team-folder']],
			'unknown tabs' => [['other-5', 'board-invalid', 'page-', 'home'], ['home', 'team-folder']],
			'migrated collective' => [['collectives-9', 'home'], ['collectives-9', 'home', 'team-folder']],
		];
	}

	#[DataProvider('navigationSettingsData')]
	public function testBatchNavigationLoadsSharedContextAndSettingsOnce(array $settings, array $entries): void {
		$spreed = $this->createMock(ITeamOwnedResourceProvider::class);
		$text = $this->createMock(ITeamOwnedResourceProvider::class);
		$this->providers['spreed'] = $spreed;
		$this->providers['text'] = $text;
		$this->member->setLevel(Member::LEVEL_MEMBER);
		$this->permissions->expects($this->once())->method('userMustBeMember')->with('member', 'team');
		$this->permissions->expects($this->never())->method('memberMustBeAtLeastAdmin');
		$this->teams->expects($this->never())->method('getTeam');
		$this->teams->expects($this->once())->method('getTeamFolderProvider');
		$circle = $this->createMock(Circle::class);
		$circle->expects($this->once())->method('getSettings')->willReturn($settings);
		$this->circles->expects($this->once())->method('getCircle')->with('team')->willReturn($circle);
		$providerBoards = [$this->resource('42', 'Board')];
		$providerConversations = [$this->resource('8', 'Conversation')];
		$providerPages = [$this->resource('7', 'Page')];
		foreach ([
			'whiteboard' => [$this->provider, $providerBoards],
			'spreed' => [$spreed, $providerConversations],
			'text' => [$text, $providerPages],
		] as $providerId => [$provider, $navigation]) {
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
			'entries' => $entries,
			'providers' => [
				'whiteboard' => ['entries' => $expectedBoards, 'createActions' => []],
				'spreed' => ['entries' => $expectedConversations, 'createActions' => []],
				'text' => ['entries' => $expectedPages, 'createActions' => []],
			],
			'providerInfo' => [['id' => 'whiteboard', 'name' => 'whiteboard'], ['id' => 'spreed', 'name' => 'spreed'], ['id' => 'text', 'name' => 'text']],
			'errors' => [],
			'favorites' => [],
		], $this->controller->getNavigation('team')->getData());
	}

	public static function navigationSettingsData(): array {
		return [
			'legacy selection settings are ignored' => [[
				'teamsAppNavigation_whiteboard' => '["42","42"]',
				'teamsAppNavigation_text' => '["7"]',
			], [
				['id' => 'home'],
				['id' => 'team-folder'],
			]],
			'canonical selection and order' => [[
				'teamsNavigation' => '["text-7","whiteboard-42","spreed-8","home"]',
				'teamsAppNavigation_whiteboard' => 'invalid legacy metadata',
			], [
				['id' => 'text-7', 'providerId' => 'text', 'entryId' => '7'],
				['id' => 'whiteboard-42', 'providerId' => 'whiteboard', 'entryId' => '42'],
				['id' => 'spreed-8', 'providerId' => 'spreed', 'entryId' => '8'],
				['id' => 'home'],
				['id' => 'team-folder'],
			]],
		];
	}

	public function testMissingProviderSettingsUseMigratedTabOrder(): void {
		$files = $this->createMock(ITeamOwnedResourceProvider::class);
		$deck = $this->createMock(ITeamOwnedResourceProvider::class);
		$collectives = $this->createMock(ITeamOwnedResourceProvider::class);
		$this->providers = ['files' => $files, 'deck' => $deck, 'collectives' => $collectives];
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([
			'teamsNavigation' => '["page-7","deck-42","collectives-9","home"]',
		]));
		$providerNavigations = [
			'files' => [$this->resource('7', 'Page')],
			'deck' => [$this->resource('42', 'Board')],
			'collectives' => [$this->resource('9', 'Collective')],
		];
		foreach ($this->providers as $providerId => $provider) {
			$provider->method('getOwnedByTeam')->willReturn($providerNavigations[$providerId]);
		}
		$this->teams->expects($this->never())->method('getSharedWith');
		$this->service->expects($this->never())->method('updateSetting');

		$result = $this->controller->getNavigation('team')->getData()['providers'];

		$this->assertSame([], $result['files']['entries']);
		$this->assertSame(['42'], array_map(static fn (TeamResource $resource) => $resource->getId(), $result['deck']['entries']));
		$this->assertSame(['9'], array_map(static fn (TeamResource $resource) => $resource->getId(), $result['collectives']['entries']));
	}

	public function testMissingNavigationOrderDoesNotPinProviderResourcesByDefault(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([]));
		$this->provider->method('getOwnedByTeam')->willReturn([
			$this->resource('42', 'Board'),
			$this->resource('43', 'Page'),
		]);

		$result = $this->controller->getNavigation('team')->getData();

		$this->assertSame(['home', 'team-folder'], array_column($result['entries'], 'id'));
		$this->assertSame([], $result['providers']['whiteboard']['entries']);
	}

	public function testNavigationOrderFollowsSavedPins(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([
			'teamsNavigation' => '["another-5","files-2","deck-3","other-1","collectives-4"]',
		]));
		$this->providers = [];
		foreach (['other' => '1', 'files' => '2', 'deck' => '3', 'collectives' => '4', 'another' => '5'] as $providerId => $id) {
			$provider = $this->createMock(ITeamOwnedResourceProvider::class);
			$provider->method('getOwnedByTeam')->willReturn([$this->resource($id, 'Resource')]);
			$this->providers[$providerId] = $provider;
		}

		$result = $this->controller->getNavigation('team')->getData();

		$this->assertSame(['another-5', 'files-2', 'deck-3', 'other-1', 'collectives-4', 'home', 'team-folder'], array_column($result['entries'], 'id'));
	}

	public function testOnlyNativePagesKeepTheirSavedOrderWithoutProviders(): void {
		$this->providers = [];
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([
			'teamsNavigation' => '["page-42","home","files-43","team-folder"]',
		]));

		$entries = $this->controller->getNavigation('team')->getData()['entries'];

		$this->assertSame([
			['id' => 'page-42'],
			['id' => 'home'],
			['id' => 'team-folder'],
		], $entries);
	}

	#[DataProvider('legacyNavigationData')]
	public function testNavigationShowsOnlySavedPins(array $settings, array $expected): void {
		$this->member->setLevel(Member::LEVEL_MEMBER);
		$circle = $this->createMock(Circle::class);
		$circle->expects($this->once())->method('getSettings')->willReturn($settings);
		$this->circles->expects($this->once())->method('getCircle')->with('team')->willReturn($circle);
		$this->providers = [];
		foreach (['files' => ['42'], 'deck' => ['7', '8'], 'collectives' => ['9']] as $providerId => $ids) {
			$provider = $this->createMock(ITeamOwnedResourceProvider::class);
			$provider->expects($this->once())->method('getOwnedByTeam')->willReturn(array_map(fn (string $id): TeamResource => $this->resource($id, 'Resource'), $ids));
			$this->providers[$providerId] = $provider;
		}
		$this->service->expects($this->never())->method('updateSetting');

		$result = $this->controller->getNavigation('team')->getData();

		$this->assertSame([], $result['errors']);
		$this->assertSame($expected, array_column($result['entries'], 'id'));
	}

	public static function legacyNavigationData(): array {
		$defaults = ['home', 'team-folder'];
		return [
			'never reordered' => [[], $defaults],
			'legacy setting is ignored' => [['teamsTabOrder' => '["home"]'], $defaults],
			'empty migrated order' => [['teamsNavigation' => '[]'], $defaults],
			'partial old order' => [
				['teamsNavigation' => '["page-42","home","deck-7"]'],
				['page-42', 'home', 'deck-7', 'team-folder'],
			],
			'resources added after the last reorder' => [
				['teamsNavigation' => '["team-folder","home"]'],
				['team-folder', 'home'],
			],
			'saved order overrides the old order' => [
				['teamsNavigation' => '["home","deck-8"]', 'teamsTabOrder' => '["page-42","board-7"]'],
				['home', 'deck-8', 'team-folder'],
			],
			'empty new order does not pin resources' => [
				['teamsNavigation' => '[]', 'teamsTabOrder' => '["page-42","board-7"]'],
				$defaults,
			],
		];
	}

	public function testSavingNavigationUpdatesPinnedResources(): void {
		$circle = (new Circle())->setSettings(['teamsNavigation' => '["home","deck-7"]']);
		$this->circles->method('getCircle')->with('team')->willReturn($circle);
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
		$this->assertSame(['home', 'deck-7', 'team-folder'], array_column($this->controller->getNavigation('team')->getData()['entries'], 'id'));

		$this->controller->setNavigation('team', ['deck-8', 'home', 'team-folder']);

		$this->assertSame('["deck-8","home","team-folder"]', $circle->getSettings()['teamsNavigation']);
		$this->assertSame(['deck-8', 'home', 'team-folder'], array_column($this->controller->getNavigation('team')->getData()['entries'], 'id'));
		$entries[] = $this->resource('9', 'Later board');
		$this->assertSame(['deck-8', 'home', 'team-folder'], array_column($this->controller->getNavigation('team')->getData()['entries'], 'id'));
	}

	public function testBatchNavigationLogsAndIsolatesProviderFailures(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([]));
		$failure = new \RuntimeException('Provider unavailable');
		$this->provider->method('getOwnedByTeam')->willThrowException($failure);
		$text = $this->createMock(ITeamOwnedResourceProvider::class);
		$this->providers['text'] = $text;
		$pages = [];
		$text->expects($this->once())->method('getOwnedByTeam')->willReturn($pages);
		$this->logger->expects($this->once())->method('error')->with('Could not load Teams app navigation', [
			'provider' => 'whiteboard', 'teamId' => 'team', 'exception' => $failure,
		]);
		$this->assertSame([
			'entries' => [['id' => 'home'], ['id' => 'team-folder']],
			'providers' => ['text' => ['entries' => [], 'createActions' => []]],
			'providerInfo' => [['id' => 'whiteboard', 'name' => 'whiteboard'], ['id' => 'text', 'name' => 'text']],
			'errors' => ['whiteboard'],
			'favorites' => [],
		], $this->controller->getNavigation('team')->getData());
	}

	public function testBatchNavigationIncludesRegistrationErrorsWithoutProviders(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([
			'teamsNavigation' => '["home","broken-42","team-folder"]',
		]));
		$this->providers = [];
		$this->registrationErrors = ['broken'];
		$result = $this->controller->getNavigation('team')->getData();
		$this->assertSame([], $result['providerInfo']);
		$this->assertSame(['broken'], $result['errors']);
		$this->assertSame(['home', 'broken-42', 'team-folder'], array_column($result['entries'], 'id'));
	}

	public function testLegacyProviderSelectionDoesNotPinResources(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings(['teamsAppNavigation_whiteboard' => '["42","99"]']));
		$navigation = [$this->resource('42', 'Pinned'), $this->resource('43', 'Unpinned')];
		$this->provider->method('getOwnedByTeam')->willReturn($navigation);

		$result = $this->controller->getNavigation('team')->getData()['providers']['whiteboard'];

		$this->assertSame([], $result['entries']);
		$this->assertSame([['id' => 'default', 'label' => 'Add resource']], $result['createActions']);
	}

	public function testNavigationRetainsSavedEntriesOfUnavailableProviders(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([
			'teamsNavigation' => '["home","whiteboard-draft-7","team-folder"]',
		]));
		$this->provider->method('getOwnedByTeam')->willThrowException(new \RuntimeException('Unavailable'));
		$this->logger->expects($this->once())->method('error');

		$result = $this->controller->getNavigation('team')->getData();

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
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings($settings));
		$this->provider->expects($this->once())->method('getOwnedByTeam')
			->with('team', ['deleted'])
			->willReturn([]);
		$this->service->expects($this->never())->method('updateSetting');

		$result = $this->controller->getNavigation('team')->getData();

		$this->assertSame(['home', 'team-folder'], array_column($result['entries'], 'id'));
	}

	public function testCanonicalOrderDoesNotShowUnpinnedProviderEntries(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([
			'teamsNavigation' => '[]',
			'teamsTabOrder' => '["whiteboard-42","home"]',
			'teamsAppNavigation_whiteboard' => '["42"]',
		]));
		$this->provider->method('getOwnedByTeam')->willReturn([
			$this->resource('42', 'Board'),
			$this->resource('43', 'Page'),
		]);

		$result = $this->controller->getNavigation('team')->getData();

		$this->assertSame([], $result['providers']['whiteboard']['entries']);
		$this->assertSame(['home', 'team-folder'], array_column($result['entries'], 'id'));
	}

	public function testCanonicalNavigationDoesNotMigrateLegacyLookingIds(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([
			'teamsNavigation' => '["board-7","home","collective"]',
		]));
		$this->teams->expects($this->never())->method('getSharedWith');
		$provider = $this->createMock(ITeamOwnedResourceProvider::class);
		$provider->method('getOwnedByTeam')->willReturn([$this->resource('7', 'Board')]);
		$this->providers = ['board' => $provider];

		$result = $this->controller->getNavigation('team')->getData();

		$this->assertSame(['board-7', 'home', 'team-folder'], array_column($result['entries'], 'id'));
	}

	public function testBatchNavigationIgnoresInvalidLegacySelectionMetadata(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([
			'teamsAppNavigation_whiteboard' => '{"invalid":"42"}',
		]));
		$boards = [
			$this->resource('42', 'Board'),
		];
		$this->provider->expects($this->once())->method('getOwnedByTeam')->willReturn($boards);
		$text = $this->createMock(ITeamOwnedResourceProvider::class);
		$this->providers['text'] = $text;
		$pages = [];
		$text->expects($this->once())->method('getOwnedByTeam')->willReturn($pages);
		$this->assertSame([
			'entries' => [
				['id' => 'home'],
				['id' => 'team-folder'],
			],
			'providers' => [
				'whiteboard' => ['entries' => [], 'createActions' => [['id' => 'default', 'label' => 'Add resource']]],
				'text' => ['entries' => [], 'createActions' => []],
			],
			'providerInfo' => [['id' => 'whiteboard', 'name' => 'whiteboard'], ['id' => 'text', 'name' => 'text']],
			'errors' => [],
			'favorites' => [],
		], $this->controller->getNavigation('team')->getData());
	}

	public function testNavigationReturnsTheUsersFavoritesWithoutStaleEntries(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([
			'teamsNavigation' => '["home","whiteboard-1","team-folder"]',
		]));
		$this->provider->method('getOwnedByTeam')->willReturn([$this->resource('1', 'Board')]);
		$this->storedFavorites = ['whiteboard-1', 'whiteboard-gone', 'home', 'team-folder', 'page-5'];

		$this->assertSame(
			['whiteboard-1', 'team-folder', 'page-5'],
			$this->controller->getNavigation('team')->getData()['favorites'],
		);
	}

	public function testNavigationKeepsFavoritesOfUnavailableProviders(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([
			'teamsNavigation' => '["whiteboard-1","team-folder"]',
		]));
		$this->provider->method('getOwnedByTeam')->willThrowException(new \RuntimeException('Unavailable'));
		$this->storedFavorites = ['whiteboard-1', 'other-1'];

		$this->assertSame(['whiteboard-1'], $this->controller->getNavigation('team')->getData()['favorites']);
	}

	public function testNonmembersCannotReadBatchNavigation(): void {
		$this->permissions->method('userMustBeMember')->willThrowException(new InsufficientPermissionException());
		$this->teams->expects($this->never())->method('getTeam');
		$this->circles->expects($this->never())->method('getCircle');
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$this->expectExceptionCode(403);
		$this->controller->getNavigation('team');
	}

	public function testAnonymousUsersCannotReadBatchNavigation(): void {
		$this->authenticated = false;
		$this->permissions->expects($this->never())->method('userMustBeMember');
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$this->expectExceptionCode(401);
		$this->controller->getNavigation('team');
	}

	public function testMembersCannotCreateProviderResources(): void {
		$this->permissions->method('memberMustBeAtLeastAdmin')->willThrowException(new InsufficientPermissionException());
		$this->provider->expects($this->never())->method('createResourceForAction');
		$this->expectExceptionCode(403);
		$this->controller->createResource('team', 'whiteboard', null, 'default');
	}

	public function testCreationIsRejectedWhenTheProviderDisallowsIt(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([]));
		$this->canCreateResource = false;
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$this->provider->expects($this->never())->method('createResourceForAction');
		$this->expectExceptionCode(403);
		$this->controller->createResource('team', 'whiteboard', null, 'default');
	}

	public function testNavigationReturnsActionsForEachProviderSeparately(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings(['teamsNavigation' => '["whiteboard-42"]']));
		$first = $this->createMock(ITeamOwnedResourceProvider::class);
		$second = $this->createMock(ITeamOwnedResourceProvider::class);
		$this->providers = ['whiteboard' => $first, 'other' => $second];
		$first->expects($this->once())->method('getOwnedByTeam')->with('team', ['42'])
			->willReturn([$this->resource('42', 'Board')]);
		$first->expects($this->once())->method('getCreateActions')->with('team', 'member', null)->willReturn([
			['id' => 'new', 'label' => 'New board'],
			['id' => "template\nnew", 'label' => 'New from template'],
		]);
		$second->method('getOwnedByTeam')->willReturn([]);
		$second->method('getCreateActions')->willReturn([['id' => 'new', 'label' => 'New page']]);

		$result = $this->controller->getNavigation('team')->getData();

		$this->assertSame(['42'], array_map(static fn (TeamResource $resource): string => $resource->getId(), $result['providers']['whiteboard']['entries']));
		$this->assertSame([['id' => 'new', 'label' => 'New board'], ['id' => "template\nnew", 'label' => 'New from template']], $result['providers']['whiteboard']['createActions']);
		$this->assertSame([['id' => 'new', 'label' => 'New page']], $result['providers']['other']['createActions']);
		$this->assertSame([], $result['errors']);
	}

	public function testMembersDoNotReceiveCreateActions(): void {
		$this->member->setLevel(Member::LEVEL_MEMBER);
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([]));
		$provider = $this->createMock(ITeamOwnedResourceProvider::class);
		$this->providers = ['whiteboard' => $provider];
		$provider->expects($this->never())->method('getCreateActions');
		$provider->method('getOwnedByTeam')->willReturn([]);

		$result = $this->controller->getNavigation('team')->getData();

		$this->assertSame([], $result['providers']['whiteboard']['createActions']);
	}

	#[DataProvider('invalidCreateActions')]
	public function testInvalidCreateActionsAreIsolated(array $actions): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([]));
		$provider = $this->createMock(ITeamOwnedResourceProvider::class);
		$provider->method('getOwnedByTeam')->willReturn([]);
		$provider->method('getCreateActions')->willReturn($actions);
		$this->providers = ['whiteboard' => $provider, 'other' => $this->createMock(ITeamOwnedResourceProvider::class)];
		$this->logger->expects($this->once())->method('error');

		$result = $this->controller->getNavigation('team')->getData();

		$this->assertSame(['whiteboard'], $result['errors']);
		$this->assertArrayNotHasKey('whiteboard', $result['providers']);
		$this->assertArrayHasKey('other', $result['providers']);
	}

	public static function invalidCreateActions(): array {
		return [
			'duplicate ids' => [[['id' => 'new', 'label' => 'First'], ['id' => 'new', 'label' => 'Second']]],
			'empty id' => [[['id' => ' ', 'label' => 'New']]],
			'empty label' => [[['id' => 'new', 'label' => ' ']]],
			'missing label' => [[['id' => 'new']]],
			'not a list' => [['new' => ['id' => 'new', 'label' => 'New']]],
		];
	}

	public function testSelectedActionIsRecheckedAndCreatesTheRequestedResource(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([]));
		$provider = $this->createMock(ITeamOwnedResourceProvider::class);
		$this->providers = ['whiteboard' => $provider];
		$provider->expects($this->once())->method('getCreateActions')->with('team', 'member', null)->willReturn([
			['id' => 'board', 'label' => 'New board'],
			['id' => "template\nnew", 'label' => 'New from template'],
		]);
		$provider->expects($this->once())->method('createResourceForAction')
			->with("template\nnew", 'team', 'Server team', 'member', null)
			->willReturn($this->resource('42', 'Board'));
		$this->service->expects($this->once())->method('updateSetting')->with('team', 'teamsNavigation', '["whiteboard-42","home","team-folder"]');

		$this->assertSame('42', $this->controller->createResource('team', 'whiteboard', null, "template\nnew")->getData());
	}

	public function testUnavailableActionCannotCreateResource(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([]));
		$provider = $this->createMock(ITeamOwnedResourceProvider::class);
		$this->providers = ['whiteboard' => $provider];
		$provider->method('getCreateActions')->willReturn([]);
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
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([]));
		$provider = $this->createMock(ITeamOwnedResourceProvider::class);
		$this->providers = ['whiteboard' => $provider];
		$provider->method('getCreateActions')->willReturn([['id' => 'new', 'label' => 'New']]);
		$provider->method('createResourceForAction')->willThrowException(new \OCP\Common\Exception\NotPermittedException('Permission changed'));
		$this->service->expects($this->never())->method('updateSetting');
		$this->expectExceptionCode(403);

		$this->controller->createResource('team', 'whiteboard', null, 'new');
	}

	public function testProviderCanRejectActionAvailability(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([]));
		$provider = $this->createMock(ITeamOwnedResourceProvider::class);
		$this->providers = ['whiteboard' => $provider];
		$provider->method('getCreateActions')->willThrowException(new \OCP\Common\Exception\NotPermittedException('Permission changed'));
		$provider->expects($this->never())->method('createResourceForAction');
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(403);

		$this->controller->createResource('team', 'whiteboard', null, 'new');
	}

	public function testMembersCannotCreateUsingAnAction(): void {
		$this->permissions->method('memberMustBeAtLeastAdmin')->willThrowException(new InsufficientPermissionException());
		$provider = $this->createMock(ITeamOwnedResourceProvider::class);
		$this->providers = ['whiteboard' => $provider];
		$provider->expects($this->never())->method('getCreateActions');
		$provider->expects($this->never())->method('createResourceForAction');
		$this->expectExceptionCode(403);

		$this->controller->createResource('team', 'whiteboard', null, 'new');
	}

	public function testMalformedActionsCannotBeUsedToCreateResources(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([]));
		$provider = $this->createMock(ITeamOwnedResourceProvider::class);
		$this->providers = ['whiteboard' => $provider];
		$provider->method('getCreateActions')->willReturn([['id' => 'new', 'label' => 'One'], ['id' => 'new', 'label' => 'Two']]);
		$provider->expects($this->never())->method('createResourceForAction');
		$this->logger->expects($this->once())->method('error');
		$this->expectExceptionCode(500);

		$this->controller->createResource('team', 'whiteboard', null, 'new');
	}

	public function testDeclaredCreateActionPinsAndReturnsTheNewResourceId(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([]));
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$this->provider->expects($this->once())->method('createResourceForAction')->with('default', 'team', 'Server team', 'member', null)->willReturn($this->resource('42', 'Board'));
		$this->service->expects($this->once())->method('updateSetting')->with('team', 'teamsNavigation', '["whiteboard-42","home","team-folder"]');
		$this->assertSame('42', $this->controller->createResource('team', 'whiteboard', null, 'default')->getData());
	}

	public function testCreateActionSavesTheSubmittedOrderWithTheNewEntry(): void {
		$circle = $this->createMock(Circle::class);
		$circle->expects($this->once())->method('getSettings')->willReturn(['teamsTabOrder' => '["collective","home"]']);
		$this->circles->expects($this->once())->method('getCircle')->with('team')->willReturn($circle);
		$this->teams->expects($this->never())->method('getSharedWith');
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$this->provider->expects($this->once())->method('createResourceForAction')->willReturn($this->resource('42', 'Board'));
		$this->service->expects($this->once())->method('updateSetting')
			->with('team', 'teamsNavigation', '["whiteboard-42","team-folder","home","board-7"]');

		$result = $this->controller->createResource('team', 'whiteboard', ['team-folder', 'home', 'board-7'], 'default');

		$this->assertSame('42', $result->getData());
	}

	public function testCreateActionPinsOnlyTheCreatedResourceWithoutSavedSettings(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([]));
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$deck = $this->createMock(ITeamOwnedResourceProvider::class);
		$deck->expects($this->never())->method('getOwnedByTeam');
		$this->providers['deck'] = $deck;
		$this->provider->expects($this->once())->method('createResourceForAction')->willReturn($this->resource('43', 'Board'));
		$this->service->expects($this->once())->method('updateSetting')->with('team', 'teamsNavigation', '["whiteboard-43","home","team-folder"]');

		$this->assertSame('43', $this->controller->createResource('team', 'whiteboard', null, 'default')->getData());
	}

	public function testCreateActionUsesDefaultOrderWhenSavedOrderIsEmpty(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings(['teamsNavigation' => '[]']));
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$this->provider->expects($this->once())->method('createResourceForAction')->willReturn($this->resource('43', 'Created'));
		$this->service->expects($this->once())->method('updateSetting')
			->with('team', 'teamsNavigation', '["whiteboard-43","home","team-folder"]');

		$this->assertSame('43', $this->controller->createResource('team', 'whiteboard', null, 'default')->getData());
	}

	public function testCreateActionPreservesMigratedOrderBeforeSaving(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings(['teamsNavigation' => '["home","deck-7"]']));
		$this->providers = ['deck' => $this->provider];
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$this->provider->expects($this->once())->method('createResourceForAction')->willReturn($this->resource('9', 'Board'));
		$this->service->expects($this->once())->method('updateSetting')
			->with('team', 'teamsNavigation', '["deck-9","home","deck-7"]');

		$this->assertSame('9', $this->controller->createResource('team', 'deck', null, 'default')->getData());
	}

	public function testCreatingAResourceDoesNotPinLegacySelections(): void {
		$circle = $this->createMock(Circle::class);
		$circle->expects($this->once())->method('getSettings')->willReturn(['teamsAppNavigation_whiteboard' => '["42","99"]']);
		$this->circles->expects($this->once())->method('getCircle')->with('team')->willReturn($circle);
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$this->provider->expects($this->once())->method('createResourceForAction')->with('default', 'team', 'Server team', 'member', null)->willReturn($this->resource('43', 'Board'));
		$this->service->expects($this->once())->method('updateSetting')->with('team', 'teamsNavigation', '["whiteboard-43","home","team-folder"]');

		$this->assertSame('43', $this->controller->createResource('team', 'whiteboard', null, 'default')->getData());
	}

	public function testCreateActionIgnoresInvalidLegacySelectionSetting(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([
			'teamsAppNavigation_whiteboard' => '{"invalid":"42"}',
		]));
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$this->provider->expects($this->once())->method('createResourceForAction')->willReturn($this->resource('43', 'Board'));
		$this->service->expects($this->once())->method('updateSetting')
			->with('team', 'teamsNavigation', '["whiteboard-43","home","team-folder"]');

		$this->assertSame('43', $this->controller->createResource('team', 'whiteboard', null, 'default')->getData());
	}

	public function testInvalidResourceIdDoesNotUpdateNavigation(): void {
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([]));
		$this->provider->expects($this->never())->method('getOwnedByTeam');
		$this->provider->method('createResourceForAction')->willReturn($this->resource('', 'Invalid'));
		$this->service->expects($this->never())->method('updateSetting');
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(400);

		$this->controller->createResource('team', 'whiteboard', null, 'default');
	}

	public function testCreateActionSavesLongNavigationIdWithControlCharacters(): void {
		$resourceId = str_repeat('x', 65) . "\n\0";
		$navigationIds = ['whiteboard-' . $resourceId, 'home', 'team-folder'];
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([]));
		$this->provider->expects($this->once())->method('createResourceForAction')->willReturn($this->resource($resourceId, 'Board'));
		$this->service->expects($this->once())->method('updateSetting')
			->with('team', 'teamsNavigation', json_encode($navigationIds, JSON_THROW_ON_ERROR));

		$this->assertSame($resourceId, $this->controller->createResource('team', 'whiteboard', null, 'default')->getData());
		$this->assertSame($navigationIds, TeamNavigationOrder::fromSettings(['teamsNavigation' => json_encode($navigationIds, JSON_THROW_ON_ERROR)]));
	}

	public function testNavigationLoadsLongResourceIdWithControlCharacters(): void {
		$resourceId = str_repeat('x', 65) . "\n\0";
		$navigationId = 'whiteboard-' . $resourceId;
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings([
			'teamsNavigation' => json_encode([$navigationId], JSON_THROW_ON_ERROR),
		]));
		$this->provider->expects($this->once())->method('getOwnedByTeam')
			->with('team', [$resourceId])->willReturn([$this->resource($resourceId, 'Board')]);

		$result = $this->controller->getNavigation('team')->getData();

		$this->assertContains(['id' => $navigationId, 'providerId' => 'whiteboard', 'entryId' => $resourceId], $result['entries']);
		$this->assertSame([], $result['errors']);
	}

	public function testCreatingAResourceCannotExceedNavigationEntryLimit(): void {
		$ids = array_map(static fn (int $id): string => (string)$id, range(1, 100));
		$this->circles->method('getCircle')->willReturn((new Circle())->setSettings(['teamsNavigation' => json_encode($ids, JSON_THROW_ON_ERROR)]));
		$this->provider->method('getOwnedByTeam')->willReturn([]);
		$this->provider->expects($this->never())->method('createResourceForAction');
		$this->service->expects($this->never())->method('updateSetting');
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(400);

		$this->controller->createResource('team', 'whiteboard', null, 'default');
	}

	public function testRoutesExposeNavigationEndpoints(): void {
		$routes = array_column((require __DIR__ . '/../../../../appinfo/routes.php')['ocs'], null, 'name');
		$this->assertSame('/teams/{circleId}/apps/navigation', $routes['TeamAppNavigation#getNavigation']['url']);
		$this->assertSame('GET', $routes['TeamAppNavigation#getNavigation']['verb']);
		$this->assertSame('/teams/{circleId}/apps/{providerId}/resources', $routes['TeamAppNavigation#createResource']['url']);
		$this->assertSame('POST', $routes['TeamAppNavigation#createResource']['verb']);
		$this->assertSame('/teams/{circleId}/apps/navigation', $routes['TeamAppNavigation#setNavigation']['url']);
		$this->assertSame('PUT', $routes['TeamAppNavigation#setNavigation']['verb']);
		$this->assertArrayNotHasKey('TeamAppNavigation#setTabOrder', $routes);
		$this->assertArrayNotHasKey('TeamAppNavigation#getTabOrder', $routes);
		$this->assertArrayNotHasKey('TeamTabs#getTabOrder', $routes);
		$this->assertArrayNotHasKey('TeamTabs#setTabOrder', $routes);
		$this->assertArrayNotHasKey('TeamAppNavigation#setEntryNavigation', $routes);
		$this->assertArrayNotHasKey('TeamAppNavigation#getNavigations', $routes);
		$this->assertArrayNotHasKey('TeamAppNavigation#getNavigationEntryIds', $routes);
		$this->assertArrayNotHasKey('TeamAppNavigation#setNavigationEntryIds', $routes);
	}

	public function testOnlyCanonicalNavigationIdsArePinned(): void {
		$this->circles->method('getCircle')->with('team')->willReturn((new Circle())->setSettings([
			'teamsNavigation' => '["home"]', 'teamsAppPins_whiteboard' => '["42"]', 'teamsAppPins_other' => '["99"]',
		]));
		$this->permissions->expects($this->never())->method('memberMustBeAtLeastAdmin');
		$this->service->expects($this->never())->method('updateSetting');
		$this->provider->expects($this->once())->method('getOwnedByTeam')->with('team', [])
			->willReturn([$this->resource('42', 'Board')]);
		$result = $this->controller->getNavigation('team')->getData();
		$this->assertSame([], $result['errors']);
		$this->assertSame([], $result['providers']['whiteboard']['entries']);
	}

	public function testSetNavigationSavesPinnedEntriesAndTheirOrder(): void {
		$this->permissions->expects($this->once())->method('memberMustBeAtLeastAdmin')->with($this->member);
		$this->federatedUserService->expects($this->once())->method('setLocalCurrentUser')->with($this->user);
		$this->service->expects($this->once())->method('updateSetting')
			->with('team', 'teamsNavigation', '["team-folder","whiteboard-42","home"]');

		$response = $this->controller->setNavigation('team', ['team-folder', 'whiteboard-42', 'home']);

		$this->assertSame([], $response->getData());
	}

	public function testSetNavigationSanitizesInvalidAndDuplicateIds(): void {
		$longId = str_repeat('x', 65);
		$this->teams->expects($this->never())->method('getSharedWith');
		$this->service->expects($this->once())->method('updateSetting')
			->with('team', 'teamsNavigation', json_encode(['team-folder', 'whiteboard-42', $longId, "invalid\nid", 'board-7', 'page-42', 'collective'], JSON_THROW_ON_ERROR));

		$response = $this->controller->setNavigation('team', [
			'team-folder', 'whiteboard-42', '', $longId, "invalid\nid", 'whiteboard-42', 42,
			'board-7', 'page-42', 'collective',
		]);

		$this->assertSame([], $response->getData());
	}

	public function testMemberCannotSetNavigation(): void {
		$this->permissions->method('memberMustBeAtLeastAdmin')->willThrowException(new InsufficientPermissionException());
		$this->service->expects($this->never())->method('updateSetting');
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(403);
		$this->controller->setNavigation('team', ['whiteboard-42']);
	}

	public function testUnknownProviderIsRejected(): void {
		$this->expectException(OCSException::class);
		$this->expectExceptionCode(404);
		$this->controller->createResource('team', '../invalid');
	}

}
