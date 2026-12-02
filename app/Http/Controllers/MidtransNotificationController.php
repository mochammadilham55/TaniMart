<?php

namespace App\Http\Controllers;

use App\Services\MidtransQris;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MidtransNotificationController extends Controller
{
    public function __invoke(Request $request, MidtransQris $gateway): JsonResponse
    {
        abort_unless($gateway->applyNotification($request->all()), 403, 'Tanda tangan tidak valid.');

        return response()->json(['status' => 'ok']);
    }
}
