<?php

namespace App\Actions;

use App\Models\Customer;
use App\Models\Driver;
use App\Models\Location;
use App\Models\Trip;
use App\Models\Truck;
use App\Support\Audit;
use App\Support\CompanyTransaction;
use Illuminate\Validation\ValidationException;

class ManageTrip
{
    public function save(array $data, ?Trip $trip = null): Trip
    {
        return app(CompanyTransaction::class)->run(function () use ($data, $trip) {
            if ($trip) {
                $trip->refresh();
                $this->require($trip->status === 'programado', 'Solo se pueden editar viajes programados.');
            }
            $status = $trip ? $trip->status : ($data['status'] ?? 'programado');
            $historical = ! $trip && $status === 'completado';
            $this->require(! $historical || auth()->user()->isAdmin(), 'Solo un administrador puede cargar históricos.');
            if ($historical) {
                $this->require($data['date'] <= now(auth()->user()->company->timezone)->toDateString(), 'La fecha histórica no puede ser futura.');
            }
            $truck = Truck::whereNull('archived_at')->findOrFail($data['truck_id']);
            $data['driver_id'] ??= $trip?->driver_id ?? $truck->currentAssignment?->driver_id;
            if (empty($data['driver_id'])) {
                throw ValidationException::withMessages(['driver_id' => 'Seleccioná un chofer o asigná uno al camión.']);
            }
            Driver::whereNull('archived_at')->findOrFail($data['driver_id']);
            $this->require(! isset($data['tons']) || (float) $data['tons'] <= (float) $truck->capacity_tons, 'La carga supera la capacidad del camión.');
            $before = $trip?->getAttributes();
            if (array_key_exists('customer_id', $data)) {
                $customerId = $data['customer_id'] ?: null;
                if (! $trip || (int) $trip->customer_id !== (int) $customerId) {
                    $data['customer_name'] = $customerId ? Customer::findOrFail($customerId)->name : null;
                }
            }
            foreach (['origin', 'destination'] as $field) {
                $key = $field.'_location_id';
                if (! empty($data[$key]) && (! $trip || (int) $trip->$key !== (int) $data[$key] || empty($data[$field]))) {
                    $data[$field] = Location::findOrFail($data[$key])->address;
                }
            }
            unset($data['status'], $data['historical']);
            if (! $historical) {
                unset($data['actual_km']);
            }
            if ($trip) {
                $trip->update($data);
            } else {
                $started = $status === 'en_viaje';
                if ($started) {
                    $this->require($data['date'] <= now(auth()->user()->company->timezone)->toDateString(), 'Un viaje con fecha futura no puede estar en viaje.');
                    $this->requireCanStart($truck, Driver::findOrFail($data['driver_id']), $data['tons'] ?? null);
                }
                $trip = Trip::create([...$data, 'status' => $status, 'historical' => $historical, 'started_at' => $started ? now() : null, 'completed_at' => $historical ? now() : null, 'created_by' => auth()->id()]);
            }
            Audit::record($trip, $before ? 'viaje_editado' : 'viaje_creado', ['before' => $before, 'after' => $trip->getAttributes()]);

            return $trip;
        });
    }

    /**
     * @param  array{value_amount?: ?string, collected?: bool, viaticos_qty?: int}  $data
     */
    public function updateCommercial(Trip $trip, array $data): void
    {
        app(CompanyTransaction::class)->run(function () use ($trip, $data) {
            $trip->refresh();
            $keys = ['value_amount', 'collected', 'viaticos_qty'];
            $before = $trip->only($keys);
            $trip->update(array_intersect_key($data, array_flip($keys)));
            Audit::record($trip, 'viaje_comercial', ['before' => $before, 'after' => $trip->only($keys)]);
        });
    }

    public function transition(Trip $trip, string $target, array $data = []): void
    {
        app(CompanyTransaction::class)->run(function () use ($trip, $target, $data) {
            $trip->refresh();
            $before = $trip->status;
            if ($target === 'en_viaje') {
                $this->require($before === 'programado', 'El viaje ya no está programado.');
                $truck = Truck::findOrFail($trip->truck_id);
                $driver = Driver::findOrFail($trip->driver_id);
                $this->requireCanStart($truck, $driver, $trip->tons);
                $trip->update(['status' => $target, 'started_at' => now()]);
            } elseif ($target === 'completado') {
                $this->require($before === 'en_viaje', 'Solo se puede completar un viaje en curso.');
                $trip->update(['status' => $target, 'actual_km' => $data['actual_km'], 'completed_at' => now()]);
            } else {
                $this->require($target === 'anulado' && $before !== 'anulado', 'Este viaje ya está anulado.');
                $trip->update(['status' => 'anulado', 'cancellation_reason' => $data['cancellation_reason']]);
            }
            Audit::record($trip, 'estado_viaje', ['from' => $before, 'to' => $target, ...$data]);
        });
    }

    private function requireCanStart(Truck $truck, Driver $driver, string|float|int|null $tons): void
    {
        $this->require(! $truck->archived_at && ! $driver->archived_at, 'El camión o chofer está archivado.');
        $this->require(! $truck->maintenance, 'El camión está en mantenimiento.');
        $this->require($tons === null || (float) $tons <= (float) $truck->capacity_tons, 'La carga supera la capacidad actual del camión.');
        $this->require(! Trip::where('status', 'en_viaje')->where(fn ($q) => $q->where('truck_id', $truck->id)->orWhere('driver_id', $driver->id))->exists(), 'El camión o chofer ya tiene un viaje en curso.');
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['operation' => $message]);
        }
    }
}
