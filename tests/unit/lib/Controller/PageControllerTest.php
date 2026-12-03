<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Controller;

use OCA\Circles\AppInfo\Application;
use OCA\Circles\Controller\PageController;
use OCA\Circles\Service\ConfigService;
use OCA\Circles\Service\PermissionService;
use OCA\Circles\Service\TeamFolderPolicy;
use OCA\Circles\Service\TeamOwnedResourceProviderRegistry;
use OCA\Files\Event\LoadFilesApp;
use OCA\Files\Teams\TeamFolderResourceProvider;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Teams\ITeamFolderProvider;
use OCP\Teams\ITeamFolderNodeProvider;
use OCP\Teams\ITeamManager;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

interface NodeFolderProvider extends ITeamFolderProvider, ITeamFolderNodeProvider {
}

final class PageControllerTest extends TestCase {
	private IRequest&MockObject $request;
	private ConfigService&MockObject $configService;
	private IInitialState&MockObject $initialState;
	private ITeamManager&MockObject $teamManager;
	private TeamFolderPolicy&MockObject $teamFolderPolicy;
	private TeamOwnedResourceProviderRegistry&MockObject $ownedResourceProviders;
	private IEventDispatcher&MockObject $eventDispatcher;
	private IUserSession&MockObject $userSession;
	private PermissionService&MockObject $permissionService;
	private PageController $pageController;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->initialState = $this->createMock(IInitialState::class);
		$this->teamManager = $this->createMock(ITeamManager::class);
		$this->teamFolderPolicy = $this->createMock(TeamFolderPolicy::class);
		$this->ownedResourceProviders = $this->createMock(TeamOwnedResourceProviderRegistry::class);
		$this->ownedResourceProviders->method('load')->willReturn(['providers' => [], 'errors' => []]);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->permissionService = $this->createMock(PermissionService::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn($user);

		$this->pageController = new PageController(
			$this->request,
			$this->configService,
			$this->initialState,
			$this->teamManager,
			$this->teamFolderPolicy,
			$this->ownedResourceProviders,
			$this->eventDispatcher,
			$this->userSession,
			$this->permissionService,
		);
	}

	/**
	 * Assert that index() provides the provider initial state and returns
	 * the SPA template when the frontend is enabled and a folder provider is
	 * registered.
	 */
	public function testIndexProvidesTeamFolderStateWithProvider(): void {
		$events = [];
		$this->eventDispatcher->expects($this->exactly(class_exists(\OCA\Text\Event\LoadEditor::class) ? 2 : 1))
			->method('dispatchTyped')->willReturnCallback(static function ($event) use (&$events): void {
				$events[] = $event;
			});
		$this->configService->expects($this->once())
			->method('getAppValueBool')
			->with(ConfigService::FRONTEND_ENABLED)
			->willReturn(true);

		$provider = $this->createMock(ITeamFolderProvider::class);
		$this->teamManager->expects($this->once())
			->method('getTeamFolderProvider')
			->willReturn($provider);
		$this->teamFolderPolicy->expects($this->once())
			->method('isTeamFolderProvisioningEnabled')
			->willReturn(true);
		$this->permissionService->expects($this->once())
			->method('canUserCreateCircle')
			->with('alice')
			->willReturn(true);

		$provided = [];
		$this->initialState->expects($this->exactly(5))
			->method('provideInitialState')
			->willReturnCallback(function (string $key, mixed $value) use (&$provided): void {
				$provided[$key] = $value;
			});

		$result = $this->pageController->index();

		$this->assertInstanceOf(RenderReferenceEvent::class, $events[0]);
		if (class_exists(\OCA\Text\Event\LoadEditor::class)) {
			$this->assertInstanceOf(\OCA\Text\Event\LoadEditor::class, $events[1]);
		}
		$this->assertInstanceOf(TemplateResponse::class, $result);
		$this->assertSame(Application::APP_ID, $result->getApp());
		$this->assertSame('main', $result->getTemplateName());
		$this->assertTrue($provided['teamFolderProviderAvailable']);
		$this->assertFalse($provided['teamFolderEmbeddingAvailable']);
		$this->assertTrue($provided['teamFolderProvisioningEnabled']);
		$this->assertTrue($provided['canCreateTeam']);
		$this->assertSame(['providers' => [], 'errors' => []], $provided['teamAppProviders']);
	}

	/**
	 * No folder provider registered (groupfolders disabled or uninstalled):
	 * `teamFolderProviderAvailable` must be false, but the page still renders
	 * so the SPA can fall back to the regular "Folder" button. The user is
	 * also not allowed to create teams, so `canCreateTeam` is false.
	 */
	public function testIndexProvidesProviderUnavailable(): void {
		$this->configService->expects($this->once())
			->method('getAppValueBool')
			->with(ConfigService::FRONTEND_ENABLED)
			->willReturn(true);

		$this->teamManager->expects($this->once())
			->method('getTeamFolderProvider')
			->willReturn(null);
		$this->teamFolderPolicy->expects($this->once())
			->method('isTeamFolderProvisioningEnabled')
			->willReturn(false);
		$this->permissionService->expects($this->once())
			->method('canUserCreateCircle')
			->with('alice')
			->willReturn(false);

		$provided = [];
		$this->initialState->expects($this->exactly(5))
			->method('provideInitialState')
			->willReturnCallback(function (string $key, mixed $value) use (&$provided): void {
				$provided[$key] = $value;
			});

		$result = $this->pageController->index();

		$this->assertInstanceOf(TemplateResponse::class, $result);
		$this->assertFalse($provided['teamFolderProviderAvailable']);
		$this->assertFalse($provided['teamFolderEmbeddingAvailable']);
		$this->assertFalse($provided['teamFolderProvisioningEnabled']);
		$this->assertFalse($provided['canCreateTeam']);
		$this->assertSame(['providers' => [], 'errors' => []], $provided['teamAppProviders']);
	}

	public function testIndexLoadsFilesForCompatibleProviders(): void {
		$this->configService->method('getAppValueBool')->willReturn(true);
		$this->teamManager->method('getTeamFolderProvider')->willReturn($this->createMock(NodeFolderProvider::class));
		$this->ownedResourceProviders->method('getProviders')->willReturn(['files' => $this->createMock(TeamFolderResourceProvider::class)]);
		$provided = [];
		$this->initialState->method('provideInitialState')->willReturnCallback(static function (string $key, mixed $value) use (&$provided): void {
			$provided[$key] = $value;
		});
		$events = [];
		$this->eventDispatcher->method('dispatchTyped')->willReturnCallback(static function ($event) use (&$events): void {
			$events[] = $event;
		});

		$this->pageController->index();

		$this->assertTrue($provided['teamFolderEmbeddingAvailable']);
		$this->assertInstanceOf(LoadFilesApp::class, $events[0]);
	}

	/**
	 * Frontend disabled: no initial state is provided and a 404 is returned.
	 */
	public function testIndexReturnsNotFoundWhenFrontendDisabled(): void {
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');
		$this->ownedResourceProviders->expects($this->never())->method('load');
		$this->configService->expects($this->once())
			->method('getAppValueBool')
			->with(ConfigService::FRONTEND_ENABLED)
			->willReturn(false);

		$this->initialState->expects($this->never())
			->method('provideInitialState');

		$this->teamManager->expects($this->never())
			->method('getTeamFolderProvider');
		$this->teamFolderPolicy->expects($this->never())
			->method('isTeamFolderProvisioningEnabled');
		$this->permissionService->expects($this->never())
			->method('canUserCreateCircle');

		$result = $this->pageController->index();

		$this->assertInstanceOf(NotFoundResponse::class, $result);
	}
}
