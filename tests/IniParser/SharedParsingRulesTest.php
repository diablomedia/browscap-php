<?php

declare(strict_types=1);

namespace BrowscapPHPTest\IniParser;

use BrowscapPHP\Browscap;
use BrowscapPHP\BrowscapUpdater;
use BrowscapPHP\Cache\BrowscapCache;
use BrowscapPHP\Exception;
use BrowscapPHP\Parser\Helper\SharedParsingMatcher;
use JsonException;
use MatthiasMullie\Scrapbook\Adapters\MemoryStore;
use MatthiasMullie\Scrapbook\Psr16\SimpleCache;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Psr\SimpleCache\InvalidArgumentException;
use Random\RandomException;
use RuntimeException;

use function base64_encode;
use function json_encode;
use function str_replace;

use const JSON_THROW_ON_ERROR;

final class SharedParsingRulesTest extends TestCase
{
    /** @throws InvalidArgumentException */
    public function testExactPlatformVersionListRejectsUnlistedMinor(): void
    {
        $cache = new BrowscapCache(new SimpleCache(new MemoryStore()), new NullLogger());
        $cache->setItem('browscap.shared-parsing-rules', [
            'platformVersions' => [
                ['platforms' => ['iOS'], 'tokens' => ['CPU iPhone OS '], 'versions' => ['26.6', '27.0'], 'overwrite' => true],
            ],
        ]);
        $matcher  = new SharedParsingMatcher($cache);
        $settings = ['Platform' => 'iOS', 'Platform_Version' => 'unknown'];

        self::assertSame('26.6', $matcher->apply('CPU iPhone OS 26_6 like Mac OS X', $settings)['Platform_Version']);
        self::assertSame('unknown', $matcher->apply('CPU iPhone OS 26_7 like Mac OS X', $settings)['Platform_Version']);
        self::assertSame('27.0', $matcher->apply('CPU iPhone OS 27_0 like Mac OS X', $settings)['Platform_Version']);
    }

    /** @throws InvalidArgumentException */
    public function testOtherPlatformReleaseListsRejectUnlistedMinorVersions(): void
    {
        $cache = new BrowscapCache(new SimpleCache(new MemoryStore()), new NullLogger());
        $cache->setItem('browscap.shared-parsing-rules', [
            'platformVersions' => [
                ['platforms' => ['Android'], 'tokens' => ['Android '], 'versions' => ['8.0', '16.0', '16.1']],
                ['platforms' => ['MacOSX'], 'tokens' => ['Mac OS X '], 'versions' => ['15.1', '15.8'], 'overwrite' => true, 'clearUnlisted' => true],
                ['platforms' => ['KaiOS'], 'tokens' => ['KAIOS/'], 'versions' => ['3.1', '4.0']],
            ],
        ]);
        $matcher = new SharedParsingMatcher($cache);

        $android = ['Platform' => 'Android', 'Platform_Version' => 'unknown'];
        self::assertSame('8.0', $matcher->apply('Android 8.0.0', $android)['Platform_Version']);
        self::assertSame('16.0', $matcher->apply('Android 16', $android)['Platform_Version']);
        self::assertSame('16.1', $matcher->apply('Android 16.1', $android)['Platform_Version']);
        self::assertSame('unknown', $matcher->apply('Android 16.99', $android)['Platform_Version']);

        $mac = ['Platform' => 'MacOSX', 'Platform_Version' => '10'];
        self::assertSame('15.1', $matcher->apply('Mac OS X 15_1', $mac)['Platform_Version']);
        self::assertSame('unknown', $matcher->apply('Mac OS X 15_99', $mac)['Platform_Version']);
        self::assertSame('10', $matcher->apply('Macintosh; OS X 10.12', $mac)['Platform_Version']);

        $kaios = ['Platform' => 'KaiOS', 'Platform_Version' => 'unknown'];
        self::assertSame('3.1', $matcher->apply('KAIOS/3.1', $kaios)['Platform_Version']);
        self::assertSame('unknown', $matcher->apply('KAIOS/3.99', $kaios)['Platform_Version']);
    }

    /** @throws InvalidArgumentException */
    public function testDisjointVersionRangesAndIpadVersion(): void
    {
        $cache = new BrowscapCache(new SimpleCache(new MemoryStore()), new NullLogger());
        $cache->setItem('browscap.shared-parsing-rules', [
            'browserIdentities' => [
                ['token' => '; wv)', 'from' => ['Android', 'Chrome'], 'platforms' => ['Android'], 'properties' => ['Browser' => 'Android WebView']],
                ['token' => 'Version/4.0 Chrome/', 'from' => ['Android'], 'platforms' => ['Android'], 'properties' => ['Browser' => 'Android WebView']],
            ],
            'browserVersions' => [
                ['browsers' => ['Google App'], 'tokens' => ['GSA/'], 'ranges' => [[390, 390], [398, 435]]],
                ['browsers' => ['Android WebView'], 'tokens' => ['Chrome/'], 'ranges' => [[60, 154]]],
            ],
            'platformVersions' => [
                ['platforms' => ['ipadOS'], 'tokens' => ['CPU OS '], 'ranges' => [[11, 18]], 'overwrite' => true],
            ],
        ]);
        $matcher = new SharedParsingMatcher($cache);

        $googleSettings = ['Browser' => 'Google App', 'Version' => '0.0', 'Platform' => 'iOS'];
        self::assertSame('390.0', $matcher->apply('GSA/390.0.817388646', $googleSettings)['Version']);
        self::assertSame('0.0', $matcher->apply('GSA/389.0.817388646', $googleSettings)['Version']);

        $webViewSettings = ['Browser' => 'Android', 'Version' => '4.0', 'Platform' => 'Android'];
        $webView         = $matcher->apply('Android 13; SM-P610; wv) Version/4.0 Chrome/148.0.7778.179', $webViewSettings);
        self::assertSame('Android WebView', $webView['Browser']);
        self::assertSame('148.0', $webView['Version']);
        self::assertSame('Android WebView', $matcher->apply('Android 13; SM-P610) Version/4.0 Chrome/148.0.7778.179', $webViewSettings)['Browser']);
        self::assertSame('Android', $matcher->apply('Android 13; SM-P610) Version/4.0 Safari/537.36', $webViewSettings)['Browser']);

        $ipadSettings = ['Browser' => 'Safari', 'Platform' => 'ipadOS', 'Platform_Version' => 'unknown'];
        self::assertSame('15.8', $matcher->apply('iPad; CPU OS 15_8_8 like Mac OS X', $ipadSettings)['Platform_Version']);
    }

    /** @throws Exception|JsonException|RandomException|RuntimeException */
    public function testVersionsStayWithinTheirMatchedFamilyAndAllowlist(): void
    {
        $rules   = [
            'browserIdentities' => [
                ['token' => 'EdgiOS/', 'from' => ['Safari'], 'platforms' => ['iOS'], 'properties' => ['Browser' => 'Edge']],
            ],
            'browserVersions' => [
                ['browsers' => ['Chrome'], 'tokens' => ['Chrome/'], 'ranges' => [[150, 152]]],
                ['browsers' => ['Edge'], 'tokens' => ['EdgiOS/'], 'ranges' => [[150, 152]]],
                ['browsers' => ['Safari'], 'tokens' => ['Version/'], 'ranges' => [[18, 18], [26, 27]]],
            ],
            'platformVersions' => [
                ['platforms' => ['Android'], 'tokens' => ['Android '], 'ranges' => [[14, 17]]],
                ['platforms' => ['iOS'], 'tokens' => ['CPU iPhone OS '], 'ranges' => [[18, 18], [26, 27]], 'overwrite' => true],
                ['platforms' => ['MacOSX'], 'tokens' => ['Mac OS X '], 'ranges' => [[10, 15]], 'overwrite' => true],
            ],
        ];
        $encoded = base64_encode(json_encode($rules, JSON_THROW_ON_ERROR));
        $source  = <<<'INI'
[GJK_Browscap_Version]
Version=1
CompactFormat=1

[DefaultProperties]
Comment="DefaultProperties"
Browser="DefaultProperties"
Version="0.0"

[Chrome Android]
Parent="DefaultProperties"
Browser="Chrome"
Platform="Android"
Platform_Version="unknown"

[Safari iOS]
Parent="DefaultProperties"
Browser="Safari"
Platform="iOS"
Platform_Version="2.0"

[Safari Mac]
Parent="DefaultProperties"
Browser="Safari"
Platform="MacOSX"
Platform_Version="10"

[Mozilla/5.0 (*Android*) Chrome/*]
Parent="Chrome Android"

[Mozilla/5.0 (*iPhone*) Version/* Safari/*]
Parent="Safari iOS"

[Mozilla/5.0 (*iPhone*) EdgiOS/* Safari/*]
Parent="Safari iOS"

[Mozilla/5.0 (*Macintosh*) Version/* Safari/*]
Parent="Safari Mac"

[*]
Parent="DefaultProperties"
Browser="Default Browser"

[__SharedParsingRules]
Rule="ENCODED"
INI;

        $cache  = new SimpleCache(new MemoryStore());
        $logger = new NullLogger();
        (new BrowscapUpdater($cache, $logger))->convertString(str_replace('ENCODED', $encoded, $source));
        $browser = new Browscap($cache, $logger);

        $chrome = $browser->getBrowser('Mozilla/5.0 (Linux; Android 16; K) Chrome/151.0.0.0');
        self::assertSame('Chrome', $chrome->browser);
        self::assertSame('151.0', $chrome->version);
        self::assertSame('16.0', $chrome->platform_version);

        $unknownChrome = $browser->getBrowser('Mozilla/5.0 (Linux; Android 99; K) Chrome/200.0.0.0');
        self::assertSame('0.0', $unknownChrome->version);
        self::assertSame('unknown', $unknownChrome->platform_version);

        $safari = $browser->getBrowser('Mozilla/5.0 (iPhone; CPU iPhone OS 18_7) Version/26.6 Safari/604.1');
        self::assertSame('Safari', $safari->browser);
        self::assertSame('26.6', $safari->version);
        self::assertSame('18.7', $safari->platform_version);

        $edge = $browser->getBrowser('Mozilla/5.0 (iPhone; CPU iPhone OS 26_6) EdgiOS/151.0.4129.72 Safari/604.1');
        self::assertSame('Edge', $edge->browser);
        self::assertSame('151.0', $edge->version);
        self::assertSame('26.6', $edge->platform_version);

        $mac = $browser->getBrowser('Mozilla/5.0 (Macintosh; Intel Mac OS X 15_1) Version/17.5 Safari/605.1.15');
        self::assertSame('MacOSX', $mac->platform);
        self::assertSame('15.1', $mac->platform_version);

        self::assertSame('Default Browser', $browser->getBrowser('__SharedParsingRules')->browser);
    }
}
