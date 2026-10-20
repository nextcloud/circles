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
use OCA\Circles\Service\TeamResourceFavorites;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\Common\Exception\NotPermittedException;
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
	private const NAVIGATION_SETTING = TeamNavigationOrder::SETTING;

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
		private TeamResourceFavorites $favorites,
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

	/** @return DataResponse<Http::STATUS_OK, array{entries: list<array{id: string, providerId?: string, entryId?: string}>, providers: array<string, array{entries: list<TeamResource>, createActions: list<array{id: string, label: string}>}>, providerInfo: list<array{id: string, name: string, iconUrl?: string}>, errors: list<string>, favorites: list<string>}, array{}> */
	#[NoAdminRequired]
	public function getNavigation(string $circleId): DataResponse {
		[$user, $member] = $this->authorize($circleId, null, false);
		$userId = $user->getUID();
		$isAdmin = $member->getLevel() >= Member::LEVEL_ADMIN;
		$folder = $this->teamManager->getTeamFolderProvider()?->getTeamFolder($circleId);
		$settings = $this->circleSettings($circleId);
		$navigationIds = TeamNavigationOrder::fromSettings($settings);
		$providerInfo = $this->providers->load();
		[$navigation, $errors] = $this->loadProviderNavigation($circleId, $userId, $isAdmin, $folder, $navigationIds);
		$errors = array_values(array_unique([...$providerInfo['errors'], ...$errors]));
		$entries = TeamNavigationOrder::orderedEntries($navigation, $navigationIds, $errors);
		$favorites = TeamResourceFavorites::prune($this->favorites->get($userId, $circleId), $entries, $errors);
		return new DataResponse(['entries' => $entries, 'providers' => $navigation, 'providerInfo' => $providerInfo['providers'], 'errors' => $errors, 'favorites' => $favorites]);
	}

	/**
	 * @param list<string> $navigationIds
	 * @return array{array<string, array{entries: list<TeamResource>, createActions: list<array{id: string, label: string}>}>, list<string>}
	 */
	private function loadProviderNavigation(string $circleId, string $userId, bool $isAdmin, ?TeamFolder $folder, array $navigationIds): array {
		$navigation = [];
		$errors = [];
		foreach ($this->providers->getProviders() as $providerId => $provider) {
			try {
				$resourceIds = TeamNavigationOrder::pinnedResourceIds($navigationIds, $providerId);
				$entries = $provider->getOwnedByTeam($circleId, $resourceIds);
				$navigation[$providerId] = [
					'entries' => array_values(array_filter($entries, static fn (TeamResource $entry): bool => in_array($entry->getId(), $resourceIds, true))),
					'createActions' => $isAdmin
						? $this->getCreateActions($provider, $circleId, $userId, $folder)
						: [],
				];
			} catch (Throwable $e) {
				unset($navigation[$providerId]);
				$errors[] = $providerId;
				$this->logger->error('Could not load Teams app navigation', ['provider' => $providerId, 'teamId' => $circleId, 'exception' => $e]);
			}
		}
		return [$navigation, $errors];
	}

	/** @return DataResponse<Http::STATUS_OK, string, array{}> */
	#[NoAdminRequired]
	public function createResource(string $circleId, string $providerId, ?array $order = null, ?string $actionId = null): DataResponse {
		[$user] = $this->authorize($circleId, $providerId, true);
		if ($actionId === null || trim($actionId) === '') {
			throw new OCSException('Teams create action is required', Http::STATUS_BAD_REQUEST);
		}
		$teamName = $this->teamName($circleId, $user);
		$userId = $user->getUID();
		$folder = $this->teamManager->getTeamFolderProvider()?->getTeamFolder($circleId);
		$settings = $this->circleSettings($circleId);
		$navigationIds = $order === null ? TeamNavigationOrder::fromSettings($settings) : TeamNavigationOrder::sanitizeIds($order);
		if ($navigationIds === []) {
			$navigationIds = ['home', 'team-folder'];
		}
		$provider = $this->providers->getProviders()[$providerId];

		try {
			$actions = $this->getCreateActions($provider, $circleId, $userId, $folder);
			if (!in_array($actionId, array_column($actions, 'id'), true)) {
				throw new OCSException('Teams create action is not available', Http::STATUS_FORBIDDEN);
			}
		} catch (\InvalidArgumentException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_BAD_REQUEST);
		} catch (NotPermittedException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_FORBIDDEN);
		} catch (\UnexpectedValueException $e) {
			$this->logger->error('Invalid Teams create actions', ['provider' => $providerId, 'teamId' => $circleId, 'exception' => $e]);
			throw new OCSException('Invalid Teams create actions', Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		if (count($navigationIds) >= TeamNavigationOrder::MAX_ENTRIES) {
			throw new OCSException('Navigation entry limit reached', Http::STATUS_BAD_REQUEST);
		}
		try {
			$resource = $provider->createResourceForAction($actionId, $circleId, $teamName, $userId, $folder);
		} catch (\InvalidArgumentException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_BAD_REQUEST);
		} catch (NotPermittedException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_FORBIDDEN);
		}
		$resourceId = $resource->getId();
		if ($resourceId === '') {
			throw new OCSException('Invalid Teams navigation entry', Http::STATUS_BAD_REQUEST);
		}
		$navigationId = $providerId . '-' . $resourceId;
		if (!in_array($navigationId, $navigationIds, true)) {
			array_unshift($navigationIds, $navigationId);
		}
		$this->saveNavigation($circleId, $user, $navigationIds);
		return new DataResponse($resourceId);
	}

	/** @return DataResponse<Http::STATUS_OK, TeamResource, array{}> */
	#[NoAdminRequired]
	public function renameResource(string $circleId, string $providerId, string $resourceId, string $name): DataResponse {
		[$user] = $this->authorize($circleId, $providerId, true);
		$provider = $this->providers->getProviders()[$providerId];
		try {
			$resource = $this->getOwnedResource($provider, $circleId, $resourceId);
			if (!$resource->canRename()) {
				throw new OCSException('Resource cannot be renamed', Http::STATUS_FORBIDDEN);
			}
			return new DataResponse($provider->renameResource($circleId, $resourceId, $user->getUID(), $name));
		} catch (\InvalidArgumentException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_BAD_REQUEST);
		} catch (NotPermittedException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_FORBIDDEN);
		}
	}

	/** @return DataResponse<Http::STATUS_OK, array{}, array{}> */
	#[NoAdminRequired]
	public function deleteResource(string $circleId, string $providerId, string $resourceId): DataResponse {
		[$user] = $this->authorize($circleId, $providerId, true);
		$provider = $this->providers->getProviders()[$providerId];
		try {
			$resource = $this->getOwnedResource($provider, $circleId, $resourceId);
			if (!$resource->canDelete()) {
				throw new OCSException('Resource cannot be deleted', Http::STATUS_FORBIDDEN);
			}
			$order = TeamNavigationOrder::fromSettings($this->circleSettings($circleId));
			$provider->deleteResource($circleId, $resourceId, $user->getUID());
		} catch (\InvalidArgumentException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_BAD_REQUEST);
		} catch (NotPermittedException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_FORBIDDEN);
		}
		$navigationId = $providerId . '-' . $resourceId;
		if (in_array($navigationId, $order, true)) {
			$this->saveNavigation($circleId, $user, array_values(array_filter($order, static fn (string $id): bool => $id !== $navigationId)));
		}
		return new DataResponse([]);
	}

	private function getOwnedResource(ITeamOwnedResourceProvider $provider, string $circleId, string $resourceId): TeamResource {
		foreach ($provider->getOwnedByTeam($circleId, [$resourceId]) as $resource) {
			if ($resource->getId() === $resourceId) {
				return $resource;
			}
		}
		throw new OCSNotFoundException('Team resource not found');
	}

	/** @return list<array{id: string, label: string}> */
	private function getCreateActions(ITeamOwnedResourceProvider $provider, string $circleId, string $userId, ?TeamFolder $folder): array {
		$actions = $provider->getCreateActions($circleId, $userId, $folder);
		if (!array_is_list($actions)) {
			throw new \UnexpectedValueException('Teams create actions must be a list');
		}
		$ids = [];
		foreach ($actions as $action) {
			if (!is_array($action) || !isset($action['id'], $action['label'])
				|| !is_string($action['id']) || trim($action['id']) === ''
				|| !is_string($action['label']) || trim($action['label']) === ''
				|| in_array($action['id'], $ids, true)) {
				throw new \UnexpectedValueException('Invalid or duplicate Teams create action');
			}
			$ids[] = $action['id'];
		}
		return $actions;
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
}
