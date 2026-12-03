<?php

namespace App\Http\Controllers\Api\Admin\Auth;

use App\Application\Admin\Auth\AdminSessionService;
use App\Application\Admin\Auth\MfaService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\LoginRequest;
use Illuminate\Http\JsonResponse;

class LoginController extends Controller
{
    public function __construct(
        private readonly AdminSessionService $sessions,
        private readonly MfaService $mfa,
    ) {}

    public function __invoke(LoginRequest $request): JsonResponse
    {
        $admin = $this->sessions->beginLogin(
            $request,
            (string) $request->validated('email'),
            (string) $request->validated('password'),
        );

        $data = $admin->hasConfirmedMfa()
            ? ['status' => 'mfa_required']
            : ['status' => 'mfa_enrollment_required', 'enrollment' => $this->mfa->enrollment($admin)];

        return response()->json(['data' => $data + ['csrf_token' => $request->session()->token()]]);
    }
}
