<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\User;

use OC\Hooks\PublicEmitter;
use OC\KnownUser\KnownUserService;
use OC\Memcache\WithLocalCache;
use OCP\Config\IUserConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudId;
use OCP\HintException;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserBackend;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Server;
use OCP\Support\Subscription\IAssertion;
use OCP\User\Backend\ICheckPasswordBackend;
use OCP\User\Backend\ICountMappedUsersBackend;
use OCP\User\Backend\ICountUsersBackend;
use OCP\User\Backend\IGetRealUIDBackend;
use OCP\User\Backend\IGetUserNameFromLoginNameBackend;
use OCP\User\Backend\ILimitAwareCountUsersBackend;
use OCP\User\Backend\IProvideEnabledStateBackend;
use OCP\User\Backend\ISearchKnownUsersBackend;
use OCP\User\Events\BeforeUserCreatedEvent;
use OCP\User\Events\UserCreatedEvent;
use OCP\User\Events\UserDeletedEvent;
use OCP\User\Exceptions\UserNotFoundException;
use OCP\UserInterface;
use OCP\Util;
use Override;
use Psr\Log\LoggerInterface;

/**
 * Class Manager
 *
 * Hooks available in scope \OC\User:
 * - assignedUserId(string $uid)
 * - preUnassignedUserId(string $uid)
 * - postUnassignedUserId(string $uid)
 *
 * @package OC\User
 */
class Manager extends PublicEmitter implements IUserManager {
	// This constructor can't autoload any class requiring a DB connection.
	public function __construct(private IConfig $config, ICacheFactory $cacheFactory, private IEventDispatcher $eventDispatcher, private LoggerInterface $logger)
    {
    }

	/**
	 * Get the active backends
	 * @return UserInterface[]
	 */
	#[\Override]
    public function getBackends(): array
    {
    }

	#[\Override]
    public function registerBackend(UserInterface $backend): void
    {
    }

	#[\Override]
    public function removeBackend(UserInterface $backend): void
    {
    }

	#[\Override]
    public function clearBackends(): void
    {
    }

	/**
	 * {@inheritDoc}
	 * @param list<string> $excludeBackends A list of IUserBackend::getBackendName() that need to be excluded from the search.
	 */
	#[\Override]
    public function get($uid, array $excludeBackends = []): ?IUser
    {
    }

	#[\Override]
    public function getDisplayName(string $uid): ?string
    {
    }

	/**
	 * get or construct the user object
	 *
	 * @param string $uid
	 * @param UserInterface $backend
	 * @param bool $cacheUser If false the newly created user object will not be cached
	 * @return User
	 */
	public function getUserObject($uid, $backend, $cacheUser = true)
    {
    }

	#[\Override]
    public function userExists(string $uid, array $excludeBackends = []): bool
    {
    }

	/**
	 * Check if the password is valid for the user
	 *
	 * @param string $loginName
	 * @param string $password
	 * @return IUser|false the User object on success, false otherwise
	 */
	#[\Override]
    public function checkPassword($loginName, $password)
    {
    }

	/**
	 * Check if the password is valid for the user
	 *
	 * @internal
	 * @param string $loginName
	 * @param string $password
	 * @return IUser|false the User object on success, false otherwise
	 */
	public function checkPasswordNoLogging($loginName, $password)
    {
    }

	#[\Override]
    public function search($pattern, $limit = null, $offset = null)
    {
    }

	#[\Override]
    public function searchDisplayName($pattern, $limit = null, $offset = null)
    {
    }

	/**
	 * @return IUser[]
	 */
	#[\Override]
    public function getDisabledUsers(?int $limit = null, int $offset = 0, string $search = ''): array
    {
    }

	/**
	 * Search known users (from phonebook sync) by displayName
	 *
	 * @param string $searcher
	 * @param string $pattern
	 * @param int|null $limit
	 * @param int|null $offset
	 * @return IUser[]
	 */
	#[\Override]
    public function searchKnownUsersByDisplayName(string $searcher, string $pattern, ?int $limit = null, ?int $offset = null): array
    {
    }

	/**
	 * @param string $uid
	 * @param string $password
	 * @return false|IUser the created user or false
	 * @throws \InvalidArgumentException
	 * @throws HintException
	 */
	#[\Override]
    public function createUser($uid, $password): IUser|false
    {
    }

	/**
	 * @param string $uid
	 * @param string $password
	 * @throws \InvalidArgumentException
	 */
	#[\Override]
    public function createUserFromBackend($uid, $password, UserInterface $backend): IUser|false
    {
    }

	/**
	 * returns how many users per backend exist (if supported by backend)
	 *
	 * @return array<string, int> an array of backend class as key and count number as value
	 */
	#[\Override]
    public function countUsers(bool $onlyMappedUsers = false)
    {
    }

	#[\Override]
    public function countUsersTotal(int $limit = 0, bool $onlyMappedUsers = false): int|false
    {
    }

	/**
	 * returns how many users per backend exist in the requested groups (if supported by backend)
	 *
	 * @param IGroup[] $groups an array of groups to search in
	 * @param int $limit limit to stop counting
	 * @return array{int,int} total number of users, and number of disabled users in the given groups, below $limit. If limit is reached, -1 is returned for number of disabled users
	 */
	public function countUsersAndDisabledUsersOfGroups(array $groups, int $limit): array
    {
    }

	/**
	 * The callback is executed for each user on each backend.
	 * If the callback returns false no further users will be retrieved.
	 *
	 * @psalm-param \Closure(IUser):?bool $callback
	 * @param string $search
	 * @param boolean $onlySeen when true only users that have a lastLogin entry
	 *                          in the preferences table will be affected
	 * @since 9.0.0
	 */
	#[\Override]
    public function callForAllUsers(\Closure $callback, $search = '', $onlySeen = false)
    {
    }

	/**
	 * returns how many users are disabled
	 *
	 * @return int
	 * @since 12.0.0
	 */
	#[\Override]
    public function countDisabledUsers(): int
    {
    }

	/**
	 * returns how many users have logged in once
	 *
	 * @return int
	 * @since 11.0.0
	 */
	#[\Override]
    public function countSeenUsers()
    {
    }

	#[\Override]
    public function callForSeenUsers(\Closure $callback)
    {
    }

	/**
	 * @internal Only for mocks it in unit tests.
	 */
	public function getUserConfig(): IUserConfig
    {
    }

	/**
	 * @param string $email
	 * @return IUser[]
	 * @since 9.1.0
	 */
	#[\Override]
    public function getByEmail($email): array
    {
    }

	/**
	 * @param string $uid
	 * @param bool $checkDataDirectory
	 * @throws \InvalidArgumentException Message is an already translated string with a reason why the id is not valid
	 * @since 26.0.0
	 */
	#[\Override]
    public function validateUserId(string $uid, bool $checkDataDirectory = false): void
    {
    }

	/**
	 * Gets the list of user ids sorted by lastLogin, from most recent to least recent
	 *
	 * @param int|null $limit how many users to fetch (default: 25, max: 100)
	 * @param int $offset from which offset to fetch
	 * @param string $search search users based on search params
	 * @return list<string> list of user IDs
	 */
	#[\Override]
    public function getLastLoggedInUsers(?int $limit = null, int $offset = 0, string $search = ''): array
    {
    }

	public function getDisplayNameCache(): DisplayNameCache
    {
    }

	#[\Override]
    public function getSeenUsers(int $offset = 0, ?int $limit = null): \Iterator
    {
    }

	#[\Override]
    public function getExistingUser(string $userId, ?string $displayName = null): IUser
    {
    }

	#[\Override]
    public function getAvatarUrlLight(string $userId, int $size): string
    {
    }

	#[\Override]
    public function getAvatarUrlDark(string $userId, int $size): string
    {
    }

	#[\Override]
    public function getFederatedUser(ICloudId $cloudId): IUser
    {
    }

	#[Override]
    public function getUserNameFromLoginName(string $loginName): string
    {
    }
}
