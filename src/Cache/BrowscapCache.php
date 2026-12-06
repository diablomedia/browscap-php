<?php

declare(strict_types=1);

namespace BrowscapPHP\Cache;

use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Psr\SimpleCache\InvalidArgumentException;
use RuntimeException;

use function array_key_exists;
use function array_key_first;
use function assert;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function serialize;
use function str_starts_with;
use function strlen;
use function unserialize;

/**
 * A cache proxy to be able to use the cache adapters provided by the WurflCache package
 */
final class BrowscapCache implements BrowscapCacheInterface
{
    // phpcs:ignore SlevomatCodingStandard.TypeHints.ClassConstantTypeHint.MissingNativeTypeHint
    public const CACHE_SCHEMA = 1;

    private const LOCAL_CACHE_MAX_ENTRIES = 128; // phpcs:ignore SlevomatCodingStandard.TypeHints.ClassConstantTypeHint.MissingNativeTypeHint

    /**
     * Path to the cache directory
     */
    private CacheInterface $cache;

    private LoggerInterface $logger;

    /**
     * Detected browscap version (read from INI file)
     */
    private ?int $version = null;

    /**
     * Release date of the Browscap data (read from INI file)
     */
    private ?string $releaseDate = null;

    /**
     * Type of the Browscap data (read from INI file)
     */
    private ?string $type = null;

    /** @var array{version: int, generation: string, schema: int, sourceHash: string}|null */
    private ?array $activeGeneration = null;

    private bool $activeGenerationLoaded = false;

    private ?string $writeGeneration = null;

    /** @var array<string, string> */
    private array $localItems = [];

    private int $localBytes = 0;

    /**
     * Constructor class, checks for the existence of (and loads) the cache and
     * if needed updated the definitions
     *
     * @throws void
     */
    public function __construct(CacheInterface $adapter, LoggerInterface $logger, private int $localCacheLimitBytes = 0)
    {
        $this->cache  = $adapter;
        $this->logger = $logger;
    }

    /**
     * Gets the version of the Browscap data
     *
     * @throws void
     */
    public function getVersion(): ?int
    {
        if ($this->version === null) {
            $active = $this->getActiveGeneration();
            if ($active !== null) {
                $this->version = $active['version'];

                return $this->version;
            }

            $success = null;

            try {
                $cachedVersion = $this->getItem('browscap.version', false, $success);
            } catch (InvalidArgumentException $e) {
                $this->logger->error(new \InvalidArgumentException('an error occurred while reading the data version from the cache', 0, $e));
                $cachedVersion = null;
            }

            assert($cachedVersion === null || is_int($cachedVersion));

            if ($cachedVersion !== null && $success) {
                $this->version                = (int) $cachedVersion;
                $this->activeGenerationLoaded = true;
            }
        }

        return $this->version;
    }

    /**
     * Gets the release date of the Browscap data
     *
     * @throws void
     */
    public function getReleaseDate(): ?string
    {
        if ($this->releaseDate === null) {
            $success = null;

            try {
                $releaseDate = $this->getItem('browscap.releaseDate', $this->getActiveGeneration() !== null, $success);
            } catch (InvalidArgumentException $e) {
                $this->logger->error(new \InvalidArgumentException('an error occurred while reading the data release date from the cache', 0, $e));
                $releaseDate = null;
            }

            assert($releaseDate === null || is_string($releaseDate));

            if ($releaseDate !== null && $success) {
                $this->releaseDate = $releaseDate;
            }
        }

        return $this->releaseDate;
    }

    /**
     * Gets the type of the Browscap data
     *
     * @throws void
     */
    public function getType(): ?string
    {
        if ($this->type === null) {
            $success = null;

            try {
                $type = $this->getItem('browscap.type', $this->getActiveGeneration() !== null, $success);
            } catch (InvalidArgumentException $e) {
                $this->logger->error(new \InvalidArgumentException('an error occurred while reading the data type from the cache', 0, $e));
                $type = null;
            }

            assert($type === null || is_string($type));

            if ($type !== null && $success) {
                $this->type = $type;
            }
        }

        return $this->type;
    }

    /**
     * Get an item.
     *
     * @return mixed Data on success, null on failure
     *
     * @throws InvalidArgumentException
     *
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ReturnTypeHint.MissingNativeTypeHint
     */
    public function getItem(string $cacheId, bool $withVersion = true, ?bool &$success = null)
    {
        if ($withVersion) {
            $cacheId .= '.' . $this->getGenerationKey();
        }

        if (isset($this->localItems[$cacheId])) {
            $content = $this->localItems[$cacheId];
            unset($this->localItems[$cacheId]);
            $this->localItems[$cacheId] = $content;
            $success                    = true;

            return unserialize($content);
        }

        $data = $this->cache->get($cacheId);

        if (! is_array($data) || ! array_key_exists('content', $data)) {
            $success = false;

            return null;
        }

        $success = true;

        if ($this->localCacheLimitBytes > 0 && $this->isLocalCacheKey($cacheId) && is_string($data['content'])) {
            $this->remember($cacheId, $data['content']);
        }

        return unserialize($data['content']);
    }

    /**
     * save the content into an php file
     *
     * @param string $cacheId The cache id
     * @param mixed  $content The content to store
     *
     * @return bool whether the file was correctly written to the disk
     *
     * @throws InvalidArgumentException
     *
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
     */
    public function setItem(string $cacheId, $content, bool $withVersion = true): bool
    {
        // Get the whole PHP code
        $data = [
            'content' => serialize($content),
        ];

        if ($withVersion) {
            $cacheId .= '.' . $this->getGenerationKey();
        } elseif ($this->writeGeneration !== null && ($cacheId === 'browscap.releaseDate' || $cacheId === 'browscap.type')) {
            $cacheId .= '.' . $this->writeGeneration;
        }

        // Save and return
        $saved = $this->cache->set($cacheId, $data);
        if ($saved) {
            $this->forget($cacheId);
        }

        return $saved;
    }

    /**
     * Test if an item exists.
     *
     * @throws InvalidArgumentException
     */
    public function hasItem(string $cacheId, bool $withVersion = true): bool
    {
        if ($withVersion) {
            $cacheId .= '.' . $this->getGenerationKey();
        }

        if (isset($this->localItems[$cacheId])) {
            return true;
        }

        return $this->cache->has($cacheId);
    }

    /**
     * Remove an item.
     *
     * @throws InvalidArgumentException
     */
    public function removeItem(string $cacheId, bool $withVersion = true): bool
    {
        if ($withVersion) {
            $cacheId .= '.' . $this->getGenerationKey();
        }

        $this->forget($cacheId);

        return $this->cache->delete($cacheId);
    }

    /**
     * Flush the whole storage
     *
     * @throws void
     */
    public function flush(): bool
    {
        $this->localItems             = [];
        $this->localBytes             = 0;
        $this->activeGeneration       = null;
        $this->activeGenerationLoaded = false;
        $this->writeGeneration        = null;
        $this->version                = null;
        $this->releaseDate            = null;
        $this->type                   = null;

        return $this->cache->clear();
    }

    /** @throws void */
    public function isCurrentSource(int $version, string $sourceHash): bool
    {
        $active = $this->getActiveGeneration();

        return $active !== null
            && $active['version'] === $version
            && $active['schema'] === self::CACHE_SCHEMA
            && $active['sourceHash'] === $sourceHash;
    }

    /** @throws void */
    public function hasCurrentSchema(): bool
    {
        return ($this->getActiveGeneration()['schema'] ?? null) === self::CACHE_SCHEMA;
    }

    /** @throws void */
    public function beginGeneration(string $generation): void
    {
        $this->writeGeneration = $generation;
    }

    /** @throws void */
    public function endGeneration(): void
    {
        $this->writeGeneration = null;
    }

    /** @throws RuntimeException */
    public function publishGeneration(int $version, string $generation, string $sourceHash): void
    {
        $active = [
            'version' => $version,
            'generation' => $generation,
            'schema' => self::CACHE_SCHEMA,
            'sourceHash' => $sourceHash,
        ];

        try {
            $saved = $this->setItem('browscap.active', $active, false);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException('Could not publish browscap cache generation', 0, $e);
        }

        if (! $saved) {
            throw new RuntimeException('Could not publish browscap cache generation');
        }

        $this->activeGeneration       = $active;
        $this->activeGenerationLoaded = true;
        $this->version                = $version;
        $this->releaseDate            = null;
        $this->type                   = null;
    }

    private function getGenerationKey(): string
    {
        if ($this->writeGeneration !== null) {
            return $this->writeGeneration;
        }

        $active = $this->getActiveGeneration();

        return $active['generation'] ?? (string) $this->getVersion();
    }

    /** @return array{version: int, generation: string, schema: int, sourceHash: string}|null */
    private function getActiveGeneration(): ?array
    {
        if ($this->activeGenerationLoaded) {
            return $this->activeGeneration;
        }

        try {
            $active = $this->getItem('browscap.active', false);
        } catch (InvalidArgumentException $e) {
            $this->logger->error(new \InvalidArgumentException('an error occurred while reading the active cache generation', 0, $e));

            return null;
        }

        if (
            is_array($active)
            && isset($active['version'], $active['generation'], $active['schema'], $active['sourceHash'])
            && is_int($active['version'])
            && is_string($active['generation'])
            && is_int($active['schema'])
            && is_string($active['sourceHash'])
        ) {
            $this->activeGeneration       = $active;
            $this->activeGenerationLoaded = true;
        }

        return $this->activeGeneration;
    }

    private function isLocalCacheKey(string $cacheId): bool
    {
        return str_starts_with($cacheId, 'browscap.iniparts.')
            || str_starts_with($cacheId, 'browscap.templates.');
    }

    private function remember(string $cacheId, string $content): void
    {
        $bytes = strlen($cacheId) + strlen($content) + 64;
        if ($bytes > $this->localCacheLimitBytes) {
            return;
        }

        while ($this->localBytes + $bytes > $this->localCacheLimitBytes || count($this->localItems) >= self::LOCAL_CACHE_MAX_ENTRIES) {
            $oldest = array_key_first($this->localItems);
            if ($oldest === null) {
                break;
            }

            $this->forget($oldest);
        }

        $this->localItems[$cacheId] = $content;
        $this->localBytes          += $bytes;
    }

    private function forget(string $cacheId): void
    {
        if (! isset($this->localItems[$cacheId])) {
            return;
        }

        $this->localBytes -= strlen($cacheId) + strlen($this->localItems[$cacheId]) + 64;
        unset($this->localItems[$cacheId]);
    }
}
