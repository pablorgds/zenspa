<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Professional;
use App\Models\ProfessionalBlock;
use App\Services\SlotOccupancy;
use Illuminate\Http\Request;

class AdminProfessionalBlockController extends Controller
{
    public function index(Professional $professional)
    {
        return response()->json(
            $professional->blocks()->orderBy('starts_at')->orderBy('id')->get()
        );
    }

    public function store(Request $request, Professional $professional)
    {
        $validated = $request->validate([
            'starts_at' => 'required|date_format:Y-m-d H:i',
            'ends_at' => 'required|date_format:Y-m-d H:i|after:starts_at',
            'reason' => 'nullable|string|max:255',
        ]);

        $conflicts = [];
        $block = SlotOccupancy::run($professional->id, function () use ($professional, $validated, &$conflicts) {
            $conflicts = SlotOccupancy::bookingIdsInInterval($professional->id, $validated['starts_at'], $validated['ends_at']);

            return $conflicts === [] ? $professional->blocks()->create($validated) : null;
        });

        if ($conflicts !== []) {
            return $this->conflict($conflicts);
        }

        return response()->json($block->fresh(), 201);
    }

    public function update(Request $request, Professional $professional, ProfessionalBlock $block)
    {
        if ($block->professional_id !== $professional->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $validated = $request->validate([
            'starts_at' => 'sometimes|required|date_format:Y-m-d H:i',
            'ends_at' => 'sometimes|required|date_format:Y-m-d H:i',
            'reason' => 'nullable|string|max:255',
        ]);

        $startsAt = $validated['starts_at'] ?? $block->starts_at->format('Y-m-d H:i');
        $endsAt = $validated['ends_at'] ?? $block->ends_at->format('Y-m-d H:i');

        if ($startsAt >= $endsAt) {
            return response()->json([
                'message' => 'O fim deve ser depois do início.',
                'errors' => ['ends_at' => ['O fim deve ser depois do início.']],
            ], 422);
        }

        $touchesInterval = array_key_exists('starts_at', $validated) || array_key_exists('ends_at', $validated);
        $conflicts = [];

        SlotOccupancy::run($professional->id, function () use ($professional, $block, $validated, $startsAt, $endsAt, $touchesInterval, &$conflicts) {
            if ($touchesInterval) {
                $conflicts = SlotOccupancy::bookingIdsInInterval($professional->id, $startsAt, $endsAt);
            }

            if ($conflicts === []) {
                $block->update($validated);
            }
        });

        if ($conflicts !== []) {
            return $this->conflict($conflicts);
        }

        return response()->json($block->fresh());
    }

    public function destroy(Professional $professional, ProfessionalBlock $block)
    {
        if ($block->professional_id !== $professional->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $block->delete();

        return response()->json(null, 204);
    }

    private function conflict(array $bookingIds)
    {
        return response()->json([
            'message' => 'Existem agendamentos ativos nesse intervalo.',
            'booking_ids' => $bookingIds,
        ], 422);
    }
}
