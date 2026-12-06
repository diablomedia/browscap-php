<?php

declare(strict_types=1);

namespace BrowscapPHP\Parser\Helper;

use BrowscapPHP\Cache\BrowscapCacheInterface;
use BrowscapPHP\Data\PropertyFormatter;
use BrowscapPHP\Data\PropertyHolder;
use BrowscapPHP\Helper\QuoterInterface;
use BrowscapPHP\IniParser\CompactVersionMatcher;
use JsonException;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\InvalidArgumentException;
use UnexpectedValueException;

use function array_key_first;
use function array_keys;
use function array_values;
use function assert;
use function count;
use function explode;
use function is_array;
use function is_string;
use function json_decode;
use function md5;
use function preg_replace;
use function sprintf;
use function str_replace;
use function strtolower;

use const JSON_THROW_ON_ERROR;

/**
 * extracts the data and the data for theses pattern from the ini content, optimized for PHP 5.5+
 */
final class GetData implements GetDataInterface
{
    /**
     * The cache instance
     */
    private BrowscapCacheInterface $cache;

    /**
     * a logger instance
     */
    private LoggerInterface $logger;

    private QuoterInterface $quoter;

    private CompactVersionMatcher $matcher;

    private ?bool $compactCache = null;

    /** @var array<string, array<string, array<array{string, array<string, array<string>>, array<string, bool|string>}>>> */
    private array $templateBuckets = [];

    /** @var array<string, array<string, bool|string>> */
    private array $resolvedParts = [];

    /** @throws void */
    public function __construct(BrowscapCacheInterface $cache, LoggerInterface $logger, QuoterInterface $quoter)
    {
        $this->cache   = $cache;
        $this->logger  = $logger;
        $this->quoter  = $quoter;
        $this->matcher = new CompactVersionMatcher();
    }

    /**
     * Gets the settings for a given pattern (method calls itself to
     * get the data from the parent patterns)
     *
     * @param  array<string, bool|string> $settings
     *
     * @return array<string, bool|string>
     *
     * @throws UnexpectedValueException
     */
    public function getSettings(string $pattern, array $settings = []): array
    {
        // The pattern has been pre-quoted on generation to speed up the pattern search,
        // but for this check we need the unquoted version
        $unquotedPattern = $this->quoter->pregUnQuote($pattern);

        // Try to get settings for the pattern
        $addedSettings = $this->getIniPart($unquotedPattern);

        // set some additional data
        if (count($settings) === 0) {
            // The optimization with replaced digits get can now result in setting searches, for which we
            // won't find a result - so only add the pattern information, is settings have been found.
            //
            // If not an empty array will be returned and the calling function can easily check if a pattern
            // has been found.
            if (0 < count($addedSettings)) {
                $settings['browser_name_regex']   = '/^' . $pattern . '$/';
                $settings['browser_name_pattern'] = $unquotedPattern;
            }
        }

        // check if parent pattern set, only keep the first one
        $parentPattern = null;

        if (isset($addedSettings['Parent'])) {
            $parentPattern = $addedSettings['Parent'];

            if (isset($settings['Parent'])) {
                unset($addedSettings['Parent']);
            }
        }

        // merge settings
        $settings += $addedSettings;

        if (is_string($parentPattern)) {
            return $this->getSettings($this->quoter->pregQuote($parentPattern), $settings);
        }

        return $settings;
    }

    /**
     * Gets the relevant part (array of settings) of the ini file for a given pattern.
     *
     * @return array<string, bool|string>
     *
     * @throws void
     */
    private function getIniPart(string $pattern): array
    {
        $key = strtolower($pattern);
        if (isset($this->resolvedParts[$key])) {
            return $this->resolvedParts[$key];
        }

        $properties = [];
        if ($this->usesCompactCache()) {
            $properties = $this->getTemplateIniPart($pattern);
        }

        if ($properties === []) {
            $properties = $this->getExactIniPart($pattern);
        }

        if ($properties !== [] && $this->compactCache === true) {
            if (count($this->resolvedParts) >= 8192) {
                unset($this->resolvedParts[array_key_first($this->resolvedParts)]);
            }

            $this->resolvedParts[$key] = $properties;
        }

        return $properties;
    }

    /**
     * @return array<string, bool|string>
     *
     * @throws void
     */
    private function getTemplateIniPart(string $pattern): array
    {
        $hash   = md5((string) preg_replace('/[0-9]+/', '', strtolower($pattern)));
        $subkey = SubKey::getPatternCacheSubkey($hash);

        if (! isset($this->templateBuckets[$subkey])) {
            try {
                $entries = $this->cache->getItem('browscap.templates.' . $subkey);
            } catch (InvalidArgumentException $e) {
                $this->logger->error(new \InvalidArgumentException('an error occurred while reading compact templates', 0, $e));

                return [];
            }

            /** @var array<string, array<array{string, array<string, array<string>>, array<string, bool|string>}>> $templateEntries */
            $templateEntries                = is_array($entries) ? $entries : [];
            $this->templateBuckets[$subkey] = $templateEntries;
            if (count($this->templateBuckets) > 16) {
                unset($this->templateBuckets[array_key_first($this->templateBuckets)]);
            }
        }

        $entries = $this->templateBuckets[$subkey][$hash] ?? [];

        foreach ($entries as [$template, $versions, $properties]) {
            $replacements = $this->matcher->match($template, $versions, strtolower($pattern));
            if ($replacements === null) {
                continue;
            }

            foreach ($properties as $property => $value) {
                if (! is_string($value)) {
                    continue;
                }

                $properties[$property] = str_replace(array_keys($replacements), array_values($replacements), $value);
            }

            return $properties;
        }

        return [];
    }

    /** @throws void */
    private function usesCompactCache(): bool
    {
        if ($this->compactCache === null) {
            try {
                $this->compactCache = $this->cache->getItem('browscap.compact') === true;
            } catch (InvalidArgumentException $e) {
                $this->logger->error(new \InvalidArgumentException('an error occurred while reading the compact cache format', 0, $e));
                $this->compactCache = false;
            }
        }

        return $this->compactCache;
    }

    /**
     * @return array<string, bool|string>
     *
     * @throws void
     */
    private function getExactIniPart(string $pattern): array
    {
        $pattern     = strtolower($pattern);
        $patternhash = Pattern::getHashForParts($pattern);
        $subkey      = SubKey::getIniPartCacheSubKey($patternhash);

        $success = null;

        try {
            $file = $this->cache->getItem('browscap.iniparts.' . $subkey, true, $success);
        } catch (InvalidArgumentException $e) {
            $this->logger->error(
                new \InvalidArgumentException(
                    sprintf(
                        'an error occurred while reading inipart "browscap.iniparts.%s" from the cache',
                        $subkey,
                    ),
                    0,
                    $e,
                ),
            );

            return [];
        }

        if (! $success) {
            $this->logger->debug(
                sprintf(
                    'cache key "browscap.iniparts.%s" for pattern "%s" not found',
                    $subkey,
                    $pattern,
                ),
            );

            return [];
        }

        if (! is_array($file) || ! count($file)) {
            $this->logger->debug(
                sprintf(
                    'cache key "browscap.iniparts.%s" for pattern "%s" was empty',
                    $subkey,
                    $pattern,
                ),
            );

            return [];
        }

        $propertyFormatter = new PropertyFormatter(new PropertyHolder());
        $return            = [];

        foreach ($file as $buffer) {
            [$tmpBuffer, $patterns] = explode("\t", $buffer, 2);

            if ($tmpBuffer === $patternhash) {
                try {
                    $return = json_decode($patterns, true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException $e) {
                    $this->logger->error(
                        sprintf(
                            'data for cache key "browscap.iniparts.%s" for pattern "%s" are not valid json',
                            $subkey,
                            $pattern,
                        ),
                    );

                    return [];
                }

                assert(is_array($return));

                foreach (array_keys($return) as $property) {
                    $return[$property] = $propertyFormatter->formatPropertyValue(
                        $return[$property],
                        (string) $property,
                    );
                }

                break;
            }
        }

        return $return;
    }
}
