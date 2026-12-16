<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version360000Date20261208110000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('circles_circle');
		if ($table->hasColumn('folder_sharing')) {
			return null;
		}

		// Teams created before this migration keep their existing sharing behaviour.
		$table->addColumn('folder_sharing', ColumnType::Smallint, ['notnull' => true, 'default' => 1]);
		return $schema;
	}
}
