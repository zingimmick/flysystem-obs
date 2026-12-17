<?php

declare(strict_types=1);

namespace Zing\Flysystem\Obs\Tests;

use Obs\Internal\Common\Model;
use Obs\ObsClient;
use Zing\Flysystem\Obs\ObsAdapter;

/**
 * Reproduction for issue #1: listDirObjects() loses every page but the last.
 *
 * processObjects() reinitializes $result['objects'] = [] at the start of each
 * page, so the pages accumulated by the while-loop in listDirObjects() are
 * thrown away. Consequence: listContents() returns only objects from the last
 * page, and deleteDirectory() only deletes keys from the last page.
 *
 * This test adds NO source changes. It is expected to FAIL on the current code
 * and PASS once processObjects() appends instead of resetting.
 *
 * @internal
 */
final class PaginationResetTest extends TestCase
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

    public function testListContentsReturnsObjectsFromEveryPage(): void
    {
        // Page 1 carries a NextMarker, so listDirObjects() must issue a
        // second request with Marker='marker-1'.
        $this->legacyMock->shouldReceive('listObjects')
            ->withArgs([
                [
                    'Bucket' => 'test',
                    'Prefix' => '',
                    'MaxKeys' => 1000,
                    'Marker' => '',
                ],
            ])
            ->andReturn(new Model([
                'NextMarker' => 'marker-1',
                'Contents' => [
                    [
                        'Key' => 'page1.txt',
                        'LastModified' => '2021-05-31T06:52:31.942Z',
                        'Size' => 5,
                        'ContentType' => 'text/plain',
                    ],
                ],
            ]));

        $this->legacyMock->shouldReceive('listObjects')
            ->withArgs([
                [
                    'Bucket' => 'test',
                    'Prefix' => '',
                    'MaxKeys' => 1000,
                    'Marker' => 'marker-1',
                ],
            ])
            ->andReturn(new Model([
                'NextMarker' => '',
                'Contents' => [
                    [
                        'Key' => 'page2.txt',
                        'LastModified' => '2021-05-31T06:52:31.942Z',
                        'Size' => 6,
                        'ContentType' => 'text/plain',
                    ],
                ],
            ]));

        $paths = [];
        foreach ($this->obsAdapter->listContents('', true) as $item) {
            $paths[] = $item->path();
        }

        // Expected: ['page1.txt', 'page2.txt']
        // Current bug: processObjects() resets $result['objects'] on page 2,
        // so only ['page2.txt'] survives -> this assertion fails and reproduces #1.
        $this->assertSame(['page1.txt', 'page2.txt'], $paths);
    }
}
