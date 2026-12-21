<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\VendorReimbursements;

use App\Services\SermsReimbursementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Inbound webhook for SERMS to push created/updated reimbursements immediately
 * into CMS's vendor_reimbursements store and trigger real-time SSE updates.
 */
final class WebhookController
{
    public function __invoke(Request $request, SermsReimbursementService $service): JsonResponse
    {
        if ($request->has('reimbursements') && is_array($request->input('reimbursements'))) {
            $items = $request->input('reimbursements');
        } elseif ($request->has('data') && is_array($request->input('data'))) {
            $data = $request->input('data');
            $items = array_is_list($data) ? $data : [$data];
        } else {
            $raw = $request->all();
            $items = array_is_list($raw) ? $raw : [$raw];
        }

        if ($items === [] || !is_array($items[0] ?? null)) {
            return response()->json(['message' => 'No reimbursement items provided.'], 422);
        }

        if (count($items) > 200) {
            return response()->json(['message' => 'Too many reimbursement items (max 200 per batch).'], 422);
        }

        $validator = Validator::make(['items' => $items], [
            'items'                    => 'required|array|min:1|max:200',
            'items.*'                  => 'required|array',
            'items.*.reimbursement_id' => 'required|integer|min:1',
            'items.*.amount'           => 'nullable|numeric|min:0|max:999999999999.99',
            'items.*.contract_id'      => 'nullable|integer|min:1',
            'items.*.vendor_name'      => 'nullable|string|max:255',
            'items.*.tin_number'       => 'nullable|string|max:100',
            'items.*.reference_no'     => 'nullable|string|max:100',
            'items.*.status'           => 'nullable|string|max:50',
            'items.*.category'         => 'nullable|string|max:100',
            'items.*.description'      => 'nullable|string|max:2000',
            'items.*.employee_name'    => 'nullable|string|max:255',
            'items.*.expense_date'     => 'nullable|date',
            'items.*.created_at'       => 'nullable|date',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $result = $service->ingestFromWebhook($validator->validated()['items']);

        return response()->json([
            'status' => 'ok',
            'data'   => $result,
        ]);
    }
}
