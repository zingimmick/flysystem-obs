<?php

declare(strict_types=1);

namespace Zing\Flysystem\Obs\Tests;

use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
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
 * These tests add NO source changes. They are expected to FAIL on the current
 * code and PASS once listDirObjects() accumulates objects and prefixes across
 * all pages instead of resetting them.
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
        $this->expectListPage('', '', true, $this->page('marker-1', [$this->file('page1.txt')]));
        $this->expectListPage('marker-1', '', true, $this->page('', [$this->file('page2.txt')]));

        $paths = $this->paths($this->obsAdapter->listContents('', true));

        // Expected: ['page1.txt', 'page2.txt']
        // Current bug: processObjects() resets $result['objects'] on page 2,
        // so only ['page2.txt'] survives -> this assertion fails and reproduces #1.
        $this->assertSame(['page1.txt', 'page2.txt'], $paths['files']);
        $this->assertSame([], $paths['directories']);
    }

    public function testListContentsKeepsObjectsAndPrefixesAcrossShallowPages(): void
    {
        $this->expectListPage(
            '',
            'orders/',
            false,
            $this->page('marker-1', [$this->file('orders/page1.txt')], [
                [
                    'Prefix' => 'orders/2026-01/',
                ],
            ])
        );
        $this->expectListPage(
            'marker-1',
            'orders/',
            false,
            $this->page('marker-2', [$this->file('orders/page2.txt')], [
                [
                    'Prefix' => 'orders/2026-02/',
                ],
            ])
        );
        // The last page has no common prefixes. It must not clear the
        // prefixes collected from the preceding pages.
        $this->expectListPage('marker-2', 'orders/', false, $this->page('', [$this->file('orders/page3.txt')]));

        $paths = $this->paths($this->obsAdapter->listContents('orders', false));

        $this->assertSame(
            ['orders/page1.txt', 'orders/page2.txt', 'orders/page3.txt'],
            $paths['files']
        );
        $this->assertSame(
            ['orders/2026-01', 'orders/2026-02'],
            $paths['directories']
        );
    }

    public function testListContentsReturnsNothingForEmptyDirectory(): void
    {
        $this->expectListPage('', '', true, $this->page(''));

        $this->assertSame(
            [
                'files' => [],
                'directories' => [],
            ],
            $this->paths($this->obsAdapter->listContents('', true))
        );
    }

    public function testListContentsKeepsEarlierObjectsWhenFinalPageIsEmpty(): void
    {
        $this->expectListPage('', '', true, $this->page('marker-1', [$this->file('page1.txt')]));
        $this->expectListPage('marker-1', '', true, $this->page(''));

        $paths = $this->paths($this->obsAdapter->listContents('', true));

        $this->assertSame(['page1.txt'], $paths['files']);
        $this->assertSame([], $paths['directories']);
    }

    public function testDeleteDirectoryDeletesObjectsFromEveryPage(): void
    {
        $this->expectListPage(
            '',
            'dir/',
            true,
            $this->page('marker-1', [$this->file('dir/page1.txt'), $this->file('dir/page2.txt')])
        );
        $this->expectListPage('marker-1', 'dir/', true, $this->page('', [$this->file('dir/page3.txt')]));

        $deletedKeys = [];
        $this->legacyMock->shouldReceive('deleteObjects')
            ->once()
            ->withArgs(static function (...$arguments) use (&$deletedKeys): bool {
                $deleteArguments = $arguments[0] ?? null;
                if (! \is_array($deleteArguments) || ! isset($deleteArguments['Objects']) || ! \is_array($deleteArguments['Objects'])) {
                    return false;
                }

                $deletedKeys = array_column($deleteArguments['Objects'], 'Key');

                return ($deleteArguments['Bucket'] ?? null) === 'test';
            })
            ->andReturn(new Model());

        $this->obsAdapter->deleteDirectory('dir');

        $this->assertSame(
            ['dir/page1.txt', 'dir/page2.txt', 'dir/page3.txt'],
            $deletedKeys
        );
    }

    /**
     * @return array{Key: string, LastModified: string, Size: int, ContentType: string}
     */
    private function file(string $key): array
    {
        return [
            'Key' => $key,
            'LastModified' => '2021-05-31T06:52:31.942Z',
            'Size' => 5,
            'ContentType' => 'text/plain',
        ];
    }

    /**
     * @param list<array<string, mixed>> $contents
     * @param list<array{Prefix: string}> $prefixes
     */
    private function page(string $nextMarker, array $contents = [], array $prefixes = []): Model
    {
        return new Model([
            'IsTruncated' => $nextMarker !== '',
            'NextMarker' => $nextMarker,
            'Contents' => $contents,
            'CommonPrefixes' => $prefixes,
        ]);
    }

    private function expectListPage(string $marker, string $prefix, bool $recursive, Model $page): void
    {
        $arguments = [
            'Bucket' => 'test',
            'Prefix' => $prefix,
            'MaxKeys' => 1000,
            'Marker' => $marker,
        ];
        if (! $recursive) {
            $arguments['Delimiter'] = '/';
        }

        $this->legacyMock->shouldReceive('listObjects')
            ->once()
            ->withArgs([$arguments])
            ->andReturn($page);
    }

    /**
     * @param iterable<\League\Flysystem\StorageAttributes> $items
     *
     * @return array{files: list<string>, directories: list<string>}
     */
    private function paths(iterable $items): array
    {
        $paths = [
            'files' => [],
            'directories' => [],
        ];
        foreach ($items as $item) {
            if ($item instanceof FileAttributes) {
                $paths['files'][] = $item->path();
            } elseif ($item instanceof DirectoryAttributes) {
                $paths['directories'][] = $item->path();
            }
        }

        return $paths;
    }
}
