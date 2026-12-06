<?php

declare(strict_types=1);

namespace BrowscapPHP\IniParser;

use function explode;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function strlen;
use function strtolower;
use function substr;

use const PREG_OFFSET_CAPTURE;

/** Resolves a concrete section name against a compact section and its version allowlists. */
final class CompactVersionMatcher
{
    /**
     * @param array<string, array<string>> $versions
     *
     * @return array<string, string>|null
     */
    public function match(string $template, array $versions, string $concrete): ?array
    {
        preg_match_all('/#(?:MAJORVER|MINORVER|PLATFORMVER|PLATFORMMAJORVER|PLATFORMMINORVER|DEVICEVER)#/', $template, $tokens, PREG_OFFSET_CAPTURE);

        $regex   = '';
        $offset  = 0;
        $groups  = [];
        $capture = 0;

        foreach ($tokens[0] as [$token, $position]) {
            $regex .= preg_quote(substr($template, $offset, $position - $offset), '~');

            if (isset($groups[$token])) {
                $regex .= '\\' . $groups[$token];
            } else {
                ++$capture;
                $regex         .= $token !== '#MAJORVER#' && $token !== '#PLATFORMMAJORVER#'
                    ? '([A-Za-z0-9.]+)'
                    : '([A-Za-z0-9]+)';
                $groups[$token] = $capture;
            }

            $offset = $position + strlen($token);
        }

        $regex       .= preg_quote(substr($template, $offset), '~');
        $replacements = [];
        if (! preg_match('~^' . $regex . '$~i', $concrete, $matches)) {
            return null;
        }

        foreach ($groups as $token => $group) {
            $replacements[$token] = $matches[$group];
        }

        foreach ($versions as $field => $allowed) {
            $found = false;
            foreach ($allowed as $version) {
                [$major, $minor] = explode('.', $version, 2) + [1 => '0'];
                $matchesVersion  = match ($field) {
                    'BrowserVersions' => (! isset($replacements['#MAJORVER#']) || strtolower($replacements['#MAJORVER#']) === strtolower($major))
                        && (! isset($replacements['#MINORVER#']) || strtolower($replacements['#MINORVER#']) === strtolower($minor)),
                    'PlatformVersions' => (! isset($replacements['#PLATFORMVER#']) || strtolower($replacements['#PLATFORMVER#']) === strtolower($version))
                        && (! isset($replacements['#PLATFORMMAJORVER#']) || strtolower($replacements['#PLATFORMMAJORVER#']) === strtolower($major))
                        && (! isset($replacements['#PLATFORMMINORVER#']) || strtolower($replacements['#PLATFORMMINORVER#']) === strtolower($minor)),
                    'DeviceVersions' => strtolower($replacements['#DEVICEVER#'] ?? '') === strtolower($version),
                    default => false,
                };
                if (! $matchesVersion) {
                    continue;
                }

                if ($field === 'BrowserVersions') {
                    $replacements['#MAJORVER#'] = $major;
                    $replacements['#MINORVER#'] = $minor;
                } elseif ($field === 'PlatformVersions') {
                    $replacements['#PLATFORMVER#']      = $version;
                    $replacements['#PLATFORMMAJORVER#'] = $major;
                    $replacements['#PLATFORMMINORVER#'] = $minor;
                } elseif ($field === 'DeviceVersions') {
                    $replacements['#DEVICEVER#'] = $version;
                }

                $found = true;
                break;
            }

            if (! $found) {
                return null;
            }
        }

        return $replacements;
    }
}
