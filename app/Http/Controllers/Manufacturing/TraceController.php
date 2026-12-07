<?php

namespace App\Http\Controllers\Manufacturing;

use App\Http\Controllers\Controller;
use App\Services\Manufacturing\TraceabilityService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Trace a batch or a serial number: back to the materials it was made of, forward to what was made of it and who got it. */
class TraceController extends Controller
{
    public function index(Request $request, TraceabilityService $trace): Response
    {
        $filters = $request->validate(['q' => 'nullable|string|max:100', 'kind' => 'nullable|in:batch,serial', 'id' => 'nullable|integer']);
        $matches = $trace->search((string) ($filters['q'] ?? ''));
        // One lot found: its story is shown at once.
        $chosen = ! empty($filters['id']) ? [$filters['kind'] ?? 'batch', (int) $filters['id']] : (count($matches) === 1 ? [$matches[0]['kind'], $matches[0]['id']] : null);

        return Inertia::render('Manufacturing/Trace/Index', [
            'filters' => $filters,
            'matches' => $matches,
            'trace' => $chosen ? $trace->trace(...$chosen) : null,
        ]);
    }
}
