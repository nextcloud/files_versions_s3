<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesVersionsS3\Versions;

use Aws\Api\DateTimeResult;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use OC\Files\ObjectStore\S3;
use OCA\DAV\Connector\Sabre\Exception\Forbidden;
use OCA\Files_External\Lib\Storage\AmazonS3;
use OCA\Files_Versions\Versions\IVersion;
use OCA\Files_Versions\Versions\IVersionBackend;
use OCA\Files_Versions\Versions\Version;
use OCP\Files\FileInfo;
use OCP\IL10N;
use OCP\IUser;
use Psr\Log\LoggerInterface;

class S3VersionProvider {
	public function __construct(
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @param S3|AmazonS3 $objectStore
	 * @param string $urn
	 * @param IUser $user
	 * @param FileInfo $sourceFile
	 * @param IVersionBackend $backend
	 * @return IVersion[]
	 * @throws \Exception
	 */
	public function getVersions($objectStore, string $urn, IUser $user, FileInfo $sourceFile, IVersionBackend $backend) {
		$client = $objectStore->getConnection();
		$bucket = $objectStore->getBucket();
		$result = $client->listObjectVersions([
			'Bucket' => $bucket,
			'Prefix' => $urn,
		]);
		/** @var list<array{Key: string, VersionId: string, LastModified: DateTimeResult, Size: string, IsLatest: bool, ETag: string}> $s3versions */
		$s3versions = array_values($result['Versions'] ?? []);
		$s3versions = array_filter($s3versions, function (array $version) use ($urn) {
			return !$version['IsLatest'] && $version['Key'] === $urn;
		});
		$versions = array_map(function (array $version) use ($client, $bucket, $urn, $user, $sourceFile, $backend) {
			$versionId = $version['VersionId'];
			$lastModified = $version['LastModified'];

			$tagSet = $client->getObjectTagging([
				'Bucket' => $bucket,
				'Key' => $urn,
				'VersionId' => $versionId,
			])['TagSet'];
			$tags = [];

			foreach ($tagSet as $tag) {
				if (str_starts_with($tag['Key'], 'metadata:')) {
					/** @var string $key */
					$key = preg_replace('/^metadata:/', '', $tag['Key']);
					$value = base64_decode(str_replace('-', '=', $tag['Value']));
					if ($value) {
						$tags[$key] = $value;
					}
				}
			}

			// Ensure compatibility with previous way of storing labels.
			if (!isset($tags['label'])) {
				foreach ($tagSet as $tag) {
					if ($tag['Key'] === 'Label') {
						$value = base64_decode(str_replace('-', '=', $tag['Value']));
						if ($value) {
							$tags['label'] = $value;
						}
					}
				}
			}

			return new Version(
				$lastModified->getTimestamp(),
				$versionId,
				$sourceFile->getName(),
				(int)$version['Size'],
				$sourceFile->getMimetype(),
				((string)$sourceFile->getId()) . '/' . $lastModified->format('c'),
				$sourceFile,
				$backend,
				$user,
				$tags,
			);
		}, $s3versions);
		usort($versions, function (IVersion $a, IVersion $b) {
			return $b->getTimestamp() - $a->getTimestamp();
		});
		return $versions;
	}

	/**
	 * @param S3|AmazonS3 $objectStore
	 * @param string $urn
	 * @param string $versionId
	 * @throws \OCP\Files\NotFoundException
	 */
	public function rollback($objectStore, string $urn, string $versionId) {
		$client = $objectStore->getConnection();
		$bucket = $objectStore->getBucket();

		$client->copyObject([
			'Bucket' => $bucket,
			'CopySource' => S3Client::encodeKey($bucket . '/' . $urn) . '?versionId=' . urlencode($versionId),
			'Key' => $urn,
		]);
	}

	/**
	 * @param S3|AmazonS3 $objectStore
	 * @param string $urn
	 * @param string $versionId
	 * @return false|resource
	 * @throws \OCP\Files\NotFoundException
	 */
	public function read($objectStore, string $urn, string $versionId) {
		$client = $objectStore->getConnection();
		$command = $client->getCommand('GetObject', [
			'Bucket' => $objectStore->getBucket(),
			'Key' => $urn,
			'VersionId' => $versionId,
		]);
		$request = \Aws\serialize($command);
		$headers = [];
		foreach ($request->getHeaders() as $key => $values) {
			foreach ($values as $value) {
				$headers[] = "$key: $value";
			}
		}
		$opts = [
			'http' => [
				'header' => $headers,
			],
		];

		$context = stream_context_create($opts);
		return fopen((string)$request->getUri(), 'r', false, $context);
	}

	/**
	 * @param S3|AmazonS3 $objectStore
	 * @param string $urn
	 * @param string $versionId
	 * @param string $label
	 * @throws \OCP\Files\NotFoundException
	 */
	public function setVersionMetadata($objectStore, string $urn, string $versionId, string $key, string $value) {
		$client = $objectStore->getConnection();
		$bucket = $objectStore->getBucket();

		$tagSet = $client->getObjectTagging([
			'Bucket' => $bucket,
			'Key' => $urn,
			'VersionId' => $versionId,
		])['TagSet'];

		if ($value === '') {
			// Filter the key out if the value is empty
			$tagSet = array_filter($tagSet, function (array $tag) use ($key) {
				return $tag['Key'] !== "metadata:$key";
			});
		} else {
			$saved = false;
			foreach ($tagSet as &$tag) {
				if ($tag['Key'] === "metadata:$key") {
					$tag['Value'] = str_replace('=', '-', base64_encode($value));
					$saved = true;
					break;
				}
			}

			if (!$saved) {
				$tagSet[] = [
					'Key' => "metadata:$key",
					'Value' => str_replace('=', '-', base64_encode($value)),
				];
			}
		}

		$client->putObjectTagging([
			'Bucket' => $bucket,
			'Key' => $urn,
			'VersionId' => $versionId,
			'Tagging' => [
				'TagSet' => $tagSet,
			],
		]);
	}

	/**
	 * @param S3|AmazonS3 $objectStore
	 * @param string $urn
	 * @param string $versionId
	 * @throws \OCP\Files\NotFoundException
	 * @throws Forbidden if the storage refuses to delete the version
	 */
	public function deleteVersion($objectStore, string $urn, string $versionId) {
		$client = $objectStore->getConnection();
		$bucket = $objectStore->getBucket();

		try {
			$client->deleteObject([
				'Bucket' => $bucket,
				'Key' => $urn,
				'VersionId' => $versionId,
			]);
		} catch (S3Exception $e) {
			if (!$this->isDeleteRefusal($e)) {
				throw $e;
			}
			$this->logger->warning('The storage refused to delete version ' . $versionId . ' of ' . $urn, ['exception' => $e]);
			throw new Forbidden($this->getRefusalMessage($client, $bucket, $urn, $versionId));
		}
	}

	/**
	 * Object Lock and access policies refuse a delete with AccessDenied (AWS, Ceph RGW),
	 * MinIO answers InvalidRequest for a version under retention or legal hold.
	 */
	private function isDeleteRefusal(S3Exception $e): bool {
		$code = $e->getAwsErrorCode();
		if ($code === 'AccessDenied') {
			return true;
		}
		return $code === 'InvalidRequest' && str_contains((string)$e->getAwsErrorMessage(), 'WORM');
	}

	private function getRefusalMessage(S3Client $client, string $bucket, string $urn, string $versionId): string {
		$target = [
			'Bucket' => $bucket,
			'Key' => $urn,
			'VersionId' => $versionId,
		];

		try {
			/** @var array{Status?: string}|null $legalHold */
			$legalHold = $client->getObjectLegalHold($target)['LegalHold'];
			if (($legalHold['Status'] ?? '') === 'ON') {
				return $this->l10n->t('This version is under legal hold and cannot be deleted');
			}
		} catch (S3Exception $e) {
			$this->logger->debug('Could not read the legal hold of version ' . $versionId . ' of ' . $urn, ['exception' => $e]);
		}

		try {
			/** @var array{RetainUntilDate?: DateTimeResult}|null $retention */
			$retention = $client->getObjectRetention($target)['Retention'];
			$retainUntil = $retention['RetainUntilDate'] ?? null;
			if ($retainUntil !== null && $retainUntil->getTimestamp() > time()) {
				return $this->l10n->t('This version is protected by the storage until %s', [
					(string)$this->l10n->l('date', \DateTime::createFromInterface($retainUntil), ['width' => 'long']),
				]);
			}
		} catch (S3Exception $e) {
			$this->logger->debug('Could not read the retention of version ' . $versionId . ' of ' . $urn, ['exception' => $e]);
		}

		return $this->l10n->t('The storage refused to delete this version');
	}
}
