<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Controller;

use OCA\Circles\AuditLog\Operation;
use OCA\Circles\ConfigLexicon;
use OCA\Circles\Controller\SettingsController;
use OCA\Circles\Service\AuditLogService;
use OCA\Circles\Settings\Admin;
use OCA\Circles\Settings\AdminTeamFolders;
use OCP\AppFramework\Http;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Settings\IManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class SettingsControllerTest extends TestCase {
	private IAppConfig&MockObject $appConfig;
	private AuditLogService&MockObject $auditLogService;
	private IGroupManager&MockObject $groupManager;
	private IUserSession&MockObject $userSession;
	private IManager&MockObject $settingsManager;
	private SettingsController $controller;

	protected function setUp(): void {
		parent::setUp();

		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->auditLogService = $this->createMock(AuditLogService::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->settingsManager = $this->createMock(IManager::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testadmin');
		$this->userSession->method('getUser')->willReturn($user);
		$this->groupManager->method('isAdmin')->willReturn(true);

		$this->controller = new SettingsController(
			'circles',
			$this->createMock(IRequest::class),
			$this->appConfig,
			$this->groupManager,
			$this->auditLogService,
			$this->userSession,
			$this->settingsManager,
		);
	}

	public static function dataSetValue(): array {
		return [
			[ConfigLexicon::FEDERATED_TEAMS_ENABLED, 'yes', 'yes'],
			[ConfigLexicon::FEDERATED_TEAMS_ENABLED, 'anything', 'no'],
			[ConfigLexicon::FEDERATED_TEAMS_FRONTAL, 'https://cloud.example.com/', 'https://cloud.example.com/'],
			[ConfigLexicon::TEAM_FOLDER_DEFAULT_QUOTA, '1024', '1024'],
			[ConfigLexicon::TEAM_FOLDER_GROUP_QUOTAS, '{"admin":2048}', '{"admin":2048}'],
		];
	}

	#[DataProvider('dataSetValue')]
	public function testSetValue(string $key, string $value, string $loggedValue): void {
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ConfigUpdated, 'Teams setting "%s" was set to "%s"', [
				'key' => $key,
				'value' => $loggedValue,
			]);

		$this->assertSame(Http::STATUS_OK, $this->controller->setValue($key, $value)->getStatus());
	}

	public static function dataSetInvalidValue(): array {
		return [
			[ConfigLexicon::FEDERATED_TEAMS_FRONTAL, 'not a url'],
			[ConfigLexicon::TEAM_FOLDER_DEFAULT_QUOTA, '-1'],
			[ConfigLexicon::TEAM_FOLDER_GROUP_QUOTAS, '{"admin":-1}'],
			['unknown_key', 'value'],
		];
	}

	#[DataProvider('dataSetInvalidValue')]
	public function testSetInvalidValueNotLogged(string $key, string $value): void {
		foreach (['setAppValueString', 'setAppValueBool', 'setAppValueInt', 'setAppValueArray'] as $method) {
			$this->appConfig->expects($this->never())
				->method($method);
		}
		$this->auditLogService->expects($this->never())
			->method('log');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->setValue($key, $value)->getStatus());
	}

	public static function dataSetValuePermissions(): array {
		return [
			'team folders delegate writes team folder key' => [AdminTeamFolders::class, ConfigLexicon::TEAM_FOLDER_DEFAULT_QUOTA, '1024', Http::STATUS_OK],
			'team folders delegate cannot write federated key' => [AdminTeamFolders::class, ConfigLexicon::FEDERATED_TEAMS_ENABLED, 'yes', Http::STATUS_FORBIDDEN],
			'federated teams delegate writes federated key' => [Admin::class, ConfigLexicon::FEDERATED_TEAMS_ENABLED, 'yes', Http::STATUS_OK],
			'federated teams delegate cannot write team folder key' => [Admin::class, ConfigLexicon::TEAM_FOLDER_DEFAULT_QUOTA, '1024', Http::STATUS_FORBIDDEN],
		];
	}

	#[DataProvider('dataSetValuePermissions')]
	public function testSetValueRespectsKeyDelegation(string $settingsClass, string $key, string $value, int $expectedStatus): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('delegated');
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn($user);

		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->groupManager->method('isAdmin')->willReturn(false);

		$settings = $this->createMock($settingsClass);
		$this->settingsManager = $this->createMock(IManager::class);
		$this->settingsManager->method('getAllAllowedAdminSettings')->willReturn([$settings]);

		$this->controller = new SettingsController(
			'circles',
			$this->createMock(IRequest::class),
			$this->appConfig,
			$this->groupManager,
			$this->auditLogService,
			$this->userSession,
			$this->settingsManager,
		);

		$this->assertSame($expectedStatus, $this->controller->setValue($key, $value)->getStatus());
	}

	public static function dataGetValuesDelegation(): array {
		return [
			'federated teams delegate' => [
				Admin::class,
				[ConfigLexicon::FEDERATED_TEAMS_FRONTAL, ConfigLexicon::FEDERATED_TEAMS_ENABLED],
				[ConfigLexicon::TEAM_FOLDER_DEFAULT_QUOTA, ConfigLexicon::TEAM_FOLDER_GROUP_QUOTAS],
			],
			'team folders delegate' => [
				AdminTeamFolders::class,
				[ConfigLexicon::TEAM_FOLDER_DEFAULT_QUOTA, ConfigLexicon::TEAM_FOLDER_GROUP_QUOTAS],
				[ConfigLexicon::FEDERATED_TEAMS_FRONTAL, ConfigLexicon::FEDERATED_TEAMS_ENABLED],
			],
		];
	}

	#[DataProvider('dataGetValuesDelegation')]
	public function testGetValuesOnlyReturnsSettingsManagedByTheDelegate(string $settingsClass, array $expectedKeys, array $unexpectedKeys): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('delegated');
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn($user);

		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->groupManager->method('isAdmin')->willReturn(false);

		$settings = $this->createMock($settingsClass);
		$this->settingsManager = $this->createMock(IManager::class);
		$this->settingsManager->method('getAllAllowedAdminSettings')->willReturn([$settings]);

		$this->controller = new SettingsController(
			'circles',
			$this->createMock(IRequest::class),
			$this->appConfig,
			$this->groupManager,
			$this->auditLogService,
			$this->userSession,
			$this->settingsManager,
		);

		$data = $this->controller->getValues()->getData();
		foreach ($expectedKeys as $key) {
			$this->assertArrayHasKey($key, $data);
		}
		foreach ($unexpectedKeys as $key) {
			$this->assertArrayNotHasKey($key, $data);
		}
	}

	public function testSetValueForbiddenWhenNoDelegation(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('plain');
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userSession->method('getUser')->willReturn($user);

		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->groupManager->method('isAdmin')->willReturn(false);

		$this->settingsManager = $this->createMock(IManager::class);
		$this->settingsManager->method('getAllAllowedAdminSettings')->willReturn([]);

		$this->controller = new SettingsController(
			'circles',
			$this->createMock(IRequest::class),
			$this->appConfig,
			$this->groupManager,
			$this->auditLogService,
			$this->userSession,
			$this->settingsManager,
		);

		foreach ([ConfigLexicon::TEAM_FOLDER_DEFAULT_QUOTA, ConfigLexicon::FEDERATED_TEAMS_ENABLED] as $key) {
			$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->setValue($key, '1024')->getStatus());
		}
	}
}
