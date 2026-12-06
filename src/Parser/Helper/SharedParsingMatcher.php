<?php

declare(strict_types=1);

namespace BrowscapPHP\Parser\Helper;

use BrowscapPHP\Cache\BrowscapCacheInterface;
use Psr\SimpleCache\InvalidArgumentException;

use function array_slice;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function preg_match;
use function preg_quote;
use function str_contains;
use function str_replace;
use function strtolower;

/**
 * Applies bounded browser and platform versions after a user-agent family matches.
 *
 * @phpstan-type IdentityRule array{token: string, from: list<string>, properties: array<string, bool|string>, platforms?: list<string>}
 * @phpstan-type VersionRule array{tokens: list<string>, ranges?: list<array{int, int}>, versions?: list<string>, browsers?: list<string>, platforms?: list<string>, overwrite?: bool, precision?: int, clearUnlisted?: bool}
 */
final class SharedParsingMatcher
{
    /** @var array{platformIdentities?: list<IdentityRule>, browserIdentities?: list<IdentityRule>, browserVersions?: list<VersionRule>, platformVersions?: list<VersionRule>}|null */
    private ?array $rules = null;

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
        if ($this->rules === null) {
            try {
                $cached = $this->cache->getItem('browscap.shared-parsing-rules', true);
            } catch (InvalidArgumentException $e) {
                $cached = [];
            }

            /** @var array{platformIdentities?: list<IdentityRule>, browserIdentities?: list<IdentityRule>, browserVersions?: list<VersionRule>, platformVersions?: list<VersionRule>} $loaded */
            $loaded      = is_array($cached) ? $cached : [];
            $this->rules = $loaded;
        }

        foreach ($this->rules['platformIdentities'] ?? [] as $rule) {
            if (! $this->matchesIdentity($userAgent, $settings['Platform'] ?? null, $rule)) {
                continue;
            }

            $settings = $rule['properties'] + $settings;
        }

        foreach ($this->rules['browserIdentities'] ?? [] as $rule) {
            if (! $this->matchesIdentity($userAgent, $settings['Browser'] ?? null, $rule)) {
                continue;
            }

            if (isset($rule['platforms']) && ! in_array($settings['Platform'] ?? null, $rule['platforms'], true)) {
                continue;
            }

            $settings             = $rule['properties'] + $settings;
            $settings['Version']  = '0.0';
            $settings['MajorVer'] = '0';
            $settings['MinorVer'] = '0';
            break;
        }

        foreach ($this->rules['browserVersions'] ?? [] as $rule) {
            if (! in_array($settings['Browser'] ?? null, $rule['browsers'] ?? [], true)) {
                continue;
            }

            if (! ($rule['overwrite'] ?? false) && ! in_array($settings['Version'] ?? '0.0', ['0.0', 'unknown'], true)) {
                continue;
            }

            $version = $this->matchedVersion($userAgent, $rule);
            if ($version === null) {
                continue;
            }

            $parts                = explode('.', $version);
            $settings['Version']  = $version;
            $settings['MajorVer'] = $parts[0];
            $settings['MinorVer'] = $parts[1] ?? '0';
            break;
        }

        foreach ($this->rules['platformVersions'] ?? [] as $rule) {
            if (! in_array($settings['Platform'] ?? null, $rule['platforms'] ?? [], true)) {
                continue;
            }

            if (! ($rule['overwrite'] ?? false) && ! in_array($settings['Platform_Version'] ?? 'unknown', ['unknown', '0.0'], true)) {
                continue;
            }

            $version = $this->matchedVersion($userAgent, $rule);
            if ($version !== null) {
                $settings['Platform_Version'] = $version;
            } elseif (($rule['clearUnlisted'] ?? false) && $this->hasVersionToken($userAgent, $rule['tokens'])) {
                $settings['Platform_Version'] = 'unknown';
            }

            break;
        }

        return $settings;
    }

    /** @param IdentityRule $rule */
    private function matchesIdentity(string $userAgent, bool|string|null $current, array $rule): bool
    {
        return is_string($current)
            && in_array($current, $rule['from'], true)
            && str_contains(strtolower($userAgent), strtolower($rule['token']));
    }

    /** @param VersionRule $rule */
    private function matchedVersion(string $userAgent, array $rule): ?string
    {
        foreach ($rule['tokens'] as $token) {
            $expression = '/(?<![a-z])' . preg_quote($token, '/') . '([0-9]+(?:[._][0-9]+)*)/i';
            if (! preg_match($expression, $userAgent, $match)) {
                continue;
            }

            $parts     = explode('.', str_replace('_', '.', $match[1]));
            $major     = (int) $parts[0];
            $precision = (int) ($rule['precision'] ?? 2);
            if ($precision > 1 && count($parts) === 1) {
                $parts[] = '0';
            }

            $version = implode('.', array_slice($parts, 0, $precision));
            if (isset($rule['versions'])) {
                $allowed = in_array($version, $rule['versions'], true);
            } else {
                $allowed = false;
                foreach ($rule['ranges'] ?? [] as [$minimum, $maximum]) {
                    if ($major >= $minimum && $major <= $maximum) {
                        $allowed = true;
                        break;
                    }
                }
            }

            if (! $allowed) {
                continue;
            }

            return $version;
        }

        return null;
    }

    /** @param list<string> $tokens */
    private function hasVersionToken(string $userAgent, array $tokens): bool
    {
        foreach ($tokens as $token) {
            if (preg_match('/(?<![a-z])' . preg_quote($token, '/') . '([0-9]+(?:[._][0-9]+)*)/i', $userAgent)) {
                return true;
            }
        }

        return false;
    }
}
