<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Contract;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

final class ContractService
{
    public function usesLocalContractsTable(): bool
    {
        return Schema::hasTable('contracts');
    }

    public function contractExists(int $contractId): bool
    {
        if ($contractId <= 0) {
            return false;
        }

        if ($this->usesLocalContractsTable()) {
            return Contract::where('contract_id', $contractId)->exists();
        }

        return $this->getContractsByIds([$contractId])->has($contractId);
    }

    /**
     * @param array<int, int|string> $contractIds
     * @return Collection<int, array<string, mixed>>
     */
    public function getContractsByIds(array $contractIds): Collection
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $contractIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($ids === []) {
            return collect();
        }

        if ($this->usesLocalContractsTable()) {
            return Contract::whereIn('contract_id', $ids)->get()
                ->mapWithKeys(static fn (Contract $contract): array => [
                    (int) $contract->contract_id => [
                        'contract_id'   => (int) $contract->contract_id,
                        'contract_code' => $contract->contract_code,
                        'description'   => $contract->description,
                        'bp_name'       => $contract->bp_name,
                        'start_date'    => $contract->start_date?->toDateString(),
                        'end_date'      => $contract->end_date?->toDateString(),
                    ],
                ]);
        }

        $baseUrl = rtrim((string) config('services.contract.url', ''), '/');
        $secret = (string) (config('services.contract.secret') ?: config('services.internal.secret', ''));
        if ($baseUrl === '' || $secret === '') {
            return collect();
        }

        try {
            $response = Http::connectTimeout(3)->timeout(8)->withHeaders([
                'Accept'            => 'application/json',
                'X-Internal-Secret' => $secret,
            ])->get("{$baseUrl}/internal/contracts/by-ids", [
                'ids' => implode(',', $ids),
            ]);

            if (!$response->successful()) {
                Log::warning('ContractService by-ids lookup failed', [
                    'status' => $response->status(),
                    'ids'    => $ids,
                ]);
                return collect();
            }

            $rows = $response->json('data') ?? [];
            return collect($rows)
                ->filter(static fn ($row): bool => is_array($row) && isset($row['contract_id']))
                ->keyBy(static fn (array $row): int => (int) $row['contract_id']);
        } catch (\Throwable $e) {
            Log::warning('ContractService by-ids lookup error: ' . $e->getMessage());
            return collect();
        }
    }
}
