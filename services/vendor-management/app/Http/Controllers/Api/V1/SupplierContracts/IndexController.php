<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\SupplierContracts;

use App\Http\Resources\VendorContractResource;
use App\Models\VendorContractAssociation;
use App\Services\ContractService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class IndexController
{
    public function __invoke(Request $request, ContractService $contracts, int $id): AnonymousResourceCollection
    {
        $query = VendorContractAssociation::forVendor('supplier', $id);

        if ($request->get('auth_role') === 'Sales') {
            $query->attachedBy((int) $request->get('auth_id'));
        }

        if ($contracts->usesLocalContractsTable()) {
            return VendorContractResource::collection($query->with('contract')->get());
        }

        $associations = $query->get();
        $summaries = $contracts->getContractsByIds($associations->pluck('contract_id')->all());
        $associations->each(static function (VendorContractAssociation $assoc) use ($summaries): void {
            $assoc->setAttribute('contract_summary', $summaries->get((int) $assoc->contract_id));
        });

        return VendorContractResource::collection($associations);
    }
}
