<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Migration;

use OC\DB\Connection;
use OC\DB\ConnectionAdapter;
use OC\DB\ConnectionFactory;
use OCA\Circles\Migration\MigrateTeamNavigationOrder;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class MigrateTeamNavigationOrderTest extends TestCase {
	private Connection $connection;

	protected function setUp(): void {
		if (!extension_loaded('pdo_sqlite')) {
			$this->markTestSkipped('pdo_sqlite is required');
		}
		$this->connection = Server::get(ConnectionFactory::class)->getConnection('sqlite3', [
			'path' => ':memory:',
			'memory' => true,
			'tablePrefix' => 'oc_',
		]);
		$this->connection->executeStatement('CREATE TABLE oc_circles_circle (id INTEGER PRIMARY KEY, unique_id TEXT NOT NULL, settings TEXT)');
	}

	private function insertCircle(int $id, string $circleId, array $settings): void {
		$query = $this->connection->getQueryBuilder();
		$query->insert('circles_circle')
			->values([
				'id' => $query->createNamedParameter($id),
				'unique_id' => $query->createNamedParameter($circleId),
				'settings' => $query->createNamedParameter(json_encode($settings, JSON_THROW_ON_ERROR)),
			]);
		$query->executeStatement();
	}

	private function settings(int $id): array {
		$query = $this->connection->getQueryBuilder();
		$query->select('settings')->from('circles_circle')
			->where($query->expr()->eq('id', $query->createNamedParameter($id)));
		$result = $query->executeQuery();
		$settings = $result->fetchOne();
		$result->closeCursor();
		return get_object_vars(json_decode($settings, false, 512, JSON_THROW_ON_ERROR));
	}

	public function testMigratesLegacyIdsUsingCollectivesTable(): void {
		$this->connection->executeStatement('CREATE TABLE oc_collectives (id INTEGER PRIMARY KEY, circle_unique_id TEXT, trash_timestamp INTEGER)');
		$this->connection->executeStatement("INSERT INTO oc_collectives VALUES (9, 'team', NULL), (10, 'trashed', 1)");
		$this->insertCircle(1, 'team', [
			'teamsTabOrder' => '["board-7","collective","deck-7","collectives-9","home","board-invalid","other-board-3"]',
			'other' => 'preserved',
			'emptyObject' => new \stdClass(),
		]);
		$this->insertCircle(2, 'trashed', ['teamsTabOrder' => '["collective","home"]']);
		$this->insertCircle(3, 'saved', ['teamsNavigation' => '["home"]', 'teamsTabOrder' => '["board-5","collective"]']);
		$this->insertCircle(4, 'empty', ['teamsTabOrder' => '[]']);
		$this->insertCircle(5, 'converted', ['teamsTabOrder' => '["deck-7","home"]']);

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with('Could not resolve the legacy collective for team trashed');
		$migration = new MigrateTeamNavigationOrder(new ConnectionAdapter($this->connection));
		$migration->run($output);
		$migration->run($output);

		$settings = $this->settings(1);
		$this->assertInstanceOf(\stdClass::class, $settings['emptyObject']);
		$this->assertSame([], get_object_vars($settings['emptyObject']));
		unset($settings['emptyObject']);
		$this->assertSame([
			'other' => 'preserved',
			'teamsNavigation' => '["deck-7","collectives-9","home","board-invalid","other-board-3"]',
		], $settings);
		$this->assertSame(['teamsNavigation' => '["home"]'], $this->settings(2));
		$this->assertSame(['teamsNavigation' => '["home"]', 'teamsTabOrder' => '["board-5","collective"]'], $this->settings(3));
		$this->assertSame(['teamsNavigation' => '[]'], $this->settings(4));
		$this->assertSame(['teamsNavigation' => '["deck-7","home"]'], $this->settings(5));
	}

	public function testMissingCollectivesTableRemovesUnresolvedPlaceholder(): void {
		$this->insertCircle(1, 'team', ['teamsTabOrder' => '["collective","board-7","home"]']);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with('Could not resolve the legacy collective for team team');

		(new MigrateTeamNavigationOrder(new ConnectionAdapter($this->connection)))->run($output);

		$this->assertSame(['teamsNavigation' => '["deck-7","home"]'], $this->settings(1));
	}

	#[TestWith(['{'])]
	#[TestWith(['{"first":"home"}'])]
	public function testInvalidOrderIsReportedWithoutPreventingOtherMigrations(string $invalidOrder): void {
		$this->insertCircle(1, 'invalid', ['teamsTabOrder' => $invalidOrder]);
		$this->insertCircle(2, 'valid', ['teamsTabOrder' => '["board-7"]']);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with($this->stringContains('team invalid'));

		(new MigrateTeamNavigationOrder(new ConnectionAdapter($this->connection)))->run($output);

		$this->assertSame(['teamsTabOrder' => $invalidOrder], $this->settings(1));
		$this->assertSame(['teamsNavigation' => '["deck-7"]'], $this->settings(2));
	}

	public function testMigratesAllMatchingTeams(): void {
		$this->connection->executeStatement("INSERT INTO oc_circles_circle VALUES (1, 'null', NULL), (2, 'empty', ''), (3, 'whitespace', ' ')");
		for ($id = 4; $id <= 254; $id++) {
			$this->insertCircle($id, 'team-' . $id, ['teamsTabOrder' => '["board-7"]']);
		}
		$this->insertCircle(255, 'unrelated', ['other' => 'teamsTabOrder']);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->never())->method('warning');
		(new MigrateTeamNavigationOrder(new ConnectionAdapter($this->connection)))
			->run($output);

		for ($id = 4; $id <= 254; $id++) {
			$this->assertSame(['teamsNavigation' => '["deck-7"]'], $this->settings($id));
		}
		$this->assertSame(['other' => 'teamsTabOrder'], $this->settings(255));
		$this->assertSame([null, '', ' '], $this->connection->executeQuery('SELECT settings FROM oc_circles_circle WHERE id <= 3 ORDER BY id')->fetchFirstColumn());
	}

	public function testAddsTeamOwnedResourcesShownAsTabs(): void {
		$this->connection->executeStatement('CREATE TABLE oc_deck_boards (id INTEGER PRIMARY KEY, team_id TEXT, archived INTEGER, deleted_at INTEGER)');
		$this->connection->executeStatement("INSERT INTO oc_deck_boards VALUES (7, 'plain', 0, 0), (8, 'plain', 1, 0), (9, 'plain', 0, 1700000000), (10, NULL, 0, 0), (11, 'nosettings', 0, 0), (12, 'reordered', 0, 0), (13, 'navigated', 0, 0), (14, 'plain', NULL, NULL), (15, 'reordered', 0, 0), (16, 'removed', 0, 0)");
		$this->connection->executeStatement('CREATE TABLE oc_collectives (id INTEGER PRIMARY KEY, circle_unique_id TEXT, trash_timestamp INTEGER)');
		$this->connection->executeStatement("INSERT INTO oc_collectives VALUES (20, 'plain', NULL), (21, 'nosettings', 1700000000)");
		$this->insertCircle(1, 'plain', ['other' => 'preserved']);
		$this->connection->executeStatement("INSERT INTO oc_circles_circle VALUES (2, 'nosettings', NULL)");
		$this->insertCircle(3, 'reordered', ['teamsTabOrder' => '["deck-15","home"]']);
		$this->insertCircle(4, 'navigated', ['teamsNavigation' => '["home"]']);
		$this->insertCircle(5, 'noresources', ['other' => 'preserved']);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->never())->method('warning');

		$migration = new MigrateTeamNavigationOrder(new ConnectionAdapter($this->connection));
		$migration->run($output);
		$migration->run($output);

		$this->assertSame([
			'other' => 'preserved',
			'teamsNavigation' => '["team-folder","home","deck-7","deck-14","collectives-20"]',
		], $this->settings(1));
		$this->assertSame(['teamsNavigation' => '["team-folder","home","deck-11"]'], $this->settings(2));
		$this->assertSame(['teamsNavigation' => '["deck-15","home","deck-12"]'], $this->settings(3));
		$this->assertSame(['teamsNavigation' => '["home"]'], $this->settings(4));
		$this->assertSame(['other' => 'preserved'], $this->settings(5));
	}

	public function testDeckWithoutTeamOwnedBoardsIsIgnored(): void {
		$this->connection->executeStatement('CREATE TABLE oc_deck_boards (id INTEGER PRIMARY KEY, archived INTEGER, deleted_at INTEGER)');
		$this->connection->executeStatement('INSERT INTO oc_deck_boards VALUES (7, 0, 0)');
		$this->insertCircle(1, 'team', ['teamsTabOrder' => '["board-7","home"]']);
		$this->insertCircle(2, 'other', ['other' => 'preserved']);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->never())->method('warning');

		(new MigrateTeamNavigationOrder(new ConnectionAdapter($this->connection)))->run($output);

		$this->assertSame(['teamsNavigation' => '["deck-7","home"]'], $this->settings(1));
		$this->assertSame(['other' => 'preserved'], $this->settings(2));
	}
}
