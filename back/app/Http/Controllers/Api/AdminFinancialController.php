<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Http\Request;

class AdminFinancialController extends Controller
{
    public function summary(Request $request)
    {
        $period = $request->query('period', 'daily');

        if ($period === 'daily') {
            $revenue = $this->net(fn ($query) => $query->whereDate('created_at', Carbon::today()));
            $bookingsCount = Booking::whereDate('created_at', Carbon::today())->count();
        } else {
            $revenue = $this->net(fn ($query) => $query
                ->whereMonth('created_at', Carbon::now()->month)
                ->whereYear('created_at', Carbon::now()->year));
            $bookingsCount = Booking::whereMonth('created_at', Carbon::now()->month)
                ->whereYear('created_at', Carbon::now()->year)
                ->count();
        }

        return response()->json([
            'period'         => $period,
            'revenue'        => $revenue,
            'bookings_count' => $bookingsCount,
            'total_revenue'  => $this->net(fn ($query) => $query),
            'total_bookings' => Booking::count(),
        ]);
    }

    public function transactions(Request $request)
    {
        $transactions = Transaction::with(['booking.service', 'booking.professional', 'booking.user'])
            ->orderBy('created_at', 'desc')
            ->paginate(15);

        return response()->json($transactions);
    }

    /**
     * Entradas minus estornos inside the given period, each by its own created_at.
     */
    private function net(callable $period): float
    {
        $entradas = $period(Transaction::query()->where('type', 'entrada'))->sum('amount');
        $estornos = $period(Transaction::query()->where('type', 'estorno'))->sum('amount');

        return (float) $entradas - (float) $estornos;
    }
}
