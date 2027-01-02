<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Service;

use OCA\Circles\Db\ShareWrapperRequest;
use OCA\Circles\Entity\ShareToken;
use OCA\Circles\Exceptions\ShareTokenAlreadyExistException;
use OCA\Circles\Model\Member;
use OCA\Circles\Model\ShareWrapper;
use OCA\Circles\Repository\ShareTokenRepository;
use OCA\Circles\Service\ConfigService;
use OCA\Circles\Service\ShareTokenService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ShareTokenServiceTest extends TestCase {
	private ShareTokenRepository&MockObject $shareTokenRepository;
	private ShareWrapperRequest&MockObject $shareWrapperRequest;
	private ShareTokenService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->shareTokenRepository = $this->createMock(ShareTokenRepository::class);
		$this->shareTokenRepository->method('findOneBy')->willThrowException(new DoesNotExistException(''));
		$this->shareTokenRepository->method('insert')->willReturnArgument(0);
		$this->shareWrapperRequest = $this->createMock(ShareWrapperRequest::class);

		$this->service = new ShareTokenService(
			$this->createMock(IURLGenerator::class),
			$this->shareTokenRepository,
			$this->createMock(ConfigService::class),
			$this->shareWrapperRequest,
		);
	}

	public function testGenerateShareTokenSkipsUsedTokens(): void {
		// first token exists in `circles_token` table, the second in `share` table, the third is free
		$checked = [];
		$this->shareTokenRepository->method('isTokenInUse')
			->willReturnCallback(static function (string $token) use (&$checked): bool {
				$checked[] = $token;
				return count($checked) === 1;
			});
		$this->shareWrapperRequest->method('isTokenInUse')
			->willReturnCallback(static function (string $token) use (&$checked): bool {
				return $token === $checked[1];
			});

		$shareToken = $this->service->generateShareToken($this->createShare(), $this->createMailMember());

		$this->assertInstanceOf(ShareToken::class, $shareToken);
		$this->assertCount(3, $checked);
		$this->assertSame($checked[2], $shareToken->token);
		$this->assertSame(19, strlen($shareToken->token));
	}

	public function testGenerateShareTokenGivesUpAfterThreeAttempts(): void {
		$this->shareTokenRepository->method('isTokenInUse')->willReturn(false);
		$this->shareWrapperRequest->expects($this->exactly(3))
			->method('isTokenInUse')
			->willReturn(true);
		$this->shareTokenRepository->expects($this->never())->method('insert');

		$this->expectException(ShareTokenAlreadyExistException::class);
		$this->service->generateShareToken($this->createShare(), $this->createMailMember());
	}

	private function createShare(): ShareWrapper&MockObject {
		$share = $this->createMock(ShareWrapper::class);
		$share->method('getId')->willReturn('42');
		$share->method('getSharedWith')->willReturn('circleId');
		return $share;
	}

	private function createMailMember(): Member&MockObject {
		$member = $this->createMock(Member::class);
		$member->method('getUserType')->willReturn(Member::TYPE_MAIL);
		return $member;
	}
}
