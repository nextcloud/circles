<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles;

use OCA\Circles\Model\ShareWrapper;
use OCA\Circles\Service\FederatedUserService;
use OCA\Circles\Service\ShareWrapperService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Teams\ITeamResourceProvider;
use OCP\Teams\TeamResource;
use Psr\Log\LoggerInterface;

class FileSharingTeamResourceProvider implements ITeamResourceProvider {
	public function __construct(
		private IL10N $l10n,
		private ?CirclesManager $circlesManager,
		private ShareWrapperService $shareWrapperService,
		private IURLGenerator $urlGenerator,
		private IUserSession $userSession,
		private FederatedUserService $federatedUserService,
		private LoggerInterface $logger,
	) {
	}

	public function getId(): string {
		return 'files';
	}

	public function getName(): string {
		return $this->l10n->t('Files');
	}

	public function getIconSvg(): string {
		return '<svg xmlns="http://www.w3.org/2000/svg" id="mdi-folder" viewBox="0 0 24 24"><path d="M10,4H4C2.89,4 2,4.89 2,6V18A2,2 0 0,0 4,20H20A2,2 0 0,0 22,18V8C22,6.89 21.1,6 20,6H12L10,4Z" /></svg>';
	}

	public function getSharedWith(string $teamId): array {
		if (!$this->circlesManager) {
			return [];
		}

		$shares = $this->shareWrapperService->filterAccessibleShares($this->shareWrapperService->getSharesToCircle($teamId));

		return $this->convertWrappedShareToResource($shares);
	}

	/**
	 * @return array<string, TeamResource[]>
	 */
	public function getSharedWithList(array $teams, string $resourceId): array {
		$shares = $data = [];
		$accessibleShares = $this->shareWrapperService->filterAccessibleShares($this->shareWrapperService->getSharesToCircles($teams, $resourceId));
		foreach ($accessibleShares as $share) {
			$shares[$share->getSharedWith()][] = $share;
		}
		foreach ($teams as $teamId) {
			$data[$teamId] = $this->convertWrappedShareToResource($shares[$teamId] ?? []);
		}

		return $data;
	}

	/**
	 * convert list of ShareWrapper to TeamResource
	 *
	 * @param ShareWrapper[] $shares
	 * @return TeamResource[]
	 */
	private function convertWrappedShareToResource(array $shares): array {
		usort($shares, function ($a, $b) {
			return (int)($b->getItemType() === 'folder') - (int)($a->getItemType() === 'folder');
		});
		$userId = $this->userSession->getUser()?->getUID();
		$childFileTargets = $this->getChildFileTargets($userId, $shares);
		return array_map(function (ShareWrapper $shareWrapper) use ($userId, $childFileTargets) {
			$isFolder = $shareWrapper->getItemType() === 'folder';
			return new TeamResource(
				$this,
				(string)$shareWrapper->getFileSource(),
				basename($this->getPathForUser($shareWrapper, $userId, $childFileTargets)),
				$this->urlGenerator->getAbsoluteURL('/index.php/f/' . $shareWrapper->getFileSource()),
				iconSvg: $isFolder ? '<svg xmlns="http://www.w3.org/2000/svg" id="mdi-folder" viewBox="0 0 24 24"><path d="M10,4H4C2.89,4 2,4.89 2,6V18A2,2 0 0,0 4,20H20A2,2 0 0,0 22,18V8C22,6.89 21.1,6 20,6H12L10,4Z" /></svg>' : null,
				iconURL: !$isFolder ?
					$this->urlGenerator->linkToRouteAbsolute('core.preview.getPreviewByFileId', ['fileId' => $shareWrapper->getFileSource(), 'mimeFallback' => true, ])
					: null,
			);
		}, $shares);
	}

	/**
	 * Path of the shared file as the user sees it in their own Files
	 *
	 * @param array<int, string> $childFileTargets file_target of the user's child shares, indexed by parent share id
	 */
	private function getPathForUser(ShareWrapper $share, ?string $userId, array $childFileTargets): string {
		// owners get the file cache path, since the share target keeps the original name
		if ($userId === $share->getShareOwner() && $share->hasFileCache()) {
			$storage = $share->getFileCache()->getStorage();
			// only home storage paths end with the file name
			if (str_starts_with($storage, 'home::') || str_starts_with($storage, 'object::user:')) {
				return $share->getFileCache()->getPath();
			}
		}

		// members get their child share target, or the share target
		return $childFileTargets[(int)$share->getId()] ?? $share->getFileTarget();
	}

	/**
	 * @param ShareWrapper[] $shares
	 * @return array<int, string> file_target of the user's child shares, indexed by parent share id
	 */
	private function getChildFileTargets(?string $userId, array $shares): array {
		if ($userId === null) {
			return [];
		}

		try {
			return $this->shareWrapperService->getChildFileTargets(
				$this->federatedUserService->getLocalFederatedUser($userId)->getSingleId(),
				array_map(fn (ShareWrapper $share): int => (int)$share->getId(), $shares)
			);
		} catch (\Exception $e) {
			$this->logger->warning('could not get child shares of ' . $userId, ['exception' => $e]);
			return [];
		}
	}

	public function isSharedWithTeam(string $teamId, string $resourceId): bool {
		if (!$this->circlesManager) {
			return false;
		}

		return count(array_filter($this->getSharedWith($teamId), function (TeamResource $resource) use ($resourceId) {
			return $resource->getId() === $resourceId;
		})) !== 0;
	}

	public function getTeamsForResource(string $resourceId): array {
		if (!$this->circlesManager) {
			return [];
		}

		$shares = $this->shareWrapperService->getSharesByFileId((int)$resourceId);

		return array_map(function ($share) {
			return $share->getSharedWith();
		}, $shares);
	}
}
