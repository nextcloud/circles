<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Sharing\External;

use OC\Files\Filesystem;
use OCA\FederatedFileSharing\Events\FederatedShareAddedEvent;
use OCA\Files_Sharing\BackgroundJob\ExternalShareScanJob;
use OCA\Files_Sharing\Helper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudFederationFactory;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Files\Events\InvalidateMountCacheEvent;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Http\Client\IClientService;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Notification\IManager;
use OCP\OCS\IDiscoveryService;
use OCP\Share\IShare;
use OCP\User\Exceptions\UserNotFoundException;
use Psr\Log\LoggerInterface;

class Manager {
	public function __construct(
		private readonly IDBConnection $connection,
		private readonly \OC\Files\Mount\Manager $mountManager,
		private readonly IClientService $clientService,
		private readonly IManager $notificationManager,
		private readonly IDiscoveryService $discoveryService,
		private readonly ICloudFederationProviderManager $cloudFederationProviderManager,
		private readonly ICloudFederationFactory $cloudFederationFactory,
		private readonly IGroupManager $groupManager,
		private readonly IEventDispatcher $eventDispatcher,
		private readonly LoggerInterface $logger,
		private readonly IRootFolder $rootFolder,
		private readonly ISetupManager $setupManager,
		private readonly ExternalShareMapper $externalShareMapper,
		private readonly IJobList $jobList,
	) {
	}

	/**
	 * Add new server-to-server share.
	 *
	 * @throws Exception
	 * @throws NotPermittedException
	 * @throws UserNotFoundException
	 */
	public function addShare(ExternalShare $externalShare, IUser|IGroup $shareWith): void
    {
    }

	public function getShare(string $id, IUser $user): ExternalShare|false
    {
    }

	public function getShareByToken(string $token): ExternalShare|false
    {
    }

	/**
	 * Accept server-to-server share.
	 *
	 * @return bool True if the share could be accepted, false otherwise
	 */
	public function acceptShare(ExternalShare $externalShare, IUser $user): bool
    {
    }

	/**
	 * Decline server-to-server share
	 *
	 * @return bool True if the share could be declined, false otherwise
	 */
	public function declineShare(ExternalShare $externalShare, Iuser $user): bool
    {
    }

	public function processNotification(ExternalShare $remoteShare, IUser $user): void
    {
    }

	/**
	 * Try to send accept message to ocm end-point
	 *
	 * @param 'accept'|'decline' $feedback
	 * @return array|false
	 */
	protected function tryOCMEndPoint(ExternalShare $externalShare, string $feedback)
    {
    }

	/**
	 * remove '/user/files' from the path and trailing slashes
	 */
	protected function stripPath(IUser $user, string $path): string
    {
    }

	public function getMountManager(): \OC\Files\Mount\Manager
    {
    }

	public function setMountPoint(IUser $user, string $source, string $target): bool
    {
    }

	public function removeShare(IUser $user, string $mountPoint): bool
    {
    }

	/**
	 * Remove re-shares from share table and mapping in the federated_reshares table
	 */
	protected function removeReShares(string $mountPointId): void
    {
    }

	/**
	 * Remove all shares for user $uid if the user was deleted.
	 */
	public function removeUserShares(IUser $user): bool
    {
    }

	public function removeGroupShares(IGroup $group): bool
    {
    }

	/**
	 * Return a list of shares which are not yet accepted by the user.
	 *
	 * @return list<ExternalShare> list of open server-to-server shares
	 */
	public function getOpenShares(IUser $user): array
    {
    }

	/**
	 * Return a list of shares which are accepted by the user.
	 *
	 * @return list<ExternalShare> list of accepted server-to-server shares
	 */
	public function getAcceptedShares(IUser $user): array
    {
    }

	/**
	 * Update the access token for a share.
	 *
	 * @param string $refreshToken The refresh token to identify the share
	 * @param string $accessToken The new access token to store
	 */
	public function updateAccessToken(string $refreshToken, string $accessToken, int $expiresAt): void
    {
    }
}
