<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Unit\Service;

use OCA\Circles\Service\TeamResourceFavorites;
use OCP\Config\IUserConfig;
use PHPUnit\Framework\TestCase;

class TeamResourceFavoritesTest extends TestCase {
	public function testGetReadsTheSanitizedStoredList(): void {
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects(self::once())
			->method('getValueArray')
			->with('alice', 'circles', 'teamsFavoriteResources_team-a', [], true)
			->willReturn(['team-folder', '', 'team-folder', 'deck-7']);

		self::assertSame(['team-folder', 'deck-7'], (new TeamResourceFavorites($userConfig))->get('alice', 'team-a'));
	}

	public function testPruneKeepsEntriesPagesAndUnavailableProvidersOnly(): void {
		$entries = [['id' => 'home'], ['id' => 'team-folder'], ['id' => 'deck-1', 'providerId' => 'deck', 'entryId' => '1']];

		self::assertSame(
			['deck-1', 'team-folder', 'page-9', 'collectives-3'],
			TeamResourceFavorites::prune(['deck-1', 'deck-2', 'home', 'team-folder', 'page-9', 'page-x', 'collectives-3'], $entries, ['collectives']),
		);
	}
}
