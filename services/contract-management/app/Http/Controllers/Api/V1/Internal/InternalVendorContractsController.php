<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Internal;

use App\Http\Controllers\Controller;
use App\Models\Contract;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class InternalVendorContractsController extends Controller
{
    public function byIds(Request $request): JsonResponse
    {
        $rawIds = (string) $request->query('ids', '');
        $ids = array_values(array_unique(array_filter(
            array_map('intval', explode(',', $rawIds)),
            static fn (int $id): bool => $id > 0
        )));

        if ($ids === []) {
            return response()->json(['data' => []]);
        }

        $contracts = Contract::whereIn('contract_id', $ids)->get();

        $data = $contracts->map(static fn (Contract $contract): array => [
            'contract_id'   => (int) $contract->contract_id,
            'contract_code' => $contract->contract_code,
            'bp_name'       => $contract->bp_name,
            'description'   => $contract->description,
            'start_date'    => $contract->start_date?->toDateString(),
            'end_date'      => $contract->end_date?->toDateString(),
        ])->values();

        return response()->json(['data' => $data]);
    }
}
