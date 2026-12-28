<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Service;

use OC\AppFramework\Bootstrap\Coordinator;
use OCP\App\IAppManager;
use OCP\Teams\ITeamOwnedResourceProvider;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use UnexpectedValueException;

class TeamOwnedResourceProviderRegistry {
	/** @var array{providers: array<string, ITeamOwnedResourceProvider>, errors: list<string>}|null */
	private ?array $result = null;

	public function __construct(
		private Coordinator $bootstrap,
		private IAppManager $appManager,
		private ContainerInterface $container,
		private LoggerInterface $logger,
	) {
	}

	/** @return array{providers: array<string, ITeamOwnedResourceProvider>, errors: list<string>} */
	public function getProviders(): array {
		if ($this->result !== null) {
			return $this->result;
		}
		$registrations = $this->bootstrap->getRegistrationContext()?->getTeamResourceProviders() ?? [];
		$providers = [];
		$errors = [];
		$registeredAppIds = [];
		foreach ($registrations as $registration) {
			$appId = $registration->getAppId();
			if (!$this->appManager->isEnabledForUser($appId)) {
				continue;
			}
			try {
				if (!is_a($registration->getService(), ITeamOwnedResourceProvider::class, true)) {
					continue;
				}
				if (!preg_match('/^[a-z][a-z0-9_]*$/D', $appId) || isset($registeredAppIds[$appId])) {
					throw new UnexpectedValueException('Invalid or duplicate Teams app provider: ' . $appId);
				}
				$registeredAppIds[$appId] = true;
				$provider = $this->container->get($registration->getService());
				if (!$provider instanceof ITeamOwnedResourceProvider) {
					throw new UnexpectedValueException('Registered service is not a Teams app provider');
				}
				$providers[$appId] = $provider;
			} catch (Throwable $e) {
				unset($providers[$appId]);
				$errors[] = $appId;
				$this->logger->error('Could not register Teams app provider', ['app' => $appId, 'exception' => $e]);
			}
		}
		return $this->result = ['providers' => $providers, 'errors' => array_values(array_unique($errors))];
	}
}
