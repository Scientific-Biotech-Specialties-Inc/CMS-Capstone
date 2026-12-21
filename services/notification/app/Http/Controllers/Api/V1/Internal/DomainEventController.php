<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Internal;

use App\Http\Controllers\Controller;
use App\Services\NotificationEventBroker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * POST /api/internal/domain-events — receives lightweight CRUD/transaction
 * invalidation beacons from peer services (protected by X-Internal-Secret)
 * and publishes them onto the multiplexed SSE stream.
 */
final class DomainEventController extends Controller
{
    public function __invoke(Request $request, NotificationEventBroker $broker): JsonResponse
    {
        if (empty($request->all())) {
            $raw = file_get_contents('php://input');
            if ($raw) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $request->merge($decoded);
                }
            }
        }

        $validator = Validator::make($request->all(), [
            'resource'    => 'required|string|max:60',
            'action'      => 'required|string|max:60',
            'entity_id'   => 'nullable',
            'contract_id' => 'nullable',
            'actor_id'    => 'nullable|integer',
            'timestamp'   => 'nullable|string|max:60',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();
        $broker->publishDomainEvent($data);

        return response()->json(['status' => 'ok'], 202);
    }
}
