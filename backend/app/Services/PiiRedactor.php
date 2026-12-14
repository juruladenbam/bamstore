<?php

namespace App\Services;

class PiiRedactor
{
    private const PHONE_PATTERN = '/(?<![0-9A-Za-z])(?:\+62|62|0)8[1-9](?:[\s\-.]?\d){5,11}(?![0-9A-Za-z])/u';

    /** @var array<string,string> token => original */
    private array $map = [];

    /** @var array<string,string> normalized key => token */
    private array $phoneTokens = [];

    /** @var array<string,string> lower name => token */
    private array $nameTokens = [];

    /** @var array<string,string> lower qobilah => token */
    private array $qobilahTokens = [];

    private int $phoneCounter = 0;
    private int $nameCounter = 0;
    private int $qobilahCounter = 0;

    public function registerPhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return $phone;
        }

        $match = $this->normalizePhone($phone);
        if (!$match) {
            // Not a recognizable phone number; still tokenize if it contains digits.
            if (!preg_match('/\d/', $phone)) {
                return $phone;
            }
            $match = preg_replace('/\D/', '', $phone);
        }

        return $this->phoneToken($match, $phone);
    }

    public function registerName(?string $name): ?string
    {
        if ($name === null || trim($name) === '') {
            return $name;
        }

        $key = mb_strtolower(trim($name));
        if (isset($this->nameTokens[$key])) {
            return $this->nameTokens[$key];
        }

        $token = '[[NAME_' . (++$this->nameCounter) . ']]';
        $this->nameTokens[$key] = $token;
        $this->map[$token] = trim($name);

        return $token;
    }

    public function registerQobilah(?string $qobilah): ?string
    {
        if ($qobilah === null || trim($qobilah) === '') {
            return $qobilah;
        }

        $key = mb_strtolower(trim($qobilah));
        if (isset($this->qobilahTokens[$key])) {
            return $this->qobilahTokens[$key];
        }

        $token = '[[QOBILAH_' . (++$this->qobilahCounter) . ']]';
        $this->qobilahTokens[$key] = $token;
        $this->map[$token] = trim($qobilah);

        return $token;
    }

    public function redactBody(
        ?string $body,
        bool $redactPhone = true,
        bool $redactNames = false,
        bool $redactQobilah = false
    ): ?string {
        if ($body === null || $body === '') {
            return $body;
        }

        $text = $body;

        if ($redactPhone) {
            $text = preg_replace_callback(self::PHONE_PATTERN, function (array $m) {
                $normalized = $this->normalizePhone($m[0]);
                if (!$normalized) {
                    return $m[0];
                }

                return $this->phoneToken($normalized, $m[0]);
            }, $text) ?? $text;
        }

        if ($redactNames && !empty($this->nameTokens)) {
            $text = $this->replaceTerms($text, array_keys($this->nameTokens), $this->nameTokens);
        }

        if ($redactQobilah && !empty($this->qobilahTokens)) {
            $text = $this->replaceTerms($text, array_keys($this->qobilahTokens), $this->qobilahTokens);
        }

        return $text;
    }

    /** @return array<string,string> */
    public function getMap(): array
    {
        return $this->map;
    }

    public function rehydrate(mixed $value): mixed
    {
        if (is_array($value)) {
            $result = [];
            foreach ($value as $k => $v) {
                $result[$k] = $this->rehydrate($v);
            }

            return $result;
        }

        if (is_string($value) && $value !== '' && !empty($this->map)) {
            return strtr($value, $this->map);
        }

        return $value;
    }

    public function containsToken(?string $value): bool
    {
        return is_string($value) && preg_match('/\[\[(?:PHONE|NAME|QOBILAH)_\d+\]\]/', $value) === 1;
    }

    private function phoneToken(string $normalized, string $original): string
    {
        if (isset($this->phoneTokens[$normalized])) {
            return $this->phoneTokens[$normalized];
        }

        $token = '[[PHONE_' . (++$this->phoneCounter) . ']]';
        $this->phoneTokens[$normalized] = $token;
        $this->map[$token] = trim($original);

        return $token;
    }

    private function normalizePhone(string $value): ?string
    {
        $digits = preg_replace('/\D/', '', $value) ?? '';
        if (strlen($digits) < 9 || strlen($digits) > 15) {
            return null;
        }
        if (str_starts_with($digits, '0')) {
            return '62' . substr($digits, 1);
        }
        if (str_starts_with($digits, '8')) {
            return '62' . $digits;
        }

        return $digits;
    }

    /**
     * @param array<int,string> $terms lowercase keys
     * @param array<string,string> $tokenMap lowercase term => token
     */
    private function replaceTerms(string $text, array $terms, array $tokenMap): string
    {
        usort($terms, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $quoted = array_map(fn ($t) => preg_quote($t, '/'), $terms);
        $pattern = '/(' . implode('|', $quoted) . ')/iu';

        return preg_replace_callback($pattern, function (array $m) use ($tokenMap) {
            $key = mb_strtolower($m[0]);

            return $tokenMap[$key] ?? $m[0];
        }, $text) ?? $text;
    }
}
