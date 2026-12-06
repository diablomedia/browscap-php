<?php

declare(strict_types=1);

namespace BrowscapPHP\Parser\Helper;

use BrowscapPHP\Cache\BrowscapCacheInterface;
use Psr\SimpleCache\InvalidArgumentException;

use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function preg_match;
use function preg_quote;
use function preg_split;
use function rtrim;
use function str_ends_with;
use function stripos;
use function strlen;
use function strtolower;
use function substr;

/** Applies an allowlisted device after the browser and platform have matched. */
final class SharedDeviceMatcher
{
    /** @var array<string, array<string, array<int, array{pattern: string, properties: array<string, bool|string>, versions?: array<int, string>}>>>|null */
    private ?array $patternsByPlatform = null;

    public function __construct(private BrowscapCacheInterface $cache)
    {
    }

    /**
     * @param array<string, bool|string> $settings
     *
     * @return array<string, bool|string>
     */
    public function apply(string $userAgent, array $settings): array
    {
        if ($this->patternsByPlatform === null) {
            $this->loadRules();
        }

        $platform = $settings['Platform'] ?? null;
        if (! is_string($platform) || $platform === 'unknown') {
            return $settings;
        }

        $rules          = $this->patternsByPlatform[strtolower($platform)] ?? [];
        $segmentPattern = $platform === 'KaiOS'
            ? '/\([^)]*Mobile;[^)]*\)/i'
            : '/\([^)]*Android\s+[0-9][^)]*\)/i';
        if ($rules === []) {
            return $settings;
        }

        if ($platform === 'iOS' || ($platform === 'Android' && stripos($userAgent, '[FBAN/FB4A;') === 0)) {
            $osSegment = [$userAgent];
        } elseif (! preg_match($segmentPattern, $userAgent, $osSegment)) {
            return $settings;
        }

        $tokens = preg_split('/[\s;()\/#]+/', strtolower($osSegment[0]));
        if ($tokens === false) {
            return $settings;
        }

        foreach ($tokens as $token) {
            for ($length = strlen($token); $length >= 4; --$length) {
                foreach ($rules[substr($token, 0, $length)] ?? [] as $rule) {
                    if (isset($rule['versions']) && ! in_array($settings['Platform_Version'] ?? null, $rule['versions'], true)) {
                        continue;
                    }

                    if (! preg_match($rule['pattern'], $userAgent)) {
                        continue;
                    }

                    foreach ($rule['properties'] as $name => $value) {
                        $settings[$name] = $value;
                    }

                    return $settings;
                }
            }
        }

        return $settings;
    }

    /** @throws void */
    private function loadRules(): void
    {
        try {
            $cached = $this->cache->getItem('browscap.device-rules', true);
        } catch (InvalidArgumentException $e) {
            $cached = [];
        }

        /** @var array<int, array{match: string, platform: string, versions: array<int, string>, properties: array<string, bool|string>, prefixes?: array<int, string>, source?: string}> $rules */
        $rules                    = is_array($cached) ? $cached : [];
        $this->patternsByPlatform = [];
        foreach ($rules as $rule) {
            $literalModel = rtrim($rule['match'], '*');
            $firstToken   = strtolower(explode(' ', $literalModel)[0]);
            $model        = preg_quote($literalModel, '/');
            if ($rule['platform'] === 'iOS') {
                $pattern                                        = ($rule['source'] ?? null) === 'code'
                    ? '/(?:FBDV\/|Mobile\/|\()' . $model . '(?=[;)\s]|$)/i'
                    : '/\(' . $model . '(?=;)/i';
                $this->patternsByPlatform['ios'][$firstToken][] = [
                    'pattern' => $pattern,
                    'properties' => $rule['properties'],
                    'versions' => $rule['versions'],
                ];

                continue;
            }

            if ($rule['platform'] === 'Android' && ($rule['source'] ?? null) === 'code') {
                foreach ($rule['versions'] as $version) {
                    $parts                                              = explode('.', (string) $version);
                    $versionPattern                                     = preg_quote($parts[0], '/');
                    $pattern                                            = '/^\[FBAN\/FB4A;[^]]*\bFBDV\/' . $model
                        . '(?=;)[^]]*\bFBSV\/' . $versionPattern . '(?![.0-9])[^]]*\]$/i';
                    $this->patternsByPlatform['android'][$firstToken][] = [
                        'pattern' => $pattern,
                        'properties' => $rule['properties'],
                        'versions' => $rule['versions'],
                    ];
                }

                continue;
            }

            $suffix        = str_ends_with($rule['match'], '*') ? '[^;)]*' : '(?:\\s+Build\\/[^;)]*)?';
            $prefixes      = $rule['prefixes'] ?? [];
            $prefixPattern = '';
            if ($prefixes !== []) {
                $escaped = [];
                foreach ($prefixes as $prefix) {
                    $escaped[] = preg_quote($prefix, '/');
                }

                $prefixPattern = '(?:(?:' . implode('|', $escaped) . ')[\\s-]+)*';
            }

            foreach ($rule['versions'] as $version) {
                $parts          = explode('.', (string) $version);
                $rawVersion     = preg_quote((string) $version, '/');
                $major          = preg_quote($parts[0], '/');
                $versionPattern = isset($parts[1]) && $parts[1] === '0'
                    ? $major . '(?:\\.0(?:\\.[0-9]+)?)?'
                    : $rawVersion . '(?:\\.[0-9]+)?';
                $pattern        = strtolower($rule['platform']) === 'kaios'
                    ? '/\([^)]*Mobile;\s*' . $prefixPattern . $model . '(?=;)[^)]*\).*\bKAIOS\/' . $versionPattern . '(?![.0-9])/i'
                    : '/\([^)]*Android\s+' . $versionPattern . '(?![.0-9])[^)]*(?:;|##)\s*'
                        . '(?:[a-z]{2}(?:-[a-z]{2})?\s+)?'
                        . $prefixPattern . $model . $suffix . '(?=[;)])/i';
                $tokenKeys      = [$firstToken];
                foreach ($prefixes as $prefix) {
                    $tokenKeys[] = strtolower($prefix . '-' . $firstToken);
                }

                foreach ($tokenKeys as $tokenKey) {
                    $this->patternsByPlatform[strtolower($rule['platform'])][$tokenKey][] = [
                        'pattern' => $pattern,
                        'properties' => $rule['properties'],
                    ];
                }
            }
        }
    }
}
