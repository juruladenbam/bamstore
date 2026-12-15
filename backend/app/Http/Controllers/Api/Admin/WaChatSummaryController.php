<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\WaMonitoredGroup;
use App\Models\WaSummaryRun;
use Illuminate\Http\Request;

class WaChatSummaryController extends Controller
{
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
                    $q->with(['items.product:id,name', 'importedOrder:id,order_number'])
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

        $groupNames = WaSummaryRun::query()
            ->select('group_id', 'group_name')
            ->whereNotNull('group_id')
            ->latest('id')
            ->get()
            ->unique('group_id')
            ->map(fn ($run) => [
                'group_id' => $run->group_id,
                'name' => $run->group_name ?: $run->group_id,
            ])
            ->values();

        if ($groupNames->isEmpty()) {
            $groupNames = WaMonitoredGroup::query()
                ->orderBy('name')
                ->get()
                ->map(fn ($group) => [
                    'group_id' => $group->group_id,
                    'name' => $group->name ?: $group->group_id,
                ])
                ->values();
        }

        return response()->json([
            'runs' => $runs,
            'groups' => $groupNames,
        ]);
    }
}
