<?php

declare(strict_types=1);

namespace Zing\Flysystem\Obs\Tests;

use Obs\Internal\Common\Model;
use Obs\ObsClient;
use Zing\Flysystem\Obs\ObsAdapter;

/**
 * Reproduction tests for implicit directory misdetection.
 *
 * A directory can exist only through keys beneath it. In that case a delimiter
 * listing returns no Contents entry and exposes the directory in CommonPrefixes.
 * These tests also guard the explicit directory-marker and empty-directory cases.
 *
 * testImplicitDirectoryExists() is expected to fail until directoryExists() checks
 * both objects and common prefixes.
 *
 * @internal
 */
final class ImplicitDirectoryExistsTest extends TestCase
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

    public function testImplicitDirectoryExists(): void
    {
        // Only a child prefix exists; there is no directory marker in Contents.
        $this->expectListPage($this->page([], [
            [
                'Prefix' => 'dir/sub/',
            ],
        ]));

        $this->assertTrue($this->obsAdapter->directoryExists('dir'));
    }

    public function testExplicitDirectoryMarkerExists(): void
    {
        $this->expectListPage($this->page([
            [
                'Key' => 'dir/',
            ],
        ], []));

        $this->assertTrue($this->obsAdapter->directoryExists('dir'));
    }

    public function testEmptyDirectoryDoesNotExist(): void
    {
        $this->expectListPage($this->page([], []));

        $this->assertFalse($this->obsAdapter->directoryExists('dir'));
    }

    /**
     * @param list<array<string, mixed>> $contents
     * @param list<array{Prefix: string}> $prefixes
     */
    private function page(array $contents, array $prefixes): Model
    {
        return new Model([
            'IsTruncated' => false,
            'NextMarker' => '',
            'Contents' => $contents,
            'CommonPrefixes' => $prefixes,
        ]);
    }

    private function expectListPage(Model $page): void
    {
        $this->legacyMock->shouldReceive('listObjects')
            ->once()
            ->withArgs([
                [
                    'Bucket' => 'test',
                    'Prefix' => 'dir/',
                    'Delimiter' => '/',
                    'MaxKeys' => 1,
                ],
            ])
            ->andReturn($page);
    }
}
