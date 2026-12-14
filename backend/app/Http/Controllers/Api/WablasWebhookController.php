<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WaMessage;
use App\Models\WaMonitoredGroup;
use App\Services\IntegrationSettingsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class WablasWebhookController extends Controller
{
    public function __construct(private IntegrationSettingsService $settings)
    {
    }

    public function handle(Request $request, string $secret)
    {
        $expected = (string) $this->settings->get('wablas_webhook_secret', '');
        if ($expected === '' || !hash_equals($expected, $secret)) {
            abort(404);
        }

        $payload = $request->all();
        if (empty($payload)) {
            return response('OK', 200);
        }

        // Device status webhook (connected/disconnected).
        if (!isset($payload['isGroup']) && isset($payload['status']) && isset($payload['deviceId'])) {
            Cache::put('wablas_device_status', $payload, now()->addDays(2));
            Log::info('Wablas device status webhook', [
                'deviceId' => $payload['deviceId'] ?? null,
                'status' => $payload['status'] ?? null,
                'note' => $payload['note'] ?? null,
            ]);

            return response('OK', 200);
        }

        $messageId = (string) ($payload['id'] ?? '');
        if ($messageId === '') {
            return response('OK', 200);
        }

        $isGroup = filter_var($payload['isGroup'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (!$isGroup) {
            // Personal chats are out of scope.
            return response('OK', 200);
        }

        $groupId = (string) ($payload['phone'] ?? '');
        if ($groupId === '') {
            return response('OK', 200);
        }

        $groupName = data_get($payload, 'group.subject');
        $sentAt = $this->parseTimestamp($payload['timestamp'] ?? null);

        $group = WaMonitoredGroup::firstOrCreate(
            ['group_id' => $groupId],
            ['name' => $groupName, 'is_active' => false]
        );

        $groupChanges = ['last_seen_at' => $sentAt ?? now()];
        if ($groupName && $group->name !== $groupName) {
            $groupChanges['name'] = $groupName;
        }
        $group->fill($groupChanges)->save();

        // Only persist message bodies for groups the admin activated.
        if (!$group->is_active) {
            return response('OK', 200);
        }

        if (WaMessage::where('wablas_message_id', $messageId)->exists()) {
            return response('OK', 200);
        }

        $messageType = (string) ($payload['messageType'] ?? 'text');
        $body = $payload['message'] ?? null;
        if (is_array($body)) {
            $body = json_encode($body, JSON_UNESCAPED_UNICODE);
        }

        try {
            WaMessage::create([
                'wablas_message_id' => $messageId,
                'group_id' => $groupId,
                'group_name' => $groupName ?? $group->name,
                'sender_phone' => $payload['group']['sender'] ?? ($payload['sender'] ?? null),
                'sender_name' => $payload['pushName'] ?? null,
                'message_type' => $messageType,
                'body' => $body,
                'media_url' => $payload['url'] ?? null,
                'is_from_me' => filter_var($payload['isFromMe'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'sent_at' => $sentAt ?? now(),
                'raw_payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // Duplicate delivery (unique wablas_message_id) — ignore.
            if (!$this->isUniqueConstraintViolation($e)) {
                throw $e;
            }
        }

        return response('OK', 200);
    }

    private function parseTimestamp(mixed $value): ?Carbon
    {
        if (!$value) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function isUniqueConstraintViolation(\Illuminate\Database\QueryException $e): bool
    {
        return in_array((string) $e->getCode(), ['23000', '23505'], true)
            || str_contains(strtolower($e->getMessage()), 'unique');
    }
}
