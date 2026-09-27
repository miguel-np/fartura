<?php

declare(strict_types=1);

namespace App\Media\Infrastructure\Storage;

use App\Media\Application\Port\ObjectStorage;
use Aws\S3\S3ClientInterface;

final class S3ObjectStorage implements ObjectStorage
{
    public function __construct(
        private readonly S3ClientInterface $client,
        private readonly string $bucket,
    ) {}

    public function putPrivate(string $path, string $contents, string $contentType): void
    {
        $this->client->putObject([
            'Bucket' => $this->bucket,
            'Key' => ltrim($path, '/'),
            'Body' => $contents,
            'ContentType' => $contentType,
            'ACL' => 'private',
            'ServerSideEncryption' => 'AES256',
            'ChecksumAlgorithm' => 'SHA256',
        ]);
    }

    public function delete(string $path): void
    {
        $this->client->deleteObject([
            'Bucket' => $this->bucket,
            'Key' => ltrim($path, '/'),
        ]);
    }
}
