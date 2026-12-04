<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

final class VendorContractResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $summary = $this->resource->getAttribute('contract_summary');
        $model = $this->relationLoaded('contract') ? $this->contract : null;

        $contractData = null;
        if (is_array($summary)) {
            $contractData = [
                'contract_code' => $summary['contract_code'] ?? null,
                'description'   => $summary['description'] ?? null,
                'bp_name'       => $summary['bp_name'] ?? null,
                'start_date'    => $summary['start_date'] ?? null,
                'end_date'      => $summary['end_date'] ?? null,
            ];
        } elseif ($model) {
            $contractData = [
                'contract_code' => $model->contract_code ?? null,
                'description'   => $model->description,
                'bp_name'       => $model->bp_name,
                'start_date'    => $model->start_date?->toDateString(),
                'end_date'      => $model->end_date?->toDateString(),
            ];
        }

        $engagementStatus = 'active';
        $rawEndDate = $contractData['end_date'] ?? null;
        if ($rawEndDate) {
            $days = (int) Carbon::today()->diffInDays(Carbon::parse($rawEndDate), false);
            $engagementStatus = match (true) {
                $days < 0 => 'expired',
                $days <= 30 => 'expiring',
                default => 'active',
            };
        }

        return [
            'association_id'    => $this->id,
            'contract_id'       => $this->contract_id,
            'vendor_type'       => $this->vendor_type,
            'vendor_id'         => $this->vendor_id,
            'engagement_status' => $engagementStatus,
            'contract'          => $contractData,
            'attached_by'       => $this->attached_by,
            'created_at'        => $this->created_at?->toIso8601String(),
        ];
    }
}
