<?php

declare(strict_types=1);

namespace BrowscapPHP\IniParser;

use JsonException;
use UnexpectedValueException;

use function base64_decode;
use function is_array;
use function json_decode;
use function preg_match;
use function preg_match_all;

use const JSON_THROW_ON_ERROR;
use const PREG_SET_ORDER;

/** Reads shared rules without copying the complete INI contents. */
final class CompactDeviceRules
{
    /**
     * @return array{string, array<int, array<string, mixed>>}
     *
     * @throws UnexpectedValueException
     */
    public function extract(string $content): array
    {
        $rules = [];
        preg_match_all('/^\[(__DeviceRule_[^\r\n]+)\]\R(.*?)(?=^\[|\z)/ms', $content, $sections, PREG_SET_ORDER);
        foreach ($sections as $section) {
            if (! preg_match('/^Rule="([A-Za-z0-9+\/=]+)"\s*$/m', $section[2], $match)) {
                throw new UnexpectedValueException('Invalid shared device rule ' . $section[1]);
            }

            $decoded = base64_decode($match[1], true);
            if ($decoded === false) {
                throw new UnexpectedValueException('Invalid shared device encoding ' . $section[1]);
            }

            try {
                $rule = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new UnexpectedValueException('Invalid shared device JSON ' . $section[1], 0, $e);
            }

            if (! is_array($rule) || ! isset($rule['match'], $rule['platform'], $rule['versions'], $rule['properties'])) {
                throw new UnexpectedValueException('Invalid shared device data ' . $section[1]);
            }

            $rules[] = $rule;
        }

        return [$content, $rules];
    }
}
