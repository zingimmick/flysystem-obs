<?php

declare(strict_types=1);

namespace Zing\Flysystem\Obs;

use GuzzleHttp\Psr7\Uri;
use League\Flysystem\ChecksumAlgoIsNotSupported;
use League\Flysystem\ChecksumProvider;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemOperationFailed;
use League\Flysystem\PathPrefixer;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToCheckDirectoryExistence;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToGeneratePublicUrl;
use League\Flysystem\UnableToGenerateTemporaryUrl;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToProvideChecksum;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\UrlGeneration\PublicUrlGenerator;
use League\Flysystem\UrlGeneration\TemporaryUrlGenerator;
use League\Flysystem\Visibility;
use League\MimeTypeDetection\FinfoMimeTypeDetector;
use League\MimeTypeDetection\MimeTypeDetector;
use Obs\ObsClient;
use Obs\ObsException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

class ObsAdapter implements FilesystemAdapter, PublicUrlGenerator, ChecksumProvider, TemporaryUrlGenerator
{
    private const EXTRA_METADATA_FIELDS = ['Metadata', 'StorageClass', 'ETag', 'VersionId'];

    private const DELIMITER = '/';

    private const MAX_KEYS = 1000;

    private const NO_SUCH_KEY_ERROR_CODE = 'NoSuchKey';

    private const AVAILABLE_OPTIONS = [
        'ACL',
        'StorageClass',
        'ContentType',
        'ContentLength',
        'Metadata',
        'WebsiteRedirectLocation',
        'SseKms',
        'SseKmsKey',
        'SseC',
        'SseCKey',
        'Expires',
        'SuccessRedirect',
    ];

    private PathPrefixer $pathPrefixer;

    private PortableVisibilityConverter|VisibilityConverter $visibilityConverter;

    private \League\MimeTypeDetection\FinfoMimeTypeDetector|MimeTypeDetector $mimeTypeDetector;

    /**
     * @param array{url?: string, temporary_url?: string, endpoint?: string, bucket_endpoint?: bool} $options
     */
    public function __construct(
        protected ObsClient $obsClient,
        protected string $bucket,
        string $prefix = '',
        ?VisibilityConverter $visibility = null,
        ?MimeTypeDetector $mimeTypeDetector = null,
        /**
         * @var array{url?: string, temporary_url?: string, endpoint?: string, bucket_endpoint?: bool}
         */
        protected array $options = []
    ) {
        $this->pathPrefixer = new PathPrefixer($prefix);
        $this->visibilityConverter = $visibility instanceof VisibilityConverter ? $visibility : new PortableVisibilityConverter();
        $this->mimeTypeDetector = $mimeTypeDetector instanceof MimeTypeDetector ? $mimeTypeDetector : new FinfoMimeTypeDetector();
    }

    public function getBucket(): string
    {
        return $this->bucket;
    }

    public function getClient(): ObsClient
    {
        return $this->obsClient;
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $this->upload($path, $contents, $config);
    }

    public function kernel(): ObsClient
    {
        return $this->getClient();
    }

    public function setBucket(string $bucket): void
    {
        $this->bucket = $bucket;
    }

    /**
     * @param resource $contents
     */
    public function writeStream(string $path, $contents, Config $config): void
    {
        $this->upload($path, $contents, $config);
    }

    /**
     * @param resource|string $contents
     */
    private function upload(string $path, $contents, Config $config): void
    {
        $options = $this->createOptionsFromConfig($config);
        if (! isset($options['ACL'])) {
            /** @var string|null $visibility */
            $visibility = $config->get(Config::OPTION_VISIBILITY);
            if ($visibility !== null) {
                $options['ACL'] ??= $this->visibilityConverter->visibilityToAcl($visibility);
            }
        }

        $shouldDetermineMimetype = $contents !== '' && ! \array_key_exists('ContentType', $options);

        if ($shouldDetermineMimetype) {
            $mimeType = $this->mimeTypeDetector->detectMimeType($path, $contents);
            if ($mimeType !== null && $mimeType !== '') {
                $options['ContentType'] = $mimeType;
            }
        }

        try {
            $this->obsClient->putObject(array_merge($options, [
                'Bucket' => $this->bucket,
                'Key' => $this->pathPrefixer->prefixPath($path),
                'Body' => $contents,
            ]));
        } catch (ObsException $obsException) {
            throw UnableToWriteFile::atLocation($path, $obsException->getMessage(), $obsException);
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        if ($source === $destination) {
            return;
        }

        try {
            $this->copy($source, $destination, $config);
            $this->delete($source);
        } catch (FilesystemOperationFailed $filesystemOperationFailed) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $filesystemOperationFailed);
        }
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        if ($source === $destination) {
            return;
        }

        try {
            /** @var string|null $visibility */
            $visibility = $config->get(Config::OPTION_VISIBILITY);
            if ($visibility === null && $config->get('retain_visibility', true)) {
                $visibility = $this->visibility($source)
                    ->visibility();
            }
        } catch (FilesystemOperationFailed $filesystemOperationFailed) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $filesystemOperationFailed);
        }

        try {
            $this->obsClient->copyObject(array_merge($this->createOptionsFromConfig($config), [
                'Bucket' => $this->bucket,
                'Key' => $this->pathPrefixer->prefixPath($destination),
                'CopySource' => $this->bucket . '/' . $this->pathPrefixer->prefixPath($source),
                'MetadataDirective' => ObsClient::CopyMetadata,
                'ACL' => $this->visibilityConverter->visibilityToAcl($visibility ?: Visibility::PRIVATE),
            ]));
        } catch (ObsException $obsException) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $obsException);
        }
    }

    public function delete(string $path): void
    {
        try {
            $this->obsClient->deleteObject([
                'Bucket' => $this->bucket,
                'Key' => $this->pathPrefixer->prefixPath($path),
            ]);
        } catch (ObsException $obsException) {
            throw UnableToDeleteFile::atLocation($path, $obsException->getMessage(), $obsException);
        }
    }

    public function deleteDirectory(string $path): void
    {
        $result = $this->listDirObjects($path, true);
        $keys = array_column($result['objects'], 'Key');
        if ($keys === []) {
            return;
        }

        try {
            foreach (array_chunk($keys, 1000) as $items) {
                $this->obsClient->deleteObjects([
                    'Bucket' => $this->bucket,
                    'Objects' => array_map(static fn (?string $key): array => [
                        'Key' => $key,
                    ], $items),
                ]);
            }
        } catch (ObsException $obsException) {
            throw UnableToDeleteDirectory::atLocation($path, $obsException->getMessage(), $obsException);
        }
    }

    public function createDirectory(string $path, Config $config): void
    {
        $defaultVisibility = $config->get('directory_visibility', $this->visibilityConverter->defaultForDirectories());
        $config = $config->withDefaults([
            'visibility' => $defaultVisibility,
        ]);

        try {
            $this->write(trim($path, '/') . '/', '', $config);
        } catch (FilesystemOperationFailed $filesystemOperationFailed) {
            throw UnableToCreateDirectory::dueToFailure($path, $filesystemOperationFailed);
        }
    }

    public function setVisibility(string $path, string $visibility): void
    {
        try {
            $this->obsClient->setObjectAcl([
                'Bucket' => $this->bucket,
                'Key' => $this->pathPrefixer->prefixPath($path),
                'ACL' => $this->visibilityConverter->visibilityToAcl($visibility),
            ]);
        } catch (ObsException $obsException) {
            throw UnableToSetVisibility::atLocation($path, $obsException->getMessage(), $obsException);
        }
    }

    public function visibility(string $path): FileAttributes
    {
        try {
            $result = $this->obsClient->getObjectAcl(
                [
                    'Bucket' => $this->bucket,
                    'Key' => $this->pathPrefixer->prefixPath($path),
                ]
            );
        } catch (ObsException $obsException) {
            throw UnableToRetrieveMetadata::visibility($path, $obsException->getMessage(), $obsException);
        }

        /** @var array<array{Grantee?: array<string, mixed>, Permission?: string}> $grants */
        $grants = (array) $result->get('Grants');
        $visibility = $this->visibilityConverter->aclToVisibility($grants);

        return new FileAttributes($path, null, $visibility);
    }

    public function fileExists(string $path): bool
    {
        try {
            $this->getMetadata($path, FileAttributes::ATTRIBUTE_PATH);
        } catch (\Throwable $throwable) {
            $previous = $throwable->getPrevious() ?? $throwable;
            if ($previous instanceof ObsException && $this->isNoSuchKey($previous)) {
                return false;
            }

            throw UnableToCheckFileExistence::forLocation($path, $previous);
        }

        return true;
    }

    private function isNoSuchKey(ObsException $obsException): bool
    {
        if ($obsException->getStatusCode() !== 404) {
            return false;
        }

        if ($obsException->getExceptionCode() === self::NO_SUCH_KEY_ERROR_CODE) {
            return true;
        }

        $response = $obsException->getResponse();
        if (! $response instanceof ResponseInterface) {
            return false;
        }

        return strcasecmp($response->getHeaderLine('x-amz-error-code'), self::NO_SUCH_KEY_ERROR_CODE) === 0
            || strcasecmp($response->getHeaderLine('x-obs-error-code'), self::NO_SUCH_KEY_ERROR_CODE) === 0;
    }

    public function directoryExists(string $path): bool
    {
        try {
            $prefix = $this->pathPrefixer->prefixDirectoryPath($path);
            $options = [
                'Bucket' => $this->bucket,
                'Prefix' => $prefix,
                'Delimiter' => '/',
                'MaxKeys' => 1,
            ];
            $model = $this->obsClient->listObjects($options);

            // A directory may exist only as a common prefix without an explicit marker object.
            return ! empty($model['Contents']) || ! empty($model['CommonPrefixes']);
        } catch (ObsException $obsException) {
            throw UnableToCheckDirectoryExistence::forLocation($path, $obsException);
        }
    }

    public function read(string $path): string
    {
        return $this->getObject($path)
            ->getContents();
    }

    /**
     * @return resource
     */
    public function readStream(string $path)
    {
        /** @var resource $resource */
        $resource = $this->getObject($path)
            ->detach();

        return $resource;
    }

    /**
     * @return \Traversable<\League\Flysystem\StorageAttributes>
     */
    public function listContents(string $path, bool $deep): iterable
    {
        $directory = rtrim($path, '/');
        $result = $this->listDirObjects($directory, $deep);

        foreach ($result['objects'] as $files) {
            $path = $this->pathPrefixer->stripDirectoryPrefix((string) ($files['Key'] ?? $files['Prefix']));
            if ($path === $directory) {
                continue;
            }

            yield $this->mapObjectMetadata($files);
        }

        foreach ($result['prefix'] as $dir) {
            yield new DirectoryAttributes($this->pathPrefixer->stripDirectoryPrefix($dir));
        }
    }

    /**
     * Get the metadata of a file.
     */
    private function getMetadata(string $path, string $type): FileAttributes
    {
        try {
            /** @var array{Key: string|null, Prefix: string|null, ContentLength?: int, Size?: int, LastModified?: string, ContentType?: string} $metadata */
            $metadata = $this->obsClient->getObjectMetadata([
                'Bucket' => $this->bucket,
                'Key' => $this->pathPrefixer->prefixPath($path),
            ])->toArray();
        } catch (ObsException $obsException) {
            throw UnableToRetrieveMetadata::create($path, $type, $obsException->getMessage(), $obsException);
        }

        $attributes = $this->mapObjectMetadata($metadata, $path);

        if (! $attributes instanceof FileAttributes) {
            throw UnableToRetrieveMetadata::create($path, $type);
        }

        return $attributes;
    }

    /**
     * @param array{Key: string|null, Prefix: ?string, ContentLength?: int, Size?: int, LastModified?: string, ContentType?: string} $metadata
     */
    private function mapObjectMetadata(array $metadata, ?string $path = null): StorageAttributes
    {
        $path ??= $this->pathPrefixer->stripPrefix((string) ($metadata['Key'] ?? $metadata['Prefix']));

        if (str_ends_with($path, '/')) {
            return new DirectoryAttributes(rtrim($path, '/'));
        }

        $dateTime = isset($metadata['LastModified']) ? strtotime($metadata['LastModified']) : null;
        $lastModified = $dateTime ?: null;

        return new FileAttributes(
            $path,
            $metadata['ContentLength'] ?? $metadata['Size'] ?? null,
            null,
            $lastModified,
            $metadata['ContentType'] ?? null,
            $this->extractExtraMetadata($metadata)
        );
    }

    /**
     * @param array<string,mixed> $metadata
     *
     * @return array<string,mixed>
     */
    private function extractExtraMetadata(array $metadata): array
    {
        $extracted = [];

        foreach (self::EXTRA_METADATA_FIELDS as $field) {
            if (! isset($metadata[$field])) {
                continue;
            }

            if ($metadata[$field] === '') {
                continue;
            }

            $extracted[$field] = $metadata[$field];
        }

        return $extracted;
    }

    public function fileSize(string $path): FileAttributes
    {
        $attributes = $this->getMetadata($path, FileAttributes::ATTRIBUTE_FILE_SIZE);
        if ($attributes->fileSize() === null) {
            throw UnableToRetrieveMetadata::fileSize($path);
        }

        return $attributes;
    }

    public function mimeType(string $path): FileAttributes
    {
        $attributes = $this->getMetadata($path, FileAttributes::ATTRIBUTE_MIME_TYPE);
        if ($attributes->mimeType() === null) {
            throw UnableToRetrieveMetadata::mimeType($path);
        }

        return $attributes;
    }

    public function lastModified(string $path): FileAttributes
    {
        $attributes = $this->getMetadata($path, FileAttributes::ATTRIBUTE_LAST_MODIFIED);
        if ($attributes->lastModified() === null) {
            throw UnableToRetrieveMetadata::lastModified($path);
        }

        return $attributes;
    }

    /**
     * Read an object from the ObsClient.
     */
    protected function getObject(string $path): StreamInterface
    {
        try {
            /** @var array{Body: \Psr\Http\Message\StreamInterface} $model */
            $model = $this->obsClient->getObject([
                'Bucket' => $this->bucket,
                'Key' => $this->pathPrefixer->prefixPath($path),
            ]);

            return $model['Body'];
        } catch (ObsException $obsException) {
            throw UnableToReadFile::fromLocation($path, $obsException->getMessage(), $obsException);
        }
    }

    /**
     * File list core method.
     *
     * @return array{prefix: array<string>, objects: array<array{Key: string|null, Prefix: string|null, ContentLength?: int, Size?: int, LastModified?: string, ContentType?: string}>}
     */
    public function listDirObjects(string $dirname = '', bool $recursive = false): array
    {
        $prefix = trim($this->pathPrefixer->prefixPath($dirname), '/');
        $prefix = $prefix === '' ? '' : $prefix . '/';

        $nextMarker = '';

        $result = [];

        $options = [
            'Bucket' => $this->bucket,
            'Prefix' => $prefix,
            'MaxKeys' => self::MAX_KEYS,
        ];
        if (! $recursive) {
            $options['Delimiter'] = self::DELIMITER;
        }

        while (true) {
            $options['Marker'] = $nextMarker;

            /** @var array{Contents: array<array{Key: string|null, Prefix: string|null, ContentLength?: int, Size?: int, LastModified?: string, ContentType?: string}>|null, CommonPrefixes: array<array<string, string>>|null, NextMarker: ?string} $model */
            $model = $this->obsClient->listObjects($options);

            $nextMarker = $model['NextMarker'];
            $objects = $model['Contents'];
            $prefixes = $model['CommonPrefixes'];
            $result = $this->processObjects($result, $objects, $dirname);
            $result = $this->processPrefixes($result, $prefixes);

            if ($nextMarker === '') {
                break;
            }
        }

        return $result;
    }

    /**
     * Append the objects from one page to the results collected so far.
     *
     * @param array{prefix?: array<string>, objects?: array<array{Key: string|null, Prefix: string|null, ContentLength?: int, Size?: int, LastModified?: string, ContentType?: string}>} $result
     * @param array<array{Key: string|null, Prefix: string|null, ContentLength?: int, Size?: int, LastModified?: string, ContentType?: string}>|null $objects
     *
     * @return array{prefix?: array<string>, objects: array<array{Key: string|null, Prefix: string|null, ContentLength?: int, Size?: int, LastModified?: string, ContentType?: string}>}
     */
    private function processObjects(array $result, ?array $objects, string $dirname): array
    {
        $result['objects'] ??= [];
        if ($objects !== null && $objects !== []) {
            foreach ($objects as $object) {
                $object['Prefix'] = $dirname;
                $result['objects'][] = $object;
            }
        }

        return $result;
    }

    /**
     * Append the common prefixes from one page to the results collected so far.
     *
     * @param array{prefix?: array<string>, objects: array<array{Key: string|null, Prefix: string|null, ContentLength?: int, Size?: int, LastModified?: string, ContentType?: string}>} $result
     * @param array<array<string, string>>|null $prefixes
     *
     * @return array{prefix: array<string>, objects: array<array{Key: string|null, Prefix: string|null, ContentLength?: int, Size?: int, LastModified?: string, ContentType?: string}>}
     */
    private function processPrefixes(array $result, ?array $prefixes): array
    {
        $result['prefix'] ??= [];
        if ($prefixes !== null && $prefixes !== []) {
            foreach ($prefixes as $prefix) {
                $result['prefix'][] = $prefix['Prefix'];
            }
        }

        return $result;
    }

    /**
     * Get options from the config.
     *
     * @return array<string, mixed>
     */
    protected function createOptionsFromConfig(Config $config): array
    {
        $options = $this->options;
        $mimetype = $config->get('mimetype');
        if ($mimetype) {
            $options['ContentType'] = $mimetype;
        }

        foreach (self::AVAILABLE_OPTIONS as $option) {
            $value = $config->get($option, '__NOT_SET__');

            if ($value !== '__NOT_SET__') {
                $options[$option] = $value;
            }
        }

        return $options;
    }

    /**
     * Get the URL for the file at the given path.
     */
    public function getUrl(string $path): string
    {
        if (isset($this->options['url'])) {
            return $this->concatPathToUrl($this->options['url'], $this->pathPrefixer->prefixPath($path));
        }

        return $this->concatPathToUrl($this->normalizeHost(), $this->pathPrefixer->prefixPath($path));
    }

    protected function normalizeHost(): string
    {
        if (! isset($this->options['endpoint'])) {
            throw UnableToGetUrl::missingOption('endpoint');
        }

        $endpoint = $this->options['endpoint'];
        if (! str_starts_with($endpoint, 'http')) {
            $endpoint = 'https://' . $endpoint;
        }

        /** @var array{scheme: string, host: string} $url */
        $url = parse_url($endpoint);
        $domain = $url['host'];
        if (! ($this->options['bucket_endpoint'] ?? false)) {
            $domain = $this->bucket . '.' . $domain;
        }

        $domain = \sprintf('%s://%s', $url['scheme'], $domain);

        return rtrim($domain, '/') . '/';
    }

    /**
     * Get a signed URL for the file at the given path.
     *
     * @param array<string, mixed> $options
     */
    public function signUrl(
        string $path,
        \DateTimeInterface|int $expiration,
        array $options = [],
        string $method = 'GET'
    ): string {
        $expires = $expiration instanceof \DateTimeInterface ? $expiration->getTimestamp() - time() : $expiration;

        /** @var array{SignedUrl: string} $model */
        $model = $this->obsClient->createSignedUrl([
            'Method' => $method,
            'Bucket' => $this->bucket,
            'Key' => $this->pathPrefixer->prefixPath($path),
            'Expires' => $expires,
            'QueryParams' => $options,
        ]);

        return $model['SignedUrl'];
    }

    /**
     * Get a temporary URL for the file at the given path.
     *
     * @param array<string, mixed> $options
     */
    public function getTemporaryUrl(
        string $path,
        \DateTimeInterface|int $expiration,
        array $options = [],
        string $method = 'GET'
    ): string {
        $uri = new Uri($this->signUrl($path, $expiration, $options, $method));

        if (isset($this->options['temporary_url'])) {
            $uri = $this->replaceBaseUrl($uri, $this->options['temporary_url']);
        }

        return (string) $uri;
    }

    /**
     * Concatenate a path to a URL.
     */
    protected function concatPathToUrl(string $url, string $path): string
    {
        return rtrim($url, '/') . '/' . ltrim($path, '/');
    }

    /**
     * Replace the scheme, host and port of the given UriInterface with values from the given URL.
     */
    protected function replaceBaseUrl(UriInterface $uri, string $url): UriInterface
    {
        /** @var array{scheme: string, host: string, port?: int} $parsed */
        $parsed = parse_url($url);

        return $uri
            ->withScheme($parsed['scheme'])
            ->withHost($parsed['host'])
            ->withPort($parsed['port'] ?? null);
    }

    public function publicUrl(string $path, Config $config): string
    {
        $location = $this->pathPrefixer->prefixPath($path);

        try {
            return $this->concatPathToUrl($this->normalizeHost(), $location);
        } catch (\Throwable $throwable) {
            throw UnableToGeneratePublicUrl::dueToError($path, $throwable);
        }
    }

    public function checksum(string $path, Config $config): string
    {
        $algo = $config->get('checksum_algo', 'etag');

        if ($algo !== 'etag') {
            throw new ChecksumAlgoIsNotSupported();
        }

        try {
            /** @var array{ETag?: string} $metadata */
            $metadata = $this->getMetadata($path, 'checksum')
                ->extraMetadata();
        } catch (UnableToRetrieveMetadata $unableToRetrieveMetadata) {
            throw new UnableToProvideChecksum($unableToRetrieveMetadata->reason(), $path, $unableToRetrieveMetadata);
        }

        if (! isset($metadata['ETag'])) {
            throw new UnableToProvideChecksum('ETag header not available.', $path);
        }

        return trim($metadata['ETag'], '"');
    }

    public function temporaryUrl(string $path, \DateTimeInterface $expiresAt, Config $config): string
    {
        try {
            /** @var array{SignedUrl: string} $model */
            $model = $this->obsClient->createSignedUrl([
                'Bucket' => $this->bucket,
                'Key' => $this->pathPrefixer->prefixPath($path),
                'Expires' => $expiresAt->getTimestamp() - time(),
                'Method' => 'GET',
                'QueryParams' => (array) $config->get('gcp_signing_options', []),
            ]);

            return $model['SignedUrl'];
        } catch (\Throwable $throwable) {
            throw UnableToGenerateTemporaryUrl::dueToError($path, $throwable);
        }
    }
}
