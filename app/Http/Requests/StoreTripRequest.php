<?php

namespace App\Http\Requests;

use App\Models\Trip;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTripRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('create', Trip::class) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::buildRules();
    }

    /**
     * Shared rules, reused by the Livewire component's own validate() call
     * so the Form Request stays the single source of truth. `status` is
     * deliberately absent — every trip captured through the UI is entered
     * after the fact, so the component always sets `status = completed`
     * itself rather than asking for it. `actual_end` ("fecha de
     * realización") defaults to today in the component but stays editable,
     * since a trip is sometimes entered a few days after it actually
     * happened (owner request, 2026-10-11). `price` is absent too: it is the
     * sum of the charges, computed by the system (docs/decisions/0005).
     *
     * @param  list<int>  $customerOptionalRows  Indexes of charges that were
     *                                           recorded before a customer
     *                                           was required and have none.
     * @return array<string, mixed>
     */
    public static function buildRules(array $customerOptionalRows = []): array
    {
        return [
            'truck_id' => ['required', 'integer', 'exists:trucks,id'],
            'driver_id' => ['required', 'integer', 'exists:drivers,id'],
            'route_id' => ['required', 'integer', 'exists:routes,id'],
            // Required: defaults from route.standard_km, but always
            // authoritative once set (docs/decisions/0002).
            'distance' => ['required', 'numeric', 'min:0.01'],
            'distance_estimated' => ['nullable', 'boolean'],
            // A trip can't be completed in the future.
            'actual_end' => ['required', 'date', 'before_or_equal:today'],
            'charges' => ['required', 'array', 'min:1', 'max:20'],
            'charges.*.customer_id' => Rule::forEach(fn (mixed $value, string $attribute): array => [
                in_array((int) explode('.', $attribute)[1], $customerOptionalRows, true) ? 'nullable' : 'required',
                'integer',
                Rule::exists('customers', 'id')->whereNull('deleted_at'),
            ]),
            'charges.*.amount' => ['required', 'numeric', 'min:0.01'],
            'charges.*.description' => ['nullable', 'string', 'max:150'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function chargeMessages(): array
    {
        return [
            'charges.required' => 'Agrega al menos un cobro.',
            'charges.*.customer_id.required' => 'Elige el cliente de este cobro.',
            'charges.*.amount.required' => 'Escribe el monto de este cobro.',
            'charges.*.amount.min' => 'El monto debe ser mayor que cero.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return self::chargeMessages();
    }
}
