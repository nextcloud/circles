<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2013-2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use OC\App\InfoParser;
use OC\Files\Filesystem;
use OC\NavigationManager;
use OC\Profiler\BuiltInProfiler;
use OC\Security\CSP\ContentSecurityPolicyNonceManager;
use OC\Share20\GroupDeletedListener;
use OC\Share20\Hooks;
use OC\Share20\UserDeletedListener;
use OC\Share20\UserRemovedListener;
use OC\User\DisabledUserException;
use OCP\App\Events\AppsLoadedEvent;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\BeforeFileSystemSetupEvent;
use OCP\Files\ISetupManager;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IInitialStateService;
use OCP\ILogger;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Server;
use OCP\Template\ITemplateManager;
use OCP\User\Events\UserChangedEvent;
use OCP\User\Events\UserDeletedEvent;
use OCP\Util;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use function OCP\Log\logger;

/**
 * Class that is a namespace for all global OC variables
 * @internal
 */
class OC {
	/**
	 * The installation path for Nextcloud  on the server (e.g. /srv/http/nextcloud)
	 * @internal Use auto-loaded $serverRoot with DI instead.
	 * @psalm-suppress ImpureStaticProperty
	 */
	public static string $SERVERROOT = '';
	/**
	 * the Nextcloud root path for http requests (e.g. /nextcloud)
	 * @psalm-suppress ImpureStaticProperty
	 */
	public static string $WEBROOT = '';
	/**
	 * The installation path array of the apps folder on the server (e.g. /srv/http/nextcloud) 'path' and
	 * web path in 'url'
	 * @psalm-suppress ImpureStaticProperty
	 */
	public static array $APPSROOTS = [];

	/**
	 * @psalm-suppress ImpureStaticProperty
	 */
	public static string $configDir;

	/**
	 * requested app
	 * @psalm-suppress ImpureStaticProperty
	 */
	public static string $REQUESTEDAPP = '';

	/**
	 * check if Nextcloud runs in cli mode
	 * @psalm-suppress ImpureStaticProperty
	 */
	public static bool $CLI = false;

	/**
	 * @psalm-suppress ImpureStaticProperty
	 */
	public static \Composer\Autoload\ClassLoader $composerAutoloader;

	/**
	 * @psalm-suppress ImpureStaticProperty
	 */
	public static \OC\Server $server;

	/**
	 * @throws \RuntimeException when the 3rdparty directory is missing or
	 *                           the app path list is empty or contains an invalid path
	 */
	public static function initPaths(): void
    {
    }

	public static function checkConfig(): void
    {
    }

	public static function checkInstalled(\OC\SystemConfig $systemConfig): void
    {
    }

	public static function checkMaintenanceMode(\OC\SystemConfig $systemConfig): void
    {
    }

	public static function initSession(): void
    {
    }

	/**
	 * @return bool true if the session expiry should only be done by gc instead of an explicit timeout
	 */
	public static function hasSessionRelaxedExpiry(): bool
    {
    }

	/**
	 * Try to set some values to the required Nextcloud default
	 */
	public static function setRequiredIniValues(): void
    {
    }

	/*
	 * Called only once at the beginning to setup things
	 */
	public static function boot(): void
    {
    }

	/*
	 * Called before each request served if the same worker serves several request
	 */
	public static function initForRequest(): void
    {
    }

	/**
	 * register hooks for the cleanup of cache and bruteforce protection
	 */
	public static function registerCleanupHooks(\OC\SystemConfig $systemConfig): void
    {
    }

	/**
	 * register hooks for sharing
	 */
	public static function registerShareHooks(\OC\SystemConfig $systemConfig): void
    {
    }

	/**
	 * Handle the request
	 */
	public static function handleRequest(): void
    {
    }

	/**
	 * Check login: apache auth, auth token, basic auth
	 */
	public static function handleLogin(OCP\IRequest $request): bool
    {
    }

	protected static function handleAuthHeaders(): void
    {
    }

	protected static function tryAppAPILogin(OCP\IRequest $request): bool
    {
    }

	/**
	 * @internal
	 */
	public static function handleRequests(callable $handler): void
    {
    }
}
