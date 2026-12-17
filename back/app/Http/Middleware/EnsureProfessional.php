<?php

namespace App\Http\Middleware;

use App\Models\Professional;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets through only a user linked to a professional (professionals.user_id) and hands
 * that professional to the controller, so no route reads an id from the request.
 */
class EnsureProfessional
{
    public function handle(Request $request, Closure $next): Response
    {
        $professional = $request->user()
            ? Professional::query()->where('user_id', $request->user()->id)->first()
            : null;

        if ($professional === null) {
            return response()->json(['message' => 'Acesso restrito a profissionais.'], 403);
        }

        $request->attributes->set('professional', $professional);

        return $next($request);
    }
}
