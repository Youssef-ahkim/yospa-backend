<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreQuoteRequest;
use App\Models\QuoteRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class QuoteRequestController extends Controller
{
    public function store(StoreQuoteRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $quoteRequest = new QuoteRequest([
            'full_name'      => $validated['full_name'],
            'spa_name'       => $validated['spa_name'],
            'email'          => $validated['email'],
            'phone'          => $validated['phone'],
            'city'           => $validated['city'] ?? null,
            'branches_count' => $validated['branches_count'] ?? 1,
            'team_size'      => $validated['team_size'] ?? null,
            'plan_interest'  => $validated['plan_interest'] ?? 'enterprise',
            'message'        => $validated['message'] ?? null,
            'status'         => 'new',
        ]);

        // System-owned metadata assigned explicitly outside mass-assignment
        $quoteRequest->ip_address = $request->ip();
        $quoteRequest->user_agent = Str::limit((string) $request->userAgent(), 255, '');
        $quoteRequest->save();

        return response()->json([
            'message' => 'Quote request received successfully.',
            'status'  => 'new',
        ], 201);
    }
}
