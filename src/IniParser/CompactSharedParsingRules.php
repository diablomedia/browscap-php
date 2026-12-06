<?php

declare(strict_types=1);

namespace BrowscapPHP\IniParser;

use JsonException;
use UnexpectedValueException;

use function base64_decode;
use function is_array;
use function json_decode;
use function preg_match;

use const JSON_THROW_ON_ERROR;

/** Reads the shared browser and platform rules from a compact INI. */
final class CompactSharedParsingRules
{
    /**
     * @return array{string, array<string, array<int, array<string, mixed>>>}
     *
     * @throws UnexpectedValueException
     */
    public function extract(string $content): array
    {
        if (! preg_match('/^\[__SharedParsingRules\]\R(.*?)(?=^\[|\z)/ms', $content, $section)) {
            return [$content, []];
        }

        if (! preg_match('/^Rule="([A-Za-z0-9+\/=]+)"\s*$/m', $section[1], $match)) {
            throw new UnexpectedValueException('Invalid shared parsing rules');
        }

        $decoded = base64_decode($match[1], true);
        if ($decoded === false) {
            throw new UnexpectedValueException('Invalid shared parsing rule encoding');
        }

        try {
            $rules = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new UnexpectedValueException('Invalid shared parsing rule JSON', 0, $e);
        }

        if (! is_array($rules)) {
            throw new UnexpectedValueException('Invalid shared parsing rule data');
        }

        return [$content, $rules];
    }
}
