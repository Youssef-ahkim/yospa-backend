<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\PlatformAuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class PlatformUserController extends Controller
{
    private function escapeLike(string $value, string $char = '='): string
    {
        return str_replace(
            [$char, '%', '_'],
            [$char . $char, $char . '%', $char . '_'],
            $value
        );
    }

    public function index(Request $request)
    {
        $request->validate([
            'page'     => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:100',
            'search'   => 'sometimes|nullable|string|max:255',
            'spa_id'   => 'sometimes|nullable|integer',
            'role'     => 'sometimes|nullable|string|in:owner,admin,staff',
            'activity' => 'sometimes|nullable|string|in:online,active_7d,inactive_14d,never',
            'sort'     => 'sometimes|nullable|string|in:last_seen_desc,last_seen_asc,name_asc,name_desc',
        ]);

        $onlineCutoff = now()->subMinutes(User::ONLINE_WINDOW_MINUTES);
        $active7dCutoff = now()->subDays(7);
        $inactive14dCutoff = now()->subDays(14);

        $query = User::query()
            ->whereNotNull('spa_id')
            ->where('role', '!=', 'superuser')
            ->with('spa:id,name,slug,status');

        if ($request->filled('spa_id')) {
            $query->where('spa_id', (int) $request->input('spa_id'));
        }

        if ($request->filled('role')) {
            $query->where('role', $request->input('role'));
        }

        if ($request->filled('search')) {
            $term = $this->escapeLike(mb_strtolower(trim($request->input('search')), 'UTF-8'), '=');
            $pattern = "%{$term}%";
            $query->where(function ($q) use ($pattern) {
                $q->whereRaw("LOWER(name) LIKE ? ESCAPE '='", [$pattern])
                  ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '='", [$pattern])
                  ->orWhereHas('spa', function ($sq) use ($pattern) {
                      $sq->whereRaw("LOWER(name) LIKE ? ESCAPE '='", [$pattern]);
                  });
            });
        }

        if ($request->filled('activity')) {
            match ($request->input('activity')) {
                'online'       => $query->where('last_seen_at', '>=', $onlineCutoff),
                'active_7d'    => $query->where('last_seen_at', '>=', $active7dCutoff),
                'inactive_14d' => $query->where(function ($q) use ($inactive14dCutoff) {
                    $q->whereNull('last_seen_at')
                      ->orWhere('last_seen_at', '<', $inactive14dCutoff);
                }),
                'never'        => $query->whereNull('last_seen_at'),
                default        => null,
            };
        }

        $sort = $request->input('sort', 'last_seen_desc');
        match ($sort) {
            'last_seen_asc' => $query->orderByRaw('CASE WHEN last_seen_at IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('last_seen_at', 'asc')
                ->orderBy('id', 'asc'),
            'name_asc'      => $query->orderBy('name', 'asc')->orderBy('id', 'asc'),
            'name_desc'     => $query->orderBy('name', 'desc')->orderBy('id', 'desc'),
            default         => $query->orderByRaw('CASE WHEN last_seen_at IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('last_seen_at', 'desc')
                ->orderBy('id', 'desc'),
        };

        $perPage = min((int) $request->input('per_page', 25), 100);
        $paginator = $query->paginate($perPage)->withQueryString();

        $paginator->through(function (User $user) use ($onlineCutoff) {
            return [
                'id'           => $user->id,
                'name'         => $user->name,
                'email'        => $user->email,
                'role'         => $user->role,
                'is_active'    => (bool) $user->is_active,
                'spa_id'       => $user->spa_id,
                'spa'          => $user->spa ? [
                    'id'     => $user->spa->id,
                    'name'   => $user->spa->name,
                    'slug'   => $user->spa->slug,
                    'status' => $user->spa->status,
                ] : null,
                'last_seen_at' => $user->last_seen_at?->toIso8601String(),
                'is_online'    => $user->last_seen_at !== null
                    && $user->last_seen_at->greaterThanOrEqualTo($onlineCutoff),
                'created_at'   => $user->created_at?->toIso8601String(),
            ];
        });

        $baseTenantUsers = User::query()
            ->whereNotNull('spa_id')
            ->where('role', '!=', 'superuser');

        $counts = [
            'total'        => (clone $baseTenantUsers)->count(),
            'online'       => (clone $baseTenantUsers)->where('last_seen_at', '>=', $onlineCutoff)->count(),
            'active_7d'    => (clone $baseTenantUsers)->where('last_seen_at', '>=', $active7dCutoff)->count(),
            'inactive_14d' => (clone $baseTenantUsers)->where(function ($q) use ($inactive14dCutoff) {
                $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<', $inactive14dCutoff);
            })->count(),
            'never'        => (clone $baseTenantUsers)->whereNull('last_seen_at')->count(),
        ];

        return response()->json(array_merge(
            $paginator->toArray(),
            ['counts' => $counts]
        ));
    }

    public function update(Request $request, $id)
    {
        $user = User::find($id);

        // 404 for the superuser account or any user without a spa
        if (! $user || $user->role === 'superuser' || $user->spa_id === null) {
            return response()->json([
                'message' => 'User not found.',
            ], 404);
        }

        $validated = $request->validate([
            'name'      => 'sometimes|string|max:255',
            'email'     => 'sometimes|email|max:255',
            'role'      => 'sometimes|string|in:owner,admin,staff',
            'is_active' => 'sometimes|boolean',
            'password'  => 'sometimes|string|min:8',
        ]);

        if (array_key_exists('email', $validated)) {
            $exists = User::whereRaw('LOWER(email) = ?', [strtolower($validated['email'])])
                ->where('id', '!=', $user->id)
                ->exists();

            if ($exists) {
                return response()->json([
                    'message' => 'The email has already been taken.',
                    'errors'  => [
                        'email' => ['The email has already been taken.'],
                    ],
                ], 422);
            }
        }

        // 409 guard: cannot deactivate or demote the last active owner of that spa
        if ($user->role === 'owner') {
            $demoting = isset($validated['role']) && $validated['role'] !== 'owner';
            $deactivating = array_key_exists('is_active', $validated) && ! $validated['is_active'];

            if ($demoting || $deactivating) {
                $otherActiveOwners = User::where('spa_id', $user->spa_id)
                    ->where('role', 'owner')
                    ->where('is_active', true)
                    ->where('id', '!=', $user->id)
                    ->count();

                if ($otherActiveOwners === 0) {
                    return response()->json([
                        'message' => 'Cannot deactivate or change role of the last active owner.',
                    ], 409);
                }
            }
        }

        $data = [];
        $metaChanges = [];
        $revokeTokens = false;

        if (array_key_exists('name', $validated)) {
            $data['name'] = $validated['name'];
            $metaChanges['name'] = $validated['name'];
        }

        if (array_key_exists('email', $validated)) {
            $data['email'] = $validated['email'];
            $metaChanges['email'] = $validated['email'];
        }

        if (array_key_exists('role', $validated)) {
            $data['role'] = $validated['role'];
            $metaChanges['role'] = $validated['role'];
            if ($validated['role'] !== $user->role) {
                $revokeTokens = true;
            }
        }

        if (array_key_exists('is_active', $validated)) {
            $data['is_active'] = $validated['is_active'];
            $metaChanges['is_active'] = $validated['is_active'];
            if (! $validated['is_active']) {
                $revokeTokens = true;
            }
        }

        if (! empty($validated['password'])) {
            $data['password'] = Hash::make($validated['password']);
            $metaChanges['password_updated'] = true;
            $revokeTokens = true;
        }

        if ($revokeTokens) {
            $user->tokens()->delete();
        }

        $user->update($data);

        PlatformAuditLog::create([
            'actor_user_id' => $request->user()->id,
            'action'        => 'user.update',
            'subject_type'  => 'user',
            'subject_id'    => $user->id,
            'spa_id'        => $user->spa_id,
            'meta'          => $metaChanges,
            'ip'            => $request->ip(),
            'created_at'    => now(),
        ]);

        return response()->json([
            'message' => 'User updated successfully',
            'user'    => [
                'id'           => $user->id,
                'name'         => $user->name,
                'email'        => $user->email,
                'role'         => $user->role,
                'is_active'    => (bool) $user->is_active,
                'last_seen_at' => $user->last_seen_at?->toIso8601String(),
                'is_online'    => $user->isOnline(),
            ],
        ]);
    }
}
