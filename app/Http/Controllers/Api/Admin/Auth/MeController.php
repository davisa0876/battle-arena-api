<?php

namespace App\Http\Controllers\Api\Admin\Auth;

use App\Domain\Admin\Models\AdminUser;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\AdminUserResource;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function __invoke(Request $request): AdminUserResource
    {
        /** @var AdminUser $admin */
        $admin = $request->user();

        return (new AdminUserResource($admin->load('roles')))
            ->additional(['meta' => ['csrf_token' => $request->session()->token()]]);
    }
}
