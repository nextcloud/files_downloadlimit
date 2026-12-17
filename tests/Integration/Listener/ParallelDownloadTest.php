<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Tests\Integration\Listener;

use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\RequestOptions;
use OCA\Files_DownloadLimit\Tests\Integration\IntegrationTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Downloads running at the same time, which needs a server handling requests in parallel
 * (e.g. PHP_CLI_SERVER_WORKERS=2 for the PHP built-in server)
 */
class ParallelDownloadTest extends IntegrationTestCase {
	private const CONTENT = 'downloaded in parallel';

	public function testParallelDownloadsDoNotExceedTheLimit(): void {
		$owner = $this->createUser();
		$token = $this->createSharedFile($owner, 'file.txt', self::CONTENT);
		$this->assertOcsStatus(200, $this->setDownloadLimit($owner, $token, 1));

		$finished = [];
		$download = function (string $name, array $options) use ($token, &$finished): PromiseInterface {
			return $this->requestAsync('GET', $this->publicDavUrl($token), null, $options)
				->then(function (ResponseInterface $response) use ($name, &$finished): ResponseInterface {
					$finished[] = $name;
					return $response;
				});
		};

		// Parsing this "If" header takes seconds, which holds the request after the share was looked up but before
		// the download is counted. It stays below the 80 KiB the PHP built-in server accepts for all headers.
		$responses = Utils::unwrap([
			'held' => $download('held', [RequestOptions::HEADERS => ['If' => str_repeat('<', 78000) . '()']]),
			'normal' => $download('normal', [RequestOptions::DELAY => 1000]),
		]);

		if ($finished !== ['normal', 'held']) {
			$this->markTestSkipped('The server did not handle the downloads in parallel');
		}
		$this->assertTrue($this->isDownloadOf($responses['normal'], self::CONTENT));
		$this->assertFalse($this->isDownloadOf($responses['held'], self::CONTENT), 'Status of the held download: ' . $responses['held']->getStatusCode());
		$this->assertFalse($this->shareExists($token));
	}
}
