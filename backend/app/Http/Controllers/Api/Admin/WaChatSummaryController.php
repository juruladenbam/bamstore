<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\WaMonitoredGroup;
use App\Models\WaOrderCandidate;
use App\Models\WaSummaryRun;
use App\Services\WaOrderDuplicateDetector;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WaChatSummaryController extends Controller
{
    public function __construct(private WaOrderDuplicateDetector $duplicateDetector)
    {
    }
    public function index(Request $request)
    {
        $validated = $request->validate([
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d',
            'group_id' => 'nullable|string|max:255',
            'status' => 'nullable|string|max:50',
        ]);

        $query = WaSummaryRun::query()
            ->with([
                'candidates' => function ($q) {
                    $q->where('status', '!=', 'superseded')
                        ->with(['items.product:id,name', 'importedOrder:id,order_number'])
                        ->orderBy('id');
                },
            ])
            ->orderByDesc('summary_date')
            ->orderByDesc('id');

        if (!empty($validated['date_from'])) {
            $query->whereDate('summary_date', '>=', $validated['date_from']);
        }
        if (!empty($validated['date_to'])) {
            $query->whereDate('summary_date', '<=', $validated['date_to']);
        }
        if (!empty($validated['group_id'])) {
            $query->where('group_id', $validated['group_id']);
        }
        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $runs = $query->limit(100)->get();

        $groupNames = WaMonitoredGroup::query()
            ->pluck('name', 'group_id')
            ->all();

        foreach ($runs as $run) {
            $run->setAttribute('group_name', $groupNames[$run->group_id] ?? null);

            foreach ($run->candidates as $candidate) {
                $detection = $this->duplicateDetector->detect($candidate);
                $candidate->setAttribute('matched_order_number', $detection['order_number']);
                $candidate->setAttribute('duplicate_flag', $detection['duplicate_flag']);
                $candidate->setAttribute('duplicate_reason', $detection['reason']);
                $candidate->setAttribute('duplicate_of_order_id', $detection['order_id']);
                $candidate->setAttribute('duplicate_of_candidate_id', $detection['candidate_id']);
            }
        }

        $groups = WaMonitoredGroup::query()
            ->orderBy('name')
            ->get()
            ->map(fn ($group) => [
                'group_id' => $group->group_id,
                'name' => $group->name ?: $group->group_id,
            ])
            ->values();

        if ($groups->isEmpty()) {
            $groups = $runs->pluck('group_id')
                ->filter()
                ->unique()
                ->map(fn ($groupId) => [
                    'group_id' => $groupId,
                    'name' => $groupId,
                ])
                ->values();
        }

        return response()->json([
            'runs' => $runs,
            'groups' => $groups,
        ]);
    }

    public function destroy(WaSummaryRun $run)
    {
        $deletedCandidates = 0;
        $keptImported = 0;

        DB::transaction(function () use ($run, &$deletedCandidates, &$keptImported) {
            $run = WaSummaryRun::lockForUpdate()->findOrFail($run->id);

            $imported = WaOrderCandidate::where('summary_run_id', $run->id)
                ->where('status', 'imported')
                ->get();
            foreach ($imported as $candidate) {
                $candidate->update(['summary_run_id' => null]);
                $keptImported++;
            }

            $nonImported = WaOrderCandidate::where('summary_run_id', $run->id)->get();
            foreach ($nonImported as $candidate) {
                $candidate->items()->delete();
                $candidate->delete();
                $deletedCandidates++;
            }

            $run->delete();
        });

        return response()->json([
            'message' => 'Ringkasan berhasil dihapus'
                . ($keptImported > 0 ? " ({$keptImported} pesanan terimport dipertahankan tanpa ringkasan)" : ''),
            'deleted_candidates' => $deletedCandidates,
            'kept_imported' => $keptImported,
        ]);
    }

    public function clearConversationSummary(WaSummaryRun $run)
    {
        $run->update(['conversation_summary' => null]);

        return response()->json([
            'message' => 'Ringkasan percakapan umum berhasil dihapus',
            'run' => $run->fresh(),
        ]);
    }
}
