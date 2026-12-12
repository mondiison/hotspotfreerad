<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\View\View;

class HotspotTemplateController extends Controller
{
    public function index(): View
    {
        return view('admin.hotspot-template.index');
    }
}
