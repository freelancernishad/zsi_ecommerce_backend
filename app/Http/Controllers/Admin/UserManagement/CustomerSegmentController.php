<?php
namespace App\Http\Controllers\Admin\UserManagement;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Order;
use Illuminate\Http\Request;
class CustomerSegmentController extends Controller {
    public function index() {
        $paid = function ($q) {
            $q->whereNotNull('user_id')
              ->whereNotIn('status', ['cancelled','refunded','returned','failed'])
              ->where(function ($pq) {
                  $pq->whereIn('payment_status', ['paid','partially_refunded'])
                     ->orWhereRaw("LOWER(COALESCE(payment_method,'')) IN ('cod','cash_on_delivery','cash')");
              });
        };
        $vipIds = Order::where($paid)->select('user_id')->groupBy('user_id')
            ->havingRaw('COUNT(*) >= 5')->havingRaw('SUM(total) >= 500')->pluck('user_id')->filter()->values();
        $newCount = User::where('created_at', '>=', now()->subDays(30))
            ->whereHas('orders', $paid)->count();
        $active90 = Order::where($paid)->where('created_at', '>=', now()->subDays(90))->distinct()->pluck('user_id')->filter()->values();
        $inactiveCount = User::when($active90->isNotEmpty(), fn ($q) => $q->whereNotIn('id', $active90))->count();
        $bigSpenderCount = Order::where($paid)->select('user_id')->groupBy('user_id')->havingRaw('AVG(total) > 100')->get()->count();
        $loyalCount = User::withCount(['orders as paid_orders_count' => $paid])->having('paid_orders_count', '>=', 10)->count();
        $active60 = Order::where($paid)->where('created_at', '>=', now()->subDays(60))->distinct()->pluck('user_id')->filter()->values();
        $churnRiskCount = User::whereIn('id', $vipIds)
            ->when($active60->isNotEmpty(), fn ($q) => $q->whereNotIn('id', $active60))->count();
        $totalCustomersWithOrders = User::whereHas('orders', $paid)->count();
        $usersWithTwoPlus = User::withCount(['orders as paid_orders_count' => $paid])->having('paid_orders_count', '>=', 2)->count();
        $retentionRate = $totalCustomersWithOrders > 0 ? round(($usersWithTwoPlus / $totalCustomersWithOrders) * 100, 1) : 0;
        $totalLtv = (float) Order::where($paid)->sum('total');
        $avgLtv = $totalCustomersWithOrders > 0 ? round($totalLtv / $totalCustomersWithOrders, 2) : 0;
        $payload = [
            'segments' => ['vip'=>$vipIds->count(),'new'=>$newCount,'inactive'=>$inactiveCount,'big_spenders'=>$bigSpenderCount,'loyal'=>$loyalCount,'risky'=>$churnRiskCount],
            'analytics' => ['retention_rate'=>$retentionRate.'%','avg_ltv'=>'$'.$avgLtv],
        ];
        return response()->json(array_merge(['data' => $payload], $payload));
    }
}
