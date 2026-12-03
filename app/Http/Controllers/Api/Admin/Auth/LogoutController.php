<?php

namespace App\Http\Controllers\Api\Admin\Auth;

use App\Application\Admin\Auth\AdminSessionService;
use App\Domain\Admin\Models\AdminUser;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LogoutController extends Controller
{
    public function __construct(
        private readonly AdminSessionService $sessions,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->user();

        $this->sessions->logout($request, $admin);

        // The session was destroyed, so hand back the replacement token for the next sign-in.
        return response()->json([
            'message' => __('admin.logged_out'),
            'meta' => ['csrf_token' => $request->session()->token()],
        ]);
    }
}
