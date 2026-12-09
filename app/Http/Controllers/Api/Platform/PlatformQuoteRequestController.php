<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\QuoteRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlatformQuoteRequestController extends Controller
{
    private function escapeLike(string $value, string $char = '='): string
    {
        return str_replace(
            [$char, '%', '_'],
            [$char . $char, $char . '%', $char . '_'],
            $value
        );
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'page'          => 'sometimes|integer|min:1',
            'per_page'      => 'sometimes|integer|min:1|max:100',
            'status'        => 'sometimes|nullable|string|in:new,contacted,qualified,converted,rejected',
            'plan_interest' => 'sometimes|nullable|string|in:classic,premium,enterprise',
            'search'        => 'sometimes|nullable|string|max:255',
        ]);

        $query = QuoteRequest::query();

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('plan_interest')) {
            $query->where('plan_interest', $request->plan_interest);
        }

        if ($request->filled('search')) {
            $term = $this->escapeLike(mb_strtolower(trim($request->search), 'UTF-8'), '=');
            $pattern = "%{$term}%";
            $query->where(function ($q) use ($pattern) {
                $q->whereRaw("LOWER(full_name) LIKE ? ESCAPE '='", [$pattern])
                  ->orWhereRaw("LOWER(spa_name) LIKE ? ESCAPE '='", [$pattern])
                  ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '='", [$pattern])
                  ->orWhereRaw("LOWER(phone) LIKE ? ESCAPE '='", [$pattern])
                  ->orWhereRaw("LOWER(city) LIKE ? ESCAPE '='", [$pattern]);
            });
        }

        $query->orderBy('created_at', 'desc')->orderBy('id', 'desc');

        $perPage = min((int) $request->input('per_page', 15), 100);
        $paginator = $query->paginate($perPage)->withQueryString();

        $rawCounts = QuoteRequest::query()
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');

        $counts = [];
        foreach (QuoteRequest::STATUSES as $status) {
            $counts[$status] = (int) ($rawCounts[$status] ?? 0);
        }

        return response()->json(array_merge(
            $paginator->toArray(),
            ['counts' => $counts]
        ));
    }

    public function update(Request $request, QuoteRequest $quoteRequest): JsonResponse
    {
        $validated = $request->validate([
            'status'      => ['sometimes', 'string', 'in:new,contacted,qualified,converted,rejected'],
            'admin_notes' => ['sometimes', 'nullable', 'string', 'max:3000'],
        ]);

        if (array_key_exists('status', $validated)) {
            $newStatus = $validated['status'];
            if ($newStatus !== 'new' && $quoteRequest->contacted_at === null) {
                $quoteRequest->contacted_at = now();
            }
            $quoteRequest->status = $newStatus;
        }

        if (array_key_exists('admin_notes', $validated)) {
            $quoteRequest->admin_notes = $validated['admin_notes'] !== null
                ? trim(strip_tags($validated['admin_notes']))
                : null;
        }

        $quoteRequest->save();

        return response()->json($quoteRequest->fresh());
    }

    public function destroy(QuoteRequest $quoteRequest): JsonResponse
    {
        $quoteRequest->delete();

        return response()->json([
            'message' => 'Quote request deleted successfully.',
        ]);
    }
}
