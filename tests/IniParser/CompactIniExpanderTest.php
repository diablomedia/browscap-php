<?php

declare(strict_types=1);

namespace BrowscapPHPTest\IniParser;

use BrowscapPHP\Browscap;
use BrowscapPHP\BrowscapUpdater;
use BrowscapPHP\Exception;
use BrowscapPHP\IniParser\CompactIniExpander;
use MatthiasMullie\Scrapbook\Adapters\MemoryStore;
use MatthiasMullie\Scrapbook\Psr16\SimpleCache;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Random\RandomException;
use RuntimeException;
use UnexpectedValueException;

use function substr_count;

final class CompactIniExpanderTest extends TestCase
{
    /** @throws UnexpectedValueException */
    public function testIndependentVersionAllowLists(): void
    {
        $source = <<<'INI'
[GJK_Browscap_Version]
Version=1
CompactFormat=1

[App/#MAJORVER#.#MINORVER# OS/#PLATFORMVER# Device/#DEVICEVER#]
Version="#MAJORVER#.#MINORVER#"
Platform_Version="#PLATFORMVER#"
Device_Name="Device #DEVICEVER#"
BrowserVersions="1,2"
PlatformVersions="12,13"
DeviceVersions="3,4"
INI;

        $expanded = (new CompactIniExpander())->expand($source);

        self::assertSame(8, substr_count($expanded, 'Platform_Version='));
        self::assertStringContainsString('[App/2.0 OS/13 Device/4]', $expanded);
        self::assertStringNotContainsString('CompactFormat', $expanded);
        self::assertStringNotContainsString('Versions=', $expanded);
    }

    /** @throws UnexpectedValueException */
    public function testMissingAllowListIsRejected(): void
    {
        $this->expectException(UnexpectedValueException::class);
        (new CompactIniExpander())->expand("[GJK_Browscap_Version]\nCompactFormat=1\n[App/#MAJORVER#]\nVersion=1\n");
    }

    /** @throws Exception|UnexpectedValueException|RandomException|RuntimeException */
    public function testPlatformMajorAndMinorAreBoundedIndependentlyOfBrowserVersion(): void
    {
        $source = <<<'INI'
[GJK_Browscap_Version]
Version=127
CompactFormat=1

[DefaultProperties]
Browser="DefaultProperties"
Version="0.0"
Platform_Version="unknown"

[Example]
Parent="DefaultProperties"
Browser="Example"

[Example OS #PLATFORMMAJORVER#_#PLATFORMMINORVER#*]
Parent="Example"
Platform="iOS"
Platform_Version="#PLATFORMMAJORVER#.#PLATFORMMINORVER#"
PlatformVersions="18.7,26.5"

[*]
Parent="DefaultProperties"
Browser="Default Browser"
INI;

        $expanded = (new CompactIniExpander())->expand($source);
        self::assertStringContainsString('[Example OS 18_7*]', $expanded);
        self::assertStringContainsString('Platform_Version="26.5"', $expanded);

        $cache  = new SimpleCache(new MemoryStore());
        $logger = new NullLogger();
        (new BrowscapUpdater($cache, $logger))->convertString($source);
        $browser = new Browscap($cache, $logger);

        self::assertSame('18.7', $browser->getBrowser('Example OS 18_7 test')->platform_version);
        self::assertSame('26.5', $browser->getBrowser('Example OS 26_5 test')->platform_version);
        self::assertSame('Default Browser', $browser->getBrowser('Example OS 18_8 test')->browser);
    }

    /** @throws Exception|RandomException|RuntimeException */
    public function testCompactInputUsesExistingParserAndRejectsUnlistedVersion(): void
    {
        $source = <<<'INI'
[GJK_Browscap_Version]
Version=123
Format=PHP
Type=STANDARD
CompactFormat=1

[DefaultProperties]
Comment="DefaultProperties"
Browser="DefaultProperties"
Version="0.0"

[Example #MAJORVER#.#MINORVER#]
Parent="DefaultProperties"
Comment="Example #MAJORVER#.#MINORVER#"
Browser="Example"
Version="#MAJORVER#.#MINORVER#"
BrowserVersions="1,2"

[Example/#MAJORVER#.#MINORVER# OS/#PLATFORMVER# Device/#DEVICEVER#*]
Parent="Example #MAJORVER#.#MINORVER#"
BrowserVersions="1,2"
PlatformVersions="12,13"
DeviceVersions="3,4"

[*]
Parent="DefaultProperties"
Comment="Default Browser"
Browser="Default Browser"
INI;

        $cache  = new SimpleCache(new MemoryStore());
        $logger = new NullLogger();
        (new BrowscapUpdater($cache, $logger))->convertString($source);
        $browser = new Browscap($cache, $logger);

        self::assertSame('2.0', $browser->getBrowser('Example/2.0 OS/13 Device/4 test')->version);
        self::assertSame('Default Browser', $browser->getBrowser('Example/3.0 OS/13 Device/4 test')->browser);
        self::assertSame('Default Browser', $browser->getBrowser('Example/2.0 OS/14 Device/4 test')->browser);
        self::assertSame('Default Browser', $browser->getBrowser('Example/2.0 OS/13 Device/5 test')->browser);
    }

    /** @throws Exception|RandomException|RuntimeException */
    public function testCompactCachePreservesDuplicateTemplatesAndFirstVersion(): void
    {
        $source = <<<'INI'
[GJK_Browscap_Version]
Version=124
CompactFormat=1

[DefaultProperties]
Comment="DefaultProperties"
Browser="DefaultProperties"
Version="0.0"

[Example]
Parent="DefaultProperties"
Version="#MAJORVER#.#MINORVER#"
BrowserVersions="2,1"

[Example/#MAJORVER#.#MINORVER#*]
Parent="Example"
Browser="First"
BrowserVersions="1"

[Example/#MAJORVER#.#MINORVER#*]
Parent="Example"
Browser="Second"
BrowserVersions="2"

[*]
Parent="DefaultProperties"
Browser="Default Browser"
INI;

        $cache  = new SimpleCache(new MemoryStore());
        $logger = new NullLogger();
        (new BrowscapUpdater($cache, $logger))->convertString($source);
        $browser = new Browscap($cache, $logger);

        self::assertSame('First', $browser->getBrowser('Example/1.0 test')->browser);
        self::assertSame('Second', $browser->getBrowser('Example/2.0 test')->browser);
        self::assertSame('2.0', $browser->getBrowser('Example/1.0 test')->version);
        self::assertSame('Default Browser', $browser->getBrowser('Example/3.0 test')->browser);
    }

    /** @throws Exception|RandomException|RuntimeException */
    public function testCompactCacheUsesFirstMinorForMajorOnlySection(): void
    {
        $source = <<<'INI'
[GJK_Browscap_Version]
Version=125
CompactFormat=1

[DefaultProperties]
Browser="DefaultProperties"
Version="0.0"

[Example/#MAJORVER#*]
Parent="DefaultProperties"
Browser="Example"
Version="#MAJORVER#.#MINORVER#"
BrowserVersions="1.2,1.1,2"

[*]
Parent="DefaultProperties"
Browser="Default Browser"
INI;

        $cache  = new SimpleCache(new MemoryStore());
        $logger = new NullLogger();
        (new BrowscapUpdater($cache, $logger))->convertString($source);
        $browser = new Browscap($cache, $logger);

        self::assertSame('1.2', $browser->getBrowser('Example/1 test')->version);
        self::assertSame('2.0', $browser->getBrowser('Example/2 test')->version);
        self::assertSame('Default Browser', $browser->getBrowser('Example/3 test')->browser);
    }

    /** @throws Exception|RandomException|RuntimeException */
    public function testCompactCachePreservesLetterCaseInAllowedVersion(): void
    {
        $source = <<<'INI'
[GJK_Browscap_Version]
Version=126
CompactFormat=1

[DefaultProperties]
Browser="DefaultProperties"
Version="0.0"

[Example/#MAJORVER#.#MINORVER#*]
Parent="DefaultProperties"
Browser="Example"
Version="#MAJORVER#.#MINORVER#"
BrowserVersions="1.0B"

[*]
Parent="DefaultProperties"
Browser="Default Browser"
INI;

        $cache  = new SimpleCache(new MemoryStore());
        $logger = new NullLogger();
        (new BrowscapUpdater($cache, $logger))->convertString($source);
        $browser = new Browscap($cache, $logger);

        self::assertSame('1.0B', $browser->getBrowser('example/1.0b test')->version);
    }
}
