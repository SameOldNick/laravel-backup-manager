<?php

namespace SameOldNick\BackupManager\Services;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use League\Flysystem\StorageAttributes;
use Psr\Log\LoggerInterface;
use SameOldNick\BackupManager\DataTransferObjects\BackupFileMetadata;
use SameOldNick\BackupManager\Jobs\RefreshBackupFileListing;
use SameOldNick\BackupManager\Models\BackupFile;
use SameOldNick\BackupManager\Models\FilesystemConfiguration;
use Throwable;

/**
 * Resolves backup file metadata in batches.
 *
 * Local destinations are listed once per directory per request. Remote
 * destinations are served from the configured cache store only, so rendering
 * a backups list never performs blocking network I/O.
 */
class BackupFileMetadataService
{
    /**
     * Directory listings resolved during the current request.
     *
     * @var array<string, BackupFileMetadata>
     */
    protected array $resolved = [];

    /**
     * Whether each disk is local, cached for the current request.
     *
     * @var array<string, bool>
     */
    protected array $localDisks = [];

    public function __construct(
        protected readonly FilesystemFactory $filesystems,
        protected readonly CacheFactory $cache,
        protected readonly LoggerInterface $logger,
    ) {
        //
    }

    /**
     * Resolves metadata for the given backup files, keyed by model id.
     *
     * @param  iterable<BackupFile>  $files
     * @return array<string, BackupFileMetadata>
     */
    public function forFiles(iterable $files): array
    {
        $resolved = [];
        $pending = [];

        foreach ($files as $file) {
            if (! $file instanceof BackupFile) {
                continue;
            }

            $id = $file->getKey();

            if ($id !== null && array_key_exists($id, $this->resolved)) {
                $resolved[$id] = $this->resolved[$id];

                continue;
            }

            $pending[] = $file;
        }

        foreach ($this->resolve($pending) as $index => $metadata) {
            $file = $pending[$index];
            $id = $file->getKey();

            if ($id !== null) {
                $this->resolved[$id] = $metadata;
                $resolved[$id] = $metadata;
            }
        }

        return $resolved;
    }

    /**
     * Resolves metadata for a single backup file.
     */
    public function for(BackupFile $file): BackupFileMetadata
    {
        $id = $file->getKey();

        if ($id !== null && array_key_exists($id, $this->resolved)) {
            return $this->resolved[$id];
        }

        $metadata = $this->resolve([$file])[0] ?? BackupFileMetadata::unknown($this->assumeExists());

        if ($id !== null) {
            $this->resolved[$id] = $metadata;
        }

        return $metadata;
    }

    /**
     * Refreshes a cached directory listing.
     */
    public function refresh(string $disk, string $directory): void
    {
        $this->resolved = [];

        if ($this->isLocalDisk($disk)) {
            return;
        }

        try {
            $this->storeListing($disk, $directory, $this->list($disk, $directory));
        } catch (Throwable $exception) {
            $this->logListingFailure($disk, $directory, $exception);
        }
    }

    /**
     * Removes a path from the cached listing for its disk and directory.
     */
    public function invalidatePath(?string $disk, ?string $path): void
    {
        if ($path === null) {
            return;
        }

        $this->resolved = [];
        $disk ??= '';
        $disk = $this->effectiveDisk($disk);

        if ($this->isLocalDisk($disk)) {
            return;
        }

        $directory = self::directoryForPath($path);
        $key = $this->cacheKey($disk, $directory);
        $payload = $this->cache()->get($key);

        if (! is_array($payload) || ! isset($payload['files']) || ! is_array($payload['files'])) {
            $this->cache()->forget($key);

            return;
        }

        unset($payload['files'][self::normalizePath($path)]);
        $payload['refreshed_at'] = now()->getTimestamp();

        $this->cache()->put($key, $payload, $this->physicalTtl());
    }

    /**
     * Adds or updates a file in the cached listing for its disk and directory.
     */
    public function rememberFile(BackupFile $file, ?int $size = null, ?\DateTimeInterface $lastModified = null, ?string $mimeType = null): void
    {
        $this->resolved = [];
        $disk = $this->effectiveDisk($file->disk);

        if ($this->isLocalDisk($disk)) {
            return;
        }

        $directory = self::directoryForPath($file->path);
        $key = $this->cacheKey($disk, $directory);
        $path = self::normalizePath($file->path);

        $entry = [
            'size' => $size,
            'last_modified' => $lastModified !== null ? Carbon::instance($lastModified)->getTimestamp() : null,
            'mime_type' => $mimeType ?? BackupFile::determineMimeType($file->path),
        ];

        $payload = $this->cache()->get($key);

        if (is_array($payload) && isset($payload['files']) && is_array($payload['files'])) {
            $payload['files'][$path] = $entry;
            $payload['refreshed_at'] = now()->getTimestamp();

            $this->cache()->put($key, $payload, $this->physicalTtl());

            return;
        }

        try {
            $listing = $this->list($disk, $directory);
            $listing[$path] = $entry;

            $this->storeListing($disk, $directory, $listing);
        } catch (Throwable $exception) {
            $this->logListingFailure($disk, $directory, $exception);
        }
    }

    /**
     * Resolves a batch of files, grouping them by disk and directory.
     *
     * @param  array<int, BackupFile>  $files
     * @return array<int, BackupFileMetadata>
     */
    protected function resolve(array $files): array
    {
        $results = [];
        $groups = [];

        foreach ($files as $index => $file) {
            $groups[$this->groupKey($file)][] = $index;
        }

        foreach ($groups as $indexes) {
            $sample = $files[$indexes[0]];
            $disk = $this->effectiveDisk($sample->disk);
            $directory = self::directoryForPath($sample->path);
            $listing = $this->listingFor($disk, $directory);

            foreach ($indexes as $index) {
                $file = $files[$index];
                $path = self::normalizePath($file->path);

                if ($listing === null) {
                    $results[$index] = $this->resolveWithoutListing($file);
                } elseif (array_key_exists($path, $listing)) {
                    $entry = $listing[$path];

                    $results[$index] = BackupFileMetadata::fromListing(
                        $entry['size'] ?? null,
                        $entry['last_modified'] ?? null,
                        $entry['mime_type'] ?? BackupFile::determineMimeType($file->path),
                    );
                } else {
                    $results[$index] = BackupFileMetadata::missing();
                }
            }
        }

        return $results;
    }

    /**
     * Gets the directory listing for a disk and directory.
     *
     * Local disks are listed immediately. Remote disks are served from the cache
     * and a refresh is queued when the cached listing is missing or stale.
     *
     * @return array<string, array{size: ?int, last_modified: ?int, mime_type: ?string}>|null
     */
    protected function listingFor(string $disk, string $directory): ?array
    {
        if ($this->isLocalDisk($disk)) {
            try {
                return $this->list($disk, $directory);
            } catch (Throwable $exception) {
                $this->logListingFailure($disk, $directory, $exception);

                return null;
            }
        }

        $payload = $this->cache()->get($this->cacheKey($disk, $directory));

        if (is_array($payload) && isset($payload['files']) && is_array($payload['files']) && $this->isFresh($payload)) {
            return $payload['files'];
        }

        $this->dispatchRefresh($disk, $directory);

        return null;
    }

    /**
     * Resolves a single file without a directory listing.
     */
    protected function resolveWithoutListing(BackupFile $file): BackupFileMetadata
    {
        if (! $this->isLocalDisk($this->effectiveDisk($file->disk))) {
            return BackupFileMetadata::unknown($this->assumeExists());
        }

        try {
            $disk = $this->filesystems->disk($file->disk);
            $path = self::normalizePath($file->path);

            if (! $disk->exists($path)) {
                return BackupFileMetadata::missing();
            }

            return BackupFileMetadata::fromListing(
                $disk->size($path),
                $disk->lastModified($path),
                BackupFile::determineMimeType($file->path),
            );
        } catch (Throwable) {
            return BackupFileMetadata::unknown($this->assumeExists());
        }
    }

    /**
     * Lists a directory on a disk and maps it by path.
     *
     * @return array<string, array{size: ?int, last_modified: ?int, mime_type: ?string}>
     */
    protected function list(string $disk, string $directory): array
    {
        $listing = [];

        foreach ($this->filesystems->disk($disk)->listContents($directory, false) as $item) {
            /** @var StorageAttributes $item */
            if (! $item->isFile()) {
                continue;
            }

            $listing[self::normalizePath($item->path())] = [
                'size' => $item->fileSize(),
                'last_modified' => $item->lastModified(),
                'mime_type' => BackupFile::determineMimeType($item->path()),
            ];
        }

        return $listing;
    }

    /**
     * Stores a directory listing in the cache.
     *
     * @param  array<string, array{size: ?int, last_modified: ?int, mime_type: ?string}>  $listing
     */
    protected function storeListing(string $disk, string $directory, array $listing): void
    {
        $this->cache()->put($this->cacheKey($disk, $directory), [
            'refreshed_at' => now()->getTimestamp(),
            'files' => $listing,
        ], $this->physicalTtl());
    }

    /**
     * Determines whether a cached payload is still fresh.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function isFresh(array $payload): bool
    {
        $refreshedAt = $payload['refreshed_at'] ?? null;

        if (! is_int($refreshedAt)) {
            return false;
        }

        return $refreshedAt + $this->ttl() > now()->getTimestamp();
    }

    /**
     * Queues a listing refresh, throttled per disk and directory.
     */
    protected function dispatchRefresh(string $disk, string $directory): void
    {
        $throttle = (int) config('backup-manager.file_metadata.refresh_throttle', 300);

        if ($throttle > 0 && ! $this->cache()->add($this->throttleKey($disk, $directory), true, $throttle)) {
            return;
        }

        $job = RefreshBackupFileListing::dispatch($disk, $directory);

        if ($connection = config('backup-manager.file_metadata.queue_connection')) {
            $job->onConnection($connection);
        }

        if ($queue = config('backup-manager.file_metadata.queue')) {
            $job->onQueue($queue);
        }
    }

    /**
     * Logs a listing failure at most once per cache TTL.
     */
    protected function logListingFailure(string $disk, string $directory, Throwable $exception): void
    {
        $ttl = max($this->ttl(), 60);

        if (! $this->cache()->add($this->logKey($disk, $directory), true, $ttl)) {
            return;
        }

        $this->logger->warning('Unable to list backup destination directory.', [
            'disk' => $disk,
            'directory' => $directory,
            'exception' => $exception,
        ]);
    }

    /**
     * Determines whether a disk uses a local driver.
     */
    public function isLocalDisk(string $disk): bool
    {
        if (array_key_exists($disk, $this->localDisks)) {
            return $this->localDisks[$disk];
        }

        $driver = config("filesystems.disks.{$disk}.driver");

        if ($driver !== null) {
            return $this->localDisks[$disk] = $driver === 'local';
        }

        if (! Str::startsWith($disk, 'dynamic-')) {
            return $this->localDisks[$disk] = false;
        }

        try {
            return $this->localDisks[$disk] = FilesystemConfiguration::query()
                ->where('slug', Str::after($disk, 'dynamic-'))
                ->value('disk_type') === 'local';
        } catch (Throwable) {
            return $this->localDisks[$disk] = false;
        }
    }

    /**
     * Gets the cache repository used for directory listings.
     */
    protected function cache(): Repository
    {
        $store = config('backup-manager.file_metadata.cache_store');

        return $this->cache->store($store ?: null);
    }

    /**
     * Gets the configured time-to-live for a listing, in seconds.
     */
    protected function ttl(): int
    {
        return max((int) config('backup-manager.file_metadata.ttl', 900), 1);
    }

    /**
     * Gets the physical cache time-to-live, allowing stale listings to be retained.
     */
    protected function physicalTtl(): int
    {
        return $this->ttl() + max((int) config('backup-manager.file_metadata.refresh_throttle', 300), 0);
    }

    /**
     * Gets whether unresolved files should be assumed to exist.
     */
    protected function assumeExists(): bool
    {
        return (bool) config('backup-manager.file_metadata.assume_exists', true);
    }

    /**
     * Gets the grouping key for a file.
     */
    protected function groupKey(BackupFile $file): string
    {
        return $this->effectiveDisk($file->disk)."\0".self::directoryForPath($file->path);
    }

    /**
     * Gets the disk name for a file, falling back to the default disk.
     */
    protected function effectiveDisk(?string $disk): string
    {
        return $disk ?? (string) config('filesystems.default', 'local');
    }

    /**
     * Gets the cache key for a directory listing.
     */
    protected function cacheKey(string $disk, string $directory): string
    {
        return 'backup-manager.file-listing.'.sha1($disk."\0".$directory);
    }

    /**
     * Gets the cache key used to throttle refresh dispatches.
     */
    protected function throttleKey(string $disk, string $directory): string
    {
        return 'backup-manager.file-listing-throttle.'.sha1($disk."\0".$directory);
    }

    /**
     * Gets the cache key used to throttle listing failure logs.
     */
    protected function logKey(string $disk, string $directory): string
    {
        return 'backup-manager.file-listing-log.'.sha1($disk."\0".$directory);
    }

    /**
     * Gets the directory portion of a file path.
     */
    public static function directoryForPath(string $path): string
    {
        $directory = str_replace('\\', '/', dirname($path));

        if ($directory === '.' || $directory === '/') {
            return '';
        }

        return trim($directory, '/');
    }

    /**
     * Normalizes a file path for comparison.
     */
    public static function normalizePath(string $path): string
    {
        return ltrim(str_replace('\\', '/', $path), '/');
    }
}
