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
use OCA\Circles\Service\PermissionService;
use OCA\Circles\Service\TeamFolderPolicy;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Teams\ITeamManager;
use OCP\Teams\Team;

class TeamFolderController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly ITeamManager $teamManager,
		private readonly TeamFolderPolicy $policy,
		private readonly CircleRequest $circleRequest,
		private readonly PermissionService $permissionService,
		private readonly IGroupManager $groupManager,
		private readonly IUserSession $userSession,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	public function getTeamFolder(string $circleId): DataResponse {
		$this->assertAuthenticatedUserIsMember($circleId);
		$folder = $this->getProvider()->getTeamFolder($circleId);
		if ($folder === null) {
			throw new OCSNotFoundException('No team folder linked to this team');
		}

		return new DataResponse($folder->jsonSerialize());
	}

	#[NoAdminRequired]
	public function upgradeTeamFolder(string $circleId, string $name = ''): DataResponse {
		$circle = $this->getCircle($circleId);
		$user = $this->getAuthenticatedUser();
		$this->assertAuthenticatedUserIsTeamOwnerOrServerAdmin($circleId, $user);

		if (!$this->policy->isTeamFolderProvisioningEnabled() && !$this->groupManager->isAdmin($user->getUID())) {
			throw new OCSException('Team folder provisioning is disabled', Http::STATUS_FORBIDDEN);
		}

		if (!$this->policy->isEligibleCircle($circle)) {
			throw new OCSException('This team cannot have a team folder', Http::STATUS_FORBIDDEN);
		}

		$folder = $this->getProvider()->createTeamFolder(
			new Team(
				teamId: $circle->getSingleId(),
				displayName: trim($name) ?: $circle->getDisplayName(),
				link: null,
			),
			$this->policy->getQuotaForCircle($circle),
		);

		return new DataResponse([
			'success' => true,
			'folderId' => $folder->getId(),
			'folder' => $folder->jsonSerialize(),
		]);
	}

	#[NoAdminRequired]
	public function getLinkableTeamFolders(string $circleId): DataResponse {
		$this->assertAuthenticatedUserIsTeamOwnerOrServerAdmin($circleId);

		return new DataResponse(array_map(
			static fn (\OCP\Teams\TeamFolder $folder): array => $folder->jsonSerialize(),
			$this->getProvider()->getLinkableTeamFolders($circleId),
		));
	}

	#[NoAdminRequired]
	public function linkTeamFolder(string $circleId, int $folderId): DataResponse {
		$this->assertAuthenticatedUserIsTeamOwnerOrServerAdmin($circleId);
		$folder = $this->getProvider()->linkTeamFolder($circleId, $folderId);

		return new DataResponse([
			'success' => true,
			'folderId' => $folder->getId(),
			'folder' => $folder->jsonSerialize(),
		]);
	}

	#[NoAdminRequired]
	public function updateTeamFolderQuota(string $circleId, int $quota): DataResponse {
		$this->assertAuthenticatedUserIsTeamOwnerOrServerAdmin($circleId);
		if ($quota < 0) {
			throw new OCSException('Quota must be a non-negative number', Http::STATUS_BAD_REQUEST);
		}

		$folder = $this->getProvider()->updateTeamFolderQuota($circleId, $quota);

		return new DataResponse([
			'success' => true,
			'folderId' => $folder->getId(),
			'folder' => $folder->jsonSerialize(),
		]);
	}

	#[NoAdminRequired]
	public function enableSharing(string $circleId, bool $enabled): DataResponse {
		$this->assertAuthenticatedUserIsTeamOwnerOrServerAdmin($circleId);
		if (!$enabled) {
			throw new OCSException('Team folder sharing cannot be disabled after activation', Http::STATUS_BAD_REQUEST);
		}
		$this->getCircle($circleId);
		$this->circleRequest->enableTeamFolderSharing($circleId);
		return new DataResponse(['enabled' => true]);
	}

	#[NoAdminRequired]
	public function unlinkTeamFolder(string $circleId, bool $deleteFolder = false): DataResponse {
		$this->assertAuthenticatedUserIsTeamOwnerOrServerAdmin($circleId);
		$provider = $this->getProvider();
		if ($deleteFolder) {
			$changed = $provider->removeTeamFolder($circleId);
		} else {
			$changed = $provider->unlinkTeamFolder($circleId) !== null;
		}
		if (!$changed) {
			throw new OCSNotFoundException('No team folder linked to this team');
		}

		return new DataResponse(['success' => true]);
	}

	private function getProvider(): \OCP\Teams\ITeamFolderProvider {
		$provider = $this->teamManager->getTeamFolderProvider();
		if ($provider === null) {
			throw new OCSNotFoundException('No team folder provider is enabled');
		}

		return $provider;
	}

	private function getCircle(string $circleId): \OCA\Circles\Model\Circle {
		try {
			return $this->circleRequest->getCircle($circleId);
		} catch (CircleNotFoundException) {
			throw new OCSNotFoundException('Team not found');
		}
	}

	private function assertAuthenticatedUserIsMember(string $circleId): void {
		try {
			$this->permissionService->userMustBeMember($this->getAuthenticatedUser()->getUID(), $circleId);
		} catch (InsufficientPermissionException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_FORBIDDEN);
		}
	}

	private function assertAuthenticatedUserIsTeamOwnerOrServerAdmin(string $circleId, ?IUser $user = null): void {
		try {
			$this->permissionService->userMustBeTeamOwnerOrServerAdmin(($user ?? $this->getAuthenticatedUser())->getUID(), $circleId);
		} catch (InsufficientPermissionException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_FORBIDDEN);
		}
	}

	private function getAuthenticatedUser(): IUser {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new OCSException('Authentication required', Http::STATUS_UNAUTHORIZED);
		}

		return $user;
	}
}
