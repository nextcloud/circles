<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Migration;

use Closure;
use JsonException;
use OCA\Circles\Service\TeamNavigationOrder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

class Version360000Date20261130080500 extends SimpleMigrationStep {
	public function __construct(
		private readonly IDBConnection $connection,
	) {
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$hasCollectives = $this->connection->tableExists('collectives');
		$lastId = 0;
		do {
			$query = $this->connection->getQueryBuilder();
			$query->select('id', 'unique_id', 'settings')
				->from('circles_circle')
				->where($query->expr()->gt('id', $query->createNamedParameter($lastId, IQueryBuilder::PARAM_INT)))
				->andWhere($query->expr()->like('settings', $query->createNamedParameter('%teamsTabOrder%')))
				->orderBy('id')
				->setMaxResults(250);
			$result = $query->executeQuery();
			$rows = $result->fetchAllAssociative();
			$result->closeCursor();

			foreach ($rows as $row) {
				$lastId = (int)$row['id'];
				try {
					$settings = json_decode($row['settings'], false, 512, JSON_THROW_ON_ERROR);
					if (!is_object($settings) || property_exists($settings, 'teamsNavigation')
						|| !is_string($settings->teamsTabOrder ?? null)) {
						continue;
					}
					$order = json_decode($settings->teamsTabOrder, false, 512, JSON_THROW_ON_ERROR);
				} catch (JsonException $e) {
					$output->warning('Could not migrate navigation order for team ' . $row['unique_id'] . ': ' . $e->getMessage());
					continue;
				}
				if (!is_array($order)) {
					$output->warning('Could not migrate navigation order for team ' . $row['unique_id'] . ': expected an array');
					continue;
				}

				$order = TeamNavigationOrder::sanitizeIds($order);
				foreach ($order as $position => $id) {
					if (preg_match('/^board-([0-9]+)$/D', $id, $matches) === 1) {
						$order[$position] = 'deck-' . $matches[1];
					} elseif ($id === 'collective') {
						$collectiveId = $hasCollectives ? $this->getCollectiveId($row['unique_id']) : null;
						if ($collectiveId === null) {
							unset($order[$position]);
							$output->warning('Could not resolve the legacy collective for team ' . $row['unique_id']);
						} else {
							$order[$position] = 'collectives-' . $collectiveId;
						}
					}
				}
				$settings->teamsNavigation = json_encode(TeamNavigationOrder::sanitizeIds($order), JSON_THROW_ON_ERROR);
				unset($settings->teamsTabOrder);
				$query = $this->connection->getQueryBuilder();
				$query->update('circles_circle')
					->set('settings', $query->createNamedParameter(json_encode($settings, JSON_THROW_ON_ERROR)))
					->where($query->expr()->eq('id', $query->createNamedParameter($lastId, IQueryBuilder::PARAM_INT)));
				$query->executeStatement();
			}
		} while (count($rows) === 250);
	}

	private function getCollectiveId(string $circleId): ?string {
		$query = $this->connection->getQueryBuilder();
		$query->select('id')
			->from('collectives')
			->where($query->expr()->eq('circle_unique_id', $query->createNamedParameter($circleId)))
			->andWhere($query->expr()->isNull('trash_timestamp'))
			->setMaxResults(2);
		$result = $query->executeQuery();
		$rows = $result->fetchAllAssociative();
		$result->closeCursor();
		return count($rows) === 1 ? (string)$rows[0]['id'] : null;
	}
}
