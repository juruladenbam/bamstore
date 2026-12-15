<?php

namespace App\Services;

use App\Models\IntegrationSetting;
use Illuminate\Support\Str;

class IntegrationSettingsService
{
    public const SECRET_KEYS = [
        'wablas_token',
        'wablas_secret_key',
        'wablas_webhook_secret',
        'ai_api_key',
    ];

    public const DEFAULTS = [
        // Wablas
        'wablas_enabled' => false,
        'wablas_token' => '',
        'wablas_secret_key' => '',
        'wablas_base_url' => 'https://jogja.wablas.com',
        'wablas_webhook_secret' => '',
        'wablas_public_url' => '',
        'wablas_monitored_products' => [],
        'wablas_message_template' => '',

        // AI
        'ai_enabled' => false,
        'ai_provider' => 'gemini',
        'ai_api_key' => '',
        'ai_model' => 'gemini-3.8-flash',
        'ai_redact_phone' => true,
        'ai_redact_name' => false,
        'ai_redact_qobilah' => false,
        'ai_schedule_time' => '23:55',
        'ai_timezone' => 'Asia/Jakarta',
        'message_retention_days' => 60,
    ];

    public function all(): array
    {
        $stored = IntegrationSetting::query()->pluck('value', 'key')->all();
        $result = [];

        foreach (self::DEFAULTS as $key => $default) {
            $result[$key] = $this->castFromStorage($key, $stored[$key] ?? null, $default);
        }

        if ($result['wablas_webhook_secret'] === '') {
            $result['wablas_webhook_secret'] = Str::random(48);
            $this->store('wablas_webhook_secret', $result['wablas_webhook_secret']);
        }

        return $result;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $all = $this->all();

        return $all[$key] ?? $default;
    }

    public function update(array $data): array
    {
        foreach (self::DEFAULTS as $key => $default) {
            if (!array_key_exists($key, $data)) {
                continue;
            }

            $value = $data[$key];

            if (in_array($key, self::SECRET_KEYS, true)) {
                // Empty secret means "keep existing value".
                if ($value === null || $value === '') {
                    continue;
                }
                $value = trim((string) $value);
            }

            if (is_bool($default)) {
                $value = filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
            } elseif (is_int($default)) {
                $value = (string) (int) $value;
            } elseif (is_array($default)) {
                if (is_string($value)) {
                    $decoded = json_decode($value, true);
                    $value = is_array($decoded) ? $decoded : [];
                }
                $value = json_encode(array_values((array) $value), JSON_UNESCAPED_UNICODE);
            } else {
                $value = (string) $value;
            }

            $this->store($key, $value);
        }

        return $this->all();
    }

    public function formattedForAdmin(): array
    {
        $all = $this->all();
        $settings = [];

        foreach ($all as $key => $value) {
            if (in_array($key, self::SECRET_KEYS, true)) {
                $settings['has_' . $key] = $value !== '';
                $settings[$key] = '';
            } else {
                $settings[$key] = $value;
            }
        }

        return [
            'settings' => $settings,
            'webhook_url' => $this->webhookUrl($all),
        ];
    }

    public function webhookUrl(?array $settings = null): string
    {
        $settings = $settings ?? $this->all();
        $base = trim((string) ($settings['wablas_public_url'] ?? ''));
        if ($base === '') {
            $base = (string) config('app.url');
        }
        $base = rtrim($base, '/');

        return $base . '/api/webhooks/wablas/' . $settings['wablas_webhook_secret'];
    }

    private function castFromStorage(string $key, mixed $raw, mixed $default): mixed
    {
        if ($raw === null) {
            return $default;
        }

        if (is_bool($default)) {
            return $raw === '1' || $raw === 'true' || $raw === 1 || $raw === true;
        }
        if (is_int($default)) {
            return (int) $raw;
        }
        if (is_array($default)) {
            $decoded = json_decode((string) $raw, true);

            return is_array($decoded) ? $decoded : [];
        }

        return (string) $raw;
    }

    private function store(string $key, string $value): void
    {
        IntegrationSetting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
