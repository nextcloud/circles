<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\DB;

use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\SchemaException as DBALSchemaException;
use Doctrine\DBAL\Schema\Table as DBALTable;
use OC\DB\Schema\Table;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ITable;
use OCP\DB\Schema\SchemaException;
use OCP\Server;
use Psr\Log\LoggerInterface;

class SchemaWrapper implements ISchemaWrapper {
	protected Schema $schema;

	/** @var array<string, true> */
	protected array $tablesToDelete = [];

	public function __construct(protected readonly Connection $connection, ?Schema $schema = null)
    {
    }

	public function getWrappedSchema(): Schema
    {
    }

	public function performDropTableCalls(): void
    {
    }

	#[\Override]
    public function getTableNamesWithoutPrefix(): array
    {
    }

	// Overwritten methods

	#[\Override]
    public function getTableNames(): array
    {
    }

	#[\Override]
    public function getTable($tableName): ITable
    {
    }

	/**
	 * Does this schema have a table with the given name?
	 */
	#[\Override]
    public function hasTable($tableName): bool
    {
    }

	#[\Override]
    public function createTable($tableName): ITable
    {
    }

	#[\Override]
    public function dropTable($tableName): self
    {
    }

	#[\Override]
    public function getTables(): array
    {
    }

	#[\Override]
    public function getDatabasePlatform(): AbstractPlatform
    {
    }

	#[\Override]
    public function dropAutoincrementColumn(string $table, string $column): void
    {
    }
}
