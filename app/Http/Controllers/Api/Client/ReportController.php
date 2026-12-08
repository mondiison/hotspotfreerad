<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Services\ClientSalesReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * JSON mirror of the web Client\ReportController -- same
 * ClientSalesReportService::build() call, just response()->json() instead
 * of a Blade view. Returns the exact same shape the web report's Blade
 * already consumes (filters/presets/summary/shopRows/packageRows), so the
 * mobile screen's model can read it verbatim.
 */
class ReportController extends Controller
{
    public function sales(Request $request, ClientSalesReportService $reports): JsonResponse
    {
        return response()->json($reports->build($request->user(), $request->only(['preset'])));
    }
}
