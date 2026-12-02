<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Tests\Unit\Listener;

use OC\Memcache\ArrayCache;
use OC\Memcache\NullCache;
use OCA\Files_DownloadLimit\Listener\BeforeNodeReadListener;
use OCA\Files_DownloadLimit\Service\LimitService;
use OCP\Files\Events\Node\BeforeNodeReadEvent;
use OCP\Files\File;
use OCP\Files\Storage\ISharedStorage;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\ISession;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BeforeNodeReadListenerTest extends TestCase {
	private const SIZE = 100;

	private int $counted = 0;
	private array $headers = [];
	private string $sessionId = 'session';
	private BeforeNodeReadListener $listener;

	protected function setUp(): void {
		parent::setUp();
		$this->createListener(new ArrayCache());
	}

	private function createListener(ICache $cache): void {
		$limitService = $this->createStub(LimitService::class);
		$limitService->method('countDownload')
			->willReturnCallback(function (): void {
				$this->counted++;
			});

		$request = $this->createStub(IRequest::class);
		$request->method('getId')->willReturn('request');
		$request->method('getHeader')
			->willReturnCallback(fn (string $name): string => $this->headers[strtolower($name)] ?? '');

		$session = $this->createStub(ISession::class);
		$session->method('getId')->willReturnCallback(fn (): string => $this->sessionId);

		$cacheFactory = $this->createStub(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);

		$this->listener = new BeforeNodeReadListener($limitService, $request, $session, $cacheFactory);
	}

	private function read(string $range = '', string $shareId = 'ocinternal:1', string $etag = 'etag1', string $ifRange = '', int $size = self::SIZE): void {
		$this->headers = ['range' => $range, 'if-range' => $ifRange];

		$share = $this->createStub(IShare::class);
		$share->method('getShareType')->willReturn(IShare::TYPE_LINK);
		$share->method('getFullId')->willReturn($shareId);

		$storage = $this->createStub(ISharedStorage::class);
		$storage->method('instanceOfStorage')->willReturn(true);
		$storage->method('getShare')->willReturn($share);

		$file = $this->createStub(File::class);
		$file->method('getId')->willReturn(42);
		$file->method('getPath')->willReturn('/user0/files/limited.txt');
		$file->method('getEtag')->willReturn($etag);
		$file->method('getSize')->willReturn($size);
		$file->method('getStorage')->willReturn($storage);

		$this->listener->handle(new BeforeNodeReadEvent($file));
	}

	public function testDownloadsWithoutRangeAreAlwaysCounted(): void {
		$this->read();
		$this->read();
		$this->read();

		$this->assertSame(3, $this->counted);
	}

	public function testRangeRequestsAreCountedOnceUpToTheAllowance(): void {
		$this->read('bytes=0-');
		$this->assertSame(1, $this->counted);

		for ($i = 0; $i < 4; $i++) {
			$this->read('bytes=0-');
		}
		$this->assertSame(1, $this->counted);

		// The 6th complete copy in a row is counted again and starts a new allowance
		$this->read('bytes=0-');
		$this->assertSame(2, $this->counted);
		$this->read('bytes=0-');
		$this->assertSame(2, $this->counted);
	}

	public function testSmallRangesOnlyUseUpTheirSize(): void {
		$this->read();
		for ($i = 0; $i < 49; $i++) {
			$start = ($i * 10) % self::SIZE;
			$this->read('bytes=' . $start . '-' . ($start + 9));
		}

		$this->assertSame(1, $this->counted);
	}

	public function testRangeRequestsOfAnotherVersionAreCounted(): void {
		$this->read('bytes=0-', etag: 'etag1');
		$this->read('bytes=0-', etag: 'etag2');
		$this->read('bytes=0-', etag: 'etag3');

		$this->assertSame(3, $this->counted);
	}

	public function testRangeRequestsOfAVersionWrittenInTheSameSecondAreCounted(): void {
		$this->read('bytes=0-', size: self::SIZE);
		$this->read('bytes=0-', size: self::SIZE + 1);

		$this->assertSame(2, $this->counted);
	}

	public function testRangeRequestsThroughAnotherShareAreCounted(): void {
		$this->read('bytes=0-', shareId: 'ocinternal:1');
		$this->read('bytes=0-', shareId: 'ocinternal:2');

		$this->assertSame(2, $this->counted);
	}

	public function testRangeRequestsOfAnotherSessionAreCounted(): void {
		$this->read('bytes=0-');
		$this->sessionId = 'other';
		$this->read('bytes=0-');

		$this->assertSame(2, $this->counted);
	}

	public function testRangeRequestsAreCountedWithoutMemoryCache(): void {
		$this->createListener(new NullCache());

		$this->read('bytes=0-');
		$this->read('bytes=0-');
		$this->read('bytes=0-');

		$this->assertSame(3, $this->counted);
	}

	public static function dataRangeSize(): array {
		return [
			'open end' => ['bytes=0-', '', true],
			'end of 0 sends the whole file' => ['bytes=0-0', '', true],
			'unparsable range sends the whole file' => ['x', '', true],
			'multiple ranges send the whole file' => ['bytes=0-9,20-29', '', true],
			'suffix of the whole file' => ['bytes=-100', '', true],
			'suffix longer than the file' => ['bytes=-1000', '', true],
			'end beyond the file' => ['bytes=0-1000', '', true],
			'If-Range of another version' => ['bytes=0-49', '"etag0"', true],
			'If-Range as a date' => ['bytes=0-49', 'Wed, 21 Oct 2015 07:28:00 GMT', true],
			'half the file' => ['bytes=0-49', '', false],
			'second half of the file' => ['bytes=50-', '', false],
			'suffix of half the file' => ['bytes=-50', '', false],
			'If-Range of the current version' => ['bytes=0-49', '"etag1"', false],
		];
	}

	/**
	 * After a counted download, five more range requests only fit into the allowance if each sends less than the whole file
	 */
	#[DataProvider('dataRangeSize')]
	public function testRangeRequestsAreChargedTheBytesSent(string $range, string $ifRange, bool $wholeFile): void {
		$this->read();
		for ($i = 0; $i < 5; $i++) {
			$this->read($range, ifRange: $ifRange);
		}

		$this->assertSame($wholeFile ? 2 : 1, $this->counted);
	}
}
