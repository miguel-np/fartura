<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Media\Infrastructure\Storage\S3ObjectStorage;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use PHPUnit\Framework\TestCase;

final class S3ObjectStorageTest extends TestCase
{
    public function testPutPrivateUsesEncryptedPrivateObjectSemantics(): void
    {
        $handler = new MockHandler();
        $handler->append(new Result(['@metadata' => []]));
        $client = new S3Client([
            'version' => 'latest',
            'region' => 'us-east-1',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => $handler,
        ]);

        (new S3ObjectStorage($client, 'fartura-test'))->putPrivate(
            'recipes/test.webp',
            'bytes',
            'image/webp',
        );

        $command = $handler->getLastCommand();
        self::assertNotNull($command);
        $params = $command->toArray();

        self::assertSame('PutObject', $command->getName());
        self::assertSame('fartura-test', $params['Bucket']);
        self::assertSame('recipes/test.webp', $params['Key']);
        self::assertSame('image/webp', $params['ContentType']);
        self::assertSame('AES256', $params['ServerSideEncryption']);
        self::assertSame('SHA256', $params['ChecksumAlgorithm']);
    }
}
