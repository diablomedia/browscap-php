<?php

declare(strict_types=1);

namespace BrowscapPHP\Helper;

use BrowscapPHP\Cache\BrowscapCacheInterface;
use BrowscapPHP\Exception\ErrorReadingFileException;
use BrowscapPHP\Exception\FileNotFoundException;
use BrowscapPHP\IniParser\CompactDeviceRules;
use BrowscapPHP\IniParser\CompactIniCacheBuilder;
use BrowscapPHP\IniParser\CompactIniPatternReducer;
use BrowscapPHP\IniParser\CompactSharedParsingRules;
use BrowscapPHP\IniParser\IniParser;
use OutOfRangeException;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\InvalidArgumentException;
use UnexpectedValueException;

use function file_get_contents;
use function is_string;
use function preg_match;
use function sprintf;

/**
 * patternHelper to convert the ini data, parses the data and stores them into the cache
 */
final class Converter implements ConverterInterface
{
    /**
     * The key to search for in the INI file to find the browscap settings
     */
    // phpcs:ignore SlevomatCodingStandard.TypeHints.ClassConstantTypeHint.MissingNativeTypeHint
    private const BROWSCAP_VERSION_KEY = 'GJK_Browscap_Version';

    private LoggerInterface $logger;

    /**
     * The cache instance
     */
    private BrowscapCacheInterface $cache;

    /**
     * a filesystem patternHelper instance
     */
    private Filesystem $filessystem;

    /**
     * version of the ini file
     */
    private int $iniVersion = 0;

    /** @throws void */
    public function __construct(LoggerInterface $logger, BrowscapCacheInterface $cache)
    {
        $this->logger      = $logger;
        $this->cache       = $cache;
        $this->filessystem = new Filesystem();
    }

    /**
     * Sets a filesystem instance
     *
     * @throws void
     */
    public function setFilesystem(Filesystem $file): void
    {
        $this->filessystem = $file;
    }

    /**
     * converts a file
     *
     * @throws FileNotFoundException
     * @throws ErrorReadingFileException
     * @throws UnexpectedValueException
     * @throws OutOfRangeException
     */
    public function convertFile(string $iniFile): void
    {
        if (! $this->filessystem->exists($iniFile)) {
            throw FileNotFoundException::fileNotFound($iniFile);
        }

        $this->logger->info('start reading file');

        $iniString = file_get_contents($iniFile);

        $this->logger->info('finished reading file');

        if (! is_string($iniString)) {
            throw new ErrorReadingFileException(sprintf('could not read file %s', $iniFile));
        }

        $this->convertString($iniString);
    }

    /**
     * converts the string content
     *
     * @throws UnexpectedValueException
     * @throws OutOfRangeException
     */
    public function convertString(string $iniString): void
    {
        $compact            = (bool) preg_match('/^CompactFormat=1\s*$/m', $iniString);
        $deviceRules        = [];
        $sharedParsingRules = [];
        if ($compact) {
            [$iniString, $deviceRules]        = (new CompactDeviceRules())->extract($iniString);
            [$iniString, $sharedParsingRules] = (new CompactSharedParsingRules())->extract($iniString);
        }

        if ($compact) {
            $this->writeCacheItem('browscap.device-rules', $deviceRules);
            $this->writeCacheItem('browscap.shared-parsing-rules', $sharedParsingRules);
        }

        $patterns  = $compact ? (new CompactIniPatternReducer())->reduce($iniString) : $iniString;
        $iniParser = new IniParser();

        $this->logger->info('start creating patterns from the ini data');

        foreach ($iniParser->createPatterns($patterns) as $subkey => $content) {
            if ($subkey === '') {
                continue;
            }

            $this->writeCacheItem('browscap.patterns.' . $subkey, $content);
        }

        $this->logger->info('finished creating patterns from the ini data');

        unset($patterns);

        $templateIndex = [];
        $dataSource    = $iniString;
        if ($compact) {
            [$dataSource, $templateIndex] = (new CompactIniCacheBuilder())->prepare($iniString);
        }

        $this->logger->info('start creating data from the ini data');

        foreach ($iniParser->createIniParts($dataSource) as $subkey => $content) {
            if ($subkey === '') {
                continue;
            }

            $this->writeCacheItem('browscap.iniparts.' . $subkey, $content);
        }

        foreach ($templateIndex as $subkey => $entries) {
            $this->writeCacheItem('browscap.templates.' . $subkey, $entries);
        }

        if ($compact) {
            $this->writeCacheItem('browscap.compact', true);
        }

        $this->writeCacheItem('browscap.releaseDate', $this->getIniReleaseDate($iniString), false);
        $this->writeCacheItem('browscap.type', $this->getIniType($iniString), false);

        $this->logger->info('finished creating data from the ini data');
    }

    /** @throws UnexpectedValueException */
    private function writeCacheItem(string $key, mixed $value, bool $withVersion = true): void
    {
        try {
            if ($this->cache->setItem($key, $value, $withVersion)) {
                return;
            }
        } catch (InvalidArgumentException $e) {
            throw new UnexpectedValueException('Could not write ' . $key . ' to the browscap cache', 0, $e);
        }

        throw new UnexpectedValueException('Could not write ' . $key . ' to the browscap cache');
    }

    /**
     * Parses the ini data to get the version of loaded ini file
     *
     * @param string $iniString The loaded ini data
     *
     * @throws void
     */
    public function getIniVersion(string $iniString): int
    {
        $quoterHelper = new Quoter();
        $key          = $quoterHelper->pregQuote(self::BROWSCAP_VERSION_KEY);

        if (preg_match('/\.*\[' . $key . '\][^\[]*Version=(\d+)\D.*/', $iniString, $matches)) {
            if (isset($matches[1])) {
                $this->iniVersion = (int) $matches[1];
            }
        }

        return $this->iniVersion;
    }

    /**
     * sets the version
     *
     * @throws void
     */
    public function setVersion(int $version): void
    {
        $this->iniVersion = $version;
    }

    /**
     * stores the version of the ini file into cache
     *
     * @throws void
     */
    public function storeVersion(): void
    {
        try {
            $this->cache->setItem('browscap.version', $this->iniVersion, false);
        } catch (InvalidArgumentException $e) {
            $this->logger->error(new \InvalidArgumentException('an error occurred while writing the data version into the cache', 0, $e));
        }
    }

    /**
     * Parses the ini data to get the releaseDate of loaded ini file
     *
     * @param string $iniString The loaded ini data
     *
     * @throws void
     */
    private function getIniReleaseDate(string $iniString): ?string
    {
        if (preg_match('/Released=(.*)/', $iniString, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Parses the ini data to get the releaseDate of loaded ini file
     *
     * @param string $iniString The loaded ini data
     *
     * @throws void
     */
    private function getIniType(string $iniString): ?string
    {
        if (preg_match('/Type=(.*)/', $iniString, $matches)) {
            return $matches[1];
        }

        return null;
    }
}
