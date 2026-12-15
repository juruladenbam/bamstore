<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class GeminiClient
{
    public function __construct(
        private string $apiKey,
        private string $model = 'gemini-3.8-flash'
    ) {
        $this->model = preg_replace('#^models/#', '', trim($this->model)) ?: 'gemini-3.8-flash';
    }

    /**
     * @return array{data: array, usage: array}
     */
    public function generateJson(string $systemPrompt, string $userPrompt, array $responseSchema): array
    {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode($this->model) . ':generateContent';

        try {
            $response = Http::timeout(60)
                ->connectTimeout(15)
                ->withOptions(['force_ip_resolve' => 'v4'])
                ->withHeaders(['x-goog-api-key' => $this->apiKey])
                ->acceptJson()
                ->post($url, [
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
                ]);
        } catch (\Throwable $e) {
            $message = preg_replace('/([?&]key=)[^&\s]+/i', '$1***', $e->getMessage()) ?? 'Koneksi gagal';

            throw new \RuntimeException('Tidak dapat terhubung ke Gemini: ' . $message);
        }

        $body = $response->json();
        if (!$response->successful() || !is_array($body)) {
            $message = is_array($body)
                ? ($body['error']['message'] ?? ('Gemini HTTP ' . $response->status()))
                : ('Gemini HTTP ' . $response->status());

            throw new \RuntimeException($message);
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
