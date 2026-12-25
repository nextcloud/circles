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

/**
 * Team-level order of the tabs shown on a team's page.
 *
 * The order is stored in the circle settings, which regular members cannot
 * read through the circle serialization (settings are only serialized for
 * admins), so this controller exposes it to every member while restricting
 * writes to team admins and above.
 */
class TeamTabsController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly CircleRequest $circleRequest,
		private readonly CircleService $circleService,
		private readonly FederatedUserService $federatedUserService,
		private readonly PermissionService $permissionService,
		private readonly IUserSession $userSession,
		private readonly TeamOwnedResourceProviderRegistry $providers,
		private readonly ITeamManager $teamManager,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/** @return DataResponse<Http::STATUS_OK, array{order: list<string>, entries: list<array{id: string, providerId?: string, entryId?: string}>, providers: array<string, array{entries: list<TeamResource>, createActions: list<array{id: string, label: string}>}>, providerInfo: list<array{id: string, name: string, iconSvg?: string}>, errors: list<string>}, array{}> */
	#[NoAdminRequired]
	public function getTabOrder(string $circleId): DataResponse {
		[$user, $member] = $this->authorize($circleId);
		$userId = $user->getUID();
		$isAdmin = $member->getLevel() >= Member::LEVEL_ADMIN;
		$folder = $this->teamManager->getTeamFolderProvider()?->getTeamFolder($circleId);
		$navigationIds = $this->navigationOrder($circleId);
		[$navigation, $providerInfo, $errors] = $this->loadProviderNavigation($circleId, $userId, $isAdmin, $folder, $navigationIds);
		return new DataResponse([
			'order' => $navigationIds,
			'entries' => TeamNavigationOrder::orderedEntries($navigation, $navigationIds, $errors),
			'providers' => $navigation,
			'providerInfo' => $providerInfo,
			'errors' => $errors,
		]);
	}

	/**
	 * @param list<string> $order Navigation entry IDs, first to last
	 * @return DataResponse<Http::STATUS_OK, array{}, array{}>
	 */
	#[NoAdminRequired]
	public function setTabOrder(string $circleId, array $order): DataResponse {
		[$user] = $this->authorize($circleId, write: true);
		try {
			$this->saveTabOrder($circleId, $user, $order);
		} catch (\Exception $e) {
			throw new OCSException($e->getMessage(), (int)$e->getCode());
		}

		return new DataResponse([]);
	}

	/**
	 * @param list<string> $navigationIds
	 * @return array{array<string, array{entries: list<TeamResource>, createActions: list<array{id: string, label: string}>}>, list<array{id: string, name: string, iconSvg?: string}>, list<string>}
	 */
	private function loadProviderNavigation(string $circleId, string $userId, bool $isAdmin, ?TeamFolder $folder, array $navigationIds): array {
		$navigation = [];
		$providerInfo = [];
		$metadataErrors = [];
		$navigationErrors = [];
		$discovery = $this->providers->getProviders();
		foreach ($discovery['providers'] as $providerId => $provider) {
			try {
				$name = $provider->getName();
				if (trim($name) === '') {
					throw new \UnexpectedValueException('Invalid Teams app provider name: ' . $providerId);
				}
				$iconSvg = $provider->getIconSvg();
				$descriptor = ['id' => $providerId, 'name' => $name];
				if (trim($iconSvg) !== '') {
					$descriptor['iconSvg'] = $iconSvg;
				}
				$providerInfo[] = $descriptor;
			} catch (Throwable $e) {
				$metadataErrors[] = $providerId;
				$this->logger->error('Could not load Teams app provider', ['app' => $providerId, 'exception' => $e]);
			}
			try {
				$resourceIds = TeamNavigationOrder::pinnedResourceIds($navigationIds, $providerId);
				$entries = $provider->getOwnedByTeam($circleId, $resourceIds);
				$navigation[$providerId] = [
					'entries' => array_values(array_filter($entries, static fn (TeamResource $entry): bool => $entry->getId() !== '')),
					'createActions' => $isAdmin
						? $this->getCreateActions($provider, $circleId, $userId, $folder)
						: [],
				];
			} catch (Throwable $e) {
				$navigationErrors[] = $providerId;
				$this->logger->error('Could not load Teams app navigation', ['provider' => $providerId, 'teamId' => $circleId, 'exception' => $e]);
			}
		}
		$errors = array_values(array_unique([...$discovery['errors'], ...$metadataErrors, ...$navigationErrors]));
		return [$navigation, $providerInfo, $errors];
	}

	/** @return DataResponse<Http::STATUS_OK, string, array{}> */
	#[NoAdminRequired]
	public function createResource(string $circleId, string $providerId, ?array $order = null, ?string $actionId = null): DataResponse {
		[$user, $provider] = $this->authorizeProvider($circleId, $providerId);
		if ($actionId === null || trim($actionId) === '') {
			throw new OCSException('Teams create action is required', Http::STATUS_BAD_REQUEST);
		}
		$teamName = $this->teamName($circleId, $user);
		$userId = $user->getUID();
		$folder = $this->teamManager->getTeamFolderProvider()?->getTeamFolder($circleId);
		$navigationIds = $order === null ? $this->navigationOrder($circleId) : TeamNavigationOrder::sanitizeIds($order);
		$navigationIds = $navigationIds ?: TeamNavigationOrder::DEFAULT_ORDER;

		try {
			$actions = $this->getCreateActions($provider, $circleId, $userId, $folder);
		} catch (\InvalidArgumentException|NotPermittedException $e) {
			throw $this->providerError($e);
		} catch (\UnexpectedValueException $e) {
			$this->logger->error('Invalid Teams create actions', ['provider' => $providerId, 'teamId' => $circleId, 'exception' => $e]);
			throw new OCSException('Invalid Teams create actions', Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		if (!in_array($actionId, array_column($actions, 'id'), true)) {
			throw new OCSException('Teams create action is not available', Http::STATUS_FORBIDDEN);
		}
		if (count($navigationIds) >= TeamNavigationOrder::MAX_ENTRIES) {
			throw new OCSException('Navigation entry limit reached', Http::STATUS_BAD_REQUEST);
		}
		try {
			$resource = $provider->createResourceForAction($actionId, $circleId, $teamName, $userId, $folder);
		} catch (\InvalidArgumentException|NotPermittedException $e) {
			throw $this->providerError($e);
		}
		$resourceId = $resource->getId();
		if ($resourceId === '') {
			throw new OCSException('Invalid Teams navigation entry', Http::STATUS_BAD_REQUEST);
		}
		$navigationId = $providerId . '-' . $resourceId;
		if (!in_array($navigationId, $navigationIds, true)) {
			array_unshift($navigationIds, $navigationId);
		}
		$this->saveTabOrder($circleId, $user, $navigationIds);
		return new DataResponse($resourceId);
	}

	/** @return DataResponse<Http::STATUS_OK, TeamResource, array{}> */
	#[NoAdminRequired]
	public function renameResource(string $circleId, string $providerId, string $resourceId, string $name): DataResponse {
		[$user, $provider] = $this->authorizeProvider($circleId, $providerId);
		try {
			$resource = $this->getOwnedResource($provider, $circleId, $resourceId);
			if (!$resource->canRename()) {
				throw new OCSException('Resource cannot be renamed', Http::STATUS_FORBIDDEN);
			}
			return new DataResponse($provider->renameResource($circleId, $resourceId, $user->getUID(), $name));
		} catch (\InvalidArgumentException|NotPermittedException $e) {
			throw $this->providerError($e);
		}
	}

	/** @return DataResponse<Http::STATUS_OK, array{}, array{}> */
	#[NoAdminRequired]
	public function deleteResource(string $circleId, string $providerId, string $resourceId): DataResponse {
		[$user, $provider] = $this->authorizeProvider($circleId, $providerId);
		try {
			$resource = $this->getOwnedResource($provider, $circleId, $resourceId);
			if (!$resource->canDelete()) {
				throw new OCSException('Resource cannot be deleted', Http::STATUS_FORBIDDEN);
			}
			$order = $this->navigationOrder($circleId);
			$provider->deleteResource($circleId, $resourceId, $user->getUID());
		} catch (\InvalidArgumentException|NotPermittedException $e) {
			throw $this->providerError($e);
		}
		$navigationId = $providerId . '-' . $resourceId;
		if (in_array($navigationId, $order, true)) {
			$this->saveTabOrder($circleId, $user, array_values(array_filter($order, static fn (string $id): bool => $id !== $navigationId)));
		}
		return new DataResponse([]);
	}

	private function providerError(\InvalidArgumentException|NotPermittedException $e): OCSException {
		return new OCSException($e->getMessage(), $e instanceof NotPermittedException ? Http::STATUS_FORBIDDEN : Http::STATUS_BAD_REQUEST);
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
		$ids = [];
		foreach ($actions as $action) {
			if (trim($action['id']) === ''
				|| trim($action['label']) === ''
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

	/** @return list<string> */
	private function navigationOrder(string $circleId): array {
		try {
			return TeamNavigationOrder::fromSettings($this->circleRequest->getCircle($circleId)->getSettings());
		} catch (CircleNotFoundException) {
			throw new OCSNotFoundException('Team not found');
		}
	}

	/**
	 * Persist the selected navigation entries and their order together.
	 *
	 * @param list<string> $order
	 */
	private function saveTabOrder(string $circleId, IUser $user, array $order): void {
		$order = TeamNavigationOrder::sanitizeIds($order);
		$this->federatedUserService->setLocalCurrentUser($user);
		$this->circleService->updateSetting($circleId, TeamNavigationOrder::SETTING, json_encode($order, JSON_THROW_ON_ERROR));
	}

	/** @return array{IUser, Member} */
	private function authorize(string $circleId, bool $write = false): array {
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
		return [$user, $member];
	}

	/** @return array{IUser, ITeamOwnedResourceProvider} */
	private function authorizeProvider(string $circleId, string $providerId): array {
		[$user] = $this->authorize($circleId, write: true);
		$provider = $this->providers->getProviders()['providers'][$providerId] ?? throw new OCSNotFoundException('Teams app provider not found');
		return [$user, $provider];
	}
}
