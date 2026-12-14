# Laravel Backup Manager

[![Packagist](https://img.shields.io/packagist/v/sameoldnick/laravel-backup-manager)](https://packagist.org/packages/sameoldnick/laravel-backup-manager)
[![codecov](https://codecov.io/gh/SameOldNick/laravel-backup-manager/graph/badge.svg?token=SgfZngm6IB)](https://codecov.io/gh/SameOldNick/laravel-backup-manager)
[![Demo](https://img.shields.io/badge/demo-repo-blue)](https://github.com/SameOldNick/laravel-backup-manager-demo)

A database-driven backup management package for Laravel that centralizes backup and cleanup schedules, supports dynamic storage destinations, and extends [Spatie Backup](https://github.com/spatie/laravel-backup) for production workflows. Provides backend responders for your front-end stack — example React components are available in the [wiki](https://github.com/SameOldNick/laravel-backup-manager/wiki).

## Demo

The [demo repository](https://github.com/SameOldNick/laravel-backup-manager-demo) shows the package wired up in a real Laravel application with Inertia and React.

## Requirements

- PHP 8.4+
- Laravel 12 / 13
- [spatie/laravel-backup](https://github.com/spatie/laravel-backup)

## Installation

```bash
composer require sameoldnick/laravel-backup-manager
```

Publish the configuration and migrations:

```bash
php artisan vendor:publish --tag=backup-manager-config
php artisan vendor:publish --tag=backup-manager-migrations
php artisan migrate
```

Publish the Spatie Backup configuration if you haven't already:

```bash
php artisan vendor:publish --provider="Spatie\Backup\BackupServiceProvider"
```

## Quick Start

1. **Run the installer** to scaffold app-level responder classes for your front-end stack:

```bash
php artisan backup-manager:install --stack=inertia
```

Supported stacks: `inertia`, `custom`

2. **Implement the frontend** — Follow the [Building React UI](https://github.com/SameOldNick/laravel-backup-manager/wiki/Building-React-UI) guide or explore the [demo repo](https://github.com/SameOldNick/laravel-backup-manager-demo) for a working example.

The installer also scaffolds an app-level service provider so your application can bind its own responder implementations for the package UI layer.

## Features

### Database-Driven Schedules

Backup and cleanup schedules live in the database — no hard-coded entries in `routes/console.php`. Each backup schedule links to one or more storage destinations.

### Database-Backed Backup Monitors

Backup monitor configuration, including monitored backup definitions and related filesystem mappings, is stored in the database and can be managed via the built-in service layer and UI responders.

### Dynamic Storage Destinations

Storage destinations (local, FTP, SFTP) are stored as database records and resolved at runtime. You can add, edit, test, and remove destinations without touching config files.

- **Local** — path-based storage on the same server
- **FTP** — remote FTP server with optional SSL and passive mode
- **SFTP** — secure SSH file transfer with key or password auth

Each destination has a unique slug that becomes its Laravel disk name.

### Fast Backup Listings for Remote Destinations

The backups list resolves file metadata in batches. Local destinations are listed once per directory, and remote FTP/SFTP destinations are served from a cache so rendering the list never blocks on an unreachable host:

- Each disk and directory is listed with a single `listContents()` call per request.
- Remote listings are cached (`backup-manager.file_metadata.ttl`, 15 minutes by default) and refreshed by the queued `SameOldNick\BackupManager\Jobs\RefreshBackupFileListing` job.
- When metadata is not cached yet, the file is assumed to exist and the page renders immediately instead of waiting for the network.
- `BackupProjectionSubscriber` warms the listing after a successful backup and refreshes it after cleanup; deleting a `BackupFile` removes the path from the cache.

Dynamic SFTP and FTP destinations use conservative connection defaults (`timeout` 5 seconds and `maxTries` 1 for SFTP). Raise them through the destination's `extra` JSON when a slow host needs it:

```php
$destination->configurable->update([
    'extra' => ['timeout' => 30, 'maxTries' => 3],
]);
```

File metadata can also be resolved explicitly, or side-effect-free serialization can be enabled by setting `backup-manager.serialize_file_metadata` to `false` and using `BackupFile::present()`:

```php
use SameOldNick\BackupManager\Services\BackupFileMetadataService;

$metadata = app(BackupFileMetadataService::class)->forFiles($files);
```

### Built on Spatie Backup

The package wraps [spatie/laravel-backup](https://github.com/spatie/laravel-backup) and extends its configuration. All Spatie Backup features — file selection, database dumping, compression, encryption, notifications, and health checks — work as expected.

### Front-End Integration

The package provides responder contracts and implementations that return responses for your front-end stack. Run the installer to scaffold them into your application:

```bash
php artisan backup-manager:install --stack=inertia
```

Supported stacks: `inertia`, `custom`

The Inertia responders return page-level props for:

- Listing and downloading backups
- Creating, editing, testing, and deleting storage destinations
- Managing backup and cleanup schedules
- Managing backup monitor configuration
- Triggering and monitoring backup runs

The UI layer is contract-based — swap in your own responders for a custom stack (REST API, Blade, Livewire, etc.).

> **Note:** React/Vue components are not included in the package. Example React components for the Inertia responders are available in the [GitHub wiki](https://github.com/SameOldNick/laravel-backup-manager/wiki).

### Real-Time Notifications

Backup progress, success, and failure events are broadcast over WebSockets so your UI can update without polling. Channel access is managed through the application cache.

### Signed Download URLs

Backup files are served through signed, time-limited URLs, keeping your storage disks private while allowing secure downloads.

### Programmatic API

All operations are backed by a service layer you can use in your own code, CLI commands, or scheduled jobs:

```php
use SameOldNick\BackupManager\Enums\BackupTypes;
use SameOldNick\BackupManager\Services\PerformBackupService;

$service = app(PerformBackupService::class);
$lease = $service->openBackupChannel($uuid, $user);
$backupRun = $service->dispatchBackupJob($lease, BackupTypes::Full, $user);
```

## Additional Information

The GitHub [wiki](https://github.com/SameOldNick/laravel-backup-manager/wiki) contains additional information about Laravel Backup Manager.

## Testing

```bash
composer test
```

## License

MIT — see [LICENSE](LICENSE) for details.
