<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PartnerContracts;

use App\Http\Resources\VendorContractResource;
use App\Models\BusinessPartner;
use App\Models\VendorContractAssociation;
use App\Services\ContractService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class IndexController
{
    public function __invoke(Request $request, ContractService $contracts, string $id): AnonymousResourceCollection
    {
        $partner = BusinessPartner::where('bp_code', $id)->orWhere('partner_id', $id)->first();
        $numericId = $partner ? (int) $partner->partner_id : (int) $id;

        $query = VendorContractAssociation::forVendor('partner', $numericId);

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
