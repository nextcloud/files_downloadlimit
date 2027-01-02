<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Listener;

use OCA\Files_DownloadLimit\Db\LimitMapper;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Share\Events\ShareDeletedEvent;
use OCP\Share\IShare;

/** @template-implements IEventListener<ShareDeletedEvent> */
class ShareDeletedListener implements IEventListener {
	public function __construct(
		private LimitMapper $mapper,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!($event instanceof ShareDeletedEvent)) {
			return;
		}

		$share = $event->getShare();
		if ($share->getShareType() !== IShare::TYPE_LINK && $share->getShareType() !== IShare::TYPE_EMAIL) {
			return;
		}

		$this->mapper->remove($share->getFullId());
	}
}
