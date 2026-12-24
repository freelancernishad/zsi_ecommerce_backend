<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Models\Product;
use App\Models\Review;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminEcommerceDashboardController extends Controller
{
    /**
     * Month bucket expression that works on both MySQL and SQLite (M21).
     * Returns a 'YYYY-MM' string; the short month label is derived in PHP.
     */
    private function monthKeyExpr(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', {$column})"
            : "DATE_FORMAT({$column}, '%Y-%m')";
    }

    /** Orders that count as revenue: actually paid (incl. partially
     *  refunded, net of refunds) and not cancelled/returned/refunded.
     *  A cancelled-but-paid order must never inflate revenue (#34). */
    private function revenueOrders()
    {
        return Order::whereIn('payment_status', ['paid', 'partially_refunded'])
            ->whereNotIn('status', ['cancelled', 'canceled', 'returned', 'refunded'])
            ->where(function ($q) {
                $q->whereNull('delivery_status')
                    ->orWhereNotIn('delivery_status', ['cancelled', 'canceled', 'returned', 'refunded']);
            });
    }

    private function netTotalExpr(string $prefix = ''): string
    {
        $col = $prefix . 'payment_details';
        $refund = DB::connection()->getDriverName() === 'sqlite'
            ? "COALESCE(json_extract({$col}, '$.refund_amount'), 0)"
            : "COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT({$col}, '$.refund_amount')) AS DECIMAL(12,2)), 0)";
        return "({$prefix}total - {$refund})";
    }

    public function index(Request $request)
    {
        $period = max(1, min(365, (int) $request->get('period', 30)));

        // ── Stats Cards ──────────────────────────────────────────────────────
        $currentRevenue  = (float) $this->revenueOrders()
            ->where('created_at', '>=', now()->subDays($period))->sum(DB::raw($this->netTotalExpr()));
        $previousRevenue = (float) $this->revenueOrders()
            ->whereBetween('created_at', [now()->subDays($period * 2), now()->subDays($period)])->sum(DB::raw($this->netTotalExpr()));
        $revenueTrend    = $previousRevenue > 0
            ? round((($currentRevenue - $previousRevenue) / $previousRevenue) * 100, 1) : 0;

        $currentOrders  = $this->revenueOrders()
            ->where('created_at', '>=', now()->subDays($period))->count();
        $previousOrders = $this->revenueOrders()
            ->whereBetween('created_at', [now()->subDays($period * 2), now()->subDays($period)])->count();
        $orderTrend     = $previousOrders > 0
            ? round((($currentOrders - $previousOrders) / $previousOrders) * 100, 1) : 0;

        // Same rule as the Customers page: every row in users (staff live in admins).
        $totalUsers  = User::count();
        $newUsers    = User::where('created_at', '>=', now()->subDays($period))->count();
        $prevUsers   = User::whereBetween('created_at', [now()->subDays($period * 2), now()->subDays($period)])->count();
        $userTrend   = $prevUsers > 0 ? round((($newUsers - $prevUsers) / $prevUsers) * 100, 1) : 0;

        // COGS = paid order item quantity * current product cost_per_item (#34)
        $currentCogs = (float) DB::table('order_items')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->whereIn('orders.payment_status', ['paid', 'partially_refunded'])
            ->whereNotIn('orders.status', ['cancelled', 'canceled', 'returned', 'refunded'])
            ->where('orders.created_at', '>=', now()->subDays($period))
            ->sum(DB::raw('order_items.quantity * COALESCE(products.cost_per_item, 0)'));
        $currentTax = (float) $this->revenueOrders()
            ->where('created_at', '>=', now()->subDays($period))->sum('tax');
        $netProfit = round($currentRevenue - $currentTax - $currentCogs, 2);

        // ── Monthly Statistics Chart ──────────────────────────────────────────
        $monthKey = $this->monthKeyExpr('created_at');
        $monthlyStats = $this->revenueOrders()->select(
                DB::raw("{$monthKey} as month_key"),
                DB::raw("SUM(" . $this->netTotalExpr() . ") as income"),
                DB::raw("COUNT(*) as sales")
            )
            ->where('created_at', '>=', now()->subMonths(12))
            ->groupBy('month_key')
            ->orderBy('month_key')
            ->get()
            ->map(fn($r) => [
                'month'  => \Carbon\Carbon::createFromFormat('Y-m', $r->month_key)->format('M'),
                'income' => (float) $r->income,
                'sales'  => (int) $r->sales,
            ]);

        // ── Balance Breakdown ─────────────────────────────────────────────────
        $totalRevenue = $currentRevenue;
        $totalTax     = $currentTax;
        $expenses     = $currentCogs;
        $profit       = $netProfit;

        $balanceBreakdown = [
            ['name' => 'Net Profit',   'value' => round(max(0, $profit), 2), 'color' => '#2563EB'],
            ['name' => 'Product Cost', 'value' => round($expenses, 2),       'color' => '#FBBF24'],
            ['name' => 'Tax',          'value' => round($totalTax, 2),       'color' => '#F97316'],
        ];

        // ── Recent Orders ─────────────────────────────────────────────────────
        $recentOrders = Order::with(['user', 'items.product'])
            ->latest()
            ->take(5)
            ->get()
            ->map(function ($order) {
                $firstItem   = $order->items->first();
                $othersCount = $order->items->count() - 1;
                return [
                    'id'      => $order->order_number,
                    'product' => $firstItem ? ($firstItem->product->name ?? 'Product') : 'N/A',
                    'items'   => $othersCount > 0 ? "+{$othersCount} others" : '',
                    'date'    => $order->created_at->format('m/d/Y'),
                    'payment' => strtoupper($order->payment_method ?? 'CARD'),
                    'amount'  => (float) $order->total,
                    'status'  => ucfirst($order->status ?? 'pending'),
                ];
            });

        // ── Best Selling Products ─────────────────────────────────────────────
        $bestSellingProducts = DB::table('order_items')
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->whereNull('products.deleted_at')
            ->whereIn('orders.payment_status', ['paid', 'partially_refunded'])
            ->whereNotIn('orders.status', ['cancelled', 'canceled', 'returned', 'refunded'])
            ->select(
                'products.id',
                'products.name',
                'products.price',
                'products.original_price',
                DB::raw('SUM(order_items.quantity) as total_sold')
            )
            ->groupBy('products.id', 'products.name', 'products.price', 'products.original_price')
            ->orderByDesc('total_sold')
            ->take(5)
            ->get();

        $bestSellingIds = $bestSellingProducts->pluck('id')->all();
        $bestSellingImages = DB::table('product_images')
            ->whereIn('product_id', $bestSellingIds)
            ->get()
            ->groupBy('product_id')
            ->map->first();
        $bestSellingReviewStats = Review::whereIn('product_id', $bestSellingIds)
            ->selectRaw('product_id, AVG(rating) as avg_rating, COUNT(*) as reviews_count')
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        $bestSellingProducts = $bestSellingProducts->map(function ($p) use ($bestSellingImages, $bestSellingReviewStats) {
                $image = $bestSellingImages->get($p->id);
                $imagePath = null;
                if ($image && $image->image_path) {
                    $imagePath = str_starts_with($image->image_path, 'http')
                        ? $image->image_path
                        : asset('storage/' . $image->image_path);
                }

                $reviewStat = $bestSellingReviewStats->get($p->id);
                $avg = $reviewStat ? (float) $reviewStat->avg_rating : 0;
                $cnt = $reviewStat ? (int) $reviewStat->reviews_count : 0;
                return [
                    'id'            => $p->id,
                    'name'          => $p->name,
                    'price'         => (float) $p->price,
                    'originalPrice' => $p->original_price ? (float) $p->original_price : null,
                    'image'         => $imagePath,
                    'rating'        => round($avg, 1),
                    'reviews'       => $cnt,
                    'status'        => 'Top Sales',
                    'color'         => 'bg-emerald-50 text-emerald-700 border-emerald-100'
                ];
            });

        // ── Best Rated Products ───────────────────────────────────────────────
        $bestRatedProducts = Product::withCount(['reviews as reviews_count' => fn ($q) => $q->where('status', 'active')])
            ->withAvg(['reviews as rating' => fn ($q) => $q->where('status', 'active')], 'rating')
            ->whereHas('reviews', fn ($q) => $q->where('status', 'active'))
            ->orderByDesc('rating')
            ->orderByDesc('reviews_count')
            ->take(5)
            ->get();

        $bestRatedIds = $bestRatedProducts->pluck('id')->all();
        $bestRatedImages = DB::table('product_images')
            ->whereIn('product_id', $bestRatedIds)
            ->get()
            ->groupBy('product_id')
            ->map->first();

        $bestRatedProducts = $bestRatedProducts->map(function ($p) use ($bestRatedImages) {
                $image = $bestRatedImages->get($p->id);
                $imagePath = null;
                if ($image && $image->image_path) {
                    $imagePath = str_starts_with($image->image_path, 'http')
                        ? $image->image_path
                        : asset('storage/' . $image->image_path);
                }

                return [
                    'id'            => $p->id,
                    'name'          => $p->name,
                    'price'         => (float) $p->price,
                    'originalPrice' => $p->original_price ? (float) $p->original_price : null,
                    'image'         => $imagePath,
                    'rating'        => round($p->rating, 1),
                    'reviews'       => $p->reviews_count,
                    'status'        => 'Best Rated',
                    'color'         => 'bg-amber-50 text-amber-700 border-amber-100'
                ];
            });

        // ── Top Customers ─────────────────────────────────────────────────────
        $customerKey = DB::connection()->getDriverName() === 'sqlite'
            ? "COALESCE('user:' || user_id, LOWER(NULLIF(shipping_email, '')))"
            : "COALESCE(CONCAT('user:', user_id), LOWER(NULLIF(shipping_email, '')))";
        $topCustomers = $this->revenueOrders()
            ->where('created_at', '>=', now()->subDays($period))
            ->select(
                DB::raw("{$customerKey} as customer_key"),
                DB::raw('MAX(user_id) as user_id'),
                DB::raw('MAX(shipping_email) as shipping_email'),
                DB::raw('MAX(shipping_first_name) as shipping_first_name'),
                DB::raw('MAX(shipping_last_name) as shipping_last_name'),
                DB::raw('COUNT(*) as purchases'),
                DB::raw('SUM(' . $this->netTotalExpr() . ') as total_spent')
            )
            ->with('user:id,name')
            ->groupBy('customer_key')
            ->orderByDesc('total_spent')
            ->take(5)
            ->get()
            ->map(fn($o) => [
                'id'        => $o->user_id,
                'name'      => $o->user->name
                    ?? (trim(($o->shipping_first_name ?? '') . ' ' . ($o->shipping_last_name ?? ''))
                        ?: ($o->shipping_email ?: 'Unknown')),
                'purchases' => (int) $o->purchases,
                'total'     => (float) $o->total_spent,
            ]);

        // ── Satisfaction Rate ─────────────────────────────────────────────────
        $avgRating = Review::where('status', 'active')->avg('rating') ?? 0;
        $satisfactionRate = round(($avgRating / 5) * 100, 2);

        // ── Top Locations ─────────────────────────────────────────────────────
        $totalPaidOrders = $this->revenueOrders()->where('created_at', '>=', now()->subDays($period))->count() ?: 1;
        $topLocations = $this->revenueOrders()
            ->where('created_at', '>=', now()->subDays($period))
            ->select('shipping_state as name', DB::raw('COUNT(*) as count'))
            ->whereNotNull('shipping_state')
            ->where('shipping_state', '!=', '')
            ->groupBy('shipping_state')
            ->orderByDesc('count')
            ->take(5)
            ->get()
            ->map(fn($l) => [
                'name'       => $l->name,
                'percentage' => round(($l->count / $totalPaidOrders) * 100, 1),
            ]);

        // ── High Revenue Categories ───────────────────────────────────────────
        $categoryRevenueCurrent = DB::table('order_items')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->join('categories', 'products.category_id', '=', 'categories.id')
            ->whereIn('orders.payment_status', ['paid', 'partially_refunded'])
            ->whereNotIn('orders.status', ['cancelled', 'canceled', 'returned', 'refunded'])
            ->where('orders.created_at', '>=', now()->subDays($period))
            ->select('categories.id', DB::raw('SUM(order_items.quantity * order_items.price) as revenue'))
            ->groupBy('categories.id')
            ->get()
            ->pluck('revenue', 'id');

        $categoryRevenuePrevious = DB::table('order_items')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->join('categories', 'products.category_id', '=', 'categories.id')
            ->whereIn('orders.payment_status', ['paid', 'partially_refunded'])
            ->whereNotIn('orders.status', ['cancelled', 'canceled', 'returned', 'refunded'])
            ->whereBetween('orders.created_at', [now()->subDays($period * 2), now()->subDays($period)])
            ->select('categories.id', DB::raw('SUM(order_items.quantity * order_items.price) as revenue'))
            ->groupBy('categories.id')
            ->get()
            ->pluck('revenue', 'id');

        $topCategories = DB::table('order_items')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->join('categories', 'products.category_id', '=', 'categories.id')
            ->whereIn('orders.payment_status', ['paid', 'partially_refunded'])
            ->whereNotIn('orders.status', ['cancelled', 'canceled', 'returned', 'refunded'])
            ->select(
                'categories.id',
                'categories.name',
                DB::raw('SUM(order_items.quantity) as total_sold'),
                DB::raw('SUM(order_items.quantity * order_items.price) as total_revenue')
            )
            ->groupBy('categories.id', 'categories.name')
            ->orderByDesc('total_revenue')
            ->take(4)
            ->get()
            ->map(function ($c) use ($categoryRevenueCurrent, $categoryRevenuePrevious) {
                $current  = $categoryRevenueCurrent[$c->id] ?? 0;
                $previous = $categoryRevenuePrevious[$c->id] ?? 0;
                $growth   = $previous > 0 ? round((($current - $previous) / $previous) * 100, 1) : 0;

                return [
                    'id'      => $c->id,
                    'name'    => $c->name,
                    'sold'    => (int) $c->total_sold,
                    'revenue' => (float) $c->total_revenue,
                    'growth'  => ($growth >= 0 ? '+' : '') . $growth . '%',
                ];
            });

        return response()->json([
            'isError' => false,
            'data' => [
                'stats' => [
                    'total_revenue'  => round($currentRevenue, 2),
                    'net_profit'     => $netProfit,
                    'total_orders'   => $currentOrders,
                    'total_users'    => $totalUsers,
                    'revenue_trend'  => $revenueTrend,
                    'order_trend'    => $orderTrend,
                    'user_trend'     => $userTrend,
                ],
                'monthly_stats'       => $monthlyStats,
                'balance_breakdown'   => $balanceBreakdown,
                'recent_orders'       => $recentOrders,
                'best_selling_products' => $bestSellingProducts,
                'best_review_products'  => $bestRatedProducts,
                'top_customers'       => $topCustomers,
                'top_locations'       => $topLocations,
                'top_categories'      => $topCategories,
                'satisfaction_rate'   => $satisfactionRate,
                'cogs_note' => 'Product cost uses current cost_per_item; historical cost at sale time is not stored.',
            ],
        ]);
    }

    public function categoryAnalytics(Request $request)
    {
        $period = max(1, min(365, (int) $request->get('period', 30)));

        // ── Category Performance List ─────────────────────────────────────────
        $currentStart  = now()->subDays($period);
        $previousStart = now()->subDays($period * 2);

        $categories = DB::table('categories')
            ->leftJoin('products', 'categories.id', '=', 'products.category_id')
            ->leftJoin('order_items', 'products.id', '=', 'order_items.product_id')
            ->leftJoin('orders', 'order_items.order_id', '=', 'orders.id')
            ->select(
                'categories.id',
                'categories.name',
                'categories.image',
                DB::raw('COUNT(DISTINCT products.id) as products_count'),
                DB::raw("SUM(CASE WHEN orders.payment_status = 'paid' THEN order_items.quantity ELSE 0 END) as total_sold"),
                DB::raw("SUM(CASE WHEN orders.payment_status = 'paid' THEN order_items.quantity * order_items.price ELSE 0 END) as total_revenue"),
                DB::raw("COUNT(DISTINCT CASE WHEN orders.payment_status = 'paid' THEN orders.id ELSE NULL END) as orders_count")
            )
            ->groupBy('categories.id', 'categories.name', 'categories.image')
            ->orderByDesc('total_revenue')
            ->get();

        // Calculate growth per category
        $currentRevenue = DB::table('order_items')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->whereIn('orders.payment_status', ['paid', 'partially_refunded'])
            ->whereNotIn('orders.status', ['cancelled', 'canceled', 'returned', 'refunded'])
            ->where('orders.created_at', '>=', $currentStart)
            ->select('products.category_id', DB::raw('SUM(order_items.quantity * order_items.price) as revenue'))
            ->groupBy('products.category_id')
            ->get()
            ->pluck('revenue', 'category_id');

        $previousRevenue = DB::table('order_items')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->whereIn('orders.payment_status', ['paid', 'partially_refunded'])
            ->whereNotIn('orders.status', ['cancelled', 'canceled', 'returned', 'refunded'])
            ->whereBetween('orders.created_at', [$previousStart, $currentStart])
            ->select('products.category_id', DB::raw('SUM(order_items.quantity * order_items.price) as revenue'))
            ->groupBy('products.category_id')
            ->get()
            ->pluck('revenue', 'category_id');

        $categoryData = $categories->map(function ($c) use ($currentRevenue, $previousRevenue) {
            $curr = $currentRevenue[$c->id] ?? 0;
            $prev = $previousRevenue[$c->id] ?? 0;
            $growth = $prev > 0 ? round((($curr - $prev) / $prev) * 100, 1) : 0;
            $aov = $c->orders_count > 0 ? round($c->total_revenue / $c->orders_count, 2) : 0;

            $catImage = null;
            if ($c->image) {
                $catImage = str_starts_with($c->image, 'http') ? $c->image : asset('storage/' . $c->image);
            }

            return [
                'id'             => $c->id,
                'name'           => $c->name,
                'image'          => $catImage,
                'products_count' => (int) $c->products_count,
                'total_sold'     => (int) $c->total_sold,
                'total_revenue'  => (float) $c->total_revenue,
                'orders_count'   => (int) $c->orders_count,
                'growth'         => (float) $growth,
                'aov'            => (float) $aov,
            ];
        });

        // ── Revenue Share (Pie Chart Data) ────────────────────────────────────
        $revenueShare = $categoryData->map(fn($c) => [
            'name'  => $c['name'],
            'value' => $c['total_revenue']
        ])->sortByDesc('value')->take(8)->values();

        // ── Performance Over Time (Bar Chart Data) ────────────────────────────
        // Group by month for the last 6 months for the top 5 categories
        $top5Ids = $categoryData->take(5)->pluck('id');
        $timeData = DB::table('order_items')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->join('categories', 'products.category_id', '=', 'categories.id')
            ->whereIn('orders.payment_status', ['paid', 'partially_refunded'])
            ->whereNotIn('orders.status', ['cancelled', 'canceled', 'returned', 'refunded'])
            ->where('orders.created_at', '>=', now()->subMonths(6))
            ->whereIn('categories.id', $top5Ids)
            ->select(
                DB::raw($this->monthKeyExpr('orders.created_at') . ' as month_key'),
                'categories.name',
                DB::raw('SUM(order_items.quantity * order_items.price) as revenue')
            )
            ->groupBy('month_key', 'categories.name')
            ->orderBy('month_key')
            ->get()
            ->map(function ($r) {
                $r->month = \Carbon\Carbon::createFromFormat('Y-m', $r->month_key)->format('M');
                return $r;
            });

        $performanceOverTime = [];
        $months = $timeData->pluck('month')->unique()->values();
        foreach ($months as $month) {
            $row = ['month' => $month];
            foreach ($categoryData->take(5) as $cat) {
                $rev = $timeData->where('month', $month)->where('name', $cat['name'])->first();
                $row[$cat['name']] = $rev ? (float) $rev->revenue : 0;
            }
            $performanceOverTime[] = $row;
        }

        return response()->json([
            'isError' => false,
            'category_performance' => $categoryData,
            'revenue_share'        => $revenueShare,
            'performance_trends'   => $performanceOverTime,
        ]);
    }

    public function bestSellingProductsFull(Request $request)
    {
        $limit = $request->get('limit', 20);

        $bestSellingProducts = DB::table('order_items')
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->whereIn('orders.payment_status', ['paid', 'partially_refunded'])
            ->whereNotIn('orders.status', ['cancelled', 'canceled', 'returned', 'refunded'])
            ->select(
                'products.id',
                'products.name',
                'products.price',
                'products.original_price',
                'products.sku',
                DB::raw('SUM(order_items.quantity) as total_sold'),
                DB::raw('SUM(order_items.quantity * order_items.price) as total_revenue')
            )
            ->groupBy('products.id', 'products.name', 'products.price', 'products.original_price', 'products.sku')
            ->orderByDesc('total_sold')
            ->paginate($limit);

        $bestSellingProducts->getCollection()->transform(function ($p) {
            $image = DB::table('product_images')->where('product_id', $p->id)->first();
            $imagePath = null;
            if ($image && $image->image_path) {
                $imagePath = str_starts_with($image->image_path, 'http')
                    ? $image->image_path
                    : asset('storage/' . $image->image_path);
            }

            $avg = Review::where('product_id', $p->id)->avg('rating') ?? 0;
            $cnt = Review::where('product_id', $p->id)->count();

            return [
                'id'            => $p->id,
                'name'          => $p->name,
                'price'         => (float) $p->price,
                'originalPrice' => $p->original_price ? (float) $p->original_price : null,
                'sku'           => $p->sku,
                'total_sold'    => (int) $p->total_sold,
                'total_revenue' => (float) $p->total_revenue,
                'image'         => $imagePath,
                'rating'        => round($avg, 1),
                'reviews'       => $cnt,
            ];
        });

        return response()->json([
            'isError' => false,
            'data' => $bestSellingProducts,
        ]);
    }

    public function bestRatedProductsFull(Request $request)
    {
        $limit = $request->get('limit', 20);

        $bestRatedProducts = Product::withCount(['reviews as reviews_count'])
            ->withAvg('reviews as avg_rating', 'rating')
            ->whereHas('reviews')
            ->orderByDesc('avg_rating')
            ->orderByDesc('reviews_count')
            ->paginate($limit);

        $bestRatedProducts->getCollection()->transform(function ($p) {
            $image = DB::table('product_images')->where('product_id', $p->id)->first();
            $imagePath = null;
            if ($image && $image->image_path) {
                $imagePath = str_starts_with($image->image_path, 'http')
                    ? $image->image_path
                    : asset('storage/' . $image->image_path);
            }

            return [
                'id'            => $p->id,
                'name'          => $p->name,
                'price'         => (float) $p->price,
                'originalPrice' => $p->original_price ? (float) $p->original_price : null,
                'sku'           => $p->sku,
                'rating'        => round($p->avg_rating, 1),
                'reviews'       => $p->reviews_count,
                'image'         => $imagePath,
                'status'        => 'Best Rated',
            ];
        });

        return response()->json([
            'isError' => false,
            'data' => $bestRatedProducts,
        ]);
    }
}
