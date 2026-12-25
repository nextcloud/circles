<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Service;

use OC\AppFramework\Bootstrap\Coordinator;
use OC\AppFramework\Bootstrap\RegistrationContext;
use OCA\Circles\Service\TeamOwnedResourceProviderRegistry;
use OCP\App\IAppManager;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\ITeamResourceProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

final class TeamOwnedResourceProviderRegistryTest extends TestCase {
	private RegistrationContext $registration;
	private Coordinator&MockObject $bootstrap;
	private IAppManager&MockObject $appManager;
	private ContainerInterface&MockObject $container;
	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		parent::setUp();
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->registration = new RegistrationContext($this->logger);
		$this->bootstrap = $this->createMock(Coordinator::class);
		$this->bootstrap->method('getRegistrationContext')->willReturn($this->registration);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->container = $this->createMock(ContainerInterface::class);
	}

	private function registry(?Coordinator $bootstrap = null): TeamOwnedResourceProviderRegistry {
		return new TeamOwnedResourceProviderRegistry($bootstrap ?? $this->bootstrap, $this->appManager, $this->container, $this->logger);
	}

	public function testDiscoversEnabledAppsOnce(): void {
		$provider = $this->createMock(ITeamOwnedResourceProvider::class);
		$provider->expects($this->never())->method('getId');
		$this->registration->for('text')->registerTeamResourceProvider(ITeamOwnedResourceProvider::class);
		$this->registration->for('disabled')->registerTeamResourceProvider(ITeamOwnedResourceProvider::class);
		$this->appManager->expects($this->exactly(2))->method('isEnabledForUser')
			->willReturnCallback(static fn (string $appId): bool => $appId === 'text');
		$this->appManager->expects($this->never())->method('getAppInfo');
		$this->appManager->expects($this->never())->method('getAppIcon');
		$this->container->expects($this->once())->method('get')->with(ITeamOwnedResourceProvider::class)->willReturn($provider);
		$this->bootstrap->expects($this->once())->method('getRegistrationContext');
		$registry = $this->registry();
		$expected = ['providers' => ['text' => $provider], 'errors' => []];
		$this->assertSame($expected, $registry->getProviders());
		$this->assertSame($expected, $registry->getProviders());
	}

	public function testResourceOnlyProviderDoesNotConflictWithOwnedProviderFromSameApp(): void {
		$this->registration->for('deck')->registerTeamResourceProvider(ITeamResourceProvider::class);
		$this->registration->for('deck')->registerTeamResourceProvider(ITeamOwnedResourceProvider::class);
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$provider = $this->createMock(ITeamOwnedResourceProvider::class);
		$this->container->expects($this->once())->method('get')->with(ITeamOwnedResourceProvider::class)->willReturn($provider);
		$this->logger->expects($this->never())->method('error');

		$this->assertSame(['providers' => ['deck' => $provider], 'errors' => []], $this->registry()->getProviders());
	}

	public function testRejectsOwnedProviderResolvedAsResourceOnlyProvider(): void {
		$this->registration->for('deck')->registerTeamResourceProvider(ITeamOwnedResourceProvider::class);
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$this->container->method('get')->willReturn($this->createMock(ITeamResourceProvider::class));

		$registry = $this->registry();
		$this->assertSame(['providers' => [], 'errors' => ['deck']], $registry->getProviders());
	}

	public function testRejectsDuplicateRegistration(): void {
		$provider = $this->createMock(ITeamOwnedResourceProvider::class);
		$this->registration->for('text')->registerTeamResourceProvider(ITeamOwnedResourceProvider::class);
		$this->registration->for('text')->registerTeamResourceProvider(ITeamOwnedResourceProvider::class);
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$this->container->expects($this->once())->method('get')->willReturn($provider);
		$registry = $this->registry();
		$this->assertSame(['providers' => [], 'errors' => ['text']], $registry->getProviders());
	}

	public function testReturnsProvidersAndRegistrationErrorsTogether(): void {
		$provider = $this->createMock(ITeamOwnedResourceProvider::class);
		$this->registration->for('text')->registerTeamResourceProvider(ITeamOwnedResourceProvider::class);
		$this->registration->for('../broken')->registerTeamResourceProvider(ITeamOwnedResourceProvider::class);
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$this->container->expects($this->once())->method('get')->willReturn($provider);

		$this->assertSame(
			['providers' => ['text' => $provider], 'errors' => ['../broken']],
			$this->registry()->getProviders(),
		);
	}

	public function testUninitializedBootstrapHasNoProviders(): void {
		$bootstrap = $this->createMock(Coordinator::class);
		$bootstrap->method('getRegistrationContext')->willReturn(null);
		$this->container->expects($this->never())->method('get');
		$registry = $this->registry($bootstrap);
		$this->assertSame(['providers' => [], 'errors' => []], $registry->getProviders());
	}

	public function testDiscoveryFailurePropagatesWithoutCachingAnEmptyRegistry(): void {
		$bootstrap = $this->createMock(Coordinator::class);
		$bootstrap->expects($this->exactly(2))->method('getRegistrationContext')
			->willThrowException(new \RuntimeException('Unavailable'));
		$registry = $this->registry($bootstrap);
		try {
			$registry->getProviders();
			$this->fail('Discovery should fail');
		} catch (\RuntimeException $e) {
			$this->assertSame('Unavailable', $e->getMessage());
		}
		$this->expectException(\RuntimeException::class);
		$registry->getProviders();
	}
}
