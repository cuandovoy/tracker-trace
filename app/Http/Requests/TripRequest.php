<?php

namespace App\Http\Requests;

use App\Models\Trip;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TripRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Trip::class);
    }

    public function rules(): array
    {
        $company = $this->user()->company_id;

        return [
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('company_id', $company)],
            'origin_location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')->where('company_id', $company)],
            'destination_location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')->where('company_id', $company)],
            'truck_id' => ['required', 'integer', Rule::exists('trucks', 'id')->where('company_id', $company)->whereNull('archived_at')],
            'driver_id' => ['nullable', 'integer', Rule::exists('drivers', 'id')->where('company_id', $company)->whereNull('archived_at')],
            'date' => 'required|date_format:Y-m-d', 'origin' => 'required_without:origin_location_id|nullable|string|max:180', 'destination' => 'required_without:destination_location_id|nullable|string|max:180',
            'cargo' => 'required|string|max:180', 'tons' => 'nullable|numeric|min:0|max:9999', 'planned_km' => 'required|numeric|min:0|max:9999999',
            'notes' => 'nullable|string|max:5000', 'status' => 'sometimes|in:programado,en_viaje,completado',
            'value_amount' => 'nullable|numeric|decimal:0,2|min:0|max:9999999999.99', 'collected' => 'sometimes|boolean', 'viaticos_qty' => 'sometimes|integer|min:0|max:999',
            'actual_km' => 'nullable|required_if:status,completado|numeric|min:0|max:9999999'];
    }
}
