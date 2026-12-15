<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\WaMessage;
use App\Models\WaMonitoredGroup;
use App\Models\WaSummaryRun;
use App\Services\ChatOrderSummarizer;
use App\Services\IntegrationSettingsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class WablasGroupController extends Controller
{
    public function __construct(
        private IntegrationSettingsService $settings,
        private ChatOrderSummarizer $summarizer
    ) {
    }

    public function index()
    {
        $counts = WaMessage::query()
            ->selectRaw('group_id, count(*) as messages_count')
            ->groupBy('group_id')
            ->pluck('messages_count', 'group_id');

        $groups = WaMonitoredGroup::query()
            ->orderByDesc('is_active')
            ->orderByDesc('last_seen_at')
            ->get()
            ->map(function (WaMonitoredGroup $group) use ($counts) {
                return [
                    ...$group->toArray(),
                    'messages_count' => (int) ($counts[$group->group_id] ?? 0),
                ];
            });

        return response()->json([
            'groups' => $groups,
            'device_status' => Cache::get('wablas_device_status'),
        ]);
    }

    public function update(Request $request, string $id)
    {
        $group = WaMonitoredGroup::findOrFail($id);

        $validated = $request->validate([
            'name' => 'nullable|string|max:255',
            'is_active' => 'sometimes|boolean',
            'product_ids' => 'nullable|array',
            'product_ids.*' => 'exists:products,id',
        ]);

        if (array_key_exists('product_ids', $validated) && is_array($validated['product_ids'])) {
            $validated['product_ids'] = array_values(array_unique(array_map('intval', $validated['product_ids'])));
        }

        $group->update($validated);

        return response()->json([
            'message' => 'Grup berhasil diperbarui',
            'group' => $group->fresh(),
        ]);
    }

    public function summarize(Request $request)
    {
        $validated = $request->validate([
            'date' => 'nullable|date_format:Y-m-d',
            'group_id' => 'nullable|string|max:255',
            'force' => 'sometimes|boolean',
        ]);

        $allSettings = $this->settings->all();
        $tz = $allSettings['ai_timezone'] ?: 'Asia/Jakarta';
        $dateString = $validated['date'] ?? Carbon::now($tz)->toDateString();
        $date = Carbon::parse($dateString);

        if (!empty($validated['group_id'])) {
            $groupIds = [$validated['group_id']];
        } else {
            $groupIds = WaMonitoredGroup::where('is_active', true)->pluck('group_id')->all();
        }

        if (empty($groupIds)) {
            return response()->json([
                'success' => false,
                'message' => 'Belum ada grup aktif. Aktifkan grup terlebih dahulu.',
            ], 422);
        }

        @set_time_limit(300);
        $force = (bool) ($validated['force'] ?? true);
        $runs = [];

        foreach ($groupIds as $groupId) {
            try {
                $run = $this->summarizer->summarize($groupId, $date, 'manual', $force);
                $runs[] = [
                    'id' => $run->id,
                    'group_id' => $run->group_id,
                    'status' => $run->status,
                    'message_count' => $run->message_count,
                    'candidate_count' => $run->candidates()->count(),
                    'error' => $run->error,
                ];
            } catch (\Throwable $e) {
                $runs[] = [
                    'group_id' => $groupId,
                    'status' => 'failed',
                    'error' => $e->getMessage(),
                ];
            }
        }

        $hasFailure = collect($runs)->contains(fn ($r) => $r['status'] === 'failed');

        return response()->json([
            'success' => !$hasFailure,
            'message' => $hasFailure
                ? 'Sebagian atau semua ringkasan gagal diproses'
                : 'Ringkasan selesai diproses',
            'runs' => $runs,
        ]);
    }

    public function runs()
    {
        $runs = WaSummaryRun::query()
            ->withCount('candidates')
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        return response()->json(['runs' => $runs]);
    }
}
