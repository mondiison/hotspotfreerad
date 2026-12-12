<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CustomerContactDirectoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Customer/subscription management" mobile gap (2026-12-12) -- the
 * mobile sibling of Admin\CustomerContactController/DocsIndex-adjacent
 * directory page, reusing CustomerContactDirectoryService::uniqueContacts()
 * directly (it was already framework-light and Livewire-free, built as a
 * reusable Collection-returning service, so this needed no duplication at
 * all). Gated by StaffPermissions::CUSTOMERS, the exact same permission
 * admin.customer-contacts already requires.
 */
class CustomerContactController extends Controller
{
    public function index(Request $request, CustomerContactDirectoryService $directory): JsonResponse
    {
        $validated = $request->validate(['shop_id' => ['nullable', 'integer']]);

        $contacts = $directory->uniqueContacts($request->user(), $validated['shop_id'] ?? null);

        return response()->json(['data' => $contacts->values()]);
    }
}
