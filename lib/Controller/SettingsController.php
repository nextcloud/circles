<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Controller;

use OCA\Circles\AuditLog\Operation;
use OCA\Circles\ConfigLexicon;
use OCA\Circles\Service\AuditLogService;
use OCA\Circles\Service\ConfigService;
use OCA\Circles\Settings\Admin;
use OCA\Circles\Settings\AdminTeamFolders;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Settings\IManager;

class SettingsController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IAppConfig $appConfig,
		private readonly IGroupManager $groupManager,
		private readonly AuditLogService $auditLogService,
		private readonly IUserSession $userSession,
		private readonly IManager $settingsManager,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Settings keys and the delegated settings class allowed to manage them.
	 *
	 * @var array<string, class-string>
	 */
	private const KEY_SETTINGS_MAP = [
		ConfigLexicon::FEDERATED_TEAMS_FRONTAL => Admin::class,
		ConfigLexicon::FEDERATED_TEAMS_ENABLED => Admin::class,
		ConfigLexicon::TEAM_FOLDER_DEFAULT_QUOTA => AdminTeamFolders::class,
		ConfigLexicon::TEAM_FOLDER_GROUP_QUOTAS => AdminTeamFolders::class,
	];

	/**
	 * Both delegated settings forms share this endpoint, so the middleware accepts
	 * either delegation; the per-key check below enforces which one may write
	 * each key. Multiple classes cannot be expressed with the repeated attribute,
	 * which is why the annotation is used here.
	 *
	 * @AuthorizedAdminSetting(settings=OCA\Circles\Settings\Admin;OCA\Circles\Settings\AdminTeamFolders)
	 */
	public function setValue(string $key, string $value): DataResponse {
		$requiredSettings = self::KEY_SETTINGS_MAP[$key] ?? null;
		if ($requiredSettings !== null && !$this->canManageSettings($requiredSettings)) {
			return new DataResponse(['data' => ['message' => 'insufficient permissions for this key']], Http::STATUS_FORBIDDEN);
		}

		if ($key === ConfigLexicon::FEDERATED_TEAMS_FRONTAL) {
			if ($this->setFrontalValue($value)) {
				$this->logSetting($key, $value);
				return $this->getValues();
			}

			return new DataResponse(['data' => ['message' => 'wrongly formated value']], Http::STATUS_BAD_REQUEST);
		}

		if ($key === ConfigLexicon::FEDERATED_TEAMS_ENABLED) {
			$this->appConfig->setAppValueBool(ConfigLexicon::FEDERATED_TEAMS_ENABLED, $value === 'yes');
			$this->logSetting($key, $value === 'yes' ? 'yes' : 'no');
			return $this->getValues();
		}

		if ($key === ConfigLexicon::TEAM_FOLDER_DEFAULT_QUOTA) {
			if (!is_numeric($value) || (int)$value < 0) {
				return new DataResponse(['data' => ['message' => 'quota must be a non-negative integer']], Http::STATUS_BAD_REQUEST);
			}

			$this->appConfig->setAppValueInt(ConfigLexicon::TEAM_FOLDER_DEFAULT_QUOTA, (int)$value);
			$this->logSetting($key, (string)(int)$value);
			return $this->getValues();
		}

		if ($key === ConfigLexicon::TEAM_FOLDER_GROUP_QUOTAS) {
			$quotas = json_decode($value, true);
			if (!is_array($quotas) || !$this->areValidGroupQuotas($quotas)) {
				return new DataResponse(['data' => ['message' => 'group quotas must be a mapping of group IDs to non-negative integers']], Http::STATUS_BAD_REQUEST);
			}

			$this->appConfig->setAppValueArray(ConfigLexicon::TEAM_FOLDER_GROUP_QUOTAS, $quotas);
			$this->logSetting($key, (string)json_encode($quotas));
			return $this->getValues();
		}

		return new DataResponse(['data' => ['message' => 'unsupported key']], Http::STATUS_BAD_REQUEST);
	}

	#[AuthorizedAdminSetting(settings: AdminTeamFolders::class)]
	public function getValues(): DataResponse {
		$values = [];
		if ($this->canManageSettings(Admin::class)) {
			$values[ConfigLexicon::FEDERATED_TEAMS_FRONTAL] = $this->getFrontalValue() ?? '';
			$values[ConfigLexicon::FEDERATED_TEAMS_ENABLED] = $this->appConfig->getAppValueBool(ConfigLexicon::FEDERATED_TEAMS_ENABLED);
		}
		if ($this->canManageSettings(AdminTeamFolders::class)) {
			$values[ConfigLexicon::TEAM_FOLDER_DEFAULT_QUOTA] = $this->appConfig->getAppValueInt(ConfigLexicon::TEAM_FOLDER_DEFAULT_QUOTA, 0);
			$values[ConfigLexicon::TEAM_FOLDER_GROUP_QUOTAS] = $this->appConfig->getAppValueArray(ConfigLexicon::TEAM_FOLDER_GROUP_QUOTAS, []);
		}

		return new DataResponse($values);
	}

	#[AuthorizedAdminSetting(settings: AdminTeamFolders::class)]
	public function getGroups(string $search = ''): DataResponse {
		return new DataResponse(array_map(
			static fn (\OCP\IGroup $group): array => [
				'id' => $group->getGID(),
				'label' => $group->getDisplayName(),
			],
			$this->groupManager->search($search, 100),
		));
	}

	/**
	 * Whether the current user is a full admin or was delegated the given
	 * settings class through an authorized group.
	 *
	 * @param class-string $settingsClass
	 */
	private function canManageSettings(string $settingsClass): bool {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return false;
		}

		if ($this->groupManager->isAdmin($user->getUID())) {
			return true;
		}

		foreach ($this->settingsManager->getAllAllowedAdminSettings($user) as $settings) {
			if ($settings instanceof $settingsClass) {
				return true;
			}
		}

		return false;
	}

	private function logSetting(string $key, string $value): void {
		$this->auditLogService->log(Operation::ConfigUpdated, 'Teams setting "%s" was set to "%s"', [
			'key' => $key,
			'value' => $value,
		]);
	}

	/** @param array<mixed> $quotas */
	private function areValidGroupQuotas(array $quotas): bool {
		foreach ($quotas as $groupId => $quota) {
			if (!is_string($groupId) || $groupId === '' || !is_int($quota) || $quota < 0) {
				return false;
			}
		}

		return true;
	}

	private function setFrontalValue(string $url): bool {
		[$scheme, $cloudId, $path] = $this->parseFrontalAddress($url);
		if (is_null($scheme)) {
			return false;
		}

		$this->appConfig->setAppValueString(ConfigLexicon::FEDERATED_TEAMS_FRONTAL, $url);
		$this->appConfig->setAppValueString(ConfigService::FRONTAL_CLOUD_SCHEME, $scheme);
		$this->appConfig->setAppValueString(ConfigService::FRONTAL_CLOUD_ID, $cloudId);
		$this->appConfig->setAppValueString(ConfigService::FRONTAL_CLOUD_PATH, $path);

		return true;
	}

	private function getFrontalValue(): ?string {
		if ($this->appConfig->hasAppKey(ConfigLexicon::FEDERATED_TEAMS_FRONTAL)) {
			return $this->appConfig->getAppValueString(ConfigLExicon::FEDERATED_TEAMS_FRONTAL);
		}

		if (!$this->appConfig->hasAppKey(ConfigService::FRONTAL_CLOUD_SCHEME)
			|| !$this->appConfig->hasAppKey(ConfigService::FRONTAL_CLOUD_ID)
			|| !$this->appConfig->hasAppKey(ConfigService::FRONTAL_CLOUD_PATH)) {
			return null;
		}

		return $this->appConfig->getAppValueString(ConfigService::FRONTAL_CLOUD_SCHEME) . '://'
			. $this->appConfig->getAppValueString(ConfigService::FRONTAL_CLOUD_ID)
			. $this->appConfig->getAppValueString(ConfigService::FRONTAL_CLOUD_PATH) . '/';
	}

	private function parseFrontalAddress(string $url): ?array {
		$scheme = parse_url($url, PHP_URL_SCHEME);
		$cloudId = parse_url($url, PHP_URL_HOST);
		$cloudIdPort = parse_url($url, PHP_URL_PORT);
		$path = parse_url($url, PHP_URL_PATH);

		if (is_bool($scheme) || is_bool($cloudId) || is_null($scheme) || is_null($cloudId)) {
			return null;
		}

		if (is_null($path) || is_bool($path)) {
			$path = '';
		}
		$path = rtrim($path, '/');
		if (!is_null($cloudIdPort)) {
			$cloudId .= ':' . ((string)$cloudIdPort);
		}

		return [$scheme, $cloudId, $path];
	}
}
