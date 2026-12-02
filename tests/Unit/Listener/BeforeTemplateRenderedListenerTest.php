<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Tests\Unit\Listener;

use OCA\Files_DownloadLimit\Db\Limit;
use OCA\Files_DownloadLimit\Db\LimitMapper;
use OCA\Files_DownloadLimit\Listener\BeforeTemplateRenderedListener;
use OCA\Files_Sharing\Event\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\Share\IShare;
use PHPUnit\Framework\TestCase;

class BeforeTemplateRenderedListenerTest extends TestCase {
	private function createShare(): IShare {
		$share = $this->createStub(IShare::class);
		$share->method('getFullId')->willReturn('ocinternal:42');
		return $share;
	}

	private function createLimitMapper(): LimitMapper {
		$shareLimit = new Limit();
		$shareLimit->setId('ocinternal:42');
		$shareLimit->setLimit(7);
		$shareLimit->setDownloads(1);

		$mapper = $this->createStub(LimitMapper::class);
		$mapper->method('get')->willReturn($shareLimit);
		return $mapper;
	}

	public function testSharePageShowsTheLimit(): void {
		$initialState = $this->createMock(IInitialState::class);
		$initialState->expects($this->once())
			->method('provideInitialState')
			->with('download_limit', ['limit' => 7, 'downloads' => 1]);

		$listener = new BeforeTemplateRenderedListener($initialState, $this->createLimitMapper());
		$listener->handle(new BeforeTemplateRenderedEvent($this->createShare()));
	}

	public function testAuthenticationPageDoesNotShowTheLimit(): void {
		$initialState = $this->createMock(IInitialState::class);
		$initialState->expects($this->never())->method('provideInitialState');

		$listener = new BeforeTemplateRenderedListener($initialState, $this->createLimitMapper());
		$listener->handle(new BeforeTemplateRenderedEvent($this->createShare(), BeforeTemplateRenderedEvent::SCOPE_PUBLIC_SHARE_AUTH));
	}
}
