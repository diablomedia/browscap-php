<?php

declare(strict_types=1);

namespace BrowscapPHP\Parser\Helper;

use BrowscapPHP\Cache\BrowscapCacheInterface;
use Generator;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\InvalidArgumentException;

use function count;
use function explode;
use function implode;
use function is_array;
use function sprintf;
use function str_contains;
use function str_repeat;
use function strlen;
use function strtolower;
use function trim;

/**
 * extracts the pattern and the data for theses pattern from the ini content, optimized for PHP 5.5+
 */
class GetPattern implements GetPatternInterface
{
    /**
     * The cache instance
     */
    private BrowscapCacheInterface $cache;

    /**
     * a logger instance
     */
    private LoggerInterface $logger;

    /** @var array<string, array<string>> */
    private array $buckets = [];

    /** @var array<string, array<string, list<array{length: int, patterns: list<string>, anchors: list<string>}>>> */
    private array $anchoredBuckets = [];

    private ?bool $compactCache = null;

    /** @throws void */
    public function __construct(BrowscapCacheInterface $cache, LoggerInterface $logger, private bool $useAnchoredPatterns = true)
    {
        $this->cache  = $cache;
        $this->logger = $logger;
    }

    /**
     * Gets some possible patterns that have to be matched against the user agent. With the given
     * user agent string, we can optimize the search for potential patterns:
     * - We check the first characters of the user agent (or better: a hash, generated from it)
     * - We compare the length of the pattern with the length of the user agent
     *   (the pattern cannot be longer than the user agent!)
     *
     * @return Generator|string[]
     *
     * @throws void
     */
    public function getPatterns(string $userAgent): Generator
    {
        $starts         = Pattern::getHashForPattern($userAgent, true);
        $length         = strlen($userAgent);
        $anchored       = $this->usesCompactCache();
        $lowerUserAgent = $anchored ? strtolower($userAgent) : '';
        $matchedAnchors = [];

        // add special key to fall back to the default browser
        $starts[] = str_repeat('z', 32);

        // get patterns, first for the given browser and if that is not found,
        // for the default browser (with a special key)
        foreach ($starts as $tmpStart) {
            $file      = [];
            $tmpSubkey = SubKey::getPatternCacheSubkey($tmpStart);
            if (! $anchored || ! isset($this->anchoredBuckets[$tmpSubkey])) {
                if (isset($this->buckets[$tmpSubkey])) {
                    $file = $this->buckets[$tmpSubkey];
                } else {
                    $success = null;

                    try {
                        $file = $this->cache->getItem('browscap.patterns.' . $tmpSubkey, true, $success);
                    } catch (InvalidArgumentException $e) {
                        $this->logger->error(
                            new \InvalidArgumentException(
                                sprintf(
                                    'an error occurred while reading pattern "browscap.patterns.%s" from the cache',
                                    $tmpSubkey,
                                ),
                                0,
                                $e,
                            ),
                        );

                        continue;
                    }

                    if (! $success) {
                        $this->logger->debug(
                            sprintf(
                                'cache key "browscap.patterns.%s" for useragent "%s" not found',
                                $tmpSubkey,
                                $userAgent,
                            ),
                        );

                        continue;
                    }

                    if (! is_array($file) || ! count($file)) {
                        $this->logger->debug(
                            sprintf(
                                'cache key "browscap.patterns.%s" for useragent "%s" was empty',
                                $tmpSubkey,
                                $userAgent,
                            ),
                        );

                        continue;
                    }

                    if (! $anchored) {
                        $this->buckets[$tmpSubkey] = $file;
                    }
                }

                if ($anchored) {
                    $this->anchoredBuckets[$tmpSubkey] = $this->indexAnchors($file);

                    $file = [];
                }
            }

            if ($anchored) {
                foreach ($this->anchoredBuckets[$tmpSubkey][$tmpStart] ?? [] as $group) {
                    if ($group['length'] > $length) {
                        continue;
                    }

                    $candidates = [];
                    foreach ($group['patterns'] as $index => $pattern) {
                        $anchor = $group['anchors'][$index];
                        if ($anchor !== '' && ! ($matchedAnchors[$anchor] ??= str_contains($lowerUserAgent, $anchor))) {
                            continue;
                        }

                        $candidates[] = $pattern;
                    }

                    if ($candidates === []) {
                        continue;
                    }

                    yield implode("\t", $candidates);
                }

                continue;
            }

            $found = false;

            foreach ($file as $buffer) {
                [$tmpBuffer, $len, $patterns] = explode("\t", $buffer, 3);

                if ($tmpBuffer === $tmpStart) {
                    if ($len <= $length) {
                        yield trim($patterns);
                    }

                    $found = true;
                } elseif ($found === true) {
                    break;
                }
            }
        }

        yield '';
    }

    private function usesCompactCache(): bool
    {
        if (! $this->useAnchoredPatterns) {
            return false;
        }

        if ($this->compactCache === null) {
            try {
                $this->compactCache = $this->cache->getItem('browscap.compact') === true;
            } catch (InvalidArgumentException $e) {
                $this->compactCache = false;
            }
        }

        return $this->compactCache;
    }

    /**
     * @param array<string> $file
     *
     * @return array<string, list<array{length: int, patterns: list<string>, anchors: list<string>}>>
     */
    private function indexAnchors(array $file): array
    {
        $frequency = [];
        foreach ($file as $buffer) {
            [, , $joined] = explode("\t", $buffer, 3);
            foreach (explode("\t", trim($joined)) as $pattern) {
                foreach (LiteralAnchor::fragments($pattern) as $fragment) {
                    $frequency[$fragment] = ($frequency[$fragment] ?? 0) + 1;
                }
            }
        }

        $indexed = [];
        foreach ($file as $buffer) {
            [$hash, $length, $joined] = explode("\t", $buffer, 3);
            $patterns                 = explode("\t", trim($joined));
            $anchors                  = [];
            foreach ($patterns as $pattern) {
                $best = '';
                foreach (LiteralAnchor::fragments($pattern) as $fragment) {
                    if (
                        $best !== '' && $frequency[$fragment] >= $frequency[$best]
                        && ($frequency[$fragment] !== $frequency[$best] || strlen($fragment) <= strlen($best))
                    ) {
                        continue;
                    }

                    $best = $fragment;
                }

                $anchors[] = $best;
            }

            $indexed[$hash][] = ['length' => (int) $length, 'patterns' => $patterns, 'anchors' => $anchors];
        }

        return $indexed;
    }
}
