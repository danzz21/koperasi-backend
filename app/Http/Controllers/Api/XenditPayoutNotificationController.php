<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\EwalletPayoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class XenditPayoutNotificationController extends Controller
{
    public function __construct(private readonly EwalletPayoutService $payouts) {}

    public function handle(Request $request): JsonResponse
    {
        $result = $this->payouts->handleWebhook(
            $request->all(),
            $request->header('x-callback-token'),
        );

        return response()->json(['message' => $result['message']], $result['status']);
    }
}
