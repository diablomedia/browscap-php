<?php

declare(strict_types=1);

namespace BrowscapPHPTest\Cache;

use BrowscapPHP\Cache\BrowscapCache;
use MatthiasMullie\Scrapbook\Adapters\MemoryStore;
use MatthiasMullie\Scrapbook\Psr16\SimpleCache;
use PHPUnit\Framework\Exception;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;
use SebastianBergmann\RecursionContext\InvalidArgumentException;

use function serialize;

/** @covers \BrowscapPHP\Cache\BrowscapCache */
final class BrowscapCacheTest extends TestCase
{
    /**
     * @throws InvalidArgumentException
     * @throws Exception
     */
    public function testConstruct(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $adapter = new SimpleCache(
            new MemoryStore(),
        );
        $cache   = new BrowscapCache($adapter, $logger);

        self::assertInstanceOf(BrowscapCache::class, $cache);
    }

    /** @throws \Psr\SimpleCache\InvalidArgumentException */
    public function testVersion(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $adapter = new SimpleCache(
            new MemoryStore(),
        );
        $cache   = new BrowscapCache($adapter, $logger);

        self::assertNull($cache->getVersion());

        $cache->setItem('browscap.version', 6012, false);
        self::assertSame(6012, $cache->getVersion());
    }

    /**
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws RuntimeException
     */
    public function testEmptyReaderObservesFirstPublishedGeneration(): void
    {
        $adapter = new SimpleCache(new MemoryStore());
        $logger  = $this->createMock(LoggerInterface::class);
        $reader  = new BrowscapCache($adapter, $logger);
        $writer  = new BrowscapCache($adapter, $logger);

        self::assertNull($reader->getVersion());
        $writer->publishGeneration(6012, 'v6012-s1-test', 'hash');
        self::assertSame(6012, $reader->getVersion());
    }

    /**
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws RuntimeException
     */
    public function testLegacyReaderKeepsItsGenerationAfterPublish(): void
    {
        $adapter = new SimpleCache(new MemoryStore());
        $logger  = $this->createMock(LoggerInterface::class);
        $writer  = new BrowscapCache($adapter, $logger);
        $writer->setItem('browscap.version', 1, false);
        $writer->setItem('section', 'old');

        $reader = new BrowscapCache($adapter, $logger);
        self::assertSame(1, $reader->getVersion());
        $writer->beginGeneration('v2-s1-test');
        $writer->setItem('section', 'new');
        $writer->endGeneration();
        $writer->publishGeneration(2, 'v2-s1-test', 'hash');

        self::assertSame('old', $reader->getItem('section'));
        self::assertSame(1, $reader->getVersion());
        self::assertSame('new', (new BrowscapCache($adapter, $logger))->getItem('section'));
    }

    /** @throws \Psr\SimpleCache\InvalidArgumentException */
    public function testReleaseDate(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $adapter = new SimpleCache(
            new MemoryStore(),
        );
        $cache   = new BrowscapCache($adapter, $logger);

        self::assertNull($cache->getVersion());

        $cache->setItem('browscap.releaseDate', 'Thu, 04 Feb 2016 12:59:23 +0000', false);
        self::assertSame('Thu, 04 Feb 2016 12:59:23 +0000', $cache->getReleaseDate());
    }

    /** @throws \Psr\SimpleCache\InvalidArgumentException */
    public function testType(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $adapter = new SimpleCache(
            new MemoryStore(),
        );
        $cache   = new BrowscapCache($adapter, $logger);

        self::assertNull($cache->getType());

        $cache->setItem('browscap.type', 'LITE', false);
        self::assertSame('LITE', $cache->getType());
    }

    /** @throws \Psr\SimpleCache\InvalidArgumentException */
    public function testLocalBucketCacheAvoidsRepeatedAdapterReads(): void
    {
        $adapter = $this->createMock(CacheInterface::class);
        $adapter->expects(self::never())->method('has');
        $adapter->expects(self::once())->method('get')->with('browscap.iniparts.test')
            ->willReturn(['content' => serialize(['Browser' => 'Test'])]);

        $cache = new BrowscapCache($adapter, $this->createMock(LoggerInterface::class), 1024);

        self::assertSame(['Browser' => 'Test'], $cache->getItem('browscap.iniparts.test', false));
        self::assertSame(['Browser' => 'Test'], $cache->getItem('browscap.iniparts.test', false));
        self::assertTrue($cache->hasItem('browscap.iniparts.test', false));
    }

    /** @throws \Psr\SimpleCache\InvalidArgumentException */
    public function testLocalBucketCacheInvalidatesAfterWrite(): void
    {
        $adapter = new SimpleCache(new MemoryStore());
        $cache   = new BrowscapCache($adapter, $this->createMock(LoggerInterface::class), 1024);

        self::assertTrue($cache->setItem('browscap.templates.test', ['first'], false));
        self::assertSame(['first'], $cache->getItem('browscap.templates.test', false));
        self::assertTrue($cache->setItem('browscap.templates.test', ['second'], false));
        self::assertSame(['second'], $cache->getItem('browscap.templates.test', false));
    }
}
