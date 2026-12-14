<?php

namespace SameOldNick\BackupManager\Tests\Support;

use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use RuntimeException;

/**
 * A local-backed filesystem adapter that records the calls used to resolve
 * backup file metadata.
 */
class CountingFilesystemAdapter extends FilesystemAdapter
{
    /**
     * The recorded disk operations.
     *
     * @var list<array{0: string, 1: string}>
     */
    public array $calls = [];

    public bool $throwOnListing = false;

    /**
     * Creates an adapter from a filesystem disk configuration.
     *
     * @param  array<string, mixed>  $config
     */
    public static function make(array $config): self
    {
        $root = (string) ($config['root'] ?? '');
        $adapter = new LocalFilesystemAdapter($root);
        $disk = new self(new Flysystem($adapter), $adapter, $config);
        $disk->throwOnListing = (bool) ($config['throw_on_listing'] ?? false);

        return $disk;
    }

    /**
     * {@inheritDoc}
     */
    public function listContents(string $directory = '', bool $recursive = false)
    {
        $this->calls[] = ['listContents', $directory];

        if ($this->throwOnListing) {
            throw new RuntimeException('The destination is unreachable.');
        }

        return $this->getDriver()->listContents($directory, $recursive);
    }

    /**
     * {@inheritDoc}
     */
    public function exists($path)
    {
        $this->calls[] = ['exists', $path];

        return parent::exists($path);
    }

    /**
     * {@inheritDoc}
     */
    public function size($path)
    {
        $this->calls[] = ['size', $path];

        return parent::size($path);
    }

    /**
     * {@inheritDoc}
     */
    public function lastModified($path)
    {
        $this->calls[] = ['lastModified', $path];

        return parent::lastModified($path);
    }
}
