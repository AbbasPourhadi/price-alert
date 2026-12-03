<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreAlertRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'expires_at' => [
                'bail',
                'nullable',
                'date',
                function (string $attribute, string $value, Closure $fail): void {
                    if (CarbonImmutable::parse($value)->lessThanOrEqualTo(CarbonImmutable::now())) {
                        $fail('validation.after')->translate(['date' => 'now']);
                    }
                },
            ],
            'target_price' => [
                'bail',
                'required',
                function (string $attribute, mixed $value, Closure $fail): void {
                    // Laravel's integer rule can coerce JSON booleans and floats to strings.
                    if (! is_int($value) && ! is_string($value)) {
                        $fail('validation.integer')->translate();
                    }
                },
                'integer',
                'min:1',
            ],
        ];
    }
}
