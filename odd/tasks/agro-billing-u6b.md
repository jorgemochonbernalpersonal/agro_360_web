# AGRO-BILLING-U6-B

Rama `staging`, base `e1a901eb`. Entrega: commits locales, sin push ni merge. Tests: `php artisan test` sobre `agro365_mariadb_test` (3308), sin `--parallel`.

## Specs

- S1 «Integración del Productor con InvoiceEmissionService»: `producer_sale` emite por el servicio común, con el contador FAC- actual.
- S2 «No permitir automáticamente una transición documental si contradice una transición logística final».
- S3 «La propiedad de una factura no es necesariamente suficiente para autorizar cualquier operación sobre ella desde cualquier consumidor».
- S4 Venta de vino de Bodega: reutilizar `InvoiceDeliveryGuard`; sin movimientos de existencias repetidos.
- S5 Cobro: una pantalla desactualizada no sobrescribe el estado persistido; las transiciones legítimas siguen permitidas.
- S6 Motor económico desactivado; sin cambios en el libro de existencias, numeraciones históricas, ADMIN, móvil ni `public/build`.
- S7 Informe `odd/tasks/agro-billing-u6b-report-01.md`, documentos actualizados, revisión independiente y contrato mínimo de U7. No iniciar U7.

## Tasks

- T1 (S1, S2) emisión del Productor y precondiciones: en línea.
- T2 (S4) servicio común de entrega y Bodega: en línea.
- T3 (S3) contextos desde las pantallas del Viticultor: en línea.
- T4 (S5) estado de cobro: en línea.
- T5 (S6, S7) regresiones, revisión independiente y documentación.

## Log

- L1 (2026-12-19) Encargo del propietario «AGRO-BILLING-U6-B», secciones 1-31 (mensaje de la sesión).
- L2 Criterio de diseño: los efectos sobre existencias los determina el documento, no la pantalla. Se bloquea una operación solo cuando la pantalla general no puede reproducir el flujo del tipo.
