<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Services\SlotOccupancy;
use Carbon\Carbon;
use DateTimeImmutable;
use Illuminate\Http\Request;

class ProfessionalAgendaController extends Controller
{
    public function agenda(Request $request)
    {
        $date = $request->query('date');
        if (! is_string($date) || ! $this->isCalendarDate($date)) {
            return response()->json(['message' => 'Data inválida.'], 422);
        }

        $professional = $request->attributes->get('professional');

        $bookings = Booking::query()
            ->with(['user:id,name,email', 'service:id,name'])
            ->where('professional_id', $professional->id)
            ->whereDate('date', $date)
            ->whereIn('status', SlotOccupancy::OCCUPYING)
            ->orderBy('time')
            ->orderBy('id')
            ->get()
            ->map(fn (Booking $booking) => $this->row($booking))
            ->values();

        $blocks = SlotOccupancy::blocksOn($professional->id, $date)
            ->map(fn ($block) => [
                'id' => $block->id,
                'starts_at' => $block->starts_at->format('Y-m-d H:i'),
                'ends_at' => $block->ends_at->format('Y-m-d H:i'),
                'reason' => $block->reason,
            ])
            ->values();

        return response()->json([
            'date' => $date,
            'professional' => ['id' => $professional->id, 'name' => $professional->name],
            'bookings' => $bookings,
            'blocks' => $blocks,
        ]);
    }

    /** The only fields a professional may see about a booking (no price, no payment). */
    private function row(Booking $booking): array
    {
        return [
            'id' => $booking->id,
            'time' => Carbon::parse($booking->time)->format('H:i'),
            'status' => $booking->status,
            'client_name' => $booking->user?->name,
            'client_email' => $booking->user?->email,
            'service_name' => $booking->service?->name,
        ];
    }

    private function isCalendarDate(string $date): bool
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $errors = DateTimeImmutable::getLastErrors();

        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            return false;
        }

        return ! is_array($errors) || ($errors['warning_count'] === 0 && $errors['error_count'] === 0);
    }
}
