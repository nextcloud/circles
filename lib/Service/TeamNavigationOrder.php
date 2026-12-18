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
	public const SETTING = 'teamsNavigation';

	/** @return list<string> */
	public static function fromSettings(array $settings): array {
		$storedOrder = $settings[self::SETTING] ?? '[]';
		$order = is_string($storedOrder) ? json_decode($storedOrder, true) : [];
		return self::sanitizeIds(is_array($order) ? $order : []);
	}

	/**
	 * Keep this behavior stable: it is also used by the navigation migration.
	 *
	 * @return list<string>
	 */
	public static function sanitizeIds(array $order): array {
		$order = array_filter($order, static fn ($id): bool => is_string($id) && $id !== '');

		return array_slice(array_values(array_unique($order)), 0, self::MAX_ENTRIES);
	}

	/**
	 * @param list<string> $navigationIds
	 * @param string $providerId
	 * @return list<string>
	 */
	public static function pinnedResourceIds(array $navigationIds, string $providerId): array {
		$prefix = $providerId . '-';
		$resourceIds = [];
		foreach ($navigationIds as $navigationId) {
			if (str_starts_with($navigationId, $prefix) && strlen($navigationId) > strlen($prefix)) {
				$resourceIds[] = substr($navigationId, strlen($prefix));
			}
		}
		return $resourceIds;
	}

	/**
	 * @param array<string, array{entries: list<TeamResource>, createActions?: list<array{id: string, label: string}>}> $navigation
	 * @param list<string> $navigationIds
	 * @param list<string> $errors
	 * @return list<array{id: string, providerId?: string, entryId?: string}>
	 */
	public static function orderedEntries(array $navigation, array $navigationIds, array $errors): array {
		$entries = [];
		$orderedIds = $navigationIds === [] ? ['home', 'team-folder'] : $navigationIds;
		if (!in_array('home', $orderedIds, true)) {
			$orderedIds[] = 'home';
		}
		if (!in_array('team-folder', $orderedIds, true)) {
			$orderedIds[] = 'team-folder';
		}
		$entries['team-folder'] = ['id' => 'team-folder'];
		$entries['home'] = ['id' => 'home'];
		foreach ($navigationIds as $id) {
			if (preg_match('/^page-[0-9]+$/D', $id) === 1) {
				$entries[$id] = ['id' => $id];
			}
		}
		foreach ($navigation as $providerId => $providerNavigation) {
			foreach ($providerNavigation['entries'] as $entry) {
				$id = $providerId . '-' . $entry->getId();
				if (in_array($id, $navigationIds, true)) {
					$entries[$id] = ['id' => $id, 'providerId' => $providerId, 'entryId' => $entry->getId()];
				}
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
		foreach ($orderedIds as $id) {
			if (isset($entries[$id])) {
				$ordered[] = $entries[$id];
				unset($entries[$id]);
			}
		}
		return $ordered;
	}
}
