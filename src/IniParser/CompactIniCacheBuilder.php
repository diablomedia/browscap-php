<?php

declare(strict_types=1);

namespace BrowscapPHP\IniParser;

use BrowscapPHP\Data\PropertyFormatter;
use BrowscapPHP\Data\PropertyHolder;
use BrowscapPHP\Parser\Helper\SubKey;
use UnexpectedValueException;

use function array_keys;
use function array_values;
use function explode;
use function md5;
use function parse_ini_string;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strtolower;

use const INI_SCANNER_RAW;
use const PREG_SET_ORDER;

/** Builds a compact property cache and a small index for resolving concrete section names. */
final class CompactIniCacheBuilder
{
    /**
     * @return array{string, array<string, array<string, array<array{string, array<string, array<string>>, array<string, bool|string>}>>>}
     *
     * @throws UnexpectedValueException
     */
    public function prepare(string $content): array
    {
        preg_match_all('/^\[([^\r\n]+)\]\R(.*?)(?=^\[|\z)/ms', $content, $sections, PREG_SET_ORDER);

        $cleaned           = '';
        $index             = [];
        $propertyFormatter = new PropertyFormatter(new PropertyHolder());

        foreach ($sections as $section) {
            $name = $section[1];
            if (str_starts_with($name, '__DeviceRule_') || $name === '__SharedParsingRules') {
                continue;
            }

            $body     = (string) $section[2];
            $versions = [];

            foreach (['BrowserVersions', 'PlatformVersions', 'DeviceVersions'] as $field) {
                if (! preg_match('/^' . $field . '="([^"]*)"\s*$/m', $body, $match)) {
                    continue;
                }

                $versions[$field] = explode(',', $match[1]);
                $body             = (string) preg_replace('/^' . $field . '="[^"]*"\s*\R?/m', '', $body);
            }

            foreach ($versions as $field => $allowed) {
                $tokenPresent = match ($field) {
                    'BrowserVersions' => str_contains($name, '#MAJORVER#') || str_contains($name, '#MINORVER#'),
                    'PlatformVersions' => str_contains($name, '#PLATFORMVER#') || str_contains($name, '#PLATFORMMAJORVER#') || str_contains($name, '#PLATFORMMINORVER#'),
                    'DeviceVersions' => str_contains($name, '#DEVICEVER#'),
                };

                if ($tokenPresent) {
                    continue;
                }

                [$major, $minor] = explode('.', $allowed[0], 2) + [1 => '0'];
                $replacements    = match ($field) {
                    'BrowserVersions' => ['#MAJORVER#' => $major, '#MINORVER#' => $minor],
                    'PlatformVersions' => ['#PLATFORMVER#' => $allowed[0], '#PLATFORMMAJORVER#' => $major, '#PLATFORMMINORVER#' => $minor],
                    'DeviceVersions' => ['#DEVICEVER#' => $allowed[0]],
                };
                $body = str_replace(array_keys($replacements), array_values($replacements), $body);
                unset($versions[$field]);
            }

            $body = (string) preg_replace('/^CompactFormat=1\s*\R?/m', '', $body);

            if ($versions === []) {
                $cleaned .= '[' . $name . "]\n" . $body . "\n";
                continue;
            }

            $properties = parse_ini_string($body, false, INI_SCANNER_RAW);
            if ($properties === false) {
                throw new UnexpectedValueException('Could not parse compact section ' . $name);
            }

            foreach ($properties as $property => $value) {
                $properties[$property] = $propertyFormatter->formatPropertyValue($value, (string) $property);
            }

            $expanded = [$name];
            foreach ($versions as $field => $allowed) {
                $next = [];
                foreach ($expanded as $entry) {
                    foreach ($allowed as $version) {
                        [$major, $minor] = explode('.', $version, 2) + [1 => '0'];
                        $replacements    = match ($field) {
                            'BrowserVersions' => ['#MAJORVER#' => $major, '#MINORVER#' => $minor],
                            'PlatformVersions' => ['#PLATFORMVER#' => $version, '#PLATFORMMAJORVER#' => $major, '#PLATFORMMINORVER#' => $minor],
                            'DeviceVersions' => ['#DEVICEVER#' => $version],
                        };
                        $next[] = str_replace(array_keys($replacements), array_values($replacements), $entry);
                    }
                }

                $expanded = $next;
            }

            $indexed = [];
            foreach ($expanded as $entry) {
                $hash = md5((string) preg_replace('/[0-9]+/', '', strtolower($entry)));
                if (isset($indexed[$hash])) {
                    continue;
                }

                $indexed[$hash]          = true;
                $subkey                  = SubKey::getPatternCacheSubkey($hash);
                $index[$subkey][$hash][] = [$name, $versions, $properties];
            }
        }

        return [$cleaned, $index];
    }
}
