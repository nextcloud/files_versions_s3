<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesVersionsS3\Tests\AuditLog;

use OCA\FilesVersionsS3\AuditLog\Operation;
use Test\TestCase;

class OperationTest extends TestCase {
	public function testOperationIdsMatchFormat(): void {
		foreach (Operation::cases() as $operation) {
			$this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $operation->value);
		}
	}

	public function testEventCarriesMessageParametersAndOperation(): void {
		$event = Operation::VersionDeleted->event('Message %s %s', ['first' => 'a', 'second' => 2]);

		$this->assertSame('Message %s %s', $event->getLogMessage());
		$this->assertSame(['first' => 'a', 'second' => 2], $event->getParameters());
		$this->assertFalse($event->getObfuscateParameters());
		if (method_exists($event, 'getOperation')) {
			$this->assertSame(Operation::VersionDeleted->value, $event->getOperation());
		}
	}

	public function testNullParameterBecomesEmptyString(): void {
		$event = Operation::VersionDeleted->event('Message %s', ['value' => null]);

		$this->assertSame(['value' => ''], $event->getParameters());
	}
}
