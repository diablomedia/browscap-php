<?php

declare(strict_types=1);

namespace BrowscapPHPTest\Parser\Helper;

use BrowscapPHP\Helper\Quoter;
use BrowscapPHP\Parser\Helper\LiteralAnchor;
use PHPUnit\Framework\TestCase;

use function preg_match;
use function str_contains;
use function strtolower;

final class LiteralAnchorTest extends TestCase
{
    public function testExtractedFragmentsAreRequiredByMatchingUserAgent(): void
    {
        $glob  = 'Mozilla/5.0 (*Android ?3*Chrome/12?.0*';
        $agent = 'Mozilla/5.0 (Linux; Android 13; Pixel) AppleWebKit/537.36 Chrome/123.0 Safari/537.36';
        $regex = (new Quoter())->pregQuote(strtolower($glob));

        self::assertSame(1, preg_match('/^' . $regex . '$/i', $agent));
        foreach (LiteralAnchor::fragments($regex) as $fragment) {
            self::assertTrue(str_contains(strtolower($agent), $fragment), $fragment);
        }
    }
}
