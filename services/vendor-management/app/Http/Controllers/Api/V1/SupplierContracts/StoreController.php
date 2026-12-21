<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\SupplierContracts;

use App\Actions\AttachContractToVendor;
use App\Exceptions\ConflictException;
use App\Http\Requests\AttachContractRequest;
use App\Http\Resources\VendorContractResource;
use App\Services\ContractService;
use App\Services\RealtimeEventPublisher;
use Illuminate\Http\JsonResponse;

final class StoreController
{
    public function __invoke(
        AttachContractRequest $request,
        AttachContractToVendor $action,
        ContractService $contracts,
        int $id
    ): JsonResponse {
        try {
            $attachedBy = (int) $request->get('auth_id');
            $payload = $request->toPayload('supplier', $id, $attachedBy);
            $association = $action->handle($payload);

            if ($contracts->usesLocalContractsTable()) {
                $association->load('contract');
            } else {
                $association->setAttribute(
                    'contract_summary',
                    $contracts->getContractsByIds([(int) $association->contract_id])->get((int) $association->contract_id)
                );
            }

            app(RealtimeEventPublisher::class)->publish('vendors', 'linked', $id, (int) $association->contract_id, $attachedBy);

            return (new VendorContractResource($association))
                ->response()
                ->setStatusCode(201);
        } catch (ConflictException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 409);
        }
    }
}
