<?php

namespace App\Http\Controllers\Api\Admin\Auth;

use App\Application\Admin\Auth\AdminSessionService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\VerifyMfaRequest;
use App\Http\Resources\Admin\AdminUserResource;
use Illuminate\Http\JsonResponse;

class VerifyMfaController extends Controller
{
    public function __construct(
        private readonly AdminSessionService $sessions,
    ) {}

    public function __invoke(VerifyMfaRequest $request): JsonResponse
    {
        $code = $request->validated('code');
        $recovery = $request->validated('recovery_code');

        $result = $this->sessions->completeMfa(
            $request,
            is_string($code) ? $code : null,
            is_string($recovery) ? $recovery : null,
        );

        $meta = ['csrf_token' => $request->session()->token()];
        if ($result['recovery_codes'] !== null) {
            $meta['recovery_codes'] = $result['recovery_codes'];
        }

        return (new AdminUserResource($result['admin']->load('roles')))
            ->additional(['meta' => $meta])
            ->response()
            ->setStatusCode(200);
    }
}
