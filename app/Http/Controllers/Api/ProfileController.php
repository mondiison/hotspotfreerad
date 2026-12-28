<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\UserResource;
use App\Services\ProfileService;
use Illuminate\Http\Request;

/**
 * The signed-in user's own profile from the app (2026-12-27): name, photo
 * and password, using the same rules as the web profile page. Open to every
 * role, since it only ever touches the caller's own account.
 */
class ProfileController extends Controller
{
    public function update(Request $request, ProfileService $profiles): UserResource
    {
        $data = $request->validate($profiles->rules());

        return new UserResource($profiles->update($request->user(), $data)->load('tenant'));
    }
}
