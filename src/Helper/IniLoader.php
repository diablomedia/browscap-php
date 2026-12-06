<?php

declare(strict_types=1);

namespace BrowscapPHP\Helper;

use function rawurlencode;
use function str_replace;

/**
 * class to load the browscap.ini
 */
final class IniLoader implements IniLoaderInterface
{
    /**
     * The location from which to download the INI file, with %q representing the asset filename.
     */
    private const REMOTE_INI_URI = 'https://github.com/diablomedia/browscap/releases/latest/download/%q';

    /**
     * The location to use to check out if a new version of the browscap.ini file is available.
     */
    private const REMOTE_TIME_URI = 'https://github.com/diablomedia/browscap/releases/latest/download/version';

    private const REMOTE_VERSION_URI = 'https://github.com/diablomedia/browscap/releases/latest/download/version-number';

    private string $remoteFilename = IniLoaderInterface::PHP_INI;

    /**
     * sets the name of the local ini file
     *
     * @param string $name the file name
     *
     * @throws Exception
     */
    public function setRemoteFilename(string $name): void
    {
        if (empty($name)) {
            throw new Exception(
                'the filename can not be empty',
                Exception::INI_FILE_MISSING,
            );
        }

        $this->remoteFilename = $name;
    }

    /**
     * returns the of the remote location for updating the ini file
     *
     * @throws void
     */
    public function getRemoteIniUrl(): string
    {
        $filename = match ($this->remoteFilename) {
            IniLoaderInterface::PHP_INI => 'compact_php_browscap.ini',
            IniLoaderInterface::PHP_INI_FULL => 'compact_full_php_browscap.ini',
            IniLoaderInterface::PHP_INI_LITE => 'compact_lite_php_browscap.ini',
            default => $this->remoteFilename,
        };

        return str_replace('%q', rawurlencode($filename), self::REMOTE_INI_URI);
    }

    /**
     * returns the of the remote location for checking the version of the ini file
     *
     * @throws void
     */
    public function getRemoteTimeUrl(): string
    {
        return self::REMOTE_TIME_URI;
    }

    /**
     * returns the of the remote location for checking the version of the ini file
     *
     * @throws void
     */
    public function getRemoteVersionUrl(): string
    {
        return self::REMOTE_VERSION_URI;
    }
}
