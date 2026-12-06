<?php

declare(strict_types=1);

namespace BrowscapPHP\IniParser;

use UnexpectedValueException;

use function array_keys;
use function array_values;
use function explode;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;

use const PREG_SET_ORDER;

/** Builds only the distinct regex shapes needed by the pattern cache. */
final class CompactIniPatternReducer
{
    /** @throws UnexpectedValueException */
    public function reduce(string $content): string
    {
        if (! preg_match('/^CompactFormat=1\s*$/m', $content)) {
            return $content;
        }

        preg_match_all('/^\[([^\r\n]+)\]\R(.*?)(?=^\[|\z)/ms', $content, $sections, PREG_SET_ORDER);
        $output = '';

        foreach ($sections as $section) {
            $name = $section[1];
            if (str_starts_with($name, '__DeviceRule_') || $name === '__SharedParsingRules') {
                continue;
            }

            $body     = (string) $section[2];
            $expanded = [$name];

            foreach (
                [
                    'BrowserVersions' => ['#MAJORVER#', '#MINORVER#'],
                    'PlatformVersions' => ['#PLATFORMVER#', '#PLATFORMMAJORVER#', '#PLATFORMMINORVER#'],
                    'DeviceVersions' => ['#DEVICEVER#'],
                ] as $field => $tokens
            ) {
                if (! preg_match('/^' . $field . '="([^"]*)"\s*$/m', $body, $match)) {
                    foreach ($tokens as $token) {
                        if (str_contains($name . $body, $token)) {
                            throw new UnexpectedValueException('Missing ' . $field . ' for ' . $name);
                        }
                    }

                    continue;
                }

                $versions = explode(',', $match[1]);
                foreach ($versions as $version) {
                    if (! preg_match('/^[A-Za-z0-9]+(?:\.[A-Za-z0-9]+)*$/', $version)) {
                        throw new UnexpectedValueException('Invalid version in ' . $field . ' for ' . $name);
                    }
                }

                $sensitivePrefix = $this->hashSensitivePrefix($name);
                $unique          = [];
                $next            = [];

                foreach ($expanded as $entry) {
                    foreach ($versions as $version) {
                        [$major, $minor] = explode('.', $version, 2) + [1 => '0'];
                        $replacement     = match ($field) {
                            'BrowserVersions' => ['#MAJORVER#' => $major, '#MINORVER#' => $minor],
                            'PlatformVersions' => ['#PLATFORMVER#' => $version, '#PLATFORMMAJORVER#' => $major, '#PLATFORMMINORVER#' => $minor],
                            'DeviceVersions' => ['#DEVICEVER#' => $version],
                        };
                        $candidate = str_replace(array_keys($replacement), array_values($replacement), $entry);

                        // IniParser replaces digits in regexes, but hashes their literal prefix.
                        // Preserve every literal prefix while retaining one version per regex shape.
                        $shape = (string) preg_replace('/[0-9]/', '0', $candidate);
                        $key   = $shape . "\0" . substr($candidate, 0, $sensitivePrefix);
                        if (isset($unique[$key])) {
                            continue;
                        }

                        $unique[$key] = true;
                        $next[]       = $candidate;
                    }
                }

                $expanded = $next;
            }

            $hasComment = (bool) preg_match('/^Comment=/m', $body);
            foreach ($expanded as $entry) {
                if (preg_match('/#(?:MAJORVER|MINORVER|PLATFORMVER|PLATFORMMAJORVER|PLATFORMMINORVER|DEVICEVER)#/', $entry)) {
                    throw new UnexpectedValueException('Unresolved version placeholder in ' . $name);
                }

                $output .= '[' . $entry . "]\n" . ($hasComment ? "Comment=\"\"\n" : '');
            }
        }

        return $output;
    }

    private function hashSensitivePrefix(string $name): int
    {
        $prefix = substr($name, 0, 32);
        foreach (['.', '*', '?', ' ', "\t", '\\'] as $delimiter) {
            $position = strpos($prefix, $delimiter);
            if ($position === false) {
                continue;
            }

            $prefix = substr($prefix, 0, $position);
        }

        return strlen($prefix);
    }
}
