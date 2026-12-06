<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\VendorReimbursements;

use App\Services\SermsReimbursementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

        $result = $service->ingestFromWebhook($items);

        return response()->json([
            'status' => 'ok',
            'data'   => $result,
        ]);
    }
}
