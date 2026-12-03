<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DashboardSummaryService;
use Illuminate\Http\JsonResponse;

/**
 * "Jendela" Superapps: GET /api/v1/superapps/dashboard
 * Dipanggil SERVER Superapps (bukan browser) dengan header X-Superapps-Key.
 * Detail lengkap tetap dibuka lewat "pintu" SSO (/sso#tiket=...).
 */
class SuperappsDashboardController extends Controller
{
    public function __invoke(DashboardSummaryService $summary): JsonResponse
    {
        return response()->json(['data' => $summary->summary()]);
    }
}
