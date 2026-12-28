<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesVersionsS3\Tests\Versions;

use Aws\Api\DateTimeResult;
use Aws\Command;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use OC\Files\ObjectStore\S3;
use OCA\DAV\Connector\Sabre\Exception\Forbidden;
use OCA\FilesVersionsS3\Tests\TestCase;
use OCA\FilesVersionsS3\Versions\S3VersionProvider;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

class S3VersionProviderDeleteTest extends TestCase {
	private const ENDPOINT = 'http://10.0.0.1:8080';

	private S3Client&MockObject $client;
	private S3&MockObject $objectStore;
	private LoggerInterface&MockObject $logger;
	private S3VersionProvider $versionProvider;

	protected function setUp(): void {
		parent::setUp();

		$this->client = $this->getMockBuilder(S3Client::class)
			->disableOriginalConstructor()
			->addMethods(['deleteObject', 'getObjectLegalHold', 'getObjectRetention'])
			->getMock();
		$this->objectStore = $this->createMock(S3::class);
		$this->objectStore->method('getConnection')->willReturn($this->client);
		$this->objectStore->method('getBucket')->willReturn('bucket');

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(fn (string $text, array $parameters = []) => vsprintf($text, $parameters));
		$l10n->method('l')->willReturnCallback(fn (string $type, \DateTimeInterface $date) => $date->format('j F Y'));
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->versionProvider = new S3VersionProvider($l10n, $this->logger);
	}

	private function s3Exception(string $operation, string $code, string $message): S3Exception {
		return new S3Exception(
			'Error executing "' . $operation . '" on "' . self::ENDPOINT . '/bucket/urn%3Aoid%3A42?versionId=v1"; AWS HTTP error: ' . $message,
			new Command($operation),
			['code' => $code, 'message' => $message],
		);
	}

	private function assertRefused(string $expectedMessage): void {
		try {
			$this->versionProvider->deleteVersion($this->objectStore, 'urn:oid:42', 'v1');
			$this->fail('Expected the delete to be refused');
		} catch (Forbidden $e) {
			$this->assertSame($expectedMessage, $e->getMessage());
			$this->assertStringNotContainsString(self::ENDPOINT, $e->getMessage());
			$this->assertNull($e->getPrevious());
		}
	}

	public function testDeleteVersion(): void {
		$this->client->expects($this->once())
			->method('deleteObject')
			->with(['Bucket' => 'bucket', 'Key' => 'urn:oid:42', 'VersionId' => 'v1']);
		$this->client->expects($this->never())->method('getObjectRetention');

		$this->versionProvider->deleteVersion($this->objectStore, 'urn:oid:42', 'v1');
	}

	public function testRefusedUnderRetention(): void {
		$this->client->method('deleteObject')
			->willThrowException($this->s3Exception('DeleteObject', 'AccessDenied', 'forbidden by object lock'));
		$this->client->method('getObjectLegalHold')
			->willReturn(new Result(['LegalHold' => ['Status' => 'OFF']]));
		$this->client->expects($this->once())
			->method('getObjectRetention')
			->with(['Bucket' => 'bucket', 'Key' => 'urn:oid:42', 'VersionId' => 'v1'])
			->willReturn(new Result(['Retention' => [
				'Mode' => 'GOVERNANCE',
				'RetainUntilDate' => new DateTimeResult('2031-03-01T00:00:00Z'),
			]]));
		$this->logger->expects($this->once())->method('warning');

		$this->assertRefused('This version is protected by the storage until 1 March 2031');
	}

	public function testRefusedWormProtectedOnMinio(): void {
		$this->client->method('deleteObject')
			->willThrowException($this->s3Exception('DeleteObject', 'InvalidRequest', 'Object is WORM protected and cannot be overwritten'));
		$this->client->method('getObjectLegalHold')
			->willThrowException($this->s3Exception('GetObjectLegalHold', 'NoSuchObjectLockConfiguration', 'no legal hold'));
		$this->client->method('getObjectRetention')
			->willReturn(new Result(['Retention' => [
				'Mode' => 'COMPLIANCE',
				'RetainUntilDate' => new DateTimeResult('2031-03-01T00:00:00Z'),
			]]));

		$this->assertRefused('This version is protected by the storage until 1 March 2031');
	}

	public function testRefusedUnderLegalHold(): void {
		$this->client->method('deleteObject')
			->willThrowException($this->s3Exception('DeleteObject', 'AccessDenied', 'forbidden by object lock'));
		$this->client->method('getObjectLegalHold')
			->willReturn(new Result(['LegalHold' => ['Status' => 'ON']]));
		$this->client->expects($this->never())->method('getObjectRetention');

		$this->assertRefused('This version is under legal hold and cannot be deleted');
	}

	public function testRefusedWithExpiredRetention(): void {
		$this->client->method('deleteObject')
			->willThrowException($this->s3Exception('DeleteObject', 'AccessDenied', ''));
		$this->client->method('getObjectLegalHold')
			->willReturn(new Result([]));
		$this->client->method('getObjectRetention')
			->willReturn(new Result(['Retention' => [
				'Mode' => 'GOVERNANCE',
				'RetainUntilDate' => new DateTimeResult('2020-01-01T00:00:00Z'),
			]]));

		$this->assertRefused('The storage refused to delete this version');
	}

	public function testRefusedWhenLockLookupsFail(): void {
		$this->client->method('deleteObject')
			->willThrowException($this->s3Exception('DeleteObject', 'AccessDenied', 'Access Denied'));
		$this->client->method('getObjectLegalHold')
			->willThrowException($this->s3Exception('GetObjectLegalHold', 'AccessDenied', 'Access Denied'));
		$this->client->method('getObjectRetention')
			->willThrowException($this->s3Exception('GetObjectRetention', 'AccessDenied', 'Access Denied'));

		$this->assertRefused('The storage refused to delete this version');
	}

	public function testOtherErrorsAreRethrown(): void {
		$exception = $this->s3Exception('DeleteObject', 'InternalError', 'We encountered an internal error');
		$this->client->method('deleteObject')->willThrowException($exception);
		$this->client->expects($this->never())->method('getObjectRetention');
		$this->client->expects($this->never())->method('getObjectLegalHold');

		try {
			$this->versionProvider->deleteVersion($this->objectStore, 'urn:oid:42', 'v1');
			$this->fail('Expected the S3 exception');
		} catch (S3Exception $e) {
			$this->assertSame($exception, $e);
		}
	}

	public function testOtherInvalidRequestIsRethrown(): void {
		$exception = $this->s3Exception('DeleteObject', 'InvalidRequest', 'Invalid version id specified');
		$this->client->method('deleteObject')->willThrowException($exception);

		$this->expectExceptionObject($exception);
		$this->versionProvider->deleteVersion($this->objectStore, 'urn:oid:42', 'v1');
	}
}
