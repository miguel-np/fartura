<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Media\Infrastructure\Storage\S3ObjectStorage;
use Aws\S3\S3ClientInterface;
use PHPUnit\Framework\TestCase;

final class S3ObjectStorageTest extends TestCase
{
    public function testPutPrivateUsesEncryptedPrivateObjectSemantics(): void
    {
        $client = $this->createMock(S3ClientInterface::class);
        $client->expects(self::once())->method('putObject')->with(self::callback(
            static function (array $params): bool {
                return 'fartura-test' === $params['Bucket']
                    && 'recipes/test.webp' === $params['Key']
                    && 'image/webp' === $params['ContentType']
                    && 'AES256' === $params['ServerSideEncryption']
                    && 'SHA256' === $params['ChecksumAlgorithm'];
            },
        ));

        (new S3ObjectStorage($client, 'fartura-test'))->putPrivate(
            'recipes/test.webp',
            'bytes',
            'image/webp',
        );
    }
}
