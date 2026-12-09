<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Reservation;
use App\Models\Spa;
use App\Models\User;
use Illuminate\Http\Request;

class PlatformStatsController extends Controller
{
    public function index(Request $request)
    {
        $activeSpas = Spa::where('status', 'active')->count();
        $suspendedSpas = Spa::where('status', 'suspended')->count();
        $totalSpas = $activeSpas + $suspendedSpas;

        $totalUsers = User::whereNotNull('spa_id')->count();
        $onlineCutoff = now()->subMinutes(User::ONLINE_WINDOW_MINUTES);
        $onlineUsers = User::whereNotNull('spa_id')
            ->where('last_seen_at', '>=', $onlineCutoff)
            ->count();
        $onlineSpas = User::whereNotNull('spa_id')
            ->where('last_seen_at', '>=', $onlineCutoff)
            ->distinct('spa_id')
            ->count('spa_id');
        $totalClients = Client::withoutGlobalScopes()->count();
        $totalReservations = Reservation::withoutGlobalScopes()->count();

        return response()->json([
            'spas' => [
                'total'     => $totalSpas,
                'active'    => $activeSpas,
                'suspended' => $suspendedSpas,
                'online'    => $onlineSpas,
            ],
            'users'        => $totalUsers,
            'online_users' => $onlineUsers,
            'clients'      => $totalClients,
            'reservations' => $totalReservations,
        ]);
    }
}
