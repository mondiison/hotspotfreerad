<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "Try the new look" switch (2026-12-26, web redesign). Flips the signed-in
 * user's own preference and returns them to the page they were on.
 */
class LookController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $user = $request->user();
        $user->forceFill(['new_ui' => ! $user->new_ui])->save();

        return redirect()->back();
    }
}
