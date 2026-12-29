<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Db;

use OCA\Circles\Db\ShareWrapperRequest;
use OCP\IDBConnection;
use OCP\Server;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class ShareWrapperRequestTest extends TestCase {
	private IDBConnection $db;
	private ShareWrapperRequest $shareWrapperRequest;

	protected function setUp(): void {
		parent::setUp();

		$this->db = Server::get(IDBConnection::class);
		$this->shareWrapperRequest = Server::get(ShareWrapperRequest::class);
		$this->db->beginTransaction();
	}

	protected function tearDown(): void {
		$this->db->rollBack();

		parent::tearDown();
	}

	public function testIsTokenInUse(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('share')->values([
			'share_type' => $qb->createNamedParameter(IShare::TYPE_LINK),
			'uid_owner' => $qb->createNamedParameter('owner'),
			'item_type' => $qb->createNamedParameter('file'),
			'token' => $qb->createNamedParameter('usedByCoreShare'),
		])->executeStatement();

		$this->assertTrue($this->shareWrapperRequest->isTokenInUse('usedByCoreShare'));
		$this->assertFalse($this->shareWrapperRequest->isTokenInUse('freeToken'));
	}
}
