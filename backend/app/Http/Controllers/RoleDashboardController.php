<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoleDashboardController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $role = $request->user()->role;

        return response()->json([
            'data' => [
                'role' => $role->value,
                'message' => match ($role) {
                    UserRole::Administrator => 'Administrator dashboard',
                    UserRole::Evaluator => 'Evaluator dashboard',
                    UserRole::Student => 'Student dashboard',
                },
            ],
        ]);
    }
}
