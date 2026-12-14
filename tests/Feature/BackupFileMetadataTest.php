<?php

namespace SameOldNick\BackupManager\Tests\Feature;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use SameOldNick\BackupManager\Enums\BackupStatus;
use SameOldNick\BackupManager\Jobs\RefreshBackupFileListing;
use SameOldNick\BackupManager\Listeners\BackupProjectionSubscriber;
use SameOldNick\BackupManager\Models\Backup;
use SameOldNick\BackupManager\Models\BackupFile;
use SameOldNick\BackupManager\Models\FilesystemConfiguration;
use SameOldNick\BackupManager\Models\FilesystemConfigurationLocal;
use SameOldNick\BackupManager\Services\BackupFileMetadataService;
use SameOldNick\BackupManager\Services\BackupsService;
use SameOldNick\BackupManager\Tests\Support\CountingFilesystemAdapter;
use SameOldNick\BackupManager\Tests\TestCase;
use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Events\CleanupWasSuccessful;

class BackupFileMetadataTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::extend('local', fn ($app, array $config) => CountingFilesystemAdapter::make($config));
        Storage::extend('sftp', fn ($app, array $config) => CountingFilesystemAdapter::make($config));
    }

    protected function tearDown(): void
    {
        foreach ($this->diskRoots as $root) {
            File::deleteDirectory($root);
        }

        parent::tearDown();
    }

    /**
     * Roots created for the counting disks in this test.
     *
     * @var list<string>
     */
    protected array $diskRoots = [];

    public function test_listing_backups_lists_each_destination_directory_at_most_once(): void
    {
        $admin = $this->createAdmin();

        $destinations = [
            ['local-backups', 'local'],
            ['remote-a', 'sftp'],
            ['remote-b', 'sftp'],
        ];

        foreach ($destinations as [$disk, $driver]) {
            $this->disk($disk, $driver);

            for ($index = 1; $index <= 5; $index++) {
                $this->backupFor($disk, "backups/app/backup-{$index}.zip");
            }

            $this->warm($disk, 'backups/app');

            $this->countedDisk($disk)->calls = [];
        }

        $response = $this->actingAs($admin)->get(route('backup.backups.index'));

        $response->assertOk();
        $this->assertCount(15, $response->json('data.backups'));

        $localCalls = collect($this->countedDisk('local-backups')->calls);
        $this->assertSame(1, $localCalls->where(0, 'listContents')->count());
        $this->assertSame(['listContents', 'backups/app'], $localCalls->first());

        $this->assertSame([], $this->countedDisk('remote-a')->calls);
        $this->assertSame([], $this->countedDisk('remote-b')->calls);
    }

    public function test_rendering_backups_with_warm_metadata_does_not_touch_any_disk(): void
    {
        $admin = $this->createAdmin();

        $destinations = ['remote-a', 'remote-b'];

        foreach ($destinations as $disk) {
            $this->disk($disk);

            $this->backupFor($disk, 'backups/app/remote.zip');
            $this->warm($disk, 'backups/app');

            $this->countedDisk($disk)->calls = [];
        }

        $response = $this->actingAs($admin)->get(route('backup.backups.index'));

        $response->assertOk();
        $this->assertCount(2, $response->json('data.backups'));

        foreach ($destinations as $disk) {
            $this->assertSame([], $this->countedDisk($disk)->calls);
        }
    }

    public function test_unreachable_remote_destination_renders_successfully_and_queues_a_refresh(): void
    {
        Queue::fake();

        $admin = $this->createAdmin();

        $this->disk('unreachable', 'sftp', throwOnListing: true);
        $this->backupFor('unreachable', 'backups/app/backup.zip', 'backup-contents');

        $response = $this->actingAs($admin)->get(route('backup.backups.index'));

        $response->assertOk();

        $backup = $response->json('data.backups.0');

        $this->assertSame('successful', $backup['status']);
        $this->assertTrue($backup['file']['file_exists']);
        $this->assertSame([], $backup['file']['meta']);

        $this->assertSame([], $this->countedDisk('unreachable')->calls);

        Queue::assertPushed(RefreshBackupFileListing::class, function (RefreshBackupFileListing $job) {
            return $job->disk === 'unreachable' && $job->directory === 'backups/app';
        });
    }

    public function test_cached_listing_without_the_path_reports_file_not_found(): void
    {
        $admin = $this->createAdmin();

        $this->disk('remote');
        $this->backupFor('remote', 'backups/app/known.zip');
        $this->warm('remote', 'backups/app');

        $backup = Backup::create();
        $backup->file()->save(BackupFile::createFromFilePath('backups/app/missing.zip', disk: 'remote'));

        $response = $this->actingAs($admin)->get(route('backup.backups.index'));

        $response->assertOk();

        $presented = collect($response->json('data.backups'))
            ->first(fn (array $backup) => ($backup['file']['name'] ?? null) === 'missing.zip');

        $this->assertNotNull($presented);
        $this->assertSame('file_not_found', $presented['status']);
        $this->assertFalse($presented['file']['file_exists']);
        $this->assertSame([], $presented['file']['meta']);
    }

    public function test_filtering_failed_and_deleted_backups_does_not_touch_any_disk(): void
    {
        $this->disk('local-backups', 'local');

        $deleted = $this->backupFor('local-backups', 'backups/app/deleted.zip');
        $deleted->delete();

        $failed = Backup::create(['error_message' => 'Backup failed']);

        $this->countedDisk('local-backups')->calls = [];

        $service = app(BackupsService::class);

        $failedRows = $service->getBackups(BackupStatus::Failed);
        $this->assertSame([$failed->uuid], $failedRows->pluck('uuid')->all());

        $deletedRows = $service->getBackups(BackupStatus::Deleted);
        $this->assertSame([$deleted->uuid], $deletedRows->pluck('uuid')->all());

        $this->assertSame([], $this->countedDisk('local-backups')->calls);
    }

    public function test_successful_backup_warms_the_cached_listing(): void
    {
        $admin = $this->createAdmin();

        $this->disk('remote');

        $this->backupFor('remote', 'App/2026-12-13-00-00-00.zip', 'old-backup');
        $this->warm('remote', 'App');

        Storage::disk('remote')->put('App/2026-12-13-01-00-00.zip', 'new-backup');

        app(BackupProjectionSubscriber::class)->handleSuccessfulBackup(
            new BackupWasSuccessful('remote', 'App')
        );

        $file = BackupFile::query()
            ->where('disk', 'remote')
            ->where('path', 'App/2026-12-13-01-00-00.zip')
            ->firstOrFail();

        $metadata = $this->freshMetadata()->for($file);

        $this->assertTrue($metadata->known);
        $this->assertTrue($metadata->exists);
        $this->assertSame(strlen('new-backup'), $metadata->size);

        $response = $this->actingAs($admin)->get(route('backup.backups.index'));

        $response->assertOk();
        $this->assertCount(2, $response->json('data.backups'));

        $presented = collect($response->json('data.backups'))
            ->first(fn (array $backup) => ($backup['file']['name'] ?? null) === '2026-12-13-01-00-00.zip');

        $this->assertNotNull($presented);
        $this->assertTrue($presented['file']['file_exists']);
        $this->assertSame(strlen('new-backup'), $presented['file']['meta']['size']);
    }

    public function test_successful_cleanup_refreshes_the_cached_listing(): void
    {
        $admin = $this->createAdmin();

        $this->disk('remote');

        $this->backupFor('remote', 'App/2026-12-13-00-00-00.zip', 'old-backup');
        $removed = $this->backupFor('remote', 'App/2026-12-13-01-00-00.zip', 'removed-backup');
        $this->warm('remote', 'App');

        Storage::disk('remote')->delete('App/2026-12-13-01-00-00.zip');

        app(BackupProjectionSubscriber::class)->handleSuccessfulCleanup(
            new CleanupWasSuccessful('remote', 'App')
        );

        $metadata = $this->freshMetadata()->for($removed->file);

        $this->assertTrue($metadata->known);
        $this->assertFalse($metadata->exists);
        $this->assertSame([], $metadata->toMeta());

        $response = $this->actingAs($admin)->get(route('backup.backups.index'));

        $response->assertOk();

        $presented = collect($response->json('data.backups'))
            ->first(fn (array $backup) => ($backup['file']['name'] ?? null) === '2026-12-13-01-00-00.zip');

        $this->assertNotNull($presented);
        $this->assertSame('file_not_found', $presented['status']);
        $this->assertFalse($presented['file']['file_exists']);
        $this->assertSame([], $presented['file']['meta']);
    }

    public function test_deleting_a_backup_file_invalidates_the_cached_listing(): void
    {
        $admin = $this->createAdmin();

        $this->disk('remote');

        $backup = $this->backupFor('remote', 'App/2026-12-13-00-00-00.zip', 'deleted-backup');
        $this->warm('remote', 'App');

        $backup->file->delete();

        $metadata = $this->freshMetadata()->for($backup->file);

        $this->assertTrue($metadata->known);
        $this->assertFalse($metadata->exists);

        $response = $this->actingAs($admin)->get(route('backup.backups.index'));

        $response->assertOk();

        $presented = collect($response->json('data.backups'))
            ->first(fn (array $backup) => ($backup['file']['name'] ?? null) === '2026-12-13-00-00-00.zip');

        $this->assertNotNull($presented);
        $this->assertFalse($presented['file']['file_exists']);
        $this->assertSame([], $presented['file']['meta']);
    }

    public function test_backup_file_serialization_keeps_metadata_by_default(): void
    {
        config()->set('backup-manager.serialize_file_metadata', true);

        $this->disk('local-backups', 'local');

        $backup = $this->backupFor('local-backups', 'backups/app/test.zip', 'contents');

        $array = $backup->file->toArray();

        $this->assertTrue($array['file_exists']);
        $this->assertSame(strlen('contents'), $array['meta']['size']);
        $this->assertSame('application/zip', $array['meta']['mime_type']);
    }

    public function test_metadata_can_be_presented_explicitly_when_serialization_is_disabled(): void
    {
        config()->set('backup-manager.serialize_file_metadata', false);

        $this->disk('local-backups', 'local');

        $backup = $this->backupFor('local-backups', 'backups/app/test.zip', 'contents');
        $file = $backup->file;

        $this->assertArrayNotHasKey('file_exists', $file->toArray());
        $this->assertArrayNotHasKey('meta', $file->toArray());

        $presented = $file->present();

        $this->assertTrue($presented['file_exists']);
        $this->assertSame(strlen('contents'), $presented['meta']['size']);
    }

    public function test_dynamic_local_destinations_resolve_metadata_inline(): void
    {
        $local = FilesystemConfigurationLocal::create([
            'root' => 'framework/testing/dynamic-backups',
            'extra' => null,
        ]);

        $this->diskRoots[] = storage_path('framework/testing/dynamic-backups');

        $destination = FilesystemConfiguration::factory()->create([
            'name' => 'Dynamic Local',
            'slug' => 'dynamic-local',
            'disk_type' => 'local',
            'is_active' => true,
            'configurable_type' => $local->getMorphClass(),
            'configurable_id' => $local->id,
        ]);

        $backup = $this->backupFor($destination->driver_name, 'backups/app/test.zip', 'contents');

        $metadata = app(BackupFileMetadataService::class)->for($backup->file);

        $this->assertTrue($metadata->known);
        $this->assertTrue($metadata->exists);
        $this->assertSame(strlen('contents'), $metadata->size);

        $listings = collect($this->countedDisk($destination->driver_name)->calls)->where(0, 'listContents');

        $this->assertCount(1, $listings);
        $this->assertSame(['listContents', 'backups/app'], $listings->first());
    }

    /**
     * Registers a counting disk with the given driver.
     */
    protected function disk(string $name, string $driver = 'sftp', bool $throwOnListing = false): void
    {
        $root = storage_path('framework/testing/disks/'.$name.'-'.Str::random(8));

        File::ensureDirectoryExists($root);

        $this->diskRoots[] = $root;

        config()->set("filesystems.disks.{$name}", [
            'driver' => $driver,
            'root' => $root,
            'throw_on_listing' => $throwOnListing,
        ]);

        Storage::forgetDisk($name);
        Storage::disk($name);
    }

    /**
     * Gets the counting disk instance for a configured disk.
     */
    protected function countedDisk(string $name): CountingFilesystemAdapter
    {
        /** @var CountingFilesystemAdapter $disk */
        $disk = Storage::disk($name);

        return $disk;
    }

    /**
     * Creates a backup and backup file record for a path on a disk.
     */
    protected function backupFor(string $disk, string $path, string $contents = 'backup-contents'): Backup
    {
        Storage::disk($disk)->put($path, $contents);

        $backup = Backup::create();
        $backup->file()->save(BackupFile::createFromFilePath($path, disk: $disk));

        return $backup;
    }

    /**
     * Warms the metadata cache for a disk and directory.
     */
    protected function warm(string $disk, string $directory): void
    {
        app(BackupFileMetadataService::class)->refresh($disk, $directory);
    }

    /**
     * Resolves a fresh metadata service instance so cached values are re-read.
     */
    protected function freshMetadata(): BackupFileMetadataService
    {
        $this->app->forgetInstance(BackupFileMetadataService::class);

        return app(BackupFileMetadataService::class);
    }
}
