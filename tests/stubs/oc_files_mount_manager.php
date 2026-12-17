<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Files\Mount;

use OC\Files\Filesystem;
use OC\Files\SetupManager;
use OC\Files\SetupManagerFactory;
use OCP\Cache\CappedMemoryCache;
use OCP\Files\Config\ICachedMountInfo;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\NotFoundException;

class Manager implements IMountManager {
	public function __construct(SetupManagerFactory $setupManagerFactory)
    {
    }

	#[\Override]
    public function addMount(IMountPoint $mount): void
    {
    }

	#[\Override]
    public function removeMount(string $mountPoint): void
    {
    }

	#[\Override]
    public function moveMount(string $mountPoint, string $target): void
    {
    }

	/**
	 * Find the mount for $path
	 */
	#[\Override]
    public function find(string $path): IMountPoint
    {
    }

	#[\Override]
    public function findIn(string $path): array
    {
    }

	#[\Override]
    public function clear(): void
    {
    }

	/**
	 * Find mounts by storage id
	 *
	 * @param string $id
	 * @return IMountPoint[]
	 */
	#[\Override]
    public function findByStorageId(string $id): array
    {
    }

	#[\Override]
    public function getAll(): array
    {
    }

	/**
	 * Find mounts by numeric storage id
	 *
	 * @param int $id
	 * @return IMountPoint[]
	 */
	#[\Override]
    public function findByNumericId(int $id): array
    {
    }

	public function getSetupManager(): SetupManager
    {
    }

	/**
	 * Return all mounts in a path from a specific mount provider, indexed by mount point
	 *
	 * @param string $path
	 * @param string[] $mountProviders
	 * @return array<string, IMountPoint>
	 */
	public function getMountsByMountProvider(string $path, array $mountProviders): array
    {
    }

	/**
	 * Return the mount matching a cached mount info (or mount file info)
	 *
	 * @param ICachedMountInfo $info
	 *
	 * @return IMountPoint|null
	 */
	#[\Override]
    public function getMountFromMountInfo(ICachedMountInfo $info): ?IMountPoint
    {
    }
}
