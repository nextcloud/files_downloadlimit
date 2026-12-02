<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// The integration tests only talk HTTP to a running instance, so they need
// Guzzle from the server's 3rdparty libraries but not the server itself.
$serverRoot = getenv('NEXTCLOUD_SERVER_ROOT') ?: dirname(__DIR__, 3);
require_once $serverRoot . '/3rdparty/autoload.php';

// The 3rdparty autoloader is classmap authoritative, so register the tests namespace separately
spl_autoload_register(static function (string $class): void {
	$prefix = 'OCA\\Files_DownloadLimit\\Tests\\';
	if (!str_starts_with($class, $prefix)) {
		return;
	}

	$file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
	if (is_file($file)) {
		require_once $file;
	}
});
