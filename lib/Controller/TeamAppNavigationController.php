<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Controller;

use OCA\Circles\Db\CircleRequest;
use OCA\Circles\Exceptions\CircleNotFoundException;
use OCA\Circles\Exceptions\InsufficientPermissionException;
use OCA\Circles\Model\Member;
use OCA\Circles\Service\CircleService;
use OCA\Circles\Service\FederatedUserService;
use OCA\Circles\Service\PermissionService;
use OCA\Circles\Service\TeamNavigationOrder;
use OCA\Circles\Service\TeamOwnedResourceProviderRegistry;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Teams\ITeamManager;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\TeamFolder;
use OCP\Teams\TeamResource;
use Psr\Log\LoggerInterface;
use Throwable;

class TeamAppNavigationController extends OCSController {
	private const NAVIGATION_SETTING = 'teamsNavigation';

	public function __construct(
		string $appName,
		IRequest $request,
		private CircleRequest $circleRequest,
		private PermissionService $permissionService,
		private IUserSession $userSession,
		private TeamOwnedResourceProviderRegistry $providers,
		private ITeamManager $teamManager,
		private CircleService $circleService,
		private FederatedUserService $federatedUserService,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * @param list<string> $order Navigation entry IDs, first to last
	 * @return DataResponse<Http::STATUS_OK, array{}, array{}>
	 */
	#[NoAdminRequired]
	public function setNavigation(string $circleId, array $order): DataResponse {
		[$user] = $this->authorize($circleId, null, true);
		try {
			$this->saveNavigation($circleId, $user, $order);
		} catch (\Exception $e) {
			throw new OCSException($e->getMessage(), (int)$e->getCode());
		}

		return new DataResponse([]);
	}

	/** @return DataResponse<Http::STATUS_OK, array{entries: list<array{id: string, providerId?: string, entryId?: string}>, providers: array<string, array{entries: list<TeamResource>, canAddResource: bool, entryPermissions: array<string, array{canRename: bool, canDelete: bool}>}>, providerInfo: list<array{id: string, name: string, iconUrl?: string, iconSvg?: string}>, errors: list<string>}, array{}> */
	#[NoAdminRequired]
	public function getNavigation(string $circleId): DataResponse {
		[$user, $member] = $this->authorize($circleId, null, false);
		$userId = $user->getUID();
		$isAdmin = $member->getLevel() >= Member::LEVEL_ADMIN;
		$folder = $this->teamManager->getTeamFolderProvider()?->getTeamFolder($circleId);
		$settings = $this->circleSettings($circleId);
		$navigationIds = $this->getSavedNavigationIds($settings);
		$providerInfo = $this->providers->load();
		[$navigation, $errors] = $this->loadProviderNavigation($circleId, $userId, $isAdmin, $folder);
		$errors = array_values(array_unique([...$providerInfo['errors'], ...$errors]));
		return new DataResponse(['entries' => TeamNavigationOrder::orderedEntries($navigation, $navigationIds, $errors), 'providers' => $navigation, 'providerInfo' => $providerInfo['providers'], 'errors' => $errors]);
	}

	/**
	 * On first create, only entry IDs are needed and the selected provider must succeed.
	 *
	 * @return array{array<string, array{entries: list<TeamResource>, canAddResource: bool, entryPermissions: array<string, array{canRename: bool, canDelete: bool}>}>, list<string>}
	 */
	private function loadProviderNavigation(string $circleId, string $userId, bool $isAdmin, ?TeamFolder $folder, ?string $creatingProviderId = null): array {
		$navigation = [];
		$errors = [];
		foreach ($this->providers->getProviders() as $providerId => $provider) {
			try {
				$entries = $provider->getOwnedByTeam($circleId, $userId, $isAdmin, $folder);
				$navigation[$providerId] = [
					'entries' => $entries,
					'canAddResource' => $creatingProviderId === null && $isAdmin && $provider->canCreateResource($circleId, $userId, $isAdmin, $folder),
					'entryPermissions' => $creatingProviderId === null && $isAdmin ? $this->entryPermissions($provider, $entries, $circleId, $userId) : [],
				];
			} catch (Throwable $e) {
				if ($providerId === $creatingProviderId) {
					throw $e;
				}
				$errors[] = $providerId;
				$this->logger->error('Could not load Teams app navigation', ['provider' => $providerId, 'teamId' => $circleId, 'exception' => $e]);
			}
		}
		return [$navigation, $errors];
	}

	/**
	 * @param list<string>|null $order Navigation entry IDs to save with the new entry
	 * @param string $name Label of the new resource; the team name when empty
	 * @return DataResponse<Http::STATUS_OK, string, array{}>
	 */
	#[NoAdminRequired]
	public function createResource(string $circleId, string $providerId, ?array $order = null, string $name = ''): DataResponse {
		[$user, $member] = $this->authorize($circleId, $providerId, true);
		$teamName = $this->teamName($circleId, $user);
		$userId = $user->getUID();
		$isAdmin = $member->getLevel() >= Member::LEVEL_ADMIN;
		$folder = $this->teamManager->getTeamFolderProvider()?->getTeamFolder($circleId);
		$settings = $this->circleSettings($circleId);
		$navigationIds = $order === null ? $this->getSavedNavigationIds($settings) : TeamNavigationOrder::sanitizeIds($order);
		$provider = $this->providers->getProviders()[$providerId];

		try {
			if (!$provider->canCreateResource($circleId, $userId, $isAdmin, $folder)) {
				throw new OCSException('Adding a resource is not available for this team', Http::STATUS_FORBIDDEN);
			}
			if ($order === null && $navigationIds === []) {
				[$navigation] = $this->loadProviderNavigation($circleId, $userId, $isAdmin, $folder, $providerId);
				$navigationIds = TeamNavigationOrder::defaultIds($navigation);
			}
		} catch (\InvalidArgumentException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_BAD_REQUEST);
		} catch (\OCP\Files\NotPermittedException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_FORBIDDEN);
		}
		if (count($navigationIds) >= TeamNavigationOrder::MAX_ENTRIES) {
			throw new OCSException('Navigation entry limit reached', Http::STATUS_BAD_REQUEST);
		}
		try {
			$resourceId = $provider->createResource($circleId, $teamName, $userId, $isAdmin, $folder, trim($name) !== '' ? trim($name) : $teamName);
		} catch (\InvalidArgumentException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_BAD_REQUEST);
		} catch (\OCP\Files\NotPermittedException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_FORBIDDEN);
		}
		if (!$this->isValidIds([$resourceId])) {
			throw new OCSException('Invalid Teams navigation entry ID', Http::STATUS_BAD_REQUEST);
		}
		$navigationId = $providerId . '-' . $resourceId;
		if (!in_array($navigationId, $navigationIds, true)) {
			array_unshift($navigationIds, $navigationId);
		}
		$this->saveNavigation($circleId, $user, $navigationIds);
		return new DataResponse($resourceId);
	}

	/** @return DataResponse<Http::STATUS_OK, array{}, array{}> */
	#[NoAdminRequired]
	public function renameResource(string $circleId, string $providerId, string $resourceId, string $name): DataResponse {
		[$user, $member] = $this->authorize($circleId, $providerId, true);
		$userId = $user->getUID();
		$isAdmin = $member->getLevel() >= Member::LEVEL_ADMIN;
		$provider = $this->providers->getProviders()[$providerId];

		try {
			if (!$provider->canRenameResource($circleId, $resourceId, $userId, $isAdmin)) {
				throw new OCSException('Renaming this resource is not available for this team', Http::STATUS_FORBIDDEN);
			}
			$provider->renameResource($circleId, $resourceId, $name, $userId, $isAdmin);
		} catch (\InvalidArgumentException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_BAD_REQUEST);
		} catch (\OCP\Files\NotPermittedException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_FORBIDDEN);
		}

		return new DataResponse([]);
	}

	/** @return DataResponse<Http::STATUS_OK, array{}, array{}> */
	#[NoAdminRequired]
	public function deleteResource(string $circleId, string $providerId, string $resourceId): DataResponse {
		[$user, $member] = $this->authorize($circleId, $providerId, true);
		$userId = $user->getUID();
		$isAdmin = $member->getLevel() >= Member::LEVEL_ADMIN;
		$provider = $this->providers->getProviders()[$providerId];

		try {
			if (!$provider->canDeleteResource($circleId, $resourceId, $userId, $isAdmin)) {
				throw new OCSException('Deleting this resource is not available for this team', Http::STATUS_FORBIDDEN);
			}
			$provider->deleteResource($circleId, $resourceId, $userId, $isAdmin);
		} catch (\InvalidArgumentException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_BAD_REQUEST);
		} catch (\OCP\Files\NotPermittedException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_FORBIDDEN);
		}

		$navigationIds = $this->getSavedNavigationIds($this->circleSettings($circleId));
		$navigationId = $providerId . '-' . $resourceId;
		if (in_array($navigationId, $navigationIds, true)) {
			$this->saveNavigation($circleId, $user, array_values(array_diff($navigationIds, [$navigationId])));
		}

		return new DataResponse([]);
	}

	/**
	 * @param list<TeamResource> $entries
	 * @return array<string, array{canRename: bool, canDelete: bool}>
	 */
	private function entryPermissions(ITeamOwnedResourceProvider $provider, array $entries, string $circleId, string $userId): array {
		$permissions = [];
		foreach ($entries as $entry) {
			$permissions[$entry->getId()] = [
				'canRename' => $provider->canRenameResource($circleId, $entry->getId(), $userId, true),
				'canDelete' => $provider->canDeleteResource($circleId, $entry->getId(), $userId, true),
			];
		}
		return $permissions;
	}

	private function teamName(string $circleId, IUser $user): string {
		$team = $this->teamManager->getTeam($circleId, $user->getUID());
		if ($team === null) {
			throw new OCSNotFoundException('Team not found');
		}
		return $team->getDisplayName();
	}

	/** @return array<string, mixed> */
	private function circleSettings(string $circleId): array {
		try {
			return $this->circleRequest->getCircle($circleId)->getSettings();
		} catch (CircleNotFoundException) {
			throw new OCSNotFoundException('Team not found');
		}
	}

	/**
	 * @param array<string, mixed> $settings
	 * @return list<string>
	 */
	private function getSavedNavigationIds(array $settings): array {
		if (!array_key_exists(self::NAVIGATION_SETTING, $settings)) {
			return [];
		}
		$storedOrder = $settings[self::NAVIGATION_SETTING] ?? '[]';
		$order = is_string($storedOrder) ? json_decode($storedOrder, true) : [];
		return TeamNavigationOrder::sanitizeIds(is_array($order) ? $order : []);
	}

	/**
	 * Persist the selected navigation entries and their order together.
	 *
	 * @param list<string> $order
	 */
	private function saveNavigation(string $circleId, IUser $user, array $order): void {
		$order = TeamNavigationOrder::sanitizeIds($order);
		$this->federatedUserService->setLocalCurrentUser($user);
		$this->circleService->updateSetting($circleId, self::NAVIGATION_SETTING, json_encode($order, JSON_THROW_ON_ERROR));
	}

	/** @return array{IUser, Member} */
	private function authorize(string $circleId, ?string $providerId, bool $write): array {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new OCSException('Authentication required', Http::STATUS_UNAUTHORIZED);
		}
		try {
			$member = $this->permissionService->userMustBeMember($user->getUID(), $circleId);
			if ($write) {
				$this->permissionService->memberMustBeAtLeastAdmin($member);
			}
		} catch (InsufficientPermissionException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_FORBIDDEN);
		}
		if ($providerId !== null && !isset($this->providers->getProviders()[$providerId])) {
			throw new OCSNotFoundException('Teams app provider not found');
		}
		return [$user, $member];
	}

	private function isValidIds(array $ids): bool {
		if (!array_is_list($ids) || count($ids) > TeamNavigationOrder::MAX_ENTRIES) {
			return false;
		}
		foreach ($ids as $id) {
			if (!is_string($id) || $id === '' || strlen($id) > 64 || preg_match('/[\x00-\x1f\x7f]/', $id)) {
				return false;
			}
		}
		return true;
	}
}
