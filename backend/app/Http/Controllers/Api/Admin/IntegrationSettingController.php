<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\IntegrationSettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class IntegrationSettingController extends Controller
{
    public function __construct(private IntegrationSettingsService $settings)
    {
    }

    public function index()
    {
        return response()->json($this->settings->formattedForAdmin());
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'wablas_enabled' => 'sometimes|boolean',
            'wablas_token' => 'nullable|string|max:500',
            'wablas_secret_key' => 'nullable|string|max:500',
            'wablas_base_url' => 'nullable|url|max:255',
            'wablas_public_url' => 'nullable|url|max:255',
            'wablas_monitored_products' => 'sometimes|array',
            'wablas_monitored_products.*.product_id' => 'required|exists:products,id',
            'wablas_monitored_products.*.aliases' => 'nullable|string|max:1000',
            'wablas_message_template' => 'nullable|string',
            'ai_enabled' => 'sometimes|boolean',
            'ai_provider' => 'sometimes|in:gemini',
            'ai_api_key' => 'nullable|string|max:500',
            'ai_model' => 'nullable|string|max:255',
            'ai_redact_phone' => 'sometimes|boolean',
            'ai_redact_name' => 'sometimes|boolean',
            'ai_redact_qobilah' => 'sometimes|boolean',
            'ai_schedule_time' => ['sometimes', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'ai_timezone' => 'sometimes|timezone',
            'message_retention_days' => 'sometimes|integer|min:1|max:365',
        ]);

        $this->settings->update($validated);

        return response()->json([
            'message' => 'Pengaturan integrasi berhasil disimpan',
            ...$this->settings->formattedForAdmin(),
        ]);
    }

    public function testWablas(Request $request)
    {
        $settings = $this->settings->all();
        $token = trim((string) ($request->filled('wablas_token')
            ? $request->input('wablas_token')
            : $settings['wablas_token']));

        if ($token === '') {
            return response()->json(['success' => false, 'message' => 'Token Wablas belum diisi'], 422);
        }

        $base = rtrim((string) ($request->filled('wablas_base_url')
            ? $request->input('wablas_base_url')
            : $settings['wablas_base_url']), '/');

        try {
            // Device info is a V1 GET endpoint: it expects the token only (no secret key).
            $response = Http::timeout(15)
                ->acceptJson()
                ->get($base . '/api/device/info', ['token' => $token]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak dapat terhubung ke Wablas: ' . $e->getMessage(),
            ], 422);
        }

        $body = $response->json();
        if (!$response->successful() || !is_array($body) || ($body['status'] ?? false) !== true) {
            return response()->json([
                'success' => false,
                'message' => $body['message'] ?? ('Wablas mengembalikan HTTP ' . $response->status()),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Koneksi Wablas berhasil',
            'data' => $body['data'] ?? $body,
        ]);
    }

    public function registerWebhook(Request $request)
    {
        $settings = $this->settings->all();
        $token = trim((string) ($request->filled('wablas_token')
            ? $request->input('wablas_token')
            : $settings['wablas_token']));
        $secretKey = trim((string) ($request->filled('wablas_secret_key')
            ? $request->input('wablas_secret_key')
            : $settings['wablas_secret_key']));

        if ($token === '') {
            return response()->json(['success' => false, 'message' => 'Token Wablas belum diisi'], 422);
        }
        if ($secretKey === '') {
            return response()->json(['success' => false, 'message' => 'Secret key Wablas belum diisi'], 422);
        }

        $base = rtrim((string) ($request->filled('wablas_base_url')
            ? $request->input('wablas_base_url')
            : $settings['wablas_base_url']), '/');

        $effectiveSettings = $settings;
        if ($request->has('wablas_public_url')) {
            $effectiveSettings['wablas_public_url'] = trim((string) $request->input('wablas_public_url'));
        }
        $webhookUrl = $this->settings->webhookUrl($effectiveSettings);

        try {
            $response = Http::timeout(20)
                ->acceptJson()
                ->withHeaders(['Authorization' => $token . '.' . $secretKey])
                ->asForm()
                ->post($base . '/api/device/change-webhook-url', [
                    'webhook_url' => $webhookUrl,
                ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak dapat terhubung ke Wablas: ' . $e->getMessage(),
            ], 422);
        }

        $body = $response->json();
        if (!$response->successful() || !is_array($body) || ($body['status'] ?? false) !== true) {
            return response()->json([
                'success' => false,
                'message' => $body['message'] ?? ('Wablas mengembalikan HTTP ' . $response->status()),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Webhook URL berhasil didaftarkan ke Wablas',
            'webhook_url' => $webhookUrl,
        ]);
    }

    public function testGemini(Request $request)
    {
        $settings = $this->settings->all();
        $apiKey = trim((string) ($request->filled('ai_api_key')
            ? $request->input('ai_api_key')
            : $settings['ai_api_key']));
        $model = trim((string) ($request->filled('ai_model')
            ? $request->input('ai_model')
            : $settings['ai_model'])) ?: 'gemini-3.8-flash';
        $model = preg_replace('#^models/#', '', $model) ?: 'gemini-3.8-flash';

        if ($apiKey === '') {
            return response()->json(['success' => false, 'message' => 'API key Gemini belum diisi'], 422);
        }

        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode($model) . ':generateContent';

        try {
            $response = Http::timeout(60)
                ->connectTimeout(15)
                ->withOptions(['force_ip_resolve' => 'v4'])
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->acceptJson()
                ->post($url, [
                    'contents' => [
                        ['parts' => [['text' => 'Balas hanya dengan JSON: {"ok": true}']]],
                    ],
                    'generationConfig' => [
                        'responseMimeType' => 'application/json',
                        'temperature' => 0,
                        'maxOutputTokens' => 64,
                    ],
                ]);
        } catch (\Throwable $e) {
            $safeMessage = preg_replace('/([?&]key=)[^&\s]+/i', '$1***', $e->getMessage()) ?? 'Koneksi gagal';

            return response()->json([
                'success' => false,
                'message' => 'Tidak dapat terhubung ke Gemini: ' . $safeMessage,
            ], 422);
        }

        $body = $response->json();
        if (!$response->successful()) {
            $errorMessage = $body['error']['message'] ?? ('Gemini mengembalikan HTTP ' . $response->status());

            return response()->json(['success' => false, 'message' => $errorMessage], 422);
        }

        $text = data_get($body, 'candidates.0.content.parts.0.text', '');

        return response()->json([
            'success' => true,
            'message' => 'Koneksi Gemini berhasil',
            'model' => $model,
            'sample_response' => $text,
        ]);
    }
}
