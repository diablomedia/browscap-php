<?php

declare(strict_types=1);

namespace BrowscapPHP\Parser\Helper;

use function array_keys;
use function array_map;
use function ord;
use function strlen;
use function strtolower;

/** Finds literal fragments that every match of a quoted browscap pattern must contain. */
final class LiteralAnchor
{
    /** @return list<string> */
    public static function fragments(string $pattern): array
    {
        $fragments = [];
        $current   = '';
        $length    = strlen($pattern);

        for ($i = 0; $i < $length; ++$i) {
            $char = $pattern[$i];
            if ($char === '[') {
                self::keep($current, $fragments);
                $current = '';
                while ($i < $length && $pattern[$i] !== ']') {
                    ++$i;
                }

                continue;
            }

            if ($char === '\\') {
                if ($i + 1 >= $length) {
                    break;
                }

                $char = $pattern[++$i];
            } elseif ($char === '.' || $char === '*' || $char === '?' || $char === '+' || $char === '|' || $char === '(' || $char === ')' || $char === '{' || $char === '}' || $char === '^' || $char === '$') {
                self::keep($current, $fragments);
                $current = '';

                continue;
            }

            if (ord($char) > 127) {
                self::keep($current, $fragments);
                $current = '';

                continue;
            }

            $current .= $char;
        }

        self::keep($current, $fragments);

        return array_map(static fn ($fragment): string => (string) $fragment, array_keys($fragments));
    }

    /** @param array<string, true> $fragments */
    private static function keep(string $candidate, array &$fragments): void
    {
        if (strlen($candidate) < 4) {
            return;
        }

        $fragments[strtolower($candidate)] = true;
    }
}
