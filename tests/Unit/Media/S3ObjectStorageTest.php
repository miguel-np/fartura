<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Media\Infrastructure\Storage\S3ObjectStorage;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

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
        self::assertSame('SHA256', $params['ChecksumAlgorithm']);
        self::assertArrayNotHasKey('ServerSideEncryption', $params);
    }
    public function testGetReturnsCompleteBinaryContentsForStringAndSeekableStream(): void
    {
        $contents = "binary\0media\xff";
        $stream = Utils::streamFor($contents);
        $stream->seek(3);
        $handler = new MockHandler();
        $handler->append(new Result(['Body' => $contents]), new Result(['Body' => $stream]), new Result(['Body' => new NoSeekStream(Utils::streamFor($contents))]));
        $storage = new S3ObjectStorage($this->client($handler), 'fartura-test');

        self::assertSame($contents, $storage->get('recipes/test.webp'));
        self::assertSame($contents, $storage->get('recipes/test.webp'));
        self::assertSame($contents, $storage->get('recipes/test.webp'));
        self::assertSame('GetObject', $handler->getLastCommand()?->getName());
    }

    public function testGetRejectsMissingBodyRatherThanReturningAnEmptyObject(): void
    {
        $handler = new MockHandler();
        $handler->append(new Result([]));
        $storage = new S3ObjectStorage($this->client($handler), 'fartura-test');

        $this->expectException(RuntimeException::class);
        $storage->get('recipes/test.webp');
    }

    public function testGetRejectsAnUnexpectedBodyInsteadOfCoercingIt(): void
    {
        $handler = new MockHandler();
        $handler->append(new Result(['Body' => 123]));
        $storage = new S3ObjectStorage($this->client($handler), 'fartura-test');

        $this->expectException(RuntimeException::class);
        $storage->get('recipes/test.webp');
    }

    public function testGetReportsStreamReadFailureInsteadOfReturningAnEmptyString(): void
    {
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('isSeekable')->willReturn(false);
        $stream->method('getContents')->willThrowException(new RuntimeException('synthetic read failure'));
        $handler = new MockHandler();
        $handler->append(new Result(['Body' => $stream]));
        $storage = new S3ObjectStorage($this->client($handler), 'fartura-test');

        try {
            $storage->get('recipes/test.webp');
            self::fail('A failed stream read must not return object bytes.');
        } catch (RuntimeException $exception) {
            self::assertSame('Unable to read media object.', $exception->getMessage());
            self::assertSame('synthetic read failure', $exception->getPrevious()?->getMessage());
        }
    }

    private function client(MockHandler $handler): S3Client
    {
        return new S3Client([
            'version' => 'latest',
            'region' => 'us-east-1',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => $handler,
        ]);
    }
}
