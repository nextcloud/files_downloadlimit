<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Tests\Integration;

use DOMDocument;
use DOMXPath;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Base class for HTTP integration tests against a running Nextcloud instance
 * with the files_downloadlimit app enabled.
 *
 * Environment:
 * - NEXTCLOUD_URL: base URL of the instance (default: http://localhost:8080)
 * - NEXTCLOUD_ADMIN_USER / NEXTCLOUD_ADMIN_PASSWORD: admin credentials (default: admin / admin)
 *
 * Every test gets fresh users through {@see self::createUser()}, they are deleted
 * together with their files and shares after the test. The admin settings of the
 * app are reset before and after every test.
 */
abstract class IntegrationTestCase extends TestCase {
	public const SHARE_TYPE_USER = 0;
	public const SHARE_TYPE_LINK = 3;

	public const NS_DAV = 'DAV:';
	public const NS_NEXTCLOUD = 'http://nextcloud.org/ns';
	public const NS_OWNCLOUD = 'http://owncloud.org/ns';

	private static ?Client $client = null;

	/** @var array<string, string> user id => password */
	private array $passwords = [];

	/** @var list<string> */
	private array $createdUsers = [];

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		$response = self::client()->get('/status.php');
		$status = json_decode((string)$response->getBody(), true);
		if ($response->getStatusCode() !== 200 || !is_array($status) || ($status['installed'] ?? false) !== true) {
			self::fail('No installed Nextcloud instance reachable at ' . self::baseUrl() . ' (set NEXTCLOUD_URL)');
		}
	}

	protected function setUp(): void {
		parent::setUp();

		$this->passwords[self::adminUser()] = getenv('NEXTCLOUD_ADMIN_PASSWORD') ?: 'admin';
		$this->resetAdminSettings();
	}

	protected function tearDown(): void {
		$this->resetAdminSettings();
		foreach ($this->createdUsers as $user) {
			$this->ocs('DELETE', '/cloud/users/' . rawurlencode($user), self::adminUser());
		}
		$this->createdUsers = [];

		parent::tearDown();
	}

	protected static function baseUrl(): string {
		return rtrim(getenv('NEXTCLOUD_URL') ?: 'http://localhost:8080', '/');
	}

	protected static function adminUser(): string {
		return getenv('NEXTCLOUD_ADMIN_USER') ?: 'admin';
	}

	private static function client(): Client {
		return self::$client ??= new Client([
			'base_uri' => self::baseUrl(),
			RequestOptions::HTTP_ERRORS => false,
			RequestOptions::ALLOW_REDIRECTS => false,
			RequestOptions::TIMEOUT => 60,
		]);
	}

	/**
	 * Send a request, authenticated as the given user or anonymously if null
	 *
	 * @param array<string, mixed> $options Guzzle request options
	 */
	protected function request(string $method, string $path, ?string $user = null, array $options = []): ResponseInterface {
		return self::client()->request($method, $path, $this->withAuth($user, $options));
	}

	/**
	 * Send a request without waiting for the response, authenticated as the given user or anonymously if null
	 *
	 * @param array<string, mixed> $options Guzzle request options
	 */
	protected function requestAsync(string $method, string $path, ?string $user = null, array $options = []): PromiseInterface {
		return self::client()->requestAsync($method, $path, $this->withAuth($user, $options));
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array<string, mixed>
	 */
	private function withAuth(?string $user, array $options): array {
		if ($user !== null) {
			$this->assertArrayHasKey($user, $this->passwords, 'Unknown user ' . $user);
			$options[RequestOptions::AUTH] = [$user, $this->passwords[$user]];
		}
		return $options;
	}

	/**
	 * Send an OCS v2 request
	 *
	 * @param string $path Path below /ocs/v2.php, e.g. /cloud/capabilities
	 * @param array<string, mixed> $parameters Query parameters for GET, JSON body otherwise
	 */
	protected function ocs(string $method, string $path, ?string $user, array $parameters = []): OcsResponse {
		$options = [
			RequestOptions::HEADERS => [
				'OCS-APIRequest' => 'true',
				'Accept' => 'application/json',
			],
		];
		if ($parameters !== []) {
			$options[$method === 'GET' ? RequestOptions::QUERY : RequestOptions::JSON] = $parameters;
		}

		return OcsResponse::fromResponse($this->request($method, '/ocs/v2.php' . $path, $user, $options));
	}

	protected function assertOcsStatus(int $expected, OcsResponse $response): void {
		$this->assertSame($expected, $response->status, 'Unexpected OCS status, message: ' . $response->message);
	}

	/**
	 * Create a new user that is deleted after the test
	 */
	protected function createUser(): string {
		$user = 'downloadlimit-' . bin2hex(random_bytes(6));
		$password = 'Secret-' . bin2hex(random_bytes(16));

		$response = $this->ocs('POST', '/cloud/users', self::adminUser(), [
			'userid' => $user,
			'password' => $password,
		]);
		$this->assertOcsStatus(200, $response);

		$this->passwords[$user] = $password;
		$this->createdUsers[] = $user;
		return $user;
	}

	protected function davFileUrl(string $user, string $path): string {
		return '/remote.php/dav/files/' . rawurlencode($user) . '/' . $this->encodePath($path);
	}

	protected function publicDavUrl(string $token, string $path = ''): string {
		$url = '/public.php/dav/files/' . rawurlencode($token);
		return $path === '' ? $url : $url . '/' . $this->encodePath($path);
	}

	private function encodePath(string $path): string {
		return implode('/', array_map(rawurlencode(...), explode('/', ltrim($path, '/'))));
	}

	protected function uploadFile(string $user, string $path, string $content = 'download limit test content'): void {
		$response = $this->request('PUT', $this->davFileUrl($user, $path), $user, [RequestOptions::BODY => $content]);
		$this->assertContains($response->getStatusCode(), [201, 204], 'Upload of ' . $path . ' failed');
	}

	protected function createFolder(string $user, string $path): void {
		$response = $this->request('MKCOL', $this->davFileUrl($user, $path), $user);
		$this->assertSame(201, $response->getStatusCode(), 'Creating folder ' . $path . ' failed');
	}

	/**
	 * Create a share through the files_sharing OCS API
	 *
	 * @param array<string, mixed> $parameters Additional share parameters
	 * @return array<string, mixed> The share data
	 */
	protected function createShare(string $user, string $path, int $shareType = self::SHARE_TYPE_LINK, array $parameters = []): array {
		$response = $this->ocs('POST', '/apps/files_sharing/api/v1/shares', $user, [
			'path' => $path,
			'shareType' => $shareType,
			...$parameters,
		]);
		$this->assertOcsStatus(200, $response);
		$this->assertIsArray($response->data);
		return $response->data;
	}

	/**
	 * Upload a file and create a link share for it
	 *
	 * @return string The share token
	 */
	protected function createSharedFile(string $user, string $path = 'shared.txt', string $content = 'download limit test content'): string {
		$this->uploadFile($user, $path, $content);
		return $this->createLinkShare($user, $path);
	}

	/**
	 * @return string The share token
	 */
	protected function createLinkShare(string $user, string $path): string {
		$share = $this->createShare($user, $path);
		$this->assertIsString($share['token'] ?? null);
		return $share['token'];
	}

	protected function shareExists(string $token): bool {
		$status = $this->request('GET', '/index.php/s/' . rawurlencode($token))->getStatusCode();
		$this->assertContains($status, [200, 404], 'Unexpected status of the public share page');
		return $status === 200;
	}

	protected function getDownloadLimit(?string $user, string $token): OcsResponse {
		return $this->ocs('GET', '/apps/files_downloadlimit/api/v1/' . rawurlencode($token) . '/limit', $user);
	}

	protected function setDownloadLimit(?string $user, string $token, int $limit): OcsResponse {
		return $this->ocs('PUT', '/apps/files_downloadlimit/api/v1/' . rawurlencode($token) . '/limit', $user, ['limit' => $limit]);
	}

	protected function removeDownloadLimit(?string $user, string $token): OcsResponse {
		return $this->ocs('DELETE', '/apps/files_downloadlimit/api/v1/' . rawurlencode($token) . '/limit', $user);
	}

	protected function assertDownloadLimit(?int $limit, ?int $count, string $user, string $token): void {
		$response = $this->getDownloadLimit($user, $token);
		$this->assertOcsStatus(200, $response);
		$this->assertSame(['limit' => $limit, 'count' => $count], $response->data);
	}

	protected function setDefaultLimit(int $limit, ?string $user = null): OcsResponse {
		return $this->ocs('PUT', '/apps/files_downloadlimit/api/v1/limit', $user ?? self::adminUser(), ['limit' => $limit]);
	}

	protected function removeDefaultLimit(?string $user = null): OcsResponse {
		return $this->ocs('DELETE', '/apps/files_downloadlimit/api/v1/limit', $user ?? self::adminUser());
	}

	protected function setLimitEnforced(bool $enforced, ?string $user = null): OcsResponse {
		return $this->ocs('PUT', '/apps/files_downloadlimit/api/v1/limit/enforced', $user ?? self::adminUser(), ['enforced' => $enforced]);
	}

	/**
	 * Remove the default limit, this also disables the limit enforcement
	 */
	private function resetAdminSettings(): void {
		$this->assertOcsStatus(200, $this->removeDefaultLimit());
	}

	/**
	 * @return array{enabled: bool, default-limit: int, enforced: bool}
	 */
	protected function getCapabilities(?string $user = null): array {
		$response = $this->ocs('GET', '/cloud/capabilities', $user ?? self::adminUser());
		$this->assertOcsStatus(200, $response);
		$this->assertIsArray($response->data);
		$this->assertIsArray($response->data['capabilities']['downloadlimit'] ?? null);
		return $response->data['capabilities']['downloadlimit'];
	}

	/**
	 * Download a single file share through the public WebDAV endpoint
	 *
	 * @param array<string, string> $headers
	 */
	protected function downloadPublicShare(string $token, array $headers = [], ?CookieJar $cookies = null): ResponseInterface {
		return $this->request('GET', $this->publicDavUrl($token), null, [
			RequestOptions::HEADERS => $headers,
			RequestOptions::COOKIES => $cookies ?? false,
		]);
	}

	protected function isDownloadOf(ResponseInterface $response, string $content): bool {
		return in_array($response->getStatusCode(), [200, 206], true) && (string)$response->getBody() === $content;
	}

	/**
	 * Skip the test unless the instance has a memory cache, which some behavior depends on
	 */
	protected function requireMemoryCache(): void {
		$occ = (getenv('NEXTCLOUD_SERVER_ROOT') ?: dirname(__DIR__, 4)) . '/occ';
		foreach (['memcache.local', 'memcache.distributed'] as $key) {
			$output = [];
			exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($occ) . ' config:system:get ' . $key, $output, $code);
			if ($code === 0 && trim(implode('', $output)) !== '') {
				return;
			}
		}
		$this->markTestSkipped('Needs memcache.local or memcache.distributed to be configured');
	}

	/**
	 * PROPFIND the given DAV URL and return the multistatus response
	 *
	 * @param list<string> $properties Properties in clark notation, e.g. {DAV:}getetag
	 */
	protected function propfind(?string $user, string $url, array $properties, int $depth = 0): DOMXPath {
		$document = new DOMDocument('1.0', 'UTF-8');
		$propfind = $document->createElementNS(self::NS_DAV, 'd:propfind');
		$prop = $document->createElementNS(self::NS_DAV, 'd:prop');
		foreach ($properties as $property) {
			$this->assertSame(1, preg_match('/^{([^}]+)}(.+)$/', $property, $matches), 'Invalid property ' . $property);
			$prop->appendChild($document->createElementNS($matches[1], $matches[2]));
		}
		$propfind->appendChild($prop);
		$document->appendChild($propfind);

		$response = $this->request('PROPFIND', $url, $user, [
			RequestOptions::HEADERS => ['Depth' => (string)$depth, 'Content-Type' => 'application/xml'],
			RequestOptions::BODY => $document->saveXML(),
		]);
		$this->assertSame(207, $response->getStatusCode(), 'PROPFIND failed: ' . $response->getBody());

		$multistatus = new DOMDocument();
		$this->assertTrue($multistatus->loadXML((string)$response->getBody()));
		$xpath = new DOMXPath($multistatus);
		$xpath->registerNamespace('d', self::NS_DAV);
		$xpath->registerNamespace('nc', self::NS_NEXTCLOUD);
		$xpath->registerNamespace('oc', self::NS_OWNCLOUD);
		return $xpath;
	}

	/**
	 * The HTTP status of a property in the first response of a multistatus
	 *
	 * @param string $property Property as prefixed XPath name, e.g. nc:share-download-limits
	 * @return int|null The status or null if the property is not part of the response
	 */
	protected function getPropertyStatus(DOMXPath $multistatus, string $property): ?int {
		$status = $multistatus->evaluate('string(/d:multistatus/d:response[1]/d:propstat[d:prop/' . $property . ']/d:status)');
		if (!is_string($status) || preg_match('/^HTTP\/\S+ (\d{3})/', $status, $matches) !== 1) {
			return null;
		}
		return (int)$matches[1];
	}
}
