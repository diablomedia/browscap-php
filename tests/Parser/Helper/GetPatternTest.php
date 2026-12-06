<?php

declare(strict_types=1);

namespace BrowscapPHPTest\Parser\Helper;

use BrowscapPHP\Cache\BrowscapCache;
use BrowscapPHP\Cache\BrowscapCacheInterface;
use BrowscapPHP\Helper\Quoter;
use BrowscapPHP\Parser\Helper\GetPattern;
use BrowscapPHP\Parser\Helper\Pattern;
use BrowscapPHP\Parser\Helper\SubKey;
use Generator;
use MatthiasMullie\Scrapbook\Adapters\MemoryStore;
use MatthiasMullie\Scrapbook\Psr16\SimpleCache;
use PHPUnit\Framework\Exception;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use SebastianBergmann\RecursionContext\InvalidArgumentException;

use function iterator_to_array;
use function serialize;
use function str_contains;
use function strtolower;

/** @covers \BrowscapPHP\Parser\Helper\GetPattern */
final class GetPatternTest extends TestCase
{
    private GetPattern $object;

    /** @throws Exception */
    protected function setUp(): void
    {
        $map = [
            [
                'browscap.version',
                null,
                [
                    'content' => serialize(42),
                ],
            ],
            [
                'test.42',
                null,
                [
                    'content' => serialize('this is a test'),
                ],
            ],
        ];

        $cache = $this->createMock(BrowscapCacheInterface::class);
        $cache
            ->expects(self::never())
            ->method('getItem')
            ->willReturnMap($map);

        $logger = $this->createMock(LoggerInterface::class);

        $this->object = new GetPattern($cache, $logger);
    }

    /**
     * @throws InvalidArgumentException
     * @throws Exception
     */
    public function testGetPatterns(): void
    {
        $result = $this->object->getPatterns('Mozilla/5.0 (compatible; Ask Jeeves/Teoma*)');

        self::assertInstanceOf(Generator::class, $result);
    }

    /** @throws \Psr\SimpleCache\InvalidArgumentException */
    public function testCompactPatternsSkipMissingRequiredLiterals(): void
    {
        $agent   = strtolower('Mozilla/5.0 (Linux; Android 13) Chrome/123.0 Safari/537.36');
        $hash    = Pattern::getHashForPattern($agent, true)[0];
        $key     = SubKey::getPatternCacheSubkey($hash);
        $quote   = new Quoter();
        $chrome  = $quote->pregQuote('mozilla/5.0*chrome/*');
        $firefox = $quote->pregQuote('mozilla/5.0*firefox/*');

        $cache = new BrowscapCache(new SimpleCache(new MemoryStore()), $this->createMock(LoggerInterface::class));
        $cache->setItem('browscap.version', 42, false);
        $cache->setItem('browscap.compact', true);
        $cache->setItem('browscap.patterns.' . $key, [$hash . "\t10\t" . $chrome . "\t" . $firefox]);

        $patterns = iterator_to_array((new GetPattern($cache, $this->createMock(LoggerInterface::class)))->getPatterns($agent));
        self::assertTrue(str_contains($patterns[0], $chrome));
        self::assertFalse(str_contains($patterns[0], $firefox));
    }
}
