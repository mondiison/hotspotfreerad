<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Models\CustomerNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'notifications' => $request->user()->notifications()->latest()->paginate(20),
        ]);
    }

    public function markRead(Request $request, CustomerNotification $notification): JsonResponse
    {
        abort_unless($notification->customer_account_id === $request->user()->id, 403);

        $notification->forceFill(['read_at' => now()])->save();

        return response()->json(['message' => 'Marked as read.']);
    }
}
