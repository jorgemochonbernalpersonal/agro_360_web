# PRODUCER-INVOICE-DELIVERY-INTEGRITY-01

Integridad de entregas y existencias. Rama `staging`, base `09f8d5fd`. Solo datos sintéticos y bases desechables.

## Problema confirmado

El hallazgo era una lectura de código. Se reprodujo en local antes de corregir:

- Una pantalla abierta antes de entregar podía confirmar la entrega otra vez y mover las existencias dos veces.
- Una pantalla desactualizada podía reabrir una entrega cerrada al guardar los estados.
- Una factura ya rectificada se podía entregar.
- Con peticiones simultáneas sobre MariaDB, sin la comprobación el lote terminaba con 0 reservado en lugar de 10 y 90 o 100 disponibles según la operación.

Causa: el estado de entrega se decidía con el valor que la pantalla había cargado, no con el persistido y bloqueado.

## Estados y transiciones

| Estado persistido | Puede pasar a |
|---|---|
| `pending` | `in_transit`, `delivered`, `cancelled` |
| `in_transit` | `pending`, `delivered`, `cancelled` |
| `delivered` | ninguno (final) |
| `cancelled` | ninguno (final) |

Además: una factura cancelada no admite cambios, un estado desconocido se rechaza y una factura rectificada no se puede entregar. Guardar el estado de cobro de una entrega final sigue permitido.

## Solución

- `App\Services\InvoiceDeliveryGuard`: única regla de transición. `assertCanMove` (confirmación) y `assertCanSave` (guardado de estados) trabajan sobre la factura ya bloqueada.
- `App\Livewire\Concerns\PersistsInvoiceStatuses`: persistencia común de estados para las pantallas de edición de Productor y Viticultor.
- Frontera transaccional: `ContainerStockService::withInvoiceLocked`, que ya existía. Comprobación, movimiento de existencias y actualización ocurren en la misma transacción.
- Sin segundo libro de existencias y sin cambios en los servicios de inventario.

## Pruebas

- `ProducerDeliveryIntegrityTest` (10).
- `DeliveryRaceTest` (2, dos procesos).
- `numbering_worker.php`: acción `deliver_producer`.
- Suite de concurrencia completa: 64 tests, 963 aserciones.
- Revisión independiente (lectura de código): sin bloqueantes.

## Limitaciones y pendientes (preexistentes, no corregidos)

- La venta de vino de Bodega (`WithProductSaleStatusModals`) tiene el mismo defecto; sus listados, modales y la API no usan la guardia.
- El estado de cobro de una pantalla desactualizada puede sobrescribir uno más reciente.
- Tras un rechazo dentro de la transacción, el modelo en memoria puede conservar el estado intentado hasta recargar.
- Cancelar o borrar desde el listado del Viticultor, editar desde sus pantallas y rectificar pueden dejar reservas de lote de vino sin liberar en facturas `producer_sale`.
- La API de bodega (`update` y `destroy`) no filtra por tipo de factura.
- No se revisaron datos históricos.
