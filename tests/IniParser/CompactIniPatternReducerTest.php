<?php

declare(strict_types=1);

namespace BrowscapPHPTest\IniParser;

use BrowscapPHP\IniParser\CompactIniExpander;
use BrowscapPHP\IniParser\CompactIniPatternReducer;
use BrowscapPHP\IniParser\IniParser;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

use function iterator_to_array;
use function substr_count;

final class CompactIniPatternReducerTest extends TestCase
{
    /** @throws UnexpectedValueException */
    public function testVersionShapesProduceTheSamePatternCacheAsFullExpansion(): void
    {
        $source = <<<'INI'
[GJK_Browscap_Version]
CompactFormat=1

[Chrome/#MAJORVER#.#MINORVER# OS/#PLATFORMVER# Device/#DEVICEVER#*]
BrowserVersions="99,100,101,102,102.1,102.2"
PlatformVersions="11,12,13,13.1"
DeviceVersions="1,2,10,11"

[A/#MAJORVER#*]
BrowserVersions="1,2,10,11"

[Exact #PLATFORMMAJORVER#.#PLATFORMMINORVER#]
Comment="Exact platform"
PlatformVersions="18.5,18.6,19.5"

[Bot/#MAJORVER#.#MINORVER#*]
BrowserVersions="1.0A,1.0B,1.1B"
INI;

        $expanded = (new CompactIniExpander())->expand($source);
        $reduced  = (new CompactIniPatternReducer())->reduce($source);
        $parser   = new IniParser();

        self::assertLessThan(substr_count($expanded, "\n["), substr_count($reduced, "\n["));
        self::assertSame(
            iterator_to_array($parser->createPatterns($expanded)),
            iterator_to_array($parser->createPatterns($reduced)),
        );
    }
}
