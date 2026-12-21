<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Internal;

use App\Http\Controllers\Controller;
use App\Models\BusinessPartner;
use App\Models\Supplier;
use App\Models\VendorContractAssociation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class InternalVendorContractController extends Controller
{
    public function sync(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'contract_id' => 'required|integer|min:1',
            'bp_name'     => 'required|string|max:255',
            'attached_by' => 'nullable|integer',
            'replace'     => 'nullable|boolean',
        ]);

        $contractId = (int) $validated['contract_id'];
        $cleanName = mb_strtolower(trim($validated['bp_name']));
        $replace = (bool) ($validated['replace'] ?? true);
        $attachedBy = $validated['attached_by'] ?? null;

        $vendorType = null;
        $vendorId = null;

        $partner = BusinessPartner::whereRaw('LOWER(TRIM(partner_name)) = ?', [$cleanName])->first();
        if ($partner) {
            $vendorType = 'partner';
            $vendorId = (int) $partner->partner_id;
        } else {
            $supplier = Supplier::whereRaw('LOWER(TRIM(supplier_name)) = ?', [$cleanName])->first();
            if ($supplier) {
                $vendorType = 'supplier';
                $vendorId = (int) $supplier->supplier_id;
            }
        }

        if ($replace) {
            VendorContractAssociation::where('contract_id', $contractId)
                ->when($vendorType && $vendorId, static function ($query) use ($vendorType, $vendorId): void {
                    $query->where(static function ($nested) use ($vendorType, $vendorId): void {
                        $nested->where('vendor_type', '!=', $vendorType)
                            ->orWhere('vendor_id', '!=', $vendorId);
                    });
                })
                ->delete();
        }

        if ($vendorType === null || $vendorId === null) {
            return response()->json([
                'data' => [
                    'linked'      => false,
                    'contract_id' => $contractId,
                ],
            ]);
        }

        $association = VendorContractAssociation::updateOrCreate(
            [
                'vendor_type' => $vendorType,
                'vendor_id'   => $vendorId,
                'contract_id' => $contractId,
            ],
            [
                'attached_by' => $attachedBy,
            ]
        );

        return response()->json([
            'data' => [
                'linked'         => true,
                'association_id' => $association->id,
                'vendor_type'    => $vendorType,
                'vendor_id'      => $vendorId,
                'contract_id'    => $contractId,
            ],
        ]);
    }

    public function destroyByContract(int $contractId): JsonResponse
    {
        $deleted = VendorContractAssociation::where('contract_id', $contractId)->delete();

        return response()->json([
            'data' => [
                'contract_id' => $contractId,
                'deleted'     => $deleted,
            ],
        ]);
    }
}
