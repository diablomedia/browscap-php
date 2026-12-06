<?php

declare(strict_types=1);

namespace BrowscapPHPTest;

use BrowscapPHP\Browscap;
use BrowscapPHP\BrowscapUpdater;
use BrowscapPHP\Cache\BrowscapCache;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MatthiasMullie\Scrapbook\Adapters\MemoryStore;
use MatthiasMullie\Scrapbook\Psr16\SimpleCache;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Throwable;

use function str_replace;

final class GitHubReleaseUpdateTest extends TestCase
{
    /** @throws Throwable */
    public function testCompactDownloadsFollowForkRevisionsAndSkipCurrentRelease(): void
    {
        $source  = <<<'INI'
[GJK_Browscap_Version]
Version=60010080001
CompactFormat=1

[DefaultProperties]
Browser="DefaultProperties"
Version="0.0"

[App/#MAJORVER#.#MINORVER#]
Parent="DefaultProperties"
Browser="App"
Version="#MAJORVER#.#MINORVER#"
BrowserVersions="1"

[*]
Parent="DefaultProperties"
Browser="Default Browser"
INI;
        $updated = str_replace(
            ['Version=60010080001', 'BrowserVersions="1"'],
            ['Version=60010080002', 'BrowserVersions="1,2"'],
            $source,
        );
        $handler = new MockHandler([
            new Response(200, [], $source),
            new Response(200, [], "60010080002\n"),
            new Response(200, [], $updated),
            new Response(200, [], "60010080002\n"),
        ]);
        $history = [];
        $stack   = HandlerStack::create($handler);
        $stack->push(Middleware::history($history));
        $adapter = new SimpleCache(new MemoryStore());
        $logger  = new NullLogger();
        $updater = new BrowscapUpdater($adapter, $logger, new Client(['handler' => $stack]));

        $updater->update();
        self::assertSame(60010080001, (new BrowscapCache($adapter, $logger))->getVersion());
        self::assertSame('Default Browser', (new Browscap($adapter, $logger))->getBrowser('App/2.0')->browser);

        $updater->update();
        self::assertSame(60010080002, (new BrowscapCache($adapter, $logger))->getVersion());
        $result = (new Browscap($adapter, $logger))->getBrowser('App/2.0');
        self::assertSame('App', $result->browser);
        self::assertSame('2.0', $result->version);

        $updater->update();
        self::assertCount(4, $history);
        $base = 'https://github.com/diablomedia/browscap/releases/latest/download/';
        foreach (['compact_php_browscap.ini', 'version-number', 'compact_php_browscap.ini', 'version-number'] as $index => $asset) {
            self::assertSame($base . $asset, (string) $history[$index]['request']->getUri());
        }
    }
}
