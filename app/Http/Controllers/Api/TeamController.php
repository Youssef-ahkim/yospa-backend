<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Models\Therapist;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TeamController extends Controller
{
    private function escapeLike(string $value, string $char = '='): string
    {
        return str_replace(
            [$char, '%', '_'],
            [$char.$char, $char.'%', $char.'_'],
            $value
        );
    }

    public function index(Request $request)
    {
        $request->validate([
            'page'      => 'sometimes|integer|min:1',
            'per_page'  => 'sometimes|integer|min:1',
            'all'       => 'sometimes|boolean',
            'search'    => 'sometimes|nullable|string|max:255',
            'sort'      => 'sometimes|nullable|string|in:name,sort_order,created_at',
            'direction' => 'sometimes|nullable|string|in:asc,desc,ASC,DESC',
        ]);

        $query = Team::query()->withCount([
            'therapists',
            'therapists as active_therapists_count' => fn ($q) => $q->where('is_active', true),
        ]);

        if (! $request->boolean('all')) {
            $query->where('is_active', true);
        }

        if ($request->filled('search')) {
            $term = $this->escapeLike(mb_strtolower(trim($request->search), 'UTF-8'), '=');
            $pattern = "%{$term}%";
            $query->where(function ($q) use ($pattern) {
                $q->whereRaw("LOWER(name) LIKE ? ESCAPE '='", [$pattern])
                  ->orWhereRaw("LOWER(description) LIKE ? ESCAPE '='", [$pattern]);
            });
        }

        $sort = $request->input('sort', 'sort_order');
        $direction = strtolower($request->input('direction', 'asc'));
        if (! in_array($direction, ['asc', 'desc'], true)) {
            $direction = 'asc';
        }

        if ($sort === 'sort_order') {
            $query->orderBy('sort_order', $direction)
                  ->orderBy('name', 'asc')
                  ->orderBy('id', 'asc');
        } else {
            $query->orderBy($sort, $direction)->orderBy('id', $direction);
        }

        if ($request->has('page') || $request->has('per_page')) {
            $perPage = min((int) $request->input('per_page', 25), 100);
            return response()->json($query->paginate($perPage)->withQueryString());
        }

        return response()->json($query->get())->header('X-Legacy-Unpaginated', '1');
    }

    public function show(Team $team)
    {
        $therapistRelations = [];
        if (method_exists(Therapist::class, 'services')) {
            $therapistRelations[] = 'services:id,name,duration_minutes,price';
        }

        $team->load([
            'therapists' => function ($q) use ($therapistRelations) {
                if (! empty($therapistRelations)) {
                    $q->with($therapistRelations);
                }
            },
        ])->loadCount([
            'therapists',
            'therapists as active_therapists_count' => fn ($q) => $q->where('is_active', true),
        ]);

        return response()->json($team);
    }

    public function store(Request $request)
    {
        $spaId = $request->user()->spa_id;

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:120',
                function ($attribute, $value, $fail) use ($spaId) {
                    $exists = Team::where('spa_id', $spaId)
                        ->whereRaw('LOWER(name) = ?', [strtolower(trim($value))])
                        ->exists();

                    if ($exists) {
                        $fail('A team with this name already exists.');
                    }
                },
            ],
            'slug'        => 'nullable|string|max:140',
            'description' => 'nullable|string|max:1000',
            'color'       => ['sometimes', 'string', 'in:violet,emerald,amber,rose,sky,slate'],
            'is_active'   => 'sometimes|boolean',
            'sort_order'  => 'sometimes|integer|min:0',
        ]);

        if (empty($validated['slug'])) {
            $validated['slug'] = Str::slug($validated['name']);
        }

        $team = Team::create($validated);
        $team->loadCount([
            'therapists',
            'therapists as active_therapists_count' => fn ($q) => $q->where('is_active', true),
        ]);

        return response()->json([
            'message' => 'Team created successfully',
            'team'    => $team,
        ], 201);
    }

    public function update(Request $request, Team $team)
    {
        $spaId = $request->user()->spa_id;

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'string',
                'max:120',
                function ($attribute, $value, $fail) use ($spaId, $team) {
                    $exists = Team::where('spa_id', $spaId)
                        ->where('id', '!=', $team->id)
                        ->whereRaw('LOWER(name) = ?', [strtolower(trim($value))])
                        ->exists();

                    if ($exists) {
                        $fail('A team with this name already exists.');
                    }
                },
            ],
            'slug'        => 'nullable|string|max:140',
            'description' => 'nullable|string|max:1000',
            'color'       => ['sometimes', 'string', 'in:violet,emerald,amber,rose,sky,slate'],
            'is_active'   => 'sometimes|boolean',
            'sort_order'  => 'sometimes|integer|min:0',
        ]);

        if (isset($validated['name']) && empty($validated['slug'])) {
            $validated['slug'] = Str::slug($validated['name']);
        }

        $team->update($validated);
        $team->loadCount([
            'therapists',
            'therapists as active_therapists_count' => fn ($q) => $q->where('is_active', true),
        ]);

        return response()->json([
            'message' => 'Team updated successfully',
            'team'    => $team,
        ]);
    }

    public function destroy(Team $team)
    {
        $team->delete();

        return response()->json([
            'message' => 'Team deleted successfully',
        ]);
    }

    public function assignTherapists(Request $request, Team $team)
    {
        $validated = $request->validate([
            'therapist_ids'   => 'required|array|min:1',
            'therapist_ids.*' => 'integer',
        ]);

        $ids = array_unique($validated['therapist_ids']);
        $spaId = $request->user()->spa_id;

        $therapistCount = Therapist::where('spa_id', $spaId)
            ->whereIn('id', $ids)
            ->count();

        if ($therapistCount !== count($ids)) {
            return response()->json([
                'message' => 'One or more therapists do not belong to this spa.',
                'errors'  => [
                    'therapist_ids' => ['One or more therapists do not belong to this spa.'],
                ],
            ], 422);
        }

        $updatedCount = Therapist::where('spa_id', $spaId)
            ->whereIn('id', $ids)
            ->update(['team_id' => $team->id]);

        return response()->json([
            'message'       => 'Therapists assigned to team successfully',
            'updated_count' => $updatedCount,
        ]);
    }
}
