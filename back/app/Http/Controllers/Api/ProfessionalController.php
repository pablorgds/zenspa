<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Professional;
use App\Models\User;
use App\Services\SlotOccupancy;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class ProfessionalController extends Controller
{
    public function index()
    {
        return response()->json(Professional::all());
    }

    public function adminIndex()
    {
        return response()->json(
            Professional::query()->with('user:id,name,email')->orderBy('name')->orderBy('id')->get()
        );
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'role' => 'required|string|max:255',
            'avatar' => 'nullable|string',
            'rating' => 'nullable|numeric',
            'specialties' => 'required|array',
            'user_email' => 'nullable|email|max:255',
        ]);

        $professional = new Professional(Arr::except($validated, ['user_email']));

        if ($request->has('user_email')) {
            [$userId, $error] = $this->resolveUser($validated['user_email'] ?? null, null);
            if ($error !== null) {
                return $error;
            }
            $professional->user_id = $userId;
        }

        return $this->save($professional, 201);
    }

    public function update(Request $request, $id)
    {
        $professional = Professional::findOrFail($id);
        $validated = $request->validate([
            'name' => 'string|max:255',
            'role' => 'string|max:255',
            'avatar' => 'nullable|string',
            'rating' => 'numeric',
            'specialties' => 'array',
            'user_email' => 'nullable|email|max:255',
        ]);

        $professional->fill(Arr::except($validated, ['user_email']));

        // An absent key leaves the link alone; null or empty unlinks (criterion 17).
        if ($request->has('user_email')) {
            [$userId, $error] = $this->resolveUser($validated['user_email'] ?? null, $professional);
            if ($error !== null) {
                return $error;
            }
            $professional->user_id = $userId;
        }

        return $this->save($professional, 200);
    }

    private function resolveUser(?string $email, ?Professional $professional): array
    {
        if ($email === null || $email === '') {
            return [null, null];
        }

        $user = User::query()->where('email', $email)->first();
        if ($user === null) {
            return [null, response()->json(['message' => 'Usuário não encontrado.'], 422)];
        }

        $taken = Professional::query()
            ->where('user_id', $user->id)
            ->when($professional?->exists, fn ($query) => $query->where('id', '!=', $professional->id))
            ->exists();
        if ($taken) {
            return [null, response()->json(['message' => 'Este usuário já está ligado a outro profissional.'], 422)];
        }

        return [$user->id, null];
    }

    private function save(Professional $professional, int $status)
    {
        try {
            $professional->save();
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'Este usuário já está ligado a outro profissional.'], 422);
        }

        return response()->json($professional->load('user:id,name,email'), $status);
    }

    public function destroy($id)
    {
        $professional = Professional::findOrFail($id);
        $professional->delete();

        return response()->json(null, 204);
    }

    public function availableSlots(Request $request, $id)
    {
        $date = $request->query('date'); // YYYY-MM-DD
        if (! $date) {
            return response()->json(['message' => 'Date is required'], 400);
        }

        Professional::findOrFail($id);

        return response()->json(SlotOccupancy::freeSlots((int) $id, $date));
    }
}
