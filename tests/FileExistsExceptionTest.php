<?php

declare(strict_types=1);

namespace Zing\Flysystem\Obs\Tests;

use GuzzleHttp\Psr7\Response;
use League\Flysystem\UnableToCheckFileExistence;
use Obs\ObsClient;
use Obs\ObsException;
use Zing\Flysystem\Obs\ObsAdapter;

/**
 * @internal
 */
final class FileExistsExceptionTest extends TestCase
{
    /**
     * @var \Mockery\MockInterface&\Obs\ObsClient
     */
    private $legacyMock;

    private ObsAdapter $obsAdapter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->legacyMock = \Mockery::mock(ObsClient::class);
        $this->obsAdapter = new ObsAdapter($this->legacyMock, 'test');
    }

    public function testNotFoundReturnsFalse(): void
    {
        $exception = new ObsException('Not Found');
        $exception->setResponse(new Response(404, [
            'x-amz-error-code' => 'NoSuchKey',
        ]));
        $this->expectMetadataLookup($exception);

        $this->assertFalse($this->obsAdapter->fileExists('file.txt'));
    }

    public function testNotFoundWithExceptionCodeReturnsFalse(): void
    {
        $exception = new ObsException('Not Found');
        $exception->setExceptionCode('NoSuchKey');
        $exception->setResponse(new Response(404));
        $this->expectMetadataLookup($exception);

        $this->assertFalse($this->obsAdapter->fileExists('file.txt'));
    }

    public function testBucketNotFoundIsWrapped(): void
    {
        $exception = new ObsException('Not Found');
        $exception->setResponse(new Response(404, [
            'x-amz-error-code' => 'NoSuchBucket',
        ]));
        $this->expectMetadataLookup($exception);

        try {
            $this->obsAdapter->fileExists('file.txt');
            $this->fail('Expected UnableToCheckFileExistence to be thrown.');
        } catch (UnableToCheckFileExistence $unableToCheckFileExistence) {
            $this->assertSame($exception, $unableToCheckFileExistence->getPrevious());
        }
    }

    public function testServerErrorIsWrapped(): void
    {
        $exception = new ObsException('Forbidden');
        $exception->setResponse(new Response(403));
        $this->expectMetadataLookup($exception);

        try {
            $this->obsAdapter->fileExists('file.txt');
            $this->fail('Expected UnableToCheckFileExistence to be thrown.');
        } catch (UnableToCheckFileExistence $unableToCheckFileExistence) {
            $this->assertSame($exception, $unableToCheckFileExistence->getPrevious());
        }
    }

    public function testClientErrorWithoutResponseIsWrapped(): void
    {
        $exception = new ObsException('Connection timed out');
        $this->expectMetadataLookup($exception);

        try {
            $this->obsAdapter->fileExists('file.txt');
            $this->fail('Expected UnableToCheckFileExistence to be thrown.');
        } catch (UnableToCheckFileExistence $unableToCheckFileExistence) {
            $this->assertSame($exception, $unableToCheckFileExistence->getPrevious());
        }
    }

    private function expectMetadataLookup(ObsException $exception): void
    {
        $this->legacyMock->shouldReceive('getObjectMetadata')
            ->once()
            ->withArgs([
                [
                    'Bucket' => 'test',
                    'Key' => 'file.txt',
                ],
            ])
            ->andThrow($exception);
    }
}
