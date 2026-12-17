<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Transaction;

class BookingCancellation
{
    /**
     * Cancels the booking and refunds its entrada, once, under the professional lock
     * (AD-001) so two cancellations of the same booking cannot both refund.
     */
    public static function cancel(Booking $booking): Booking
    {
        return SlotOccupancy::run((int) $booking->professional_id, function () use ($booking) {
            return self::cancelLocked(Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail());
        });
    }

    /**
     * The same cancel for a caller that already holds the professional lock and has
     * re-read the booking under it (SlotOccupancy::run does not nest).
     */
    public static function cancelLocked(Booking $booking): Booking
    {
        $booking->update(['status' => Booking::STATUS_CANCELLED]);
        self::refundOnce($booking);

        return $booking;
    }

    /**
     * For a booking whose status was just set to cancelado by another write: refund it
     * now, with the same lock and the same once-only rule.
     */
    public static function refund(Booking $booking): void
    {
        SlotOccupancy::run((int) $booking->professional_id, function () use ($booking) {
            self::refundOnce(Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail());
        });
    }

    private static function refundOnce(Booking $booking): void
    {
        $entrada = Transaction::query()
            ->where('booking_id', $booking->id)
            ->where('type', 'entrada')
            ->orderBy('id')
            ->first();

        if ($entrada === null) {
            return;
        }

        $refunded = Transaction::query()
            ->where('booking_id', $booking->id)
            ->where('type', 'estorno')
            ->exists();

        if ($refunded) {
            return;
        }

        Transaction::create([
            'booking_id' => $booking->id,
            'amount' => $entrada->amount,
            'type' => 'estorno',
            'description' => "Estorno do agendamento #{$booking->id}",
        ]);
    }
}
