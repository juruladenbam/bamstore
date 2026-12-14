<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $endDate = $request->input('end_date', Carbon::now()->toDateString());
        $startDate = $request->input('start_date', Carbon::now()->subDays(50)->toDateString());

        // 1. Overview Stats (within date range, default last 50 days)
        $totalRevenue = Order::where('status', '!=', 'cancelled')
            ->whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate)
            ->sum('grand_total');
        $totalOrders = Order::whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate)
            ->count();
        $totalProducts = Product::count();
        // Count unique customers based on phone_number (within date range)
        $totalCustomers = Order::whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate)
            ->distinct('phone_number')
            ->count('phone_number');

        // 2. Recent Orders (within date range)
        $recentOrders = Order::with('items')
            ->whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate)
            ->latest()
            ->take(5)
            ->get();

        // 3. Sales Chart (within date range, default last 50 days)
        $salesData = Order::select(
                DB::raw('DATE(created_at) as date'),
                DB::raw('SUM(grand_total) as total')
            )
            ->where('status', '!=', 'cancelled')
            ->whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate)
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        // 4. Order Status Distribution (within date range)
        $orderStatus = Order::select('status', DB::raw('count(*) as count'))
            ->whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate)
            ->groupBy('status')
            ->get();

        return response()->json([
            'stats' => [
                'total_revenue' => $totalRevenue,
                'total_orders' => $totalOrders,
                'total_products' => $totalProducts,
                'total_customers' => $totalCustomers,
            ],
            'recent_orders' => $recentOrders,
            'sales_chart' => $salesData,
            'order_status' => $orderStatus,
            'period' => [
                'start' => $startDate,
                'end' => $endDate,
            ],
        ]);
    }
}
