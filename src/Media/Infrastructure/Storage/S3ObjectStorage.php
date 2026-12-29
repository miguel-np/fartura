<?php

declare(strict_types=1);

namespace App\Media\Infrastructure\Storage;

use App\Media\Application\Port\ObjectStorage;
use Aws\S3\S3ClientInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final readonly class S3ObjectStorage implements ObjectStorage
{
    public function __construct(
        private S3ClientInterface $client,
        private string $bucket,
    ) {}

    public function putPrivate(string $path, string $contents, string $contentType): void
    {
        $this->client->putObject([
            'Bucket' => $this->bucket,
            'Key' => ltrim($path, '/'),
            'Body' => $contents,
            'ContentType' => $contentType,
            'ChecksumAlgorithm' => 'SHA256',
        ]);
    }

    public function get(string $path): string
    {
        try {
            $result = $this->client->getObject([
                'Bucket' => $this->bucket,
                'Key' => ltrim($path, '/'),
            ]);
            $body = $result['Body'] ?? null;
            if (is_string($body)) {
                return $body;
            }
            if (!$body instanceof StreamInterface) {
                throw new RuntimeException('Media object response has no readable body.');
            }
            if ($body->isSeekable()) {
                $body->rewind();
            }

            return $body->getContents();
        } catch (\Throwable $exception) {
            throw new RuntimeException('Unable to read media object.', 0, $exception);
        }
    }

    public function delete(string $path): void
    {
        try {
            $this->client->deleteObject([
                'Bucket' => $this->bucket,
                'Key' => ltrim($path, '/'),
            ]);
        } catch (\Throwable $exception) {
            throw new RuntimeException('Unable to delete media object.', 0, $exception);
        }
    }
}
