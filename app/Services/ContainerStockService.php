<?php

namespace App\Services;

use App\Exceptions\HarvestStockException;
use App\Exceptions\StockConcurrencyException;
use App\Models\Container;
use App\Models\ContainerCurrentState;
use App\Models\ContainerHistory;
use App\Models\Harvest;
use App\Models\HarvestStock;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

/**
 * ContainerStockService
 *
 * Fuente de verdad para todos los movimientos de stock de cosecha/contenedor.
 *
 * Reglas semánticas de Container.used_capacity y ContainerCurrentState.current_quantity:
 *   - Crear cosecha      → sube (físico)
 *   - Ajustar peso       → sube/baja (físico)
 *   - Eliminar cosecha   → baja (físico)
 *   - Reservar (draft)   → SIN cambio (las uvas siguen en el contenedor)
 *   - Confirmar venta    → baja (las uvas salen físicamente)
 *   - Revertir venta     → sube (las uvas vuelven)
 *   - Cancelar draft     → SIN cambio
 *   - Cancelar sent      → sube (las uvas vuelven)
 */
class ContainerStockService
{
    use DetectsConcurrencyErrors;

    /**
     * Ejecuta la operación en una transacción completa y traduce los conflictos de concurrencia.
     * Orden de bloqueo: factura, cosechas (por id), contenedores (por id), libro y estados. Quien
     * escriba una factura o sus líneas debe entrar por withInvoiceLocked().
     * El libro va detrás porque su lectura bloquea el hueco donde inserta la cosecha anterior.
     * Con más de un intento, la operación debe releer sus modelos y no producir efectos externos.
     *
     * @throws StockConcurrencyException
     */
    public function atomically(callable $operation, int $attempts = 1): mixed
    {
        try {
            return DB::transaction($operation, $attempts);
        } catch (PDOException $e) {
            if (! $this->causedByConcurrencyError($e)) {
                throw $e;
            }

            throw new StockConcurrencyException($e);
        }
    }

    // -------------------------------------------------------------------------
    // Operaciones de cosecha
    // -------------------------------------------------------------------------

    /**
     * Registra el stock inicial al crear una cosecha y actualiza el contenedor.
     */
    public function initializeStock(Harvest $harvest): void
    {
        DB::transaction(function () use ($harvest) {
            HarvestStock::create([
                'harvest_id' => $harvest->id,
                'container_id' => $harvest->container_id,
                'user_id' => $harvest->activity->user_id ?? Auth::id(),
                'movement_type' => 'initial',
                'quantity_change' => $harvest->total_weight,
                'quantity_after' => $harvest->total_weight,
                'available_qty' => $harvest->total_weight,
                'reserved_qty' => 0,
                'sold_qty' => 0,
                'gifted_qty' => 0,
                'lost_qty' => 0,
                'notes' => __('Registro inicial de cosecha'),
            ]);

            if ($harvest->container_id) {
                $container = Container::lockForUpdate()->find($harvest->container_id);
                if ($container) {
                    if (! $container->hasAvailableCapacity((float) $harvest->total_weight)) {
                        throw HarvestStockException::capacity(
                            "El contenedor '{$container->name}' no tiene capacidad suficiente. ".
                            "Disponible: {$container->getAvailableCapacity()} kg, ".
                            "Requerido: {$harvest->total_weight} kg"
                        );
                    }

                    $container->incrementUsedCapacity((float) $harvest->total_weight);

                    ContainerCurrentState::updateOrCreate(
                        ['container_id' => $container->id, 'harvest_id' => $harvest->id],
                        [
                            'current_quantity' => $harvest->total_weight,
                            'available_qty' => $harvest->total_weight,
                            'reserved_qty' => 0,
                            'sold_qty' => 0,
                            'has_subproducts' => false,
                        ]
                    );

                    $this->recordHistory($container, $harvest, 'fill', (float) $harvest->total_weight);
                }
            }

            Log::info('[ContainerStockService] Stock inicial registrado', [
                'harvest_id' => $harvest->id,
                'total_weight' => $harvest->total_weight,
                'container_id' => $harvest->container_id,
            ]);
        });
    }

    /**
     * Ajusta el stock cuando cambia el peso total de la cosecha.
     * Afecta únicamente al available_qty (lo vendido/reservado no se toca).
     *
     * @throws \Exception Si el contenedor no tiene capacidad para el incremento.
     */
    public function adjustWeight(Harvest $harvest, float $oldWeight, float $newWeight): void
    {
        DB::transaction(function () use ($harvest, $oldWeight, $newWeight) {
            $difference = $newWeight - $oldWeight;
            $containerId = $this->lockHarvest($harvest);
            $containers = $this->lockContainersInOrder($harvest->container_id);
            $lastStock = $this->requireLedger($harvest);
            $this->assertCurrent($harvest, $containerId, $harvest->container_id, $lastStock);
            $container = $containers[$harvest->container_id] ?? null;
            $state = $this->stateFor($container, $harvest);
            $physical = $this->accreditedRemainder($container, $harvest, $state, $lastStock);
            $physicalAfter = $physical + $difference;
            $availableAfter = (float) $lastStock->available_qty + $difference;

            if ($physicalAfter < -0.001 || $availableAfter < -0.001) {
                throw HarvestStockException::unaccountable(
                    "El nuevo peso ({$newWeight} kg) es inferior a lo ya vendido o reservado de la cosecha #{$harvest->id}. ".
                    'Corrige primero las ventas o reservas.'
                );
            }

            $physicalAfter = max(0.0, $physicalAfter);
            $availableAfter = max(0.0, $availableAfter);

            HarvestStock::create([
                'harvest_id' => $harvest->id,
                'container_id' => $harvest->container_id,
                'user_id' => Auth::id(),
                'movement_type' => 'adjustment',
                'quantity_change' => $difference,
                'quantity_after' => $lastStock->quantity_after + $difference,
                'available_qty' => $availableAfter,
                'reserved_qty' => $lastStock->reserved_qty,
                'sold_qty' => $lastStock->sold_qty,
                'gifted_qty' => $lastStock->gifted_qty,
                'lost_qty' => $lastStock->lost_qty,
                'notes' => sprintf(
                    'Ajuste de peso: %s kg → %s kg (%+.3f kg)',
                    $oldWeight,
                    $newWeight,
                    $difference
                ),
            ]);

            if ($container) {
                $this->applyWeightDifferenceToContainer($container, $harvest, $state, $difference, $physicalAfter, $availableAfter);
            }

            Log::info('[ContainerStockService] Peso ajustado', [
                'harvest_id' => $harvest->id,
                'old_weight' => $oldWeight,
                'new_weight' => $newWeight,
                'difference' => $difference,
                'physical_after' => $physicalAfter,
            ]);
        });
    }

    /**
     * Existencia física que tendría la cosecha en un nuevo contenedor si su peso pasara a $newWeight.
     * Lectura sin bloqueos, para prechequeos orientativos: la autoridad es adjustAndTransfer.
     */
    public function physicalQuantityIfWeightBecomes(Harvest $harvest, float $newWeight): float
    {
        $state = $harvest->container_id
            ? ContainerCurrentState::where('container_id', $harvest->container_id)->where('harvest_id', $harvest->id)->first()
            : null;
        $lastStock = HarvestStock::where('harvest_id', $harvest->id)->orderByDesc('id')->first();
        $current = (float) $harvest->total_weight;
        $physical = $this->physicalRemainder($harvest, $state, $lastStock, $current, false);

        return max(0.0, $physical + $newWeight - $current);
    }

    /**
     * Transfiere la cosecha de un contenedor a otro.
     *
     * Mueve únicamente la existencia física restante (ContainerCurrentState.current_quantity):
     * lo ya vendido salió del contenedor y total_weight conserva el peso histórico.
     * La reserva viaja con la cosecha; lo vendido queda como histórico en la fila de origen.
     *
     * @throws \Exception Si el contenedor destino no tiene capacidad.
     */
    public function transferContainer(Harvest $harvest, ?int $oldContainerId, ?int $newContainerId): void
    {
        DB::transaction(function () use ($harvest, $oldContainerId, $newContainerId) {
            $containerId = $this->lockHarvest($harvest);
            $containers = $this->lockContainersInOrder($oldContainerId, $newContainerId);
            $lastStock = $this->requireLedger($harvest);
            $this->assertCurrent($harvest, $containerId, $oldContainerId, $lastStock);
            $oldState = $this->stateFor($containers[$oldContainerId] ?? null, $harvest);
            $physical = $this->accreditedRemainder($containers[$oldContainerId] ?? null, $harvest, $oldState, $lastStock);
            $reserved = (float) $lastStock->reserved_qty;
            $available = (float) $lastStock->available_qty;

            if ($oldContainerId && isset($containers[$oldContainerId])) {
                $this->releaseFromContainer($containers[$oldContainerId], $harvest, $oldState, $physical);
            }

            if ($newContainerId && isset($containers[$newContainerId])) {
                $this->receiveInContainer($containers[$newContainerId], $harvest, $physical, $available, $reserved);
            }

            Log::info('[ContainerStockService] Contenedor transferido', [
                'harvest_id' => $harvest->id,
                'old_container_id' => $oldContainerId,
                'new_container_id' => $newContainerId,
                'physical_moved' => $physical,
            ]);
        });
    }

    /**
     * Ajusta el peso Y cambia de contenedor en una sola operación atómica.
     * Libera del contenedor antiguo la existencia física anterior e ingresa en el destino
     * la existencia física resultante (anterior + variación de peso).
     *
     * @throws \Exception Si el destino no tiene capacidad o el ajuste dejaría existencias negativas.
     */
    public function adjustAndTransfer(Harvest $harvest, float $oldWeight, float $newWeight, ?int $oldContainerId, ?int $newContainerId): void
    {
        DB::transaction(function () use ($harvest, $oldWeight, $newWeight, $oldContainerId, $newContainerId) {
            $difference = $newWeight - $oldWeight;
            $containerId = $this->lockHarvest($harvest);
            $containers = $this->lockContainersInOrder($oldContainerId, $newContainerId);
            $lastStock = $this->requireLedger($harvest);
            $this->assertCurrent($harvest, $containerId, $oldContainerId, $lastStock);
            $oldState = $this->stateFor($containers[$oldContainerId] ?? null, $harvest);
            $physical = $this->accreditedRemainder($containers[$oldContainerId] ?? null, $harvest, $oldState, $lastStock);
            $physicalAfter = $physical + $difference;
            $availableAfter = (float) $lastStock->available_qty + $difference;

            if ($physicalAfter < -0.001 || $availableAfter < -0.001) {
                throw HarvestStockException::unaccountable(
                    "El nuevo peso ({$newWeight} kg) es inferior a lo ya vendido o reservado de la cosecha #{$harvest->id}. ".
                    'Corrige primero las ventas o reservas.'
                );
            }

            $physicalAfter = max(0.0, $physicalAfter);
            $availableAfter = max(0.0, $availableAfter);

            HarvestStock::create([
                'harvest_id' => $harvest->id,
                'container_id' => $newContainerId,
                'user_id' => Auth::id(),
                'movement_type' => 'adjustment',
                'quantity_change' => $difference,
                'quantity_after' => $lastStock->quantity_after + $difference,
                'available_qty' => $availableAfter,
                'reserved_qty' => $lastStock->reserved_qty,
                'sold_qty' => $lastStock->sold_qty,
                'gifted_qty' => $lastStock->gifted_qty,
                'lost_qty' => $lastStock->lost_qty,
                'notes' => sprintf('Ajuste de peso y cambio de contenedor: %s → %s kg', $oldWeight, $newWeight),
            ]);

            if ($oldContainerId && isset($containers[$oldContainerId])) {
                $this->releaseFromContainer($containers[$oldContainerId], $harvest, $oldState, $physical);
            }

            if ($newContainerId && isset($containers[$newContainerId])) {
                $this->receiveInContainer($containers[$newContainerId], $harvest, $physicalAfter, $availableAfter, (float) $lastStock->reserved_qty);
            }

            Log::info('[ContainerStockService] Peso ajustado y contenedor transferido', [
                'harvest_id' => $harvest->id,
                'old_weight' => $oldWeight,
                'new_weight' => $newWeight,
                'old_container_id' => $oldContainerId,
                'new_container_id' => $newContainerId,
                'physical_before' => $physical,
                'physical_after' => $physicalAfter,
            ]);
        });
    }

    /**
     * Libera la capacidad del contenedor al eliminar una cosecha.
     */
    public function releaseHarvestStock(Harvest $harvest): void
    {
        DB::transaction(function () use ($harvest) {
            $containerId = $this->lockHarvest($harvest);
            if (! $containerId) {
                return;
            }

            $container = Container::lockForUpdate()->find($containerId);
            if (! $container) {
                return;
            }

            // Solo sale lo que queda: el peso cosechado incluye lo ya vendido o trasladado.
            $state = $this->stateFor($container, $harvest);
            $lastStock = $this->getLatestStock($harvest);
            $remainder = $lastStock
                ? $this->accreditedRemainder($container, $harvest, $state, $lastStock)
                : $this->physicalRemainder($harvest, $state, null);

            $container->decrementUsedCapacity($remainder);

            if ($state) {
                if ($container->isEmpty()) {
                    $state->delete();
                } else {
                    $state->update([
                        'current_quantity' => 0,
                        'available_qty' => 0,
                        'last_movement_at' => now(),
                        'last_movement_by' => Auth::id(),
                    ]);
                }
            }

            $this->recordHistory($container, $harvest, 'empty', -$remainder);

            Log::info('[ContainerStockService] Stock de cosecha liberado al eliminar', [
                'harvest_id' => $harvest->id,
                'container_id' => $containerId,
            ]);
        });
    }

    // -------------------------------------------------------------------------
    // Operaciones de facturación
    // -------------------------------------------------------------------------

    /**
     * Ejecuta una operación sobre una factura con todo su inventario bloqueado de antemano.
     * Las cosechas de sus líneas se leen antes de abrir la transacción: dentro, esa lectura fijaría
     * la instantánea antes de tener los bloqueos.
     *
     * @param array<int, int|string|null> $newHarvestIds Cosechas de las líneas que se van a añadir.
     *
     * @throws StockConcurrencyException
     */
    public function withInvoiceLocked(Invoice $invoice, callable $operation, array $newHarvestIds = []): mixed
    {
        $harvestIds = [...$this->invoiceHarvestIds($invoice), ...$newHarvestIds];

        return $this->atomically(function () use ($invoice, $operation, $harvestIds) {
            $this->lockForInvoice($invoice, $harvestIds);

            // El modelo del llamante se leyó antes del bloqueo.
            if (! Invoice::withoutGlobalScopes()->whereKey($invoice->id)->exists()) {
                throw new StockConcurrencyException;
            }
            $invoice->refresh();

            return $operation();
        });
    }

    /**
     * Bloquea en el orden global: factura, cosechas y contenedores, cada grupo por id ascendente.
     * Bloquear línea a línea retiene un contenedor mientras se pide la siguiente cosecha.
     * Las líneas no se leen con bloqueo: el hueco de su índice cruza facturas distintas.
     *
     * @param array<int, int|string|null> $harvestIds Cosechas conocidas antes de la transacción.
     *
     * @throws StockConcurrencyException Si la transacción ya había leído una ubicación anterior.
     */
    public function lockForInvoice(Invoice $invoice, array $harvestIds): void
    {
        $this->lockInvoiceRow($invoice->id);
        $this->lockHarvests($harvestIds);

        $added = array_diff($this->invoiceHarvestIds($invoice), $harvestIds);
        if ($added !== []) {
            $this->lockHarvests($added);
        }
    }

    /** @return array<int, int> */
    public function invoiceHarvestIds(Invoice $invoice): array
    {
        return $invoice->items()->whereNotNull('harvest_id')->pluck('harvest_id')->all();
    }

    /**
     * La inserción de una línea bloquea en compartido la factura y la cosecha por sus claves
     * foráneas; pedirlas después en exclusivo interbloquea, así que se toman antes.
     */
    public function lockForNewLine(InvoiceItem $item): void
    {
        $this->lockInvoiceRow($item->invoice_id);
        $this->lockHarvests([$item->harvest_id]);
    }

    /**
     * @param array<int, int|string|null> $harvestIds
     *
     * @throws StockConcurrencyException
     */
    public function lockHarvests(array $harvestIds): void
    {
        $ids = array_values(array_unique(array_map('intval', array_filter($harvestIds))));
        sort($ids);

        $containerIds = [];
        foreach ($ids as $id) {
            $containerIds[$id] = $this->lockHarvestRow($id);
        }

        $this->lockContainersInOrder(...array_values($containerIds));

        foreach ($containerIds as $harvestId => $containerId) {
            if ((int) Harvest::whereKey($harvestId)->value('container_id') !== (int) $containerId) {
                throw new StockConcurrencyException;
            }
        }
    }

    /** Antes de insertar una cosecha en un contenedor, por el mismo motivo que en lockForNewLine. */
    public function lockDestination(?int $containerId): void
    {
        $this->lockContainersInOrder($containerId);
    }

    /**
     * Reserva stock para un item de factura en estado draft.
     * NO cambia used_capacity ni current_quantity (las uvas siguen físicamente).
     *
     * @throws \Exception Si no hay stock disponible suficiente.
     */
    public function reserveStock(Harvest $harvest, InvoiceItem $item): void
    {
        DB::transaction(function () use ($harvest, $item) {
            $containerId = $this->lockHarvestAndContainer($harvest);
            $lastStock = $this->ensureInitialStock($harvest, $item->invoice->user_id ?? null);
            $this->assertCurrent($harvest, $containerId, $containerId, $lastStock);

            if ($lastStock->available_qty < $item->quantity) {
                throw new \RuntimeException(
                    "Stock insuficiente para cosecha #{$harvest->id}: ".
                    "disponible {$lastStock->available_qty} kg, solicitado {$item->quantity} kg."
                );
            }

            $newAvailable = $lastStock->available_qty - $item->quantity;
            $newReserved = $lastStock->reserved_qty + $item->quantity;

            HarvestStock::create([
                'harvest_id' => $harvest->id,
                'container_id' => $containerId,
                'user_id' => Auth::id() ?? $item->invoice->user_id,
                'invoice_item_id' => $item->id,
                'movement_type' => 'reserve',
                'quantity_change' => 0,
                'quantity_after' => $lastStock->quantity_after,
                'available_qty' => $newAvailable,
                'reserved_qty' => $newReserved,
                'sold_qty' => $lastStock->sold_qty,
                'gifted_qty' => $lastStock->gifted_qty,
                'lost_qty' => $lastStock->lost_qty,
                'notes' => sprintf(
                    'Stock reservado - Item #%d en Factura %s',
                    $item->id,
                    $item->invoice->delivery_note_code ?? $item->invoice_id
                ),
                'reference_number' => $item->invoice->delivery_note_code,
            ]);

            // Solo actualiza los sub-campos de stock, NO current_quantity ni used_capacity
            if ($containerId) {
                $container = Container::lockForUpdate()->find($containerId);
                if ($container) {
                    $state = $this->getOrCreateContainerState($container, $harvest, $lastStock);
                    $state->update([
                        'available_qty' => max(0, ($state->available_qty ?? 0) - $item->quantity),
                        'reserved_qty' => ($state->reserved_qty ?? 0) + $item->quantity,
                        'last_movement_at' => now(),
                        'last_movement_by' => Auth::id() ?? $item->invoice->user_id,
                    ]);
                }
            }

            Log::info('[ContainerStockService] Stock reservado', [
                'harvest_id' => $harvest->id,
                'item_id' => $item->id,
                'quantity' => $item->quantity,
                'new_available' => $newAvailable,
                'new_reserved' => $newReserved,
            ]);
        });
    }

    /**
     * Libera una reserva al eliminar un item de factura draft.
     * NO cambia used_capacity ni current_quantity.
     */
    public function unreserveStock(Harvest $harvest, InvoiceItem $item): void
    {
        DB::transaction(function () use ($harvest, $item) {
            $containerId = $this->lockHarvestAndContainer($harvest);
            $lastStock = $this->getLatestStock($harvest);
            if (! $lastStock) {
                return;
            }
            $this->assertCurrent($harvest, $containerId, $containerId, $lastStock);

            if (in_array($this->itemMovements($item)->first(), ['unreserve', 'return'], true)) {
                return;
            }

            $newReserved = max(0, $lastStock->reserved_qty - $item->quantity);
            $newAvailable = $lastStock->available_qty + $item->quantity;

            // Techo defensivo: available+reserved+sold+gifted+lost no puede superar
            // quantity_after. Si esta reserva ya se liberó antes (doble evento), el
            // resto de campos no baja de 0 y este tope evita que available_qty se
            // infle por encima del físico real disponible.
            $maxAvailable = max(0, $lastStock->quantity_after - $newReserved - $lastStock->sold_qty - $lastStock->gifted_qty - $lastStock->lost_qty);
            $newAvailable = min($newAvailable, $maxAvailable);

            HarvestStock::create([
                'harvest_id' => $harvest->id,
                'container_id' => $containerId,
                'user_id' => Auth::id() ?? $item->invoice->user_id,
                'invoice_item_id' => $item->id,
                'movement_type' => 'unreserve',
                'quantity_change' => 0,
                'quantity_after' => $lastStock->quantity_after,
                'available_qty' => $newAvailable,
                'reserved_qty' => $newReserved,
                'sold_qty' => $lastStock->sold_qty,
                'gifted_qty' => $lastStock->gifted_qty,
                'lost_qty' => $lastStock->lost_qty,
                'notes' => sprintf(
                    'Reserva liberada - Item #%d eliminado de Factura %s',
                    $item->id,
                    $item->invoice->delivery_note_code ?? $item->invoice_id
                ),
                'reference_number' => $item->invoice->delivery_note_code,
            ]);

            // Solo actualiza sub-campos, NO current_quantity ni used_capacity.
            // Usa el delta realmente aplicado al ledger (ya con el tope defensivo
            // aplicado) en vez de $item->quantity, para no desincronizar el estado
            // del contenedor respecto al HarvestStock recién creado.
            $appliedDelta = $newAvailable - $lastStock->available_qty;

            if ($containerId) {
                $container = Container::lockForUpdate()->find($containerId);
                if ($container) {
                    $state = $this->stateFor($container, $harvest);
                    if ($state) {
                        $state->update([
                            'available_qty' => ($state->available_qty ?? 0) + $appliedDelta,
                            'reserved_qty' => max(0, ($state->reserved_qty ?? 0) - $item->quantity),
                            'last_movement_at' => now(),
                            'last_movement_by' => Auth::id(),
                        ]);
                    }
                }
            }

            Log::info('[ContainerStockService] Reserva liberada', [
                'harvest_id' => $harvest->id,
                'item_id' => $item->id,
                'quantity' => $item->quantity,
            ]);
        });
    }

    /**
     * Confirma una venta: convierte reserva → vendido.
     * Las uvas salen físicamente → decrements used_capacity y current_quantity.
     */
    public function confirmSale(Harvest $harvest, InvoiceItem $item, string $invoiceRef = ''): void
    {
        DB::transaction(function () use ($harvest, $item, $invoiceRef) {
            $containerId = $this->lockHarvestAndContainer($harvest);
            $lastStock = $this->getLatestStock($harvest);
            if (! $lastStock) {
                return;
            }
            $this->assertCurrent($harvest, $containerId, $containerId, $lastStock);

            if ($this->itemMovements($item)->first() === 'sale') {
                return;
            }

            // Solo confirmar si hay cantidad reservada suficiente
            if ($lastStock->reserved_qty < $item->quantity) {
                Log::warning('[ContainerStockService] No hay suficiente stock reservado para confirmar venta', [
                    'harvest_id' => $harvest->id,
                    'item_id' => $item->id,
                    'reserved' => $lastStock->reserved_qty,
                    'required' => $item->quantity,
                ]);

                return;
            }

            $newReserved = $lastStock->reserved_qty - $item->quantity;
            $newSold = $lastStock->sold_qty + $item->quantity;

            HarvestStock::create([
                'harvest_id' => $harvest->id,
                'container_id' => $containerId,
                'user_id' => Auth::id(),
                'invoice_item_id' => $item->id,
                'movement_type' => 'sale',
                'quantity_change' => 0,
                'quantity_after' => $lastStock->quantity_after,
                'available_qty' => $lastStock->available_qty,
                'reserved_qty' => $newReserved,
                'sold_qty' => $newSold,
                'gifted_qty' => $lastStock->gifted_qty,
                'lost_qty' => $lastStock->lost_qty,
                'notes' => "Venta confirmada - Factura #{$invoiceRef} aprobada",
                'reference_number' => $invoiceRef,
            ]);

            // Salida física: baja used_capacity y current_quantity
            if ($containerId) {
                $container = Container::lockForUpdate()->find($containerId);
                if ($container) {
                    $container->decrementUsedCapacity((float) $item->quantity);

                    $state = $this->stateFor($container, $harvest);
                    if ($state) {
                        $state->update([
                            'current_quantity' => max(0, $state->current_quantity - $item->quantity),
                            'reserved_qty' => max(0, ($state->reserved_qty ?? 0) - $item->quantity),
                            'sold_qty' => ($state->sold_qty ?? 0) + $item->quantity,
                            'last_movement_at' => now(),
                            'last_movement_by' => Auth::id(),
                        ]);
                    }

                    $this->recordHistory($container, $harvest, 'sale', -(float) $item->quantity);
                }
            }

            Log::info('[ContainerStockService] Venta confirmada', [
                'harvest_id' => $harvest->id,
                'item_id' => $item->id,
                'quantity' => $item->quantity,
                'invoice_ref' => $invoiceRef,
            ]);
        });
    }

    /**
     * Revierte una venta confirmada a estado reservado (sent → draft).
     * Las uvas vuelven físicamente → increments used_capacity y current_quantity.
     */
    public function revertSaleToReservation(Harvest $harvest, InvoiceItem $item): void
    {
        DB::transaction(function () use ($harvest, $item) {
            $containerId = $this->lockHarvestAndContainer($harvest);
            $lastStock = $this->getLatestStock($harvest);
            if (! $lastStock) {
                return;
            }
            $this->assertCurrent($harvest, $containerId, $containerId, $lastStock);

            $newReserved = $lastStock->reserved_qty + $item->quantity;
            $newSold = max(0, $lastStock->sold_qty - $item->quantity);

            HarvestStock::create([
                'harvest_id' => $harvest->id,
                'container_id' => $containerId,
                'user_id' => Auth::id(),
                'invoice_item_id' => $item->id,
                'movement_type' => 'reserve',
                'quantity_change' => 0,
                'quantity_after' => $lastStock->quantity_after,
                'available_qty' => $lastStock->available_qty,
                'reserved_qty' => $newReserved,
                'sold_qty' => $newSold,
                'gifted_qty' => $lastStock->gifted_qty,
                'lost_qty' => $lastStock->lost_qty,
                'notes' => __('Venta revertida a reserva - Factura vuelta a borrador'),
            ]);

            // Vuelta física: sube used_capacity y current_quantity
            if ($containerId) {
                $container = Container::lockForUpdate()->find($containerId);
                if ($container) {
                    $container->incrementUsedCapacity((float) $item->quantity);

                    $state = $this->stateFor($container, $harvest);
                    if ($state) {
                        $state->update([
                            'current_quantity' => $state->current_quantity + $item->quantity,
                            'reserved_qty' => ($state->reserved_qty ?? 0) + $item->quantity,
                            'sold_qty' => max(0, ($state->sold_qty ?? 0) - $item->quantity),
                            'last_movement_at' => now(),
                            'last_movement_by' => Auth::id(),
                        ]);
                    }

                    $this->recordHistory($container, $harvest, 'adjustment', (float) $item->quantity);
                }
            }

            Log::info('[ContainerStockService] Venta revertida a reserva', [
                'harvest_id' => $harvest->id,
                'item_id' => $item->id,
                'quantity' => $item->quantity,
            ]);
        });
    }

    /**
     * Libera completamente el stock de un item al cancelar/eliminar una factura.
     *
     * @param string $fromStatus Estado anterior de la factura ('draft' o cualquier otro).
     *                           Si era 'draft', la cantidad estaba reservada.
     *                           Si era otro estado (sent/approved), la cantidad estaba vendida.
     */
    public function releaseFromInvoice(Harvest $harvest, InvoiceItem $item, string $fromStatus): void
    {
        DB::transaction(function () use ($harvest, $item, $fromStatus) {
            $containerId = $this->lockHarvestAndContainer($harvest);
            $lastStock = $this->getLatestStock($harvest);
            if (! $lastStock) {
                return;
            }
            $this->assertCurrent($harvest, $containerId, $containerId, $lastStock);

            // El libro dice dónde está la uva de cada línea; los estados de la factura no.
            $movements = $this->itemMovements($item);
            if (in_array($movements->first(), ['unreserve', 'return'], true)) {
                return;
            }

            $wasDraft = match (true) {
                $movements->first() === 'sale' => false,
                $movements->contains('sale') => true,
                default => $fromStatus === 'draft',
            };
            $movementType = $wasDraft ? 'unreserve' : 'return';

            $newAvailable = $lastStock->available_qty + $item->quantity;
            $newReserved = $wasDraft ? max(0, $lastStock->reserved_qty - $item->quantity) : $lastStock->reserved_qty;
            $newSold = $wasDraft ? $lastStock->sold_qty : max(0, $lastStock->sold_qty - $item->quantity);

            HarvestStock::create([
                'harvest_id' => $harvest->id,
                'container_id' => $containerId,
                'user_id' => Auth::id(),
                'invoice_item_id' => $item->id,
                'movement_type' => $movementType,
                'quantity_change' => 0,
                'quantity_after' => $lastStock->quantity_after,
                'available_qty' => $newAvailable,
                'reserved_qty' => $newReserved,
                'sold_qty' => $newSold,
                'gifted_qty' => $lastStock->gifted_qty,
                'lost_qty' => $lastStock->lost_qty,
                'notes' => sprintf(
                    'Stock liberado - Factura cancelada (estado previo: %s)',
                    $fromStatus
                ),
            ]);

            if ($containerId) {
                $container = Container::lockForUpdate()->find($containerId);
                if ($container) {
                    $state = $this->stateFor($container, $harvest);

                    if ($wasDraft) {
                        // Las uvas nunca salieron → solo restaurar sub-campos
                        if ($state) {
                            $state->update([
                                'available_qty' => ($state->available_qty ?? 0) + $item->quantity,
                                'reserved_qty' => max(0, ($state->reserved_qty ?? 0) - $item->quantity),
                                'last_movement_at' => now(),
                                'last_movement_by' => Auth::id(),
                            ]);
                        }
                    } else {
                        // Las uvas habían salido → restaurar físicamente
                        $container->incrementUsedCapacity((float) $item->quantity);
                        if ($state) {
                            $state->update([
                                'current_quantity' => $state->current_quantity + $item->quantity,
                                'available_qty' => ($state->available_qty ?? 0) + $item->quantity,
                                'sold_qty' => max(0, ($state->sold_qty ?? 0) - $item->quantity),
                                'last_movement_at' => now(),
                                'last_movement_by' => Auth::id(),
                            ]);
                        }
                        $this->recordHistory($container, $harvest, 'adjustment', (float) $item->quantity);
                    }
                }
            }

            Log::info('[ContainerStockService] Stock liberado por cancelación', [
                'harvest_id' => $harvest->id,
                'item_id' => $item->id,
                'quantity' => $item->quantity,
                'from_status' => $fromStatus,
                'was_draft' => $wasDraft,
            ]);
        });
    }

    /**
     * Venta directa: añadir un item a una factura ya enviada/aprobada.
     * No hay reserva previa — descuenta directamente del disponible.
     */
    public function directSale(Harvest $harvest, InvoiceItem $item, string $invoiceRef = ''): void
    {
        DB::transaction(function () use ($harvest, $item, $invoiceRef) {
            $containerId = $this->lockHarvestAndContainer($harvest);
            $lastStock = $this->ensureInitialStock($harvest, $item->invoice->user_id ?? null);
            $this->assertCurrent($harvest, $containerId, $containerId, $lastStock);

            if ($lastStock->available_qty < $item->quantity) {
                throw new \RuntimeException(
                    "Stock insuficiente para venta directa de cosecha #{$harvest->id}: ".
                    "disponible {$lastStock->available_qty} kg, solicitado {$item->quantity} kg."
                );
            }

            $newAvailable = $lastStock->available_qty - $item->quantity;
            $newSold = $lastStock->sold_qty + $item->quantity;

            HarvestStock::create([
                'harvest_id' => $harvest->id,
                'container_id' => $containerId,
                'user_id' => Auth::id() ?? $item->invoice->user_id,
                'invoice_item_id' => $item->id,
                'movement_type' => 'sale',
                'quantity_change' => 0,
                'quantity_after' => $lastStock->quantity_after,
                'available_qty' => $newAvailable,
                'reserved_qty' => $lastStock->reserved_qty,
                'sold_qty' => $newSold,
                'gifted_qty' => $lastStock->gifted_qty,
                'lost_qty' => $lastStock->lost_qty,
                'notes' => sprintf(
                    'Venta directa - Item #%d añadido a Factura %s',
                    $item->id,
                    $invoiceRef
                ),
                'reference_number' => $invoiceRef,
            ]);

            if ($containerId) {
                $container = Container::lockForUpdate()->find($containerId);
                if ($container) {
                    $container->decrementUsedCapacity((float) $item->quantity);

                    $state = $this->stateFor($container, $harvest);
                    if ($state) {
                        $state->update([
                            'current_quantity' => max(0, $state->current_quantity - $item->quantity),
                            'available_qty' => ($state->available_qty ?? 0) - $item->quantity,
                            'sold_qty' => ($state->sold_qty ?? 0) + $item->quantity,
                            'last_movement_at' => now(),
                            'last_movement_by' => Auth::id(),
                        ]);
                    }

                    $this->recordHistory($container, $harvest, 'sale', -(float) $item->quantity);
                }
            }

            Log::info('[ContainerStockService] Venta directa registrada', [
                'harvest_id' => $harvest->id,
                'item_id' => $item->id,
                'quantity' => $item->quantity,
                'invoice_ref' => $invoiceRef,
            ]);
        });
    }

    /**
     * Ajusta el stock cuando cambia la cantidad de un InvoiceItem existente.
     *
     * @param bool $isDelivered Si la entrega ya está confirmada (delivery_status=delivered),
     *                          el item está vendido; si no, sigue reservado.
     */
    public function adjustItemQuantity(Harvest $harvest, InvoiceItem $item, float $oldQty, float $newQty, bool $isDelivered): void
    {
        $diff = $newQty - $oldQty;
        if ($diff == 0) {
            return;
        }

        DB::transaction(function () use ($harvest, $item, $oldQty, $newQty, $diff, $isDelivered) {
            $containerId = $this->lockHarvestAndContainer($harvest);
            $lastStock = $this->getLatestStock($harvest);
            if (! $lastStock) {
                return;
            }
            $this->assertCurrent($harvest, $containerId, $containerId, $lastStock);

            if (! $isDelivered) {
                // Ajuste de reserva
                if ($diff > 0 && $lastStock->available_qty < $diff) {
                    throw new \RuntimeException(
                        "Stock insuficiente para ajustar reserva de cosecha #{$harvest->id}: ".
                        "disponible {$lastStock->available_qty} kg, incremento {$diff} kg."
                    );
                }
                $newReserved = $lastStock->reserved_qty + $diff;
                $newAvailable = $lastStock->available_qty - $diff;

                HarvestStock::create([
                    'harvest_id' => $harvest->id,
                    'container_id' => $containerId,
                    'user_id' => Auth::id(),
                    'invoice_item_id' => $item->id,
                    'movement_type' => 'reserve',
                    'quantity_change' => 0,
                    'quantity_after' => $lastStock->quantity_after,
                    'available_qty' => $newAvailable,
                    'reserved_qty' => max(0, $newReserved),
                    'sold_qty' => $lastStock->sold_qty,
                    'gifted_qty' => $lastStock->gifted_qty,
                    'lost_qty' => $lastStock->lost_qty,
                    'notes' => sprintf('Ajuste de reserva: %.3f → %.3f kg', $oldQty, $newQty),
                ]);

                // La reserva no cambia used_capacity
                if ($containerId) {
                    $container = Container::lockForUpdate()->find($containerId);
                    if ($container) {
                        $state = $this->stateFor($container, $harvest);
                        if ($state) {
                            $state->update([
                                'available_qty' => ($state->available_qty ?? 0) - $diff,
                                'reserved_qty' => max(0, ($state->reserved_qty ?? 0) + $diff),
                                'last_movement_at' => now(),
                                'last_movement_by' => Auth::id(),
                            ]);
                        }
                    }
                }
            } else {
                // Ajuste de venta (sent, approved, etc.)
                $newSold = $lastStock->sold_qty + $diff;
                $newAvailable = $lastStock->available_qty - $diff;

                HarvestStock::create([
                    'harvest_id' => $harvest->id,
                    'container_id' => $containerId,
                    'user_id' => Auth::id(),
                    'invoice_item_id' => $item->id,
                    'movement_type' => $diff > 0 ? 'sale' : 'return',
                    'quantity_change' => 0,
                    'quantity_after' => $lastStock->quantity_after,
                    'available_qty' => $newAvailable,
                    'reserved_qty' => $lastStock->reserved_qty,
                    'sold_qty' => max(0, $newSold),
                    'gifted_qty' => $lastStock->gifted_qty,
                    'lost_qty' => $lastStock->lost_qty,
                    'notes' => sprintf('Ajuste de venta: %.3f → %.3f kg', $oldQty, $newQty),
                ]);

                // Ajuste físico en el contenedor
                if ($containerId) {
                    $container = Container::lockForUpdate()->find($containerId);
                    if ($container) {
                        if ($diff > 0) {
                            $container->decrementUsedCapacity($diff);
                        } else {
                            $container->incrementUsedCapacity(abs($diff));
                        }

                        $state = $this->stateFor($container, $harvest);
                        if ($state) {
                            $state->update([
                                'current_quantity' => max(0, $state->current_quantity - $diff),
                                'available_qty' => ($state->available_qty ?? 0) - $diff,
                                'sold_qty' => max(0, ($state->sold_qty ?? 0) + $diff),
                                'last_movement_at' => now(),
                                'last_movement_by' => Auth::id(),
                            ]);
                        }
                    }
                }
            }

            Log::info('[ContainerStockService] Cantidad de item ajustada', [
                'harvest_id' => $harvest->id,
                'item_id' => $item->id,
                'old_qty' => $oldQty,
                'new_qty' => $newQty,
                'is_delivered' => $isDelivered,
            ]);
        });
    }

    /**
     * @return \Illuminate\Support\Collection<int, string> Movimientos de la línea, del último al primero.
     */
    private function itemMovements(InvoiceItem $item): \Illuminate\Support\Collection
    {
        return HarvestStock::where('invoice_item_id', $item->id)->orderByDesc('id')->pluck('movement_type');
    }

    private function lockInvoiceRow(?int $invoiceId): void
    {
        Invoice::withoutGlobalScopes()->whereKey($invoiceId)->lockForUpdate()->value('id');
    }

    // -------------------------------------------------------------------------
    // Métodos privados de soporte
    // -------------------------------------------------------------------------

    /**
     * Bloquea los contenedores implicados siempre en orden ascendente de id, con una consulta
     * por fila, para que dos operaciones que los comparten adquieran los bloqueos en el mismo orden.
     *
     * @return array<int, Container>
     */
    private function lockContainersInOrder(?int ...$containerIds): array
    {
        $ids = array_values(array_unique(array_filter($containerIds)));
        sort($ids);

        $containers = [];
        foreach ($ids as $id) {
            $container = Container::lockForUpdate()->find($id);
            if ($container) {
                $containers[$id] = $container;
            }
        }

        return $containers;
    }

    /**
     * @throws \Exception Si el contenedor no tiene capacidad para el incremento.
     */
    private function applyWeightDifferenceToContainer(Container $container, Harvest $harvest, ?ContainerCurrentState $state, float $difference, float $physicalAfter, float $availableAfter): void
    {
        if ($difference > 0) {
            if (! $container->hasAvailableCapacity($difference)) {
                throw HarvestStockException::capacity(
                    'No hay capacidad suficiente en el contenedor. '.
                    "Disponible: {$container->getAvailableCapacity()} kg, ".
                    "Requerido: {$difference} kg"
                );
            }
            $container->incrementUsedCapacity($difference);
        } else {
            $container->decrementUsedCapacity(abs($difference));
        }

        $state?->update([
            'current_quantity' => $physicalAfter,
            'available_qty' => $availableAfter,
            'last_movement_at' => now(),
            'last_movement_by' => Auth::id(),
        ]);

        $this->recordHistory($container, $harvest, 'adjustment', $difference);
    }

    private function lockHarvest(Harvest $harvest): ?int
    {
        return $this->lockHarvestRow($harvest->id);
    }

    /**
     * Una cosecha sin registros propios puede borrarse al eliminar su actividad: su ausencia tras
     * el bloqueo no equivale a "sin contenedor" y la operación debe rechazarse.
     *
     * @throws StockConcurrencyException
     */
    private function lockHarvestRow(int $harvestId): ?int
    {
        $row = Harvest::whereKey($harvestId)->lockForUpdate()->first(['id', 'container_id']);

        if ($row === null) {
            throw new StockConcurrencyException;
        }

        return $row->container_id;
    }

    private function lockHarvestAndContainer(Harvest $harvest): ?int
    {
        $containerId = $this->lockHarvest($harvest);
        $this->lockContainersInOrder($containerId);

        return $containerId;
    }

    /**
     * Se invoca con el contenedor ya bloqueado. Rechaza la operación si la cosecha ya no está donde
     * se esperaba o si la instantánea de la transacción es anterior a lo que otra acaba de confirmar.
     *
     * @throws StockConcurrencyException
     */
    private function assertCurrent(Harvest $harvest, ?int $lockedContainerId, ?int $expectedContainerId, ?HarvestStock $lastStock = null): void
    {
        $seenContainerId = Harvest::whereKey($harvest->id)->value('container_id');

        $outdated = (int) $seenContainerId !== (int) $lockedContainerId
            || (int) $lockedContainerId !== (int) $expectedContainerId
            || ($lastStock && (int) HarvestStock::where('harvest_id', $harvest->id)->max('id') !== (int) $lastStock->id);

        if ($outdated) {
            throw new StockConcurrencyException;
        }
    }

    /**
     * Lectura actual sin bloquear huecos del índice: se localiza la fila con una lectura ordinaria
     * y se bloquea por clave primaria, así dos operaciones sobre contenedores distintos no se cruzan.
     */
    private function stateFor(?Container $container, Harvest $harvest): ?ContainerCurrentState
    {
        if (! $container) {
            return null;
        }

        $id = ContainerCurrentState::where('container_id', $container->id)
            ->where('harvest_id', $harvest->id)
            ->value('id');

        return $id ? ContainerCurrentState::lockForUpdate()->find($id) : null;
    }

    /**
     * Estados de las demás cosechas, bloqueados uno a uno por clave primaria. Si la ocupación o
     * alguna cantidad difiere de la lectura ordinaria, la instantánea ya no es fiable.
     *
     *
     * @throws StockConcurrencyException
     *
     * @return Collection<int, ContainerCurrentState>
     */
    private function lockOtherStates(Container $container, Harvest $harvest): Collection
    {
        $seenUsed = (float) Container::whereKey($container->id)->value('used_capacity');
        $seen = ContainerCurrentState::where('container_id', $container->id)
            ->where(fn ($query) => $query->whereNull('harvest_id')->orWhere('harvest_id', '!=', $harvest->id))
            ->get();

        if (round($seenUsed - (float) $container->used_capacity, 2) != 0) {
            throw new StockConcurrencyException;
        }

        $locked = new Collection;
        foreach ($seen as $state) {
            $current = ContainerCurrentState::lockForUpdate()->find($state->id);

            if (! $current || (float) $current->current_quantity !== (float) $state->current_quantity) {
                throw new StockConcurrencyException;
            }

            $locked->push($current);
        }

        return $locked;
    }

    /**
     * Último asiento del libro de stock. Sin él no se puede acreditar ningún ajuste ni traslado:
     * no se inventa un libro ni se fabrican movimientos históricos.
     *
     * @throws \Exception Si la cosecha no tiene libro de stock.
     */
    private function requireLedger(Harvest $harvest): HarvestStock
    {
        return $this->getLatestStock($harvest) ?? throw HarvestStockException::unaccountable(
            "La cosecha #{$harvest->id} no tiene libro de stock y el cambio no se puede acreditar. ".
            'Regulariza sus existencias antes de modificar su peso o contenedor.'
        );
    }

    /**
     * Existencia física de la cosecha en su contenedor: current_quantity del estado.
     * Sin estado, se deriva del libro de stock (cosechado menos lo que ya salió).
     * Un valor negativo mayor que el redondeo es un estado imposible y se rechaza en modo estricto;
     * el modo laxo solo sirve a los prechequeos orientativos que no escriben.
     *
     * @throws \Exception En modo estricto, si el estado físico es negativo.
     */
    private function physicalRemainder(Harvest $harvest, ?ContainerCurrentState $state, ?HarvestStock $lastStock, ?float $fallbackWeight = null, bool $strict = true): float
    {
        if ($state) {
            return $this->nonNegative((float) $state->current_quantity, $harvest, $strict);
        }

        if ($lastStock) {
            return $this->nonNegative((float) $lastStock->quantity_after - (float) $lastStock->sold_qty
                - (float) $lastStock->gifted_qty - (float) $lastStock->lost_qty, $harvest, $strict);
        }

        return $fallbackWeight ?? (float) $harvest->total_weight;
    }

    /**
     * Existencia física que la cosecha puede acreditar en su contenedor: nunca más de lo que queda
     * de la ocupación tras descontar lo que reclaman las demás cosechas que lo comparten.
     *
     * @throws HarvestStockException Si la cifra incluiría existencias ajenas.
     */
    private function accreditedRemainder(?Container $container, Harvest $harvest, ?ContainerCurrentState $state, HarvestStock $lastStock): float
    {
        $physical = $this->physicalRemainder($harvest, $state, $lastStock);

        if ($container && round($physical - $this->capacityNotClaimedByOthers($container, $harvest), 2) > 0) {
            throw HarvestStockException::unaccountable(
                "La cosecha #{$harvest->id} figura con {$physical} kg, más de lo que le corresponde en el contenedor. ".
                'Regulariza sus existencias antes de continuar.'
            );
        }

        return $physical;
    }

    /**
     * Las demás cosechas reclaman su estado o, si no tienen, lo que acredita su propio libro.
     * Cosechas y libros ajenos se leen sin bloqueo para no esperar por sus filas mientras se
     * retiene el contenedor.
     */
    private function capacityNotClaimedByOthers(Container $container, Harvest $harvest): float
    {
        $states = $this->lockOtherStates($container, $harvest);

        $claimedWithoutState = Harvest::where('container_id', $container->id)
            ->where('id', '!=', $harvest->id)
            ->whereNotIn('id', $states->pluck('harvest_id')->filter())
            ->get()
            ->reject(fn (Harvest $other) => $other->isWineryReception() && $other->isCancelled())
            ->sum(fn (Harvest $other) => $this->physicalRemainder(
                $other,
                null,
                HarvestStock::where('harvest_id', $other->id)->orderByDesc('id')->first(),
                null,
                false
            ));

        return (float) $container->used_capacity - (float) $states->sum('current_quantity') - $claimedWithoutState;
    }

    private function nonNegative(float $quantity, Harvest $harvest, bool $strict): float
    {
        if ($strict && $quantity < -0.001) {
            throw HarvestStockException::unaccountable(
                "La cosecha #{$harvest->id} tiene una existencia física negativa ({$quantity} kg) y la operación no se puede acreditar. ".
                'Regulariza el estado del contenedor antes de continuar.'
            );
        }

        return max(0.0, $quantity);
    }

    private function releaseFromContainer(Container $container, Harvest $harvest, ?ContainerCurrentState $state, float $quantity): void
    {
        $container->decrementUsedCapacity($quantity);

        if ($state) {
            if ($container->isEmpty()) {
                $state->delete();
            } else {
                $state->update([
                    'current_quantity' => 0,
                    'available_qty' => 0,
                    'reserved_qty' => 0,
                    'last_movement_at' => now(),
                    'last_movement_by' => Auth::id(),
                ]);
            }
        }

        $this->recordHistory($container, $harvest, 'transfer', -$quantity);
    }

    /**
     * @throws \Exception Si el contenedor no tiene capacidad para la cantidad física recibida.
     */
    private function receiveInContainer(Container $container, Harvest $harvest, float $quantity, float $available, float $reserved): void
    {
        $container = Container::lockForUpdate()->findOrFail($container->id);

        if (! $container->hasAvailableCapacity($quantity)) {
            throw HarvestStockException::capacity(
                "El contenedor '{$container->name}' no tiene capacidad suficiente. ".
                "Disponible: {$container->getAvailableCapacity()} kg, ".
                "Requerido: {$quantity} kg"
            );
        }

        $container->incrementUsedCapacity($quantity);

        $values = [
            'current_quantity' => $quantity,
            'available_qty' => $available,
            'reserved_qty' => $reserved,
            'has_subproducts' => false,
            'last_movement_at' => now(),
            'last_movement_by' => Auth::id(),
        ];

        $existing = $this->stateFor($container, $harvest);

        if ($existing) {
            $existing->update($values);
        } else {
            ContainerCurrentState::create($values + [
                'container_id' => $container->id,
                'harvest_id' => $harvest->id,
                'sold_qty' => 0,
            ]);
        }

        $this->recordHistory($container, $harvest, 'transfer', $quantity);
    }

    /**
     * Obtiene el último movimiento de stock con lock pesimista.
     */
    private function getLatestStock(Harvest $harvest): ?HarvestStock
    {
        return HarvestStock::where('harvest_id', $harvest->id)
            ->lockForUpdate()
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Obtiene el último stock o crea el registro inicial si no existe.
     */
    private function ensureInitialStock(Harvest $harvest, ?int $userId = null): HarvestStock
    {
        // Bloquear la cosecha para prevenir race conditions
        $harvest = Harvest::lockForUpdate()->find($harvest->id);
        $lastStock = $this->getLatestStock($harvest);

        if (! $lastStock) {
            $lastStock = HarvestStock::create([
                'harvest_id' => $harvest->id,
                'container_id' => $harvest->container_id,
                'user_id' => Auth::id() ?? $userId,
                'movement_type' => 'initial',
                'quantity_change' => $harvest->total_weight,
                'quantity_after' => $harvest->total_weight,
                'available_qty' => $harvest->total_weight,
                'reserved_qty' => 0,
                'sold_qty' => 0,
                'gifted_qty' => 0,
                'lost_qty' => 0,
                'notes' => __('Stock inicial de cosecha (auto-creado)'),
            ]);

            Log::info('[ContainerStockService] Stock inicial auto-creado', [
                'harvest_id' => $harvest->id,
                'total_weight' => $harvest->total_weight,
            ]);
        }

        return $lastStock;
    }

    /**
     * Obtiene el ContainerCurrentState o lo reconstruye desde el libro de la propia cosecha.
     * Un libro recién creado desde total_weight no acredita qué queda físicamente.
     *
     * @throws HarvestStockException Si no hay datos suficientes para reconstruirlo.
     */
    private function getOrCreateContainerState(Container $container, Harvest $harvest, HarvestStock $lastStock): ContainerCurrentState
    {
        $state = $this->stateFor($container, $harvest);
        if ($state) {
            return $state;
        }

        if ($lastStock->wasRecentlyCreated) {
            throw HarvestStockException::unaccountable(
                "La cosecha #{$harvest->id} no tiene estado en el contenedor ni libro de stock que lo acredite. ".
                'Regulariza sus existencias antes de reservarlas.'
            );
        }

        return ContainerCurrentState::create([
            'container_id' => $container->id,
            'harvest_id' => $harvest->id,
            'current_quantity' => $this->accreditedRemainder($container, $harvest, null, $lastStock),
            'available_qty' => $lastStock->available_qty,
            'reserved_qty' => $lastStock->reserved_qty,
            'sold_qty' => $lastStock->sold_qty,
            'has_subproducts' => false,
        ]);
    }

    /**
     * Registra una entrada en el historial del contenedor.
     * Quantity positiva = entrada, negativa = salida.
     */
    private function recordHistory(Container $container, Harvest $harvest, string $operationType, float $quantity): void
    {
        ContainerHistory::create([
            'container_id' => $container->id,
            'harvest_id' => $harvest->id,
            'field_activity_id' => $harvest->activity_id,
            'operation_type' => $operationType,
            'created_by' => Auth::id(),
            'quantity' => $quantity,
            'start_date' => now(),
        ]);
    }
}
