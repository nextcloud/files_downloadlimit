<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Tests\Integration\Listener;

use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\RequestOptions;
use OCA\Files_DownloadLimit\Tests\Integration\IntegrationTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * The download limit provided to the public page of a password protected link
 */
class BeforeTemplateRenderedListenerTest extends IntegrationTestCase {
	private const PASSWORD = 'Limit-Test-Password-42';

	private string $token;
	private CookieJar $visitor;

	protected function setUp(): void {
		parent::setUp();

		$owner = $this->createUser();
		$this->uploadFile($owner, 'file.txt');
		$share = $this->createShare($owner, 'file.txt', self::SHARE_TYPE_LINK, ['password' => self::PASSWORD]);
		$this->assertIsString($share['token'] ?? null);
		$this->token = $share['token'];
		$this->assertOcsStatus(200, $this->setDownloadLimit($owner, $this->token, 7));
		$this->visitor = new CookieJar();
	}

	private function authenticateUrl(): string {
		return '/index.php/s/' . rawurlencode($this->token) . '/authenticate/showShare';
	}

	private function submitPassword(string $password): ResponseInterface {
		$csrf = $this->request('GET', '/index.php/csrftoken', null, [RequestOptions::COOKIES => $this->visitor]);
		$requestToken = json_decode((string)$csrf->getBody(), true, flags: JSON_THROW_ON_ERROR)['token'];

		return $this->request('POST', $this->authenticateUrl(), null, [
			RequestOptions::COOKIES => $this->visitor,
			RequestOptions::FORM_PARAMS => [
				'password' => $password,
				'requesttoken' => $requestToken,
			],
			RequestOptions::HEADERS => ['Origin' => self::baseUrl()],
			RequestOptions::ALLOW_REDIRECTS => true,
		]);
	}

	/**
	 * @return ?array{limit: int, downloads: int}
	 */
	private function getInitialState(ResponseInterface $response): ?array {
		$this->assertSame(200, $response->getStatusCode());
		$found = preg_match(
			'/<input type="hidden" id="initial-state-files_downloadlimit-download_limit" value="([^"]*)">/',
			(string)$response->getBody(),
			$matches,
		);
		if ($found !== 1) {
			return null;
		}
		return json_decode(base64_decode(html_entity_decode($matches[1])), true, flags: JSON_THROW_ON_ERROR);
	}

	public function testSharePageContainsTheLimitAfterThePasswordWasEntered(): void {
		$this->assertSame(['limit' => 7, 'downloads' => 0], $this->getInitialState($this->submitPassword(self::PASSWORD)));
	}

	public function testPasswordPageDoesNotContainTheLimit(): void {
		$response = $this->request('GET', $this->authenticateUrl(), null, [RequestOptions::COOKIES => $this->visitor]);
		$this->assertNull($this->getInitialState($response));
	}

	public function testPageAfterAWrongPasswordDoesNotContainTheLimit(): void {
		$this->assertNull($this->getInitialState($this->submitPassword('wrong-password')));
	}
}
