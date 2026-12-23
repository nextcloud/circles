<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Migration;

use JsonException;
use OCA\Circles\Service\TeamNavigationOrder;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

class MigrateTeamNavigationOrder implements IRepairStep {
	public function __construct(
		private readonly IDBConnection $connection,
	) {
	}

	public function getName(): string {
		return 'Migrate team navigation order';
	}

	public function run(IOutput $output): void {
		$hasCollectives = $this->connection->tableExists('collectives');
		// Add the team's deck boards and collectives as tabs
		$ownedResources = $this->getOwnedResources();

		$query = $this->connection->getQueryBuilder();
		$query->select('id', 'unique_id', 'settings')
			->from('circles_circle')
			->where($query->expr()->like('settings', $query->createNamedParameter('%teamsTabOrder%')))
			->orderBy('id');
		$result = $query->executeQuery();

		while ($row = $result->fetchAssociative()) {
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
			// Also add $ownedResources missing from the saved order, e.g. created after the last reorder
			$settings->teamsNavigation = json_encode(TeamNavigationOrder::sanitizeIds([...$order, ...$ownedResources[$row['unique_id']] ?? []]), JSON_THROW_ON_ERROR);
			unset($settings->teamsTabOrder);
			$query = $this->connection->getQueryBuilder();
			$query->update('circles_circle')
				->set('settings', $query->createNamedParameter(json_encode($settings, JSON_THROW_ON_ERROR)))
				->where($query->expr()->eq('id', $query->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
			$query->executeStatement();
		}
		$result->closeCursor();

		foreach ($ownedResources as $teamId => $resourceIds) {
			$this->migrateTeamWithoutSavedOrder((string)$teamId, $resourceIds);
		}
	}

	/**
	 * Teams whose admins never reordered the tabs have no saved order to convert
	 *
	 * @param list<string> $resourceIds
	 */
	private function migrateTeamWithoutSavedOrder(string $teamId, array $resourceIds): void {
		$query = $this->connection->getQueryBuilder();
		$query->select('id', 'settings')
			->from('circles_circle')
			->where($query->expr()->eq('unique_id', $query->createNamedParameter($teamId)));
		$row = $query->executeQuery()->fetchAllAssociative()[0] ?? null;
		$settings = $row === null ? null : json_decode($row['settings'] ?: '{}');
		// Teams migrated above, or before, already have a navigation setting
		if (!is_object($settings) || isset($settings->teamsNavigation) || isset($settings->teamsTabOrder)) {
			return;
		}

		$settings->teamsNavigation = json_encode(TeamNavigationOrder::sanitizeIds([...TeamNavigationOrder::DEFAULT_ORDER, ...$resourceIds]), JSON_THROW_ON_ERROR);
		$query = $this->connection->getQueryBuilder();
		$query->update('circles_circle')
			->set('settings', $query->createNamedParameter(json_encode($settings, JSON_THROW_ON_ERROR)))
			->where($query->expr()->eq('id', $query->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
		$query->executeStatement();
	}

	/**
	 * Navigation IDs of the deck boards and collectives owned by each team
	 *
	 * @return array<string, list<string>>
	 */
	private function getOwnedResources(): array {
		$owned = [];
		if ($this->connection->tableExists('deck_boards')) {
			$query = $this->connection->getQueryBuilder();
			$query->select('id', 'team_id')
				->from('deck_boards')
				->where($query->expr()->isNotNull('team_id'))
				->andWhere($query->expr()->orX(
					$query->expr()->eq('archived', $query->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)),
					$query->expr()->isNull('archived'),
				))
				->andWhere($query->expr()->orX(
					$query->expr()->eq('deleted_at', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
					$query->expr()->isNull('deleted_at'),
				))
				->orderBy('id');
			try {
				foreach ($query->executeQuery()->fetchAllAssociative() as $row) {
					// SQLite returns rows without team_id instead of failing when the column is missing
					if (isset($row['team_id'])) {
						$owned[$row['team_id']][] = 'deck-' . $row['id'];
					}
				}
			} catch (Exception) {
				// Older deck versions have no team-owned boards (no team_id column)
			}
		}
		if ($this->connection->tableExists('collectives')) {
			$query = $this->connection->getQueryBuilder();
			$query->select('id', 'circle_unique_id')
				->from('collectives')
				->where($query->expr()->isNull('trash_timestamp'))
				->orderBy('id');
			foreach ($query->executeQuery()->fetchAllAssociative() as $row) {
				$owned[$row['circle_unique_id']][] = 'collectives-' . $row['id'];
			}
		}
		return $owned;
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
