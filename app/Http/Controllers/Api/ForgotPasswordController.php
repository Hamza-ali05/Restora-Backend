<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PasswordResetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ForgotPasswordController extends Controller
{
    public function __invoke(Request $request, PasswordResetService $resets): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $resets->sendResetLink($data['email']);

        return response()->json([
            'message' => 'If that email is registered, a reset link has been sent.',
        ]);
    }
}
