<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreQuoteRequest;
use App\Mail\NewQuoteRequestMail;
use App\Models\QuoteRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class QuoteRequestController extends Controller
{
    private const ACTIVE_STATUSES = ['new', 'contacted', 'qualified'];

    private function normalizePhone(string $phone): string
    {
        $clean = preg_replace('/[\s\-\.\(\)]+/', '', trim($phone)) ?? '';

        if (str_starts_with($clean, '00212')) {
            return '+212' . substr($clean, 5);
        }

        if (preg_match('/^212([567]\d{8})$/', $clean, $matches)) {
            return '+212' . $matches[1];
        }

        if (preg_match('/^0([567]\d{8})$/', $clean, $matches)) {
            return '+212' . $matches[1];
        }

        return $clean;
    }

    public function store(StoreQuoteRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $normalizedEmail = mb_strtolower(trim($validated['email']), 'UTF-8');
        $normalizedPhone = $this->normalizePhone($validated['phone']);

        // Check for an existing active quote request with the same email
        $duplicateByEmail = QuoteRequest::query()
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->exists();

        // Check for an existing active quote request with the same normalized phone
        $duplicateByPhone = false;
        if (! $duplicateByEmail && $normalizedPhone !== '') {
            $activePhones = QuoteRequest::query()
                ->whereIn('status', self::ACTIVE_STATUSES)
                ->pluck('phone');

            foreach ($activePhones as $existingPhone) {
                if (is_string($existingPhone) && $this->normalizePhone($existingPhone) === $normalizedPhone) {
                    $duplicateByPhone = true;
                    break;
                }
            }
        }

        if ($duplicateByEmail || $duplicateByPhone) {
            return response()->json([
                'code'    => 'ALREADY_REQUESTED',
                'message' => 'Une demande est déjà enregistrée avec cet e-mail ou ce numéro de téléphone. Notre équipe vous contactera très prochainement.',
            ], 409);
        }

        $quoteRequest = new QuoteRequest([
            'full_name'      => $validated['full_name'],
            'spa_name'       => $validated['spa_name'],
            'email'          => $normalizedEmail,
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

        try {
            $recipient = config('mail.quote_recipient', 'contact@yospa.ma');
            if (is_string($recipient) && $recipient !== '') {
                Mail::to($recipient)->send(new NewQuoteRequestMail($quoteRequest));
            }
        } catch (\Throwable $e) {
            Log::error('Failed to send new quote request notification email.', [
                'quote_request_id' => $quoteRequest->id,
                'error'            => $e->getMessage(),
            ]);
        }

        return response()->json([
            'message' => 'Quote request received successfully.',
            'status'  => 'new',
        ], 201);
    }
}
