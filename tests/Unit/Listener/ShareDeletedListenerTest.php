<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Tests\Unit\Listener;

use OCA\Files_DownloadLimit\Db\LimitMapper;
use OCA\Files_DownloadLimit\Listener\ShareDeletedListener;
use OCP\Share\Events\ShareDeletedEvent;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ShareDeletedListenerTest extends TestCase {
	public static function dataShareTypes(): array {
		return [
			'link' => [IShare::TYPE_LINK, true],
			'mail' => [IShare::TYPE_EMAIL, true],
			'user' => [IShare::TYPE_USER, false],
		];
	}

	#[DataProvider('dataShareTypes')]
	public function testLimitIsRemovedWithTheShare(int $shareType, bool $removed): void {
		$share = $this->createStub(IShare::class);
		$share->method('getShareType')->willReturn($shareType);
		$share->method('getFullId')->willReturn('ocinternal:42');

		$mapper = $this->createMock(LimitMapper::class);
		$mapper->expects($removed ? $this->once() : $this->never())
			->method('remove')
			->with('ocinternal:42');

		(new ShareDeletedListener($mapper))->handle(new ShareDeletedEvent($share));
	}
}
