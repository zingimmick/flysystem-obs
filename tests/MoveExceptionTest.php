<?php

declare(strict_types=1);

namespace Zing\Flysystem\Obs\Tests;

use League\Flysystem\Config;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToMoveFile;
use Obs\Internal\Common\Model;
use Obs\ObsClient;
use Obs\ObsException;
use Zing\Flysystem\Obs\ObsAdapter;

/**
 * @internal
 */
final class MoveExceptionTest extends TestCase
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

    public function testCopyFailureIsPreservedAsMoveExceptionPrevious(): void
    {
        $exception = new ObsException('copy failed');
        $this->legacyMock->shouldReceive('copyObject')
            ->once()
            ->andThrow($exception);

        try {
            $this->obsAdapter->move('source.txt', 'destination.txt', new Config([
                'retain_visibility' => false,
            ]));
            $this->fail('Expected UnableToMoveFile to be thrown.');
        } catch (UnableToMoveFile $unableToMoveFile) {
            $copyException = $unableToMoveFile->getPrevious();
            $this->assertInstanceOf(UnableToCopyFile::class, $copyException);
            $this->assertSame($exception, $copyException->getPrevious());
        }
    }

    public function testDeleteFailureIsPreservedAsMoveExceptionPrevious(): void
    {
        $exception = new ObsException('delete failed');
        $this->legacyMock->shouldReceive('copyObject')
            ->once()
            ->andReturn(new Model());
        $this->legacyMock->shouldReceive('deleteObject')
            ->once()
            ->andThrow($exception);

        try {
            $this->obsAdapter->move('source.txt', 'destination.txt', new Config([
                'retain_visibility' => false,
            ]));
            $this->fail('Expected UnableToMoveFile to be thrown.');
        } catch (UnableToMoveFile $unableToMoveFile) {
            $deleteException = $unableToMoveFile->getPrevious();
            $this->assertInstanceOf(UnableToDeleteFile::class, $deleteException);
            $this->assertSame($exception, $deleteException->getPrevious());
        }
    }
}
