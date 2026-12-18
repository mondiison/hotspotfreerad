<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Super-admin pages for landing-page content (2026-12-18, Phase 2). */
class MarketingContentController extends Controller
{
    public function routerCatalog(Request $request): View
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        return view('admin.marketing.router-catalog');
    }

    public function testimonials(Request $request): View
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        return view('admin.marketing.testimonials');
    }
}
