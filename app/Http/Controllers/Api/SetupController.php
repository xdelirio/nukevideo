<?php

namespace App\Http\Controllers\Api;

use App\Data\SetupStepData;
use App\Data\ValidationCheckData;
use App\Http\Controllers\Controller;
use App\Services\SetupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The setup checklist the panel's home page shows an administrator until the installation can take
 * an upload and play it back.
 */
class SetupController extends Controller
{
    public function __construct(private SetupService $setup) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => SetupStepData::collect($this->setup->steps($request->user()))]);
    }

    public function checkStorage(): JsonResponse
    {
        return response()->json(['data' => ValidationCheckData::collect($this->setup->checkStorage())]);
    }
}
