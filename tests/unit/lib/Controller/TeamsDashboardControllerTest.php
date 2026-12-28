<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Controller;

use OCA\Circles\Controller\TeamsDashboardController;
use OCA\Circles\FileSharingTeamResourceProvider;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\Member;
use OCA\Circles\Model\ModelManager;
use OCA\Circles\Service\CircleService;
use OCA\Circles\Service\ConfigService;
use OCA\Circles\Service\FederatedUserService;
use OCA\Circles\Service\MemberService;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TeamsDashboardControllerTest extends TestCase {
	public function testMarksOnlyNestedTeamsAsTeams(): void {
		$circleService = $this->createMock(CircleService::class);
		$circleService->method('probeCircles')->willReturn([
			(new Circle())->setSingleId('outer')->setName('Outer')->setDisplayName('Outer'),
		]);

		$memberService = $this->createMock(MemberService::class);
		$memberService->method('getMembers')->willReturn([
			$this->member('user', Member::TYPE_USER, Member::TYPE_USER),
			$this->member('group', Member::TYPE_CIRCLE, Member::TYPE_GROUP),
			$this->member('team', Member::TYPE_CIRCLE, Member::TYPE_CIRCLE),
		]);

		$configService = $this->createMock(ConfigService::class);
		$configService->method('getAppValueBool')->willReturn(true);

		$controller = new TeamsDashboardController(
			'circles',
			$this->createMock(IRequest::class),
			$circleService,
			$memberService,
			$this->createMock(FederatedUserService::class),
			$configService,
			$this->createMock(IUserSession::class),
			$this->createMock(FileSharingTeamResourceProvider::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(ModelManager::class),
			$this->createMock(LoggerInterface::class),
		);

		$members = $controller->getCompleteTeamsData()->getData()[0]['members'];

		$this->assertSame(
			['user' => false, 'group' => false, 'team' => true],
			array_column($members, 'isTeam', 'singleId'),
		);
	}

	private function member(string $singleId, int $userType, int $source): Member {
		return (new Member())
			->setSingleId($singleId)
			->setUserId($singleId)
			->setUserType($userType)
			->setDisplayName($singleId)
			->setBasedOn((new Circle())->setSource($source));
	}
}
