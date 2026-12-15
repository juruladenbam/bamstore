<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class GeminiClient
{
    private const TIMEOUT_SECONDS = 120;
    private const MAX_ATTEMPTS = 2;

    private string $model;

    public function __construct(
        private string $apiKey,
        string $model = 'gemini-3.8-flash',
        private int $timeout = self::TIMEOUT_SECONDS
    ) {
        $this->model = preg_replace('#^models/#', '', trim($model)) ?: 'gemini-3.8-flash';
    }

    /**
     * @return array{data: array, usage: array}
     */
    public function generateJson(string $systemPrompt, string $userPrompt, array $responseSchema): array
    {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode($this->model) . ':generateContent';

        $payload = [
            'system_instruction' => [
                'parts' => [['text' => $systemPrompt]],
            ],
            'contents' => [
                ['role' => 'user', 'parts' => [['text' => $userPrompt]]],
            ],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => $responseSchema,
                'temperature' => 0.1,
            ],
        ];

        $body = null;

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                $response = Http::timeout($this->timeout)
                    ->connectTimeout(20)
                    ->withOptions(['force_ip_resolve' => 'v4'])
                    ->withHeaders(['x-goog-api-key' => $this->apiKey])
                    ->acceptJson()
                    ->post($url, $payload);
            } catch (\Throwable $e) {
                $safeMessage = preg_replace('/([?&]key=)[^&\s]+/i', '$1***', $e->getMessage()) ?? 'Koneksi gagal';

                if ($attempt < self::MAX_ATTEMPTS) {
                    sleep(3);
                    continue;
                }

                throw new \RuntimeException('Tidak dapat terhubung ke Gemini: ' . $safeMessage);
            }

            $body = $response->json();

            if ($response->successful() && is_array($body)) {
                break;
            }

            $message = is_array($body)
                ? ($body['error']['message'] ?? ('Gemini HTTP ' . $response->status()))
                : ('Gemini HTTP ' . $response->status());

            $lower = strtolower($message);
            $retryable = $response->status() === 429
                || $response->status() >= 500
                || str_contains($lower, 'high demand')
                || str_contains($lower, 'overloaded')
                || str_contains($lower, 'try again');

            if ($retryable && $attempt < self::MAX_ATTEMPTS) {
                sleep(3 * $attempt);
                continue;
            }

            throw new \RuntimeException($message);
        }

        if (!is_array($body)) {
            throw new \RuntimeException('Respons Gemini tidak valid');
        }

        $text = data_get($body, 'candidates.0.content.parts.0.text');
        if (!is_string($text) || trim($text) === '') {
            $finishReason = data_get($body, 'candidates.0.finishReason');
            throw new \RuntimeException('Respons Gemini kosong' . ($finishReason ? " (finishReason: {$finishReason})" : ''));
        }

        $data = json_decode($text, true);
        if (!is_array($data)) {
            throw new \RuntimeException('Respons Gemini bukan JSON valid');
        }

        return [
            'data' => $data,
            'usage' => $body['usageMetadata'] ?? [],
        ];
    }
}
