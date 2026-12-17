<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Professional;
use App\Models\ProfessionalBlock;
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

        $block = $professional->blocks()->create($validated);

        return response()->json($block->fresh(), 201);
    }

    public function destroy(Professional $professional, ProfessionalBlock $block)
    {
        if ($block->professional_id !== $professional->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $block->delete();

        return response()->json(null, 204);
    }
}
