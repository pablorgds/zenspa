<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Services\BookingCancellation;
use App\Services\SlotOccupancy;
use Carbon\Carbon;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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

    /**
     * The professional's own bookings: conclude a confirmed one or cancel a pending or
     * confirmed one. Everything else about the booking is the reception's.
     */
    public function update(Request $request, Booking $booking)
    {
        $professional = $request->attributes->get('professional');

        if ((int) $booking->professional_id !== (int) $professional->id) {
            return response()->json(['message' => 'Não autorizado.'], 403);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in([Booking::STATUS_COMPLETED, Booking::STATUS_CANCELLED])],
        ]);

        $message = null;

        // The status is read again under the professional lock (AD-001), so a conclusion
        // and a reception cancel of the same booking cannot both act on a stale status.
        $updated = SlotOccupancy::run((int) $professional->id, function () use (&$message, $booking, $validated) {
            $fresh = Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($validated['status'] === Booking::STATUS_COMPLETED) {
                if ($fresh->status !== Booking::STATUS_CONFIRMED) {
                    $message = 'Só é possível concluir um agendamento confirmado.';

                    return null;
                }
                $fresh->update(['status' => Booking::STATUS_COMPLETED]);

                return $fresh;
            }

            if (! in_array($fresh->status, [Booking::STATUS_PENDING, Booking::STATUS_CONFIRMED], true)) {
                $message = 'Este agendamento não pode mais ser cancelado.';

                return null;
            }

            return BookingCancellation::cancelLocked($fresh);
        });

        if ($message !== null) {
            return response()->json(['message' => $message], 422);
        }

        return response()->json($this->row($updated->load(['user:id,name,email', 'service:id,name'])));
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
