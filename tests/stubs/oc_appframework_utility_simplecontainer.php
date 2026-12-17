<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\AppFramework\Utility;

use Closure;
use OC\AppFramework\QueryException;
use OCP\IContainer;
use Pimple\Container;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionException;
use ReflectionNamedType;
use ReflectionParameter;
use RuntimeException;
use function class_exists;

/**
 * SimpleContainer is a simple implementation of a container on basis of Pimple
 */
class SimpleContainer implements ContainerInterface, IContainer {
	/** @psalm-suppress ImpureStaticProperty A static property is the only way to pass the information from config to autoload */
	public static bool $useLazyObjects = false;

	protected Container $container;

	public function __construct()
    {
    }

	/**
	 * @template T
	 * @param class-string<T>|string $id
	 * @return ($id is class-string<T> ? T : mixed)
	 */
	#[\Override]
    public function get(string $id): mixed
    {
    }

	#[\Override]
    public function has(string $id): bool
    {
    }

	/**
	 * @template T
	 *
	 * Try to instantiate by using reflection to find out how to build the class.
	 *
	 * @param class-string<T>|string $name
	 * @param list<class-string> $chain
	 * @return ($name is class-string<T> ? T : mixed)
	 * @internal
	 * @throws ContainerExceptionInterface if the class could not be found or instantiated
	 */
	public function resolve(string $name, array $chain = []): mixed
    {
    }

	/**
	 * @param string $name Already sanitized name
	 * @param list<class-string> $chain
	 */
	protected function query(string $name, bool $autoload = true, array $chain = []): mixed
    {
    }

	/**
	 * A value is stored in the container with its corresponding name
	 *
	 * @since 6.0.0
	 * @internal apps should use \OCP\AppFramework\Bootstrap\IRegistrationContext::registerParameter
	 */
	public function registerParameter(string $name, mixed $value): void
    {
    }

	/**
	 * A service is registered in the container where a closure is passed in which will actually
	 * create the service on demand.
	 * In case the parameter $shared is set to true (the default usage) the once created service will remain in
	 * memory and be reused on subsequent calls.
	 * In case the parameter is false the service will be recreated on every call.
	 *
	 * @param \Closure(IContainer): mixed $closure
	 * @internal apps should use \OCP\AppFramework\Bootstrap\IRegistrationContext::registerService
	 */
	public function registerService(string $name, Closure $closure, bool $shared = true): void
    {
    }

	/**
	 * Shortcut for returning a service from a service under a different key,
	 * e.g. to tell the container to return a class when queried for an
	 * interface
	 * @param string $alias the alias that should be registered
	 * @param string $target the target that should be resolved instead
	 */
	public function registerAlias(string $alias, string $target): void
    {
    }

	protected function resolveAlias(string $name): string
    {
    }

	protected function registerDeprecatedAlias(string $alias, string $target): void
    {
    }

	/**
	 * @param string $name
	 * @return string
	 */
	protected function sanitizeName($name)
    {
    }

	/**
	 * @internal Used by tests
	 */
	public function removeFromInternalContainer(string $service): void
    {
    }

	/**
	 * @internal Used by server container on app containers
	 */
	public function setInInternalContainer(string $service, mixed $value): void
    {
    }
}
