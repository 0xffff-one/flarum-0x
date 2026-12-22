<?php

declare(strict_types=1);

namespace Flarum0x\Extend\DiskRedis;

use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\Visibility;
use League\MimeTypeDetection\ExtensionMimeTypeDetector;
use Predis\ClientInterface;

final class RedisFlysystemAdapter implements FilesystemAdapter
{
    private string $filesKey;
    private string $metaKey;
    private ExtensionMimeTypeDetector $mimeDetector;

    public function __construct(
        private ClientInterface $redis,
        string $diskName,
    ) {
        $prefix = 'flarum:disk:' . $diskName;
        $this->filesKey = $prefix . ':files';
        $this->metaKey = $prefix . ':meta';
        $this->mimeDetector = new ExtensionMimeTypeDetector();
    }

    private function normalizePath(string $path): string
    {
        return ltrim(str_replace('\\', '/', $path), '/');
    }

    public function fileExists(string $path): bool
    {
        return (bool) $this->redis->hexists($this->filesKey, $this->normalizePath($path));
    }

    public function directoryExists(string $path): bool
    {
        $prefix = rtrim($this->normalizePath($path), '/');
        if ($prefix === '') {
            return true;
        }
        $prefix .= '/';
        foreach ($this->redis->hkeys($this->filesKey) as $key) {
            if (str_starts_with((string) $key, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $key = $this->normalizePath($path);
        $this->redis->hset($this->filesKey, $key, $contents);
        $this->redis->hset($this->metaKey, $key, (string) time());
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $data = stream_get_contents($contents);
        if ($data === false) {
            throw UnableToWriteFile::atLocation($path, 'Failed to read stream contents');
        }
        $this->write($path, $data, $config);
    }

    public function read(string $path): string
    {
        $key = $this->normalizePath($path);
        $value = $this->redis->hget($this->filesKey, $key);
        if ($value === null) {
            throw UnableToReadFile::fromLocation($path, 'Object not found in Redis disk');
        }

        return (string) $value;
    }

    public function readStream(string $path)
    {
        $data = $this->read($path);
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw UnableToReadFile::fromLocation($path, 'Failed to allocate temp stream');
        }
        fwrite($stream, $data);
        rewind($stream);

        return $stream;
    }

    public function delete(string $path): void
    {
        $key = $this->normalizePath($path);
        $this->redis->hdel($this->filesKey, [$key]);
        $this->redis->hdel($this->metaKey, [$key]);
    }

    public function deleteDirectory(string $path): void
    {
        $prefix = rtrim($this->normalizePath($path), '/');
        if ($prefix === '') {
            $this->redis->del([$this->filesKey, $this->metaKey]);
            return;
        }
        $prefix .= '/';
        $toDelete = [];
        foreach ($this->redis->hkeys($this->filesKey) as $key) {
            $k = (string) $key;
            if (str_starts_with($k, $prefix)) {
                $toDelete[] = $k;
            }
        }
        if ($toDelete !== []) {
            $this->redis->hdel($this->filesKey, $toDelete);
            $this->redis->hdel($this->metaKey, $toDelete);
        }
    }

    public function createDirectory(string $path, Config $config): void
    {
        // Virtual directories in Redis Hash require no explicit creation.
    }

    public function setVisibility(string $path, string $visibility): void
    {
        // All objects on the Redis disk are logically public; no-op.
    }

    public function visibility(string $path): FileAttributes
    {
        if (!$this->fileExists($path)) {
            throw UnableToRetrieveMetadata::visibility($path, 'Object not found in Redis disk');
        }

        return new FileAttributes($this->normalizePath($path), visibility: Visibility::PUBLIC);
    }

    public function mimeType(string $path): FileAttributes
    {
        if (!$this->fileExists($path)) {
            throw UnableToRetrieveMetadata::mimeType($path, 'Object not found in Redis disk');
        }
        $normalized = $this->normalizePath($path);
        $mime = $this->mimeDetector->detectMimeTypeFromPath($normalized) ?? 'application/octet-stream';

        return new FileAttributes($normalized, mimeType: $mime);
    }

    public function lastModified(string $path): FileAttributes
    {
        $key = $this->normalizePath($path);
        if (!$this->fileExists($key)) {
            throw UnableToRetrieveMetadata::lastModified($path, 'Object not found in Redis disk');
        }
        $ts = $this->redis->hget($this->metaKey, $key);

        return new FileAttributes($key, lastModified: $ts !== null ? (int) $ts : time());
    }

    public function fileSize(string $path): FileAttributes
    {
        $key = $this->normalizePath($path);
        if (!$this->fileExists($key)) {
            throw UnableToRetrieveMetadata::fileSize($path, 'Object not found in Redis disk');
        }
        $len = (int) $this->redis->hstrlen($this->filesKey, $key);

        return new FileAttributes($key, fileSize: $len);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        $prefix = rtrim($this->normalizePath($path), '/');
        $prefixSlash = $prefix === '' ? '' : $prefix . '/';
        $seenDirs = [];

        foreach ($this->redis->hkeys($this->filesKey) as $rawKey) {
            $key = (string) $rawKey;
            if ($prefixSlash !== '' && !str_starts_with($key, $prefixSlash)) {
                continue;
            }
            $relative = $prefixSlash === '' ? $key : substr($key, strlen($prefixSlash));
            if (!$deep && str_contains($relative, '/')) {
                $dirName = $prefixSlash . explode('/', $relative, 2)[0];
                if (!isset($seenDirs[$dirName])) {
                    $seenDirs[$dirName] = true;
                    yield new DirectoryAttributes($dirName);
                }
                continue;
            }
            $ts = $this->redis->hget($this->metaKey, $key);
            yield new FileAttributes(
                $key,
                fileSize: (int) $this->redis->hstrlen($this->filesKey, $key),
                visibility: Visibility::PUBLIC,
                lastModified: $ts !== null ? (int) $ts : null,
            );
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        try {
            $this->copy($source, $destination, $config);
            $this->delete($source);
        } catch (\Throwable $e) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $e);
        }
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        try {
            $data = $this->read($source);
            $this->write($destination, $data, $config);
        } catch (\Throwable $e) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $e);
        }
    }
}
