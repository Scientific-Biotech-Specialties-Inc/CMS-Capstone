<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Payloads\AttachContractPayload;
use App\Services\ContractService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

final class AttachContractRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(ContractService $contracts): array
    {
        return [
            'contract_id' => [
                'required',
                'integer',
                static function (string $attribute, mixed $value, Closure $fail) use ($contracts): void {
                    if (!$contracts->contractExists((int) $value)) {
                        $fail('The selected contract id is invalid.');
                    }
                },
            ],
        ];
    }

    public function toPayload(string $vendorType, int $vendorId, int $attachedBy): AttachContractPayload
    {
        return new AttachContractPayload(
            vendorType: $vendorType,
            vendorId: $vendorId,
            contractId: (int) $this->input('contract_id'),
            attachedBy: $attachedBy
        );
    }
}
