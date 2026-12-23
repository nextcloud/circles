<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Service;

use OCA\Circles\AppInfo\Application;
use OCA\Circles\ConfigLexicon;
use OCP\Config\IUserConfig;

/**
 * Per-user, ordered list of favorite navigation entries of a team. The ids are
 * the navigation entry ids of the team navigation (e.g. "team-folder",
 * "deck-7", "page-42").
 */
class TeamResourceFavorites {
	public const MAX_ENTRIES = 100;
	private const MAX_ID_LENGTH = 255;

	public function __construct(
		private readonly IUserConfig $userConfig,
	) {
	}

	/** @return list<string> */
	public function get(string $userId, string $circleId): array {
		return self::sanitize($this->userConfig->getValueArray($userId, Application::APP_ID, ConfigLexicon::USER_RESOURCE_FAVORITES_PREFIX . $circleId, [], true));
	}

	/**
	 * @param list<string> $favorites
	 * @return list<string> The stored favorites
	 */
	public function set(string $userId, string $circleId, array $favorites): array {
		$favorites = self::sanitize($favorites);
		$this->userConfig->setValueArray($userId, Application::APP_ID, ConfigLexicon::USER_RESOURCE_FAVORITES_PREFIX . $circleId, $favorites, true);
		return $favorites;
	}

	/** @return list<string> */
	public static function sanitize(array $favorites): array {
		$favorites = array_filter($favorites, static fn ($id): bool => is_string($id)
			&& $id !== ''
			&& strlen($id) <= self::MAX_ID_LENGTH);

		return array_slice(array_values(array_unique($favorites)), 0, self::MAX_ENTRIES);
	}

	/**
	 * Drop favorites that are provably gone from the team navigation. Native
	 * pages are not part of the server navigation until they are ordered, and
	 * entries of unavailable providers are unknown, so both are kept.
	 *
	 * @param list<string> $favorites
	 * @param list<array{id: string}> $entries The navigation entries of the team
	 * @param list<string> $unavailableProviderIds
	 * @return list<string>
	 */
	public static function prune(array $favorites, array $entries, array $unavailableProviderIds): array {
		$known = array_flip(array_column($entries, 'id'));
		unset($known['home']);

		return array_values(array_filter($favorites, static function (string $id) use ($known, $unavailableProviderIds): bool {
			if (isset($known[$id]) || preg_match('/^page-[0-9]+$/D', $id) === 1) {
				return true;
			}
			foreach ($unavailableProviderIds as $providerId) {
				if (str_starts_with($id, $providerId . '-')) {
					return true;
				}
			}
			return false;
		}));
	}
}
