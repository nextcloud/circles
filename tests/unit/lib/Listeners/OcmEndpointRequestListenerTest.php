<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Tests\Unit\Listeners;

use OCA\Circles\AuditLog\Operation;
use OCA\Circles\Listeners\OcmEndpointRequestListener;
use OCA\Circles\Model\Federated\FederatedEvent;
use OCA\Circles\Model\Federated\RemoteInstance;
use OCA\Circles\Service\AuditLogService;
use OCA\Circles\Service\InterfaceService;
use OCA\Circles\Service\RemoteDownstreamService;
use OCA\Circles\Service\RemoteStreamService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IRequest;
use OCP\OCM\Events\OCMEndpointRequestEvent;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class OcmEndpointRequestListenerTest extends TestCase {
	private RemoteDownstreamService&MockObject $remoteDownstreamService;
	private RemoteStreamService&MockObject $remoteStreamService;
	private AuditLogService&MockObject $auditLogService;
	private OcmEndpointRequestListener $listener;

	protected function setUp(): void {
		parent::setUp();

		$this->remoteDownstreamService = $this->createMock(RemoteDownstreamService::class);
		$this->remoteStreamService = $this->createMock(RemoteStreamService::class);
		$this->auditLogService = $this->createMock(AuditLogService::class);

		$interfaceService = $this->createMock(InterfaceService::class);
		$interfaceService->method('getCurrentInterface')->willReturn(InterfaceService::IFACE_INTERNAL);

		$this->listener = new OcmEndpointRequestListener(
			$this->createMock(IRequest::class),
			$this->createMock(IAppConfig::class),
			$interfaceService,
			$this->remoteDownstreamService,
			$this->remoteStreamService,
			$this->auditLogService,
		);
	}

	private function mockRemoteInstance(string $type): void {
		$remoteInstance = new RemoteInstance();
		$remoteInstance->setType($type);
		$remoteInstance->setInstance('remote.example');
		$this->remoteStreamService->method('getRemoteInstanceFromAddress')
			->with('remote.example')
			->willReturn($remoteInstance);
	}

	public function testIgnoresOtherCapability(): void {
		$event = new OCMEndpointRequestEvent('POST', 'other/incoming', [], 'remote.example');
		$this->remoteDownstreamService->expects($this->never())->method('incomingEvent');

		$this->listener->handle($event);

		$this->assertNull($event->getResponse());
	}

	public function testRejectsUnsignedRequest(): void {
		$event = new OCMEndpointRequestEvent('POST', 'circles/incoming', [], null);
		$this->remoteDownstreamService->expects($this->never())->method('incomingEvent');

		$this->listener->handle($event);

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $event->getResponse()?->getStatus());
	}

	public function testUntrustedInstanceWritesAuditLog(): void {
		$event = new OCMEndpointRequestEvent('POST', 'circles/incoming', [], 'remote.example');
		$this->mockRemoteInstance(RemoteInstance::TYPE_UNKNOWN);
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::RemoteRequestRejected, 'Federated request from instance "%s" rejected: %s', [
				'instance' => 'remote.example',
				'reason' => 'untrusted_instance',
			]);
		$this->remoteDownstreamService->expects($this->never())->method('incomingEvent');

		$this->listener->handle($event);

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $event->getResponse()?->getStatus());
	}

	public function testIncomingEvent(): void {
		$event = new OCMEndpointRequestEvent('POST', 'circles/incoming', [], 'remote.example');
		$this->mockRemoteInstance(RemoteInstance::TYPE_TRUSTED);
		$this->remoteDownstreamService->expects($this->once())
			->method('incomingEvent')
			->with($this->callback(fn (FederatedEvent $federatedEvent): bool => $federatedEvent->getSender() === 'remote.example'));

		$this->listener->handle($event);

		$this->assertSame(Http::STATUS_OK, $event->getResponse()?->getStatus());
	}

	public function testRequestedEventReturnsOutcome(): void {
		$event = new OCMEndpointRequestEvent('POST', 'circles/event', [], 'remote.example');
		$this->mockRemoteInstance(RemoteInstance::TYPE_TRUSTED);
		$this->remoteDownstreamService->expects($this->once())
			->method('requestedEvent')
			->willReturnCallback(function (FederatedEvent $federatedEvent): void {
				$federatedEvent->setOutcome(['key' => 'value']);
			});

		$this->listener->handle($event);

		$response = $event->getResponse();
		$this->assertInstanceOf(DataResponse::class, $response);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['key' => 'value'], $response->getData());
	}
}
