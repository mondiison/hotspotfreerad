<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Services\CustomerSubscriptionAggregationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    public function index(Request $request, CustomerSubscriptionAggregationService $aggregator): JsonResponse
    {
        return response()->json([
            'subscriptions' => $aggregator->forPhone($request->user()->phone),
        ]);
    }
}
