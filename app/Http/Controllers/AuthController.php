<?php

namespace App\Http\Controllers;

use App\Data\Auth\LoginData;
use App\Data\Auth\SetupData;
use App\Data\Auth\SetupStatusData;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function __construct(protected AuthService $authService) {}

    public function login(Request $request, LoginData $data): JsonResponse
    {
        $this->authService->login($data->toDatabase());

        $request->session()->regenerate();

        return response()->json(['message' => 'Login successful']);
    }

    public function setupStatus(): JsonResponse
    {
        return response()->json(['data' => new SetupStatusData($this->authService->setupRequired())]);
    }

    public function setup(Request $request, SetupData $data): JsonResponse
    {
        $this->authService->setup($data->toDatabase());

        // Only the panel's requests carry a session (statefulApi). A script calling this with curl
        // still gets its admin, and then signs in or mints a token like any other client.
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        return response()->json(['message' => 'Setup complete'], 201);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->authService->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Logged out successfully']);
    }
}
