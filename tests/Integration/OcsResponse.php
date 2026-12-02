<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Tests\Integration;

use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Decoded response of an OCS v2 request
 */
final readonly class OcsResponse {
	public function __construct(
		/** HTTP status, mirrors the OCS status code for OCS v2 */
		public int $status,
		public string $message,
		public mixed $data,
	) {
	}

	public static function fromResponse(ResponseInterface $response): self {
		$body = (string)$response->getBody();
		if ($body === '' && $response->getStatusCode() >= 400) {
			// Requests rejected by the parameter validation of the server have no OCS body
			return new self($response->getStatusCode(), '', null);
		}

		try {
			$json = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new RuntimeException('Invalid OCS response (HTTP ' . $response->getStatusCode() . '): ' . $body, previous: $e);
		}

		if (!is_array($json) || !is_array($json['ocs'] ?? null)) {
			throw new RuntimeException('Invalid OCS response (HTTP ' . $response->getStatusCode() . '): ' . $body);
		}

		return new self(
			$response->getStatusCode(),
			(string)($json['ocs']['meta']['message'] ?? ''),
			$json['ocs']['data'] ?? null,
		);
	}
}
