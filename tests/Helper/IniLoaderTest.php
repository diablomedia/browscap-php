<?php

declare(strict_types=1);

namespace BrowscapPHPTest\Helper;

use BrowscapPHP\Helper\Exception;
use BrowscapPHP\Helper\IniLoader;
use BrowscapPHP\Helper\IniLoaderInterface;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use SebastianBergmann\RecursionContext\InvalidArgumentException;

/** @covers \BrowscapPHP\Helper\IniLoader */
final class IniLoaderTest extends TestCase
{
    private IniLoader $object;

    /** @throws void */
    protected function setUp(): void
    {
        $this->object = new IniLoader();
    }

    /** @throws Exception */
    public function testSetMissingRemoteFilename(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('the filename can not be empty');
        $this->object->setRemoteFilename('');
    }

    /** @throws Exception */
    public function testGetRemoteIniUrl(): void
    {
        $this->object->setRemoteFilename(IniLoaderInterface::PHP_INI_LITE);
        self::assertSame('https://github.com/diablomedia/browscap/releases/latest/download/compact_lite_php_browscap.ini', $this->object->getRemoteIniUrl());

        $this->object->setRemoteFilename(IniLoaderInterface::PHP_INI);
        self::assertSame('https://github.com/diablomedia/browscap/releases/latest/download/compact_php_browscap.ini', $this->object->getRemoteIniUrl());

        $this->object->setRemoteFilename(IniLoaderInterface::PHP_INI_FULL);
        self::assertSame('https://github.com/diablomedia/browscap/releases/latest/download/compact_full_php_browscap.ini', $this->object->getRemoteIniUrl());
    }

    /** @throws ExpectationFailedException */
    public function testDefaultDownloadsCompactStandardFile(): void
    {
        self::assertSame(
            'https://github.com/diablomedia/browscap/releases/latest/download/compact_php_browscap.ini',
            $this->object->getRemoteIniUrl(),
        );
    }

    /** @throws Exception */
    public function testExplicitLegacyAssetIsAvailable(): void
    {
        $this->object->setRemoteFilename('php_browscap.ini');
        self::assertSame(
            'https://github.com/diablomedia/browscap/releases/latest/download/php_browscap.ini',
            $this->object->getRemoteIniUrl(),
        );
    }

    /** @throws ExpectationFailedException */
    public function testRemoteVersionUrlUsesReleaseAsset(): void
    {
        self::assertSame(
            'https://github.com/diablomedia/browscap/releases/latest/download/version-number',
            $this->object->getRemoteVersionUrl(),
        );
    }

    /**
     * @throws InvalidArgumentException
     * @throws \PHPUnit\Framework\Exception
     */
    public function testGetRemoteVerUrl(): void
    {
        self::assertSame('https://github.com/diablomedia/browscap/releases/latest/download/version', $this->object->getRemoteTimeUrl());
    }
}
