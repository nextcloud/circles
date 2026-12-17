<?php

/**
 * SPDX-FileCopyrightText: 2016-2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Share20;

use OCP\Constants;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IUserManager;
use OCP\Security\IHasher;
use OCP\Server;
use OCP\Share\Exceptions\IllegalIDChangeException;
use OCP\Share\IAttributes;
use OCP\Share\IManager;
use OCP\Share\IShare;
use OCP\User\Exceptions\UserNotFoundException;
use Override;

class Share implements IShare {
	public function __construct(
		private IRootFolder $rootFolder,
		private IUserManager $userManager,
	) {
	}

	#[Override]
    public function setId(string $id): self
    {
    }

	#[Override]
    public function getId(): string
    {
    }

	#[Override]
    public function getFullId(): string
    {
    }

	#[Override]
    public function setProviderId(string $id): self
    {
    }

	#[Override]
    public function getProviderId(): string
    {
    }

	#[Override]
    public function setNode(Node $node): self
    {
    }

	#[Override]
    public function getNode(): Node
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setNodeId($fileId)
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getNodeId(): int
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setNodeType($type)
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getNodeType()
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setShareType($shareType)
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getShareType()
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setSharedWith($sharedWith)
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getSharedWith()
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setSharedWithDisplayName($displayName)
    {
    }

	/**
	 * @param callable(IShare):?string $callback
	 * @return $this
	 */
	public function setSharedWithDisplayNameCallback(callable $callback)
    {
    }

	#[\Override]
    public function getSharedWithDisplayName()
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setSharedWithAvatar($src)
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getSharedWithAvatar()
    {
    }

	#[\Override]
    public function setPermissions(int $permissions): self
    {
    }

	#[\Override]
    public function getPermissions(): int
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function newAttributes(): IAttributes
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setAttributes(?IAttributes $attributes)
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getAttributes(): ?IAttributes
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setStatus(int $status): IShare
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getStatus(): ?int
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setNote($note)
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getNote()
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setLabel($label)
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getLabel()
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setExpirationDate($expireDate)
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getExpirationDate()
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setNoExpirationDate(bool $noExpirationDate)
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getNoExpirationDate(): bool
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function isExpired()
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setSharedBy($sharedBy)
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getSharedBy()
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setShareOwner($shareOwner)
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getShareOwner()
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setPassword($password)
    {
    }

	#[\Override]
    public function setPasswordHash(string $passwordHash): IShare
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getPassword()
    {
    }

	#[\Override]
    public function isPasswordHashed(): bool
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function isPasswordProtected(): bool
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setPasswordExpirationTime(?\DateTimeInterface $passwordExpirationTime = null): IShare
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getPasswordExpirationTime(): ?\DateTimeInterface
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setSendPasswordByTalk(bool $sendPasswordByTalk)
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getSendPasswordByTalk(): bool
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setToken($token)
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getToken()
    {
    }

	#[\Override]
    public function setParent(int $parent): self
    {
    }

	#[\Override]
    public function getParent(): ?int
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setTarget($target)
    {
    }

	/**
	 * Return the original target, if this share was moved
	 */
	#[\Override]
    public function getOriginalTarget(): ?string
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getTarget()
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setShareTime(\DateTime $shareTime)
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getShareTime()
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setMailSend($mailSend)
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getMailSend()
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setNodeCacheEntry(ICacheEntry $entry)
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getNodeCacheEntry()
    {
    }

	#[\Override]
    public function setHideDownload(bool $hide): IShare
    {
    }

	#[\Override]
    public function getHideDownload(): bool
    {
    }

	#[\Override]
    public function setReminderSent(bool $reminderSent): IShare
    {
    }

	#[\Override]
    public function getReminderSent(): bool
    {
    }

	#[\Override]
    public function canDownload(): bool
    {
    }

	#[\Override]
    public function canSeeContent(): bool
    {
    }
}
