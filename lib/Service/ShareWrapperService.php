<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Service;

use Exception;
use OCA\Circles\Db\ShareWrapperRequest;
use OCA\Circles\Exceptions\RequestBuilderException;
use OCA\Circles\Exceptions\ShareWrapperNotFoundException;
use OCA\Circles\Model\FederatedUser;
use OCA\Circles\Model\FileCacheWrapper;
use OCA\Circles\Model\Probes\CircleProbe;
use OCA\Circles\Model\ShareWrapper;
use OCA\Circles\Tools\Exceptions\InvalidItemException;
use OCA\Circles\Tools\Traits\TDeserialize;
use OCA\Circles\Tools\Traits\TStringTools;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\Share\IShare;

/**
 * Class ShareWrapperService
 *
 * @package OCA\Circles\Service
 */
class ShareWrapperService {
	use TStringTools;
	use TDeserialize;

	public const CACHE_SHARED_WITH = 'circles/getSharedWith';
	public const CACHE_SHARED_WITH_TTL = 900;
	private const CACHE_GENERATION = 'generation';
	private const CACHE_GENERATION_TTL = 86400;

	private ICache $cache;

	public function __construct(
		ICacheFactory $cacheFactory,
		private ShareWrapperRequest $shareWrapperRequest,
	) {
		$this->cache = $cacheFactory->createDistributed(self::CACHE_SHARED_WITH);
	}

	/**
	 * @throws RequestBuilderException
	 * @throws ShareWrapperNotFoundException
	 */
	public function searchShare(string $singleId, int $nodeId): ShareWrapper {
		return $this->shareWrapperRequest->searchShare($singleId, $nodeId);
	}

	/**
	 * @throws NotFoundException
	 */
	public function save(IShare $share): void {
		$this->shareWrapperRequest->save($share);
		$this->clearCacheForCircle($share->getSharedWith());
	}

	public function update(ShareWrapper $shareWrapper): void {
		$this->shareWrapperRequest->update($shareWrapper);
		$this->clearCacheForCircle($shareWrapper->getSharedWith());
	}

	public function updateChildPermissions(ShareWrapper $shareWrapper): void {
		$this->shareWrapperRequest->updateChildPermissions($shareWrapper);
		$this->clearCacheForCircle($shareWrapper->getSharedWith());
	}

	public function delete(ShareWrapper $shareWrapper): void {
		$this->shareWrapperRequest->delete((int)$shareWrapper->getId());
		$this->clearCacheForCircle($shareWrapper->getSharedWith());
	}

	/**
	 * @throws Exception
	 */
	public function deleteUserSharesToCircle(string $circleId, string $userId): void {
		if ($userId === '') {
			throw new Exception('$initiator cannot be empty');
		}

		$this->shareWrapperRequest->deleteSharesToCircle($circleId, $userId);
		// Clear cache for the entire circle as we don't know all affected users
		$this->clearCacheForCircle($circleId);
	}

	public function deleteAllSharesToCircle(string $circleId): void {
		$this->shareWrapperRequest->deleteSharesToCircle($circleId, '');
		$this->clearCacheForCircle($circleId);
	}

	/**
	 * @return ShareWrapper[]
	 * @throws RequestBuilderException
	 */
	public function getSharesToCircle(
		string $circleId,
		?FederatedUser $shareRecipient = null,
		?FederatedUser $shareInitiator = null,
		bool $completeDetails = false,
	): array {
		return $this->shareWrapperRequest->getSharesToCircle(
			$circleId,
			$shareRecipient,
			$shareInitiator,
			$completeDetails
		);
	}

	/**
	 * @return ShareWrapper[]
	 */
	public function getSharesToCircles(array $circleIds, ?string $fileId = null): array {
		return $this->shareWrapperRequest->getSharesToCircles($circleIds, $fileId);
	}

	/**
	 * @throws ShareWrapperNotFoundException
	 * @throws RequestBuilderException
	 */
	public function getShareById(int $shareId, ?FederatedUser $federatedUser = null): ShareWrapper {
		return $this->shareWrapperRequest->getShareById($shareId, $federatedUser);
	}

	/**
	 * @return ShareWrapper[]
	 * @throws RequestBuilderException
	 */
	public function getSharesByFileId(int $fileId, bool $getData = false): array {
		return $this->shareWrapperRequest->getSharesByFileId($fileId, $getData);
	}

	/**
	 * @return ShareWrapper[]
	 * @throws RequestBuilderException
	 */
	public function getSharesByFileIds(array $fileIds, bool $getData = false, bool $getChild = false): array {
		return $fileIds === [] ? [] : $this->shareWrapperRequest->getSharesByFileIds($fileIds, $getData, $getChild);
	}

	/**
	 * @throws RequestBuilderException
	 * @throws ShareWrapperNotFoundException
	 */
	public function getShareByToken(string $token, ?FederatedUser $federatedUser = null): ShareWrapper {
		return $this->shareWrapperRequest->getShareByToken($token, $federatedUser);
	}

	/**
	 * @return ShareWrapper[]
	 * @throws RequestBuilderException
	 */
	public function getSharedWith(
		FederatedUser $federatedUser,
		int $nodeId,
		?CircleProbe $probe,
	): array {
		$key = $this->generateSharedWithCacheKey($federatedUser, $nodeId, $probe->getChecksum());

		$cachedData = $this->cache->get($key);
		try {
			if (!is_string($cachedData)) {
				throw new InvalidItemException();
			}

			return $this->refreshFileCaches($this->deserializeList($cachedData, ShareWrapper::class));
		} catch (InvalidItemException) {
			// Cache miss, continue to fetch from database
		}

		$shares = $this->shareWrapperRequest->getSharedWith($federatedUser, $nodeId, $probe);
		$this->cache->set($key, json_encode($shares), self::CACHE_SHARED_WITH_TTL);

		return $shares;
	}

	/**
	 * @return ShareWrapper[]
	 */
	public function getSharedWithByPath(
		FederatedUser $federatedUser,
		string $path,
		bool $forChildren,
		?CircleProbe $probe,
	): array {
		$key = $this->generateSharedWithByPathCacheKey($federatedUser, $path, $forChildren, $probe?->getChecksum());

		$cachedData = $this->cache->get($key);
		try {
			if (!is_string($cachedData)) {
				throw new InvalidItemException();
			}

			return $this->refreshFileCaches($this->deserializeList($cachedData, ShareWrapper::class));
		} catch (InvalidItemException) {
			// Cache miss, continue to fetch from database
		}

		$shares = $this->shareWrapperRequest->getSharedWithByPath($federatedUser, $path, $forChildren, $probe);
		$this->cache->set($key, json_encode($shares), self::CACHE_SHARED_WITH_TTL);

		return $shares;
	}

	/**
	 * Cached file cache entries are outdated when a shared file is moved to the trashbin or restored
	 *
	 * @param ShareWrapper[] $shares
	 *
	 * @return ShareWrapper[]
	 */
	private function refreshFileCaches(array $shares): array {
		$fileCaches = $this->shareWrapperRequest->getFileCaches(
			array_map(fn (ShareWrapper $share): int => $share->getFileSource(), $shares)
		);

		$refreshed = [];
		foreach ($shares as $share) {
			if (!array_key_exists($share->getFileSource(), $fileCaches)) {
				continue;
			}

			$fileCache = $share->hasFileCache() ? $share->getFileCache() : new FileCacheWrapper();
			$fileCache->setPath($fileCaches[$share->getFileSource()]->getPath())
				->setStorage($fileCaches[$share->getFileSource()]->getStorage());
			$share->setFileCache($fileCache);
			$refreshed[] = $share;
		}

		return $refreshed;
	}

	/**
	 * Keeps only shares with accessible files (not trashed, not deleted)
	 *
	 * @param ShareWrapper[] $shares
	 *
	 * @return ShareWrapper[]
	 */
	public function filterAccessibleShares(array $shares): array {
		if ($shares === []) {
			return [];
		}

		$fileCaches = $this->shareWrapperRequest->getFileCaches(
			array_map(fn (ShareWrapper $share): int => $share->getFileSource(), $shares)
		);

		$accessible = [];
		foreach ($shares as $share) {
			if (!array_key_exists($share->getFileSource(), $fileCaches)
				|| !$fileCaches[$share->getFileSource()]->isAccessible()) {
				continue;
			}
			$share->setFileCache($fileCaches[$share->getFileSource()]);
			$accessible[] = $share;
		}

		return $accessible;
	}

	/**
	 * @param int[] $parentIds
	 *
	 * @return array<int, string> file_target of the member's child shares, indexed by parent share id
	 */
	public function getChildFileTargets(string $singleId, array $parentIds): array {
		return $parentIds === [] ? [] : $this->shareWrapperRequest->getChildFileTargets($singleId, $parentIds);
	}

	/**
	 * @return ShareWrapper[]
	 * @throws RequestBuilderException
	 */
	public function getSharesBy(
		FederatedUser $federatedUser,
		int $nodeId,
		bool $reshares,
		int $limit,
		int $offset,
		bool $getData = false,
		bool $completeDetails = false,
	): array {
		return $this->shareWrapperRequest->getSharesBy(
			$federatedUser,
			$nodeId,
			$reshares,
			$limit,
			$offset,
			$getData,
			$completeDetails
		);
	}

	/**
	 * @return ShareWrapper[]
	 * @throws RequestBuilderException
	 */
	public function getSharesInFolder(
		?FederatedUser $federatedUser,
		Folder $node,
		bool $reshares,
		bool $shallow = true,
	): array {
		return $this->shareWrapperRequest->getSharesInFolder($federatedUser, $node, $reshares, $shallow);
	}

	/**
	 * @throws NotFoundException
	 * @throws ShareWrapperNotFoundException
	 * @throws RequestBuilderException
	 */
	public function getChild(IShare $share, FederatedUser $federatedUser): ShareWrapper {
		try {
			return $this->shareWrapperRequest->getChild($federatedUser, (int)$share->getId());
		} catch (ShareWrapperNotFoundException) {
			// Child doesn't exist, create it
		}

		return $this->createChild($share, $federatedUser);
	}

	/**
	 * Clear cache entries for a specific singleId
	 * If singleId is empty, clears the entire cache
	 */
	public function clearCache(string $singleId): void {
		$this->renewGeneration($singleId === '' ? self::CACHE_GENERATION : self::CACHE_GENERATION . '#' . $singleId);
	}

	/**
	 * @param list<string> $clear
	 */
	public function clearCacheList(array $clear): void {
		foreach ($clear as $item) {
			$this->clearCache($item);
		}
	}

	/**
	 * Clear cache for all members of a circle
	 * This is a fallback when we can't determine specific affected users
	 */
	public function clearCacheForCircle(string $circleId): void {
		// Since we can't easily determine all singleIds affected by a circle,
		// we clear the entire cache.
		// A better approach would be to iterate over all circle members,
		// but that would require circular dependency with MembershipService.
		$this->clearCache('');
	}

	/**
	 * Clear cache for a specific node across all users
	 * Should be called when a file/folder is modified, deleted, or renamed
	 */
	public function clearCacheForNode(int $nodeId): void {
		// Since cache keys include nodeId but we can't use it as a prefix,
		// we need to clear the entire cache.
		// TODO: Implement a reverse index (nodeId -> singleIds) for efficient invalidation
		$this->clearCache('');
	}

	/**
	 * @throws ShareWrapperNotFoundException
	 * @throws NotFoundException
	 * @throws RequestBuilderException
	 */
	private function createChild(IShare $share, FederatedUser $federatedUser): ShareWrapper {
		$share->setSharedWith($federatedUser->getSingleId());
		$childId = $this->shareWrapperRequest->save($share, (int)$share->getId());
		$this->clearCache($federatedUser->getSingleId());

		return $this->getShareById($childId, $federatedUser);
	}

	private function generateSharedWithByPathCacheKey(
		FederatedUser $federatedUser,
		string $path,
		bool $forChildren,
		?string $probeSum,
	): string {
		$pathHash = md5($path);
		return $this->getKeyPrefix($federatedUser->getSingleId())
			. $pathHash . '#'
			. (int)$forChildren . '#'
			. $probeSum;
	}

	private function generateSharedWithCacheKey(
		FederatedUser $federatedUser,
		int $nodeId,
		string $probeSum,
	): string {
		return $this->getKeyPrefix($federatedUser->getSingleId())
			. $nodeId . '#'
			. $probeSum;
	}

	/**
	 * Cache keys include the current generation of the whole cache and of the user,
	 * so that renewing a generation invalidates entries without scanning the cache for them
	 */
	private function getKeyPrefix(string $singleId): string {
		return $this->getGeneration(self::CACHE_GENERATION) . '#'
			. $this->getGeneration(self::CACHE_GENERATION . '#' . $singleId) . '#'
			. $singleId . '#';
	}

	private function getGeneration(string $key): string {
		$generation = $this->cache->get($key);
		return is_string($generation) ? $generation : $this->renewGeneration($key);
	}

	private function renewGeneration(string $key): string {
		$generation = bin2hex(random_bytes(8));
		$this->cache->set($key, $generation, self::CACHE_GENERATION_TTL);
		return $generation;
	}
}
