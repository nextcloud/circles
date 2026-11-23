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
use OCP\App\IAppManager;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Dashboard\ITeamWidget;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Teams\ITeamFolderProvider;
use OCP\Teams\ITeamManager;
use OCP\Util;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

final class PageControllerTest extends TestCase {
	private IRequest&MockObject $request;
	private ConfigService&MockObject $configService;
	private IInitialState&MockObject $initialState;
	private ITeamManager&MockObject $teamManager;
	private TeamFolderPolicy&MockObject $teamFolderPolicy;
	private IEventDispatcher&MockObject $eventDispatcher;
	private IUserSession&MockObject $userSession;
	private PermissionService&MockObject $permissionService;
	private IAppManager&MockObject $appManager;
	private PageController $pageController;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->initialState = $this->createMock(IInitialState::class);
		$this->teamManager = $this->createMock(ITeamManager::class);
		$this->teamFolderPolicy = $this->createMock(TeamFolderPolicy::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->permissionService = $this->createMock(PermissionService::class);
		$this->appManager = $this->createMock(IAppManager::class);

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
			$this->eventDispatcher,
			$this->userSession,
			$this->permissionService,
			$this->appManager,
		);
	}

	public function testLoadsDashboardEmbedBeforeTeamsWhenEnabled(): void {
		if (!interface_exists(ITeamWidget::class)) {
			$this->markTestSkipped('Server does not support team dashboard widgets');
		}

		$this->configService->method('getAppValueBool')->with(ConfigService::FRONTEND_ENABLED)->willReturn(true);
		$this->appManager->method('isEnabledForUser')->with('dashboard')->willReturn(true);

		$this->pageController->index();

		$scripts = Util::getScripts();
		$dashboard = array_search('dashboard/js/team-dashboard-widget', $scripts, true);
		$teams = array_search(Application::APP_ID . '/js/teams-main', $scripts, true);
		$this->assertNotFalse($dashboard);
		$this->assertNotFalse($teams);
		$this->assertLessThan($teams, $dashboard);
	}

	/**
	 * Assert that index() provides the provider initial state and returns
	 * the SPA template when the frontend is enabled and a folder provider is
	 * registered.
	 */
	public function testIndexProvidesTeamFolderStateWithProvider(): void {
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
		$this->initialState->expects($this->exactly(3))
			->method('provideInitialState')
			->willReturnCallback(function (string $key, mixed $value) use (&$provided): void {
				$provided[$key] = $value;
			});

		$result = $this->pageController->index();

		$this->assertInstanceOf(TemplateResponse::class, $result);
		$this->assertSame(Application::APP_ID, $result->getApp());
		$this->assertSame('main', $result->getTemplateName());
		$this->assertTrue($provided['teamFolderProviderAvailable']);
		$this->assertTrue($provided['teamFolderProvisioningEnabled']);
		$this->assertTrue($provided['canCreateTeam']);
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
		$this->initialState->expects($this->exactly(3))
			->method('provideInitialState')
			->willReturnCallback(function (string $key, mixed $value) use (&$provided): void {
				$provided[$key] = $value;
			});

		$result = $this->pageController->index();

		$this->assertInstanceOf(TemplateResponse::class, $result);
		$this->assertFalse($provided['teamFolderProviderAvailable']);
		$this->assertFalse($provided['teamFolderProvisioningEnabled']);
		$this->assertFalse($provided['canCreateTeam']);
	}

	/**
	 * Frontend disabled: no initial state is provided and a 404 is returned.
	 */
	public function testIndexReturnsNotFoundWhenFrontendDisabled(): void {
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
