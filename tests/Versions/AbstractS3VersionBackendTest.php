<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesVersionsS3\Tests\Versions;

use OCA\Files_Versions\Versions\IVersion;
use OCA\FilesVersionsS3\AuditLog\Operation;
use OCA\FilesVersionsS3\Versions\AbstractS3VersionBackend;
use OCA\FilesVersionsS3\Versions\S3VersionProvider;
use OCP\Constants;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\FileInfo;
use OCP\Files\Storage\IStorage;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class AbstractS3VersionBackendTest extends TestCase {
	private S3VersionProvider&MockObject $versionProvider;
	private IEventDispatcher&MockObject $eventDispatcher;
	private ?object $s3;

	protected function setUp(): void {
		parent::setUp();

		$this->versionProvider = $this->createMock(S3VersionProvider::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->s3 = new \stdClass();
	}

	private function getBackend(): AbstractS3VersionBackend {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		return new class($this->versionProvider, $userSession, $this->eventDispatcher, $this->s3) extends AbstractS3VersionBackend {
			public function __construct(
				S3VersionProvider $versionProvider,
				IUserSession $userSession,
				IEventDispatcher $eventDispatcher,
				private readonly ?object $s3,
			) {
				parent::__construct($versionProvider, $userSession, $eventDispatcher);
			}

			public function useBackendForStorage(IStorage $storage): bool {
				return true;
			}

			protected function getS3(FileInfo $file) {
				return $this->s3;
			}

			protected function getUrn(FileInfo $file): string {
				return 'urn:oid:42';
			}

			protected function postRollback(FileInfo $file, IVersion $version): void {
			}
		};
	}

	private function getVersion(): IVersion&MockObject {
		$sourceFile = $this->createMock(FileInfo::class);
		$sourceFile->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$sourceFile->method('getId')->willReturn(42);
		$version = $this->createMock(IVersion::class);
		$version->method('getSourceFile')->willReturn($sourceFile);
		$version->method('getRevisionId')->willReturn('rev1');
		return $version;
	}

	public function testDeleteVersionLogsAuditEvent(): void {
		$this->versionProvider->expects($this->once())
			->method('deleteVersion')
			->with($this->s3, 'urn:oid:42', 'rev1');
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->willReturnCallback(function (CriticalActionPerformedEvent $event): void {
				$this->assertSame('Version %s of file %s was deleted', $event->getLogMessage());
				$this->assertSame(['versionId' => 'rev1', 'fileId' => 42], $event->getParameters());
				if (method_exists($event, 'getOperation')) {
					$this->assertSame(Operation::VersionDeleted->value, $event->getOperation());
				}
			});

		$this->getBackend()->deleteVersion($this->getVersion());
	}

	public function testDeleteVersionWithoutS3DoesNotLog(): void {
		$this->s3 = null;
		$this->versionProvider->expects($this->never())
			->method('deleteVersion');
		$this->eventDispatcher->expects($this->never())
			->method('dispatchTyped');

		$this->getBackend()->deleteVersion($this->getVersion());
	}
}
