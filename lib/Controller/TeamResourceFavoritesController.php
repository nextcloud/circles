<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Controller;

use OCA\Circles\Exceptions\InsufficientPermissionException;
use OCA\Circles\Service\PermissionService;
use OCA\Circles\Service\TeamResourceFavorites;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Stores the current user's ordered favorite navigation entries of a team.
 * They are read together with the team navigation.
 */
class TeamResourceFavoritesController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly TeamResourceFavorites $favorites,
		private readonly PermissionService $permissionService,
		private readonly IUserSession $userSession,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * @param list<string> $favorites Navigation entry ids, first to last
	 * @return DataResponse<Http::STATUS_OK, array{favorites: list<string>}, array{}>
	 */
	#[NoAdminRequired]
	public function setFavorites(string $circleId, array $favorites): DataResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new OCSException('Authentication required', Http::STATUS_UNAUTHORIZED);
		}
		try {
			$this->permissionService->userMustBeMember($user->getUID(), $circleId);
		} catch (InsufficientPermissionException $e) {
			throw new OCSException($e->getMessage(), Http::STATUS_FORBIDDEN);
		}

		return new DataResponse(['favorites' => $this->favorites->set($user->getUID(), $circleId, $favorites)]);
	}
}
