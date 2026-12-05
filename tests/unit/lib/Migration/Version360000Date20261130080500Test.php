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
use OCA\Circles\Migration\Version360000Date20261130080500;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class Version360000Date20261130080500Test extends TestCase {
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
		]);
		$this->insertCircle(2, 'trashed', ['teamsTabOrder' => '["collective","home"]']);
		$this->insertCircle(3, 'saved', ['teamsNavigation' => '["home"]', 'teamsTabOrder' => '["board-5","collective"]']);

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with('Could not resolve the legacy collective for team trashed');
		(new Version360000Date20261130080500(new ConnectionAdapter($this->connection)))->postSchemaChange($output, static fn () => null, []);

		$this->assertSame([
			'other' => 'preserved',
			'teamsNavigation' => '["deck-7","collectives-9","home","board-invalid","other-board-3"]',
		], $this->settings(1));
		$this->assertSame(['teamsNavigation' => '["home"]'], $this->settings(2));
		$this->assertSame(['teamsNavigation' => '["home"]', 'teamsTabOrder' => '["board-5","collective"]'], $this->settings(3));
	}

	public function testMissingCollectivesTableRemovesUnresolvedPlaceholder(): void {
		$this->insertCircle(1, 'team', ['teamsTabOrder' => '["collective","board-7","home"]']);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with('Could not resolve the legacy collective for team team');

		(new Version360000Date20261130080500(new ConnectionAdapter($this->connection)))->postSchemaChange($output, static fn () => null, []);

		$this->assertSame(['teamsNavigation' => '["deck-7","home"]'], $this->settings(1));
	}

	public function testPreservesUnrelatedEmptyObject(): void {
		$this->insertCircle(1, 'team', ['other' => new \stdClass(), 'teamsTabOrder' => '["page-42"]']);
		(new Version360000Date20261130080500(new ConnectionAdapter($this->connection)))
			->postSchemaChange($this->createMock(IOutput::class), static fn () => null, []);

		$settings = $this->settings(1);
		$this->assertInstanceOf(\stdClass::class, $settings['other']);
		$this->assertSame([], get_object_vars($settings['other']));
		$this->assertSame('["page-42"]', $settings['teamsNavigation']);
	}

	public function testMigratesEmptyAndAlreadyConvertedOrders(): void {
		$this->insertCircle(1, 'empty', ['teamsTabOrder' => '[]']);
		$this->insertCircle(2, 'converted', ['teamsTabOrder' => '["deck-7","home"]']);

		$migration = new Version360000Date20261130080500(new ConnectionAdapter($this->connection));
		$output = $this->createMock(IOutput::class);
		$migration->postSchemaChange($output, static fn () => null, []);
		$migration->postSchemaChange($output, static fn () => null, []);

		$this->assertSame(['teamsNavigation' => '[]'], $this->settings(1));
		$this->assertSame(['teamsNavigation' => '["deck-7","home"]'], $this->settings(2));
	}

	#[TestWith(['{'])]
	#[TestWith(['{"first":"home"}'])]
	public function testInvalidOrderIsReportedWithoutPreventingOtherMigrations(string $invalidOrder): void {
		$this->insertCircle(1, 'invalid', ['teamsTabOrder' => $invalidOrder]);
		$this->insertCircle(2, 'valid', ['teamsTabOrder' => '["board-7"]']);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with($this->stringContains('team invalid'));

		(new Version360000Date20261130080500(new ConnectionAdapter($this->connection)))->postSchemaChange($output, static fn () => null, []);

		$this->assertSame(['teamsTabOrder' => $invalidOrder], $this->settings(1));
		$this->assertSame(['teamsNavigation' => '["deck-7"]'], $this->settings(2));
	}

	public function testMigratesBeyondFirstBatch(): void {
		$this->connection->executeStatement("INSERT INTO oc_circles_circle VALUES (1, 'null', NULL), (2, 'empty', ''), (3, 'whitespace', ' ')");
		for ($id = 4; $id <= 254; $id++) {
			$this->insertCircle($id, 'team-' . $id, ['teamsTabOrder' => '["board-7"]']);
		}
		$this->insertCircle(255, 'unrelated', ['other' => 'teamsTabOrder']);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->never())->method('warning');
		(new Version360000Date20261130080500(new ConnectionAdapter($this->connection)))
			->postSchemaChange($output, static fn () => null, []);

		$this->assertSame(['teamsNavigation' => '["deck-7"]'], $this->settings(254));
		$this->assertSame(['other' => 'teamsTabOrder'], $this->settings(255));
		$this->assertSame([null, '', ' '], $this->connection->executeQuery('SELECT settings FROM oc_circles_circle WHERE id <= 3 ORDER BY id')->fetchFirstColumn());
	}
}
