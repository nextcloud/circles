<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Service;

use OCP\Teams\TeamResource;

final class TeamNavigationOrder {
	public const MAX_ENTRIES = 100;

	/**
	 * Keep this behavior stable: it is also used by the navigation migration.
	 *
	 * @return list<string>
	 */
	public static function sanitizeIds(array $order): array {
		$order = array_filter($order, static fn ($id): bool => is_string($id)
			&& $id !== ''
			&& strlen($id) <= 64
			&& preg_match('/[\x00-\x1f\x7f]/', $id) !== 1);

		return array_slice(array_values(array_unique($order)), 0, self::MAX_ENTRIES);
	}

	/**
	 * @param array<string, array{entries: list<TeamResource>, canAddResource?: bool}> $navigation
	 * @return list<string>
	 */
	public static function defaultIds(array $navigation): array {
		$ids = ['home', 'team-folder'];
		foreach ($navigation as $providerId => $providerNavigation) {
			foreach ($providerNavigation['entries'] as $entry) {
				$ids[] = $providerId . '-' . $entry->getId();
			}
		}
		return array_values(array_unique($ids));
	}

	/**
	 * @param array<string, array{entries: list<TeamResource>, canAddResource?: bool}> $navigation
	 * @param list<string> $navigationIds
	 * @param list<string> $errors
	 * @return list<array{id: string, providerId?: string, entryId?: string}>
	 */
	public static function orderedEntries(array $navigation, array $navigationIds, array $errors): array {
		$entries = ['team-folder' => ['id' => 'team-folder'], 'home' => ['id' => 'home']];
		foreach ($navigationIds as $id) {
			if (preg_match('/^page-[0-9]+$/D', $id) === 1) {
				$entries[$id] = ['id' => $id];
			}
		}
		foreach ($navigation as $providerId => $providerNavigation) {
			foreach ($providerNavigation['entries'] as $entry) {
				$id = $providerId . '-' . $entry->getId();
				$entries[$id] = ['id' => $id, 'providerId' => $providerId, 'entryId' => $entry->getId()];
			}
		}
		// Keep saved navigation entries when a provider is temporarily unavailable.
		foreach ($errors as $providerId) {
			$prefix = $providerId . '-';
			foreach ($navigationIds as $id) {
				if (str_starts_with($id, $prefix) && strlen($id) > strlen($prefix)) {
					$entries[$id] = ['id' => $id, 'providerId' => $providerId, 'entryId' => substr($id, strlen($prefix))];
				}
			}
		}
		$ordered = [];
		foreach ($navigationIds ?: self::defaultIds($navigation) as $id) {
			if (isset($entries[$id])) {
				$ordered[] = $entries[$id];
				unset($entries[$id]);
			}
		}
		return [...$ordered, ...array_values($entries)];
	}
}
