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

use const PREG_SET_ORDER;

/** Expands the allowlisted version templates in a compact browscap INI. */
final class CompactIniExpander
{
    /** @throws UnexpectedValueException */
    public function expand(string $content): string
    {
        if (! preg_match('/^CompactFormat=1\s*$/m', $content)) {
            return $content;
        }

        preg_match_all('/^\[([^\r\n]+)\]\R(.*?)(?=^\[|\z)/ms', $content, $sections, PREG_SET_ORDER);
        $output = '';
        $seen   = [];

        foreach ($sections as $section) {
            $name = $section[1];
            if (str_starts_with($name, '__DeviceRule_') || $name === '__SharedParsingRules') {
                continue;
            }

            $body        = (string) $section[2];
            $versionSets = [];

            foreach (
                [
                    'BrowserVersions' => '#MAJORVER#',
                    'PlatformVersions' => '#PLATFORMVER#',
                    'DeviceVersions' => '#DEVICEVER#',
                ] as $field => $token
            ) {
                if (! preg_match('/^' . $field . '="([^"]*)"\s*$/m', $body, $match)) {
                    if (
                        str_contains($name . $body, $token)
                        || ($field === 'BrowserVersions' && str_contains($name . $body, '#MINORVER#'))
                        || ($field === 'PlatformVersions' && (str_contains($name . $body, '#PLATFORMMAJORVER#') || str_contains($name . $body, '#PLATFORMMINORVER#')))
                    ) {
                        throw new UnexpectedValueException('Missing ' . $field . ' for ' . $name);
                    }

                    continue;
                }

                $versions = explode(',', $match[1]);
                foreach ($versions as $version) {
                    if (! preg_match('/^[A-Za-z0-9]+(?:\.[A-Za-z0-9]+)*$/', $version)) {
                        throw new UnexpectedValueException('Invalid version in ' . $field . ' for ' . $name);
                    }
                }

                $versionSets[$field] = $versions;
                $body                = (string) preg_replace('/^' . $field . '="[^"]*"\s*\R?/m', '', $body);
            }

            $body     = (string) preg_replace('/^CompactFormat=1\s*\R?/m', '', $body);
            $expanded = ['[' . $name . "]\n" . $body];

            foreach ($versionSets as $field => $versions) {
                $next = [];
                foreach ($expanded as $entry) {
                    foreach ($versions as $version) {
                        [$major, $minor] = explode('.', $version, 2) + [1 => '0'];
                        $replacement     = match ($field) {
                            'BrowserVersions' => ['#MAJORVER#' => $major, '#MINORVER#' => $minor],
                            'PlatformVersions' => ['#PLATFORMVER#' => $version, '#PLATFORMMAJORVER#' => $major, '#PLATFORMMINORVER#' => $minor],
                            'DeviceVersions' => ['#DEVICEVER#' => $version],
                        };
                        $next[] = str_replace(array_keys($replacement), array_values($replacement), $entry);
                    }
                }

                $expanded = $next;
            }

            foreach ($expanded as $entry) {
                if (preg_match('/#(?:MAJORVER|MINORVER|PLATFORMVER|PLATFORMMAJORVER|PLATFORMMINORVER|DEVICEVER)#/', $entry)) {
                    throw new UnexpectedValueException('Unresolved version placeholder in ' . $name);
                }

                if (preg_match('/^\[([^\r\n]+)\]/', $entry, $expandedName)) {
                    if (isset($seen[$expandedName[1]])) {
                        continue;
                    }

                    $seen[$expandedName[1]] = true;
                }

                $output .= $entry . "\n";
            }
        }

        return $output;
    }
}
