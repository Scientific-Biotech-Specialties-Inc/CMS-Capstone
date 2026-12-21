<?php

namespace App\Http\Controllers;

use App\Models\ContractApprovalStatus;
use App\Models\ContractCategory;
use App\Models\ContractRegion;
use App\Models\ContractStatus;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;

class LookupController extends Controller
{
    private const APPROVAL_HIERARCHY = [
        'Draft'    => 0,
        'Pending'  => 1,
        'Approved' => 2,
        'Rejected' => 3,
    ];

    private const WORKFLOW_HIERARCHY = [
        'SBSI Review'   => 0,
        'Client Review' => 1,
        'For Signing'   => 2,
        'Signed'        => 3,
        'Notarized PDF' => 4,
    ];

    /**
     * Return lookup values for a given type.
     *
     * Supported types:
     *   categories        — contract category names
     *   approval-statuses — Draft | Pending | Approved | Rejected
     *   workflow-statuses — SBSI Review | Client Review | For Signing | Signed | Notarized PDF
     *   regions           — Luzon | Visayas | Mindanao
     *   branches          — SBSI branches synced from auth-service
     */
    public function show(string $type, AuthService $authService): JsonResponse
    {
        return match ($type) {
            'categories' => response()->json([
                'data' => ContractCategory::where('is_active', true)
                    ->orderBy('category_name')
                    ->pluck('category_name'),
            ]),

            'approval-statuses' => response()->json([
                'data' => ContractApprovalStatus::pluck('status_name')
                    ->sortBy(fn (string $name): int => self::APPROVAL_HIERARCHY[$name] ?? 99)
                    ->values(),
            ]),

            'workflow-statuses' => response()->json([
                'data' => ContractStatus::select('status_name', 'color_code')
                    ->get()
                    ->sortBy(fn ($row): int => self::WORKFLOW_HIERARCHY[(string) $row->status_name] ?? 99)
                    ->values(),
            ]),

            'regions' => response()->json([
                'data' => ContractRegion::orderBy('region_name')->pluck('region_name'),
            ]),

            'branches' => response()->json([
                'data' => $authService->getBranches(),
            ]),

            default => response()->json([
                'message' => "Unknown lookup type: '{$type}'.",
            ], 404),
        };
    }
}
