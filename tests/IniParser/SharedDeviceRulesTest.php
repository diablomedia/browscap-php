<?php

declare(strict_types=1);

namespace BrowscapPHPTest\IniParser;

use BrowscapPHP\Browscap;
use BrowscapPHP\BrowscapUpdater;
use BrowscapPHP\Cache\BrowscapCache;
use BrowscapPHP\Exception;
use BrowscapPHP\Parser\Helper\SharedDeviceMatcher;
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
use function strtolower;

use const JSON_THROW_ON_ERROR;

final class SharedDeviceRulesTest extends TestCase
{
    /** @throws InvalidArgumentException */
    public function testIosModelCodesAndNamesUseAllowedReleases(): void
    {
        $cache = new BrowscapCache(new SimpleCache(new MemoryStore()), new NullLogger());
        $cache->setItem('browscap.device-rules', [
            ['match' => 'iPhone14,5', 'source' => 'code', 'platform' => 'iOS', 'versions' => ['16.4', '18.7', '26.3'], 'properties' => ['Device_Name' => 'iPhone 13']],
            ['match' => 'iPhone 13 Mini', 'source' => 'name', 'platform' => 'iOS', 'versions' => ['16.4'], 'properties' => ['Device_Name' => 'iPhone 13 Mini']],
        ]);
        $matcher = new SharedDeviceMatcher($cache);
        $ios     = ['Platform' => 'iOS', 'Platform_Version' => '16.4', 'Device_Name' => 'iPhone'];

        self::assertSame('iPhone 13', $matcher->apply('Mozilla/5.0 (iPhone; CPU iPhone OS 16_4) Mobile/15E148 [FBDV/iPhone14,5;FBMD/iPhone;]', $ios)['Device_Name']);
        self::assertSame('iPhone 13', $matcher->apply('Mozilla/5.0 (iPhone; CPU iPhone OS 16_4) Mobile/iPhone14,5', $ios)['Device_Name']);
        self::assertSame('iPhone 13 Mini', $matcher->apply('Mozilla/5.0 (iPhone 13 Mini; CPU iPhone OS 16_4) Mobile FBAN/FBIOS', $ios)['Device_Name']);
        self::assertSame('iPhone', $matcher->apply('Mozilla/5.0 (iPhone; CPU iPhone OS 19_0) Mobile/iPhone14,5', ['Platform' => 'iOS', 'Platform_Version' => 'unknown', 'Device_Name' => 'iPhone'])['Device_Name']);
        self::assertSame('iPhone', $matcher->apply('Mozilla/5.0 (iPhone; CPU iPhone OS 16_4) Mobile/iPhone14,5', ['Platform' => 'Android', 'Platform_Version' => '16.0', 'Device_Name' => 'iPhone'])['Device_Name']);
    }

    /** @throws InvalidArgumentException */
    public function testAdditionalIosModelCodesAcrossAppFormats(): void
    {
        $models = [
            ['iPhone11,8', 'iPhone XR', '18.7', 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_7) Mobile/15E148 [FBDV/iPhone11,8;]'],
            ['iPhone15,3', 'iPhone 14 Pro Max', '26.4', 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_4) Mobile/15E148 [FBDV/iPhone15,3;]'],
            ['iPhone17,1', 'iPhone 16 Pro', '26.5', 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_5) Instagram (iPhone17,1; iOS 26_5)'],
            ['iPhone17,4', 'iPhone 16 Plus', '26.4', 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_4) Mobile/15E148 [FBDV/iPhone17,4;]'],
            ['iPhone18,1', 'iPhone 17 Pro', '26.5', 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_5) Instagram (iPhone18,1; iOS 26_5)'],
            ['iPhone18,3', 'iPhone 17', '26.6', 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_6) Mobile/15E148 [FBDV/iPhone18,3;]'],
        ];
        $cache  = new BrowscapCache(new SimpleCache(new MemoryStore()), new NullLogger());
        $rules  = [];
        foreach ($models as [$code, $name]) {
            $rules[] = ['match' => $code, 'source' => 'code', 'platform' => 'iOS', 'versions' => ['18.7', '26.4', '26.5', '26.6'], 'properties' => ['Device_Name' => $name]];
        }

        $rules[] = ['match' => 'iPhone 17 Pro', 'source' => 'name', 'platform' => 'iOS', 'versions' => ['26.5'], 'properties' => ['Device_Name' => 'iPhone 17 Pro']];
        $cache->setItem('browscap.device-rules', $rules);
        $matcher = new SharedDeviceMatcher($cache);

        foreach ($models as [, $name, $release, $agent]) {
            self::assertSame($name, $matcher->apply($agent, ['Platform' => 'iOS', 'Platform_Version' => $release, 'Device_Name' => 'iPhone'])['Device_Name']);
        }

        self::assertSame('iPhone 17 Pro', $matcher->apply('Mozilla/5.0 (iPhone 17 Pro; CPU iPhone OS 26_5) Mobile FBAN/FBIOS', ['Platform' => 'iOS', 'Platform_Version' => '26.5', 'Device_Name' => 'iPhone'])['Device_Name']);
        self::assertSame('iPhone', $matcher->apply('Mozilla/5.0 (iPhone; CPU iPhone OS 26_5) Mobile/15E148 [FBDV/iPhone18,3;]', ['Platform' => 'iOS', 'Platform_Version' => '19.0', 'Device_Name' => 'iPhone'])['Device_Name']);
        self::assertSame('iPhone', $matcher->apply('Mozilla/5.0 (Linux; Android 16; iPhone18,3) Mobile/15E148', ['Platform' => 'Android', 'Platform_Version' => '16.0', 'Device_Name' => 'iPhone'])['Device_Name']);
    }

    /** @throws InvalidArgumentException */
    public function testBareFacebookAndroidModelCodeRequiresTheDeclaredRelease(): void
    {
        $cache = new BrowscapCache(new SimpleCache(new MemoryStore()), new NullLogger());
        $cache->setItem('browscap.device-rules', [
            ['match' => 'SM-S721U1', 'source' => 'code', 'platform' => 'Android', 'versions' => ['17.0'], 'properties' => ['Device_Name' => 'Galaxy S24 FE']],
        ]);
        $matcher  = new SharedDeviceMatcher($cache);
        $settings = ['Platform' => 'Android', 'Platform_Version' => '17.0', 'Device_Name' => 'general Mobile Phone'];
        $agent    = '[FBAN/FB4A;FBAV/586.0.0.52.53;FBBV/1106981668;FBDM/{density=2.8125,width=1080,height=2340};FBLC/en_US;FBRV/1111653687;FBCR/Verizon ;FBMF/samsung;FBBD/samsung;FBPN/com.facebook.katana;FBDV/SM-S721U1;FBSV/17;FBOP/1;FBCA/arm64-v8a:;]';

        self::assertSame('Galaxy S24 FE', $matcher->apply($agent, $settings)['Device_Name']);
        self::assertSame('Galaxy S24 FE', $matcher->apply(strtolower($agent), $settings)['Device_Name']);
        self::assertSame('general Mobile Phone', $matcher->apply($agent, ['Platform' => 'Android', 'Platform_Version' => '16.0', 'Device_Name' => 'general Mobile Phone'])['Device_Name']);
        self::assertSame('general Mobile Phone', $matcher->apply('[FBAN/FB4A;FBAV/586.0;FBDV/SM-S721U1;FBSV/16;]', $settings)['Device_Name']);
        self::assertSame('general Mobile Phone', $matcher->apply('[FBAN/FBIOS;FBAV/586.0;FBDV/SM-S721U1;FBSV/17;]', $settings)['Device_Name']);
    }

    /** @throws InvalidArgumentException */
    public function testMayModelsAreRestrictedToTheirPlatformAndRelease(): void
    {
        $cache = new BrowscapCache(new SimpleCache(new MemoryStore()), new NullLogger());
        $cache->setItem('browscap.device-rules', [
            ['match' => 'Moto G (4)', 'platform' => 'Android', 'versions' => ['6.0'], 'properties' => ['Device_Name' => 'Moto G4']],
            ['match' => 'SM-X210', 'platform' => 'Android', 'versions' => ['16.0'], 'properties' => ['Device_Name' => 'Galaxy Tab A9+', 'Device_Type' => 'Tablet']],
            ['match' => 'T435D', 'prefixes' => ['TCL'], 'platform' => 'KaiOS', 'versions' => ['3.1'], 'properties' => ['Device_Name' => 'Flip 3']],
        ]);
        $matcher = new SharedDeviceMatcher($cache);

        $android = ['Platform' => 'Android', 'Device_Name' => 'general Mobile Phone'];
        $kaios   = ['Platform' => 'KaiOS', 'Device_Name' => 'general Mobile Phone'];

        self::assertSame('Moto G4', $matcher->apply('Mozilla/5.0 (Linux; Android 6.0.1; Moto G (4)) Chrome/104', $android)['Device_Name']);
        self::assertSame('general Mobile Phone', $matcher->apply('Mozilla/5.0 (Linux; Android 7.0; Moto G (4)) Chrome/104', $android)['Device_Name']);
        self::assertSame('Tablet', $matcher->apply('Mozilla/5.0 (Linux; Android 16; SM-X210 Build/ABC; wv) Chrome/147', $android)['Device_Type']);
        self::assertSame('Flip 3', $matcher->apply('Mozilla/5.0 (Mobile; TCL T435D; rv:84.0) Firefox/84.0 KAIOS/3.1', $kaios)['Device_Name']);
        self::assertSame('general Mobile Phone', $matcher->apply('Mozilla/5.0 (Mobile; TCL T435D; rv:84.0) Firefox/84.0 KAIOS/3.0', $kaios)['Device_Name']);
        self::assertSame('general Mobile Phone', $matcher->apply('Mozilla/5.0 (Mobile; TCL T435D; rv:84.0) Firefox/84.0 KAIOS/3.1', $android)['Device_Name']);
    }

    /** @throws Exception|JsonException|RandomException|RuntimeException */
    public function testDeviceCanBeSharedAcrossBrowsersOnAnAllowedPlatform(): void
    {
        $rule            = [
            'match' => 'SM-A202*',
            'platform' => 'Android',
            'versions' => ['11.0'],
            'properties' => [
                'Device_Name' => 'Galaxy A20e',
                'Device_Code_Name' => 'SM-A202',
                'Device_Maker' => 'Samsung',
            ],
        ];
        $encoded         = base64_encode(json_encode($rule, JSON_THROW_ON_ERROR));
        $prefixedRule    = [
            'match' => 'SM-G960F*',
            'prefixes' => ['SAMSUNG'],
            'platform' => 'Android',
            'versions' => ['8.0'],
            'properties' => ['Device_Name' => 'Galaxy S9'],
        ];
        $encodedPrefixed = base64_encode(json_encode($prefixedRule, JSON_THROW_ON_ERROR));
        $redmiRule       = [
            'match' => 'Redmi Note 4',
            'platform' => 'Android',
            'versions' => ['7.1'],
            'properties' => ['Device_Name' => 'Redmi Note 4'],
        ];
        $encodedRedmi    = base64_encode(json_encode($redmiRule, JSON_THROW_ON_ERROR));
        $source          = <<<'INI'
[GJK_Browscap_Version]
Version=1
CompactFormat=1

[DefaultProperties]
Comment="DefaultProperties"
Browser="DefaultProperties"
Version="0.0"

[Chrome Android]
Parent="DefaultProperties"
Comment="Chrome Android"
Browser="Chrome"
Platform="Android"
Device_Name="general Mobile Phone"

[Samsung Android]
Parent="DefaultProperties"
Comment="Samsung Android"
Browser="Samsung Browser"
Platform="Android"
Device_Name="general Mobile Phone"

[Chrome iOS]
Parent="DefaultProperties"
Comment="Chrome iOS"
Browser="Chrome"
Platform="iOS"
Device_Name="iPhone"

[Mozilla/5.0 (*Android 11;*) Chrome/*]
Parent="Chrome Android"

[Mozilla/5.0 (*Android 12;*) Chrome/*]
Parent="Chrome Android"

[Mozilla/5.0 (*Android 8.0.0;*) Chrome/*]
Parent="Chrome Android"

[Mozilla/5.0 (*Android 8.0.0##*) Chrome/*]
Parent="Chrome Android"

[Mozilla/5.0 (*Android 11;*) SamsungBrowser/*]
Parent="Samsung Android"

[Mozilla/5.0 (*Android 7.1;*) SamsungBrowser/*]
Parent="Samsung Android"

[Mozilla/5.0 (*iPhone*) CriOS/*]
Parent="Chrome iOS"

[*]
Parent="DefaultProperties"
Comment="Default Browser"
Browser="Default Browser"

[__DeviceRule_0]
Rule="ENCODED"

[__DeviceRule_1]
Rule="ENCODED_PREFIXED"

[__DeviceRule_2]
Rule="ENCODED_REDMI"
INI;
        $source          = str_replace(['ENCODED_PREFIXED', 'ENCODED_REDMI', 'ENCODED'], [$encodedPrefixed, $encodedRedmi, $encoded], $source);
        $cache           = new SimpleCache(new MemoryStore());
        $logger          = new NullLogger();
        (new BrowscapUpdater($cache, $logger))->convertString($source);
        $browser = new Browscap($cache, $logger);

        $chrome        = $browser->getBrowser('Mozilla/5.0 (Linux; Android 11; SM-A202F) Chrome/120');
        $samsung       = $browser->getBrowser('Mozilla/5.0 (Linux; Android 11; SM-A202F) SamsungBrowser/19');
        $newer         = $browser->getBrowser('Mozilla/5.0 (Linux; Android 12; SM-A202F) Chrome/120');
        $ios           = $browser->getBrowser('Mozilla/5.0 (iPhone; SM-A202F) CriOS/120');
        $prefixed      = $browser->getBrowser('Mozilla/5.0 (Linux; Android 8.0.0; SAMSUNG SM-G960F Build/R16NW) Chrome/64');
        $hyphenated    = $browser->getBrowser('Mozilla/5.0 (Linux; Android 8.0.0; SAMSUNG-SM-G960F Build/R16NW) Chrome/64');
        $doublePrefix  = $browser->getBrowser('Mozilla/5.0 (Linux; Android 8.0.0; SAMSUNG SAMSUNG-SM-G960F Build/R16NW) Chrome/64');
        $localePrefix  = $browser->getBrowser('Mozilla/5.0 (Linux; Android 8.0.0; en-us SM-G960F Build/R16NW) Chrome/64');
        $hashDelimited = $browser->getBrowser('Mozilla/5.0 (Linux## U## Android 8.0.0## SM-G960F Build/R16NW) Chrome/64');
        $redmi         = $browser->getBrowser('Mozilla/5.0 (Linux; Android 7.1; Redmi Note 4 Build/NMF26F) SamsungBrowser/19');
        $redmiVariant  = $browser->getBrowser('Mozilla/5.0 (Linux; Android 7.1; Redmi Note 4X Build/NMF26F) SamsungBrowser/19');

        self::assertSame('Galaxy A20e', $chrome->device_name);
        self::assertSame('Galaxy A20e', $samsung->device_name);
        self::assertSame('general Mobile Phone', $newer->device_name);
        self::assertSame('iPhone', $ios->device_name);
        self::assertSame('Galaxy S9', $prefixed->device_name);
        self::assertSame('Galaxy S9', $hyphenated->device_name);
        self::assertSame('Galaxy S9', $doublePrefix->device_name);
        self::assertSame('Galaxy S9', $localePrefix->device_name);
        self::assertSame('Galaxy S9', $hashDelimited->device_name);
        self::assertSame('Redmi Note 4', $redmi->device_name);
        self::assertSame('general Mobile Phone', $redmiVariant->device_name);
        self::assertSame('Default Browser', $browser->getBrowser('__DeviceRule_0')->browser);
    }
}
