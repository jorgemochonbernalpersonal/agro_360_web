# AGRO-BILLING-U6 — Emisión documental común

Fecha: 2026-12-19. Rama `staging`, partida `09f8d5fd`. Datos sintéticos y bases desechables.

## 1. Resumen

- Fase A: confirmado y corregido un defecto de entrega del Productor que podía mover existencias dos veces.
- Fase B: creado `InvoiceEmissionService` y usado por un piloto, la factura estándar del Viticultor.
- Sin cambios en numeración, motor económico, servicios de inventario, datos históricos ni flujos fiscales.

## 2. Estado Git

Inicial: `09f8d5fd`, sin cambios versionados pendientes; había archivos sin versionar ajenos a la unidad, que no se añaden. Final: cuatro commits locales sobre esa base, sin push, amend, merge ni cambio de rama.

## 3. Entrega del Productor

Problema, estados, solución y limitaciones en `producer-invoice-delivery-integrity-01.md`.

## 4. Servicio construido

`App\Services\Billing\InvoiceEmissionService::emit(int $invoiceId, int $userId, string $invoiceDate, ?string $invoiceType = null): Invoice`

| Aspecto | Contrato |
|---|---|
| Entrada | Identificador, emisor, fecha y, opcionalmente, tipo exigido |
| Resultado | La factura persistida en `sent` con fecha y número definitivos |
| Estados admitidos | Solo borrador |
| Errores | Los de `InvoiceEmissionGuard` (no existe o no es del usuario, tipo distinto, ya no está en borrador) |
| Transacción | Una: bloqueo, número, estado y efectos del observer; un fallo revierte todo |
| No hace | Calcular importes, validar el formulario, autorizar por rol, cobrar, entregar |

## 5. Piloto y compatibilidad

Piloto: `Viticulturist\Invoices\Index::confirmEmitir` y `Edit::markAsSent`. Motivo: es el flujo estándar, tenía el mismo bloque duplicado en dos pantallas y usa la numeración `FAC-` vigente.

Reutiliza `InvoiceEmissionGuard`, el contador de `InvoicingSetting` y `InvoiceObserver`. Conserva `FAC-`, `R-`, `HS-`, `GP-`, contadores, series y números existentes. Elimina las dos copias de guardia, contador y guardado.

## 6. Pruebas

| Comprobación | Resultado |
|---|---|
| `InvoiceEmissionServiceTest` | 8 tests, 24 aserciones |
| `ProducerDeliveryIntegrityTest` | 10 tests, 49 aserciones |
| Suite de concurrencia completa | 64 tests, 963 aserciones |
| Producer, Billing, Viticulturist/Invoices, inventario y bloqueo de existencias | 346 tests: 1 fallo preexistente, 1 Incomplete y 1 error de un test nuevo, corregido y repetido en su archivo |
| Bodega billing | 52 tests en verde |
| Traducciones y guardarraíles de vistas | 81 tests en verde |
| Compra de uva, API de venta de cosecha y VeriFactu local | 77 tests: 4 fallos y 1 error preexistentes |
| Pint, `php -l`, PHPStan, `git diff --check` sobre los archivos propios | Sin errores |

Preexistentes: `MixedInvoiceEditTest` (1), `VerifactuServiceTest` (2 fallos y 1 error) y `GrapePurchaseInvoiceApiTest` (2), seis en total. El informe de U5-B citaba «5 fallos, 1 error» en el lote de 77 tests; hoy son 4 y 1. Lo más probable es que entonces se contara el error también como fallo, pero la salida no se conserva y no se puede comprobar. El Incomplete es el de borradores API.

No se ejecutó la suite completa ni pruebas de navegador.

## 7. Revisión independiente

- Primera revisión de la entrega: sin bloqueantes; dos hallazgos importantes (reapertura desde pantalla desactualizada y entrega de una factura rectificada), corregidos.
- Segunda revisión, entrega y servicio: sin bloqueantes. Fue una lectura de código: no ejecutó pruebas ni comprobó bloqueos reales.
- Después de ese veredicto solo cambiaron dos archivos de test (comprobar el motivo del rechazo y cubrir `Edit::markAsSent`); no hay cambios de producción sin revisar.

## 8. Riesgos pendientes (preexistentes)

- La venta de vino de Bodega (`WithProductSaleStatusModals`) tiene el mismo defecto de entrega, sin guardia ni bloqueo.
- Las pantallas del Viticultor no exigen tipo al emitir: un Productor puede emitir desde ellas sus `producer_sale` y `wine_sale`. La propiedad sí se comprueba.
- La emisión ignora `delivery_status`: un borrador con la entrega cancelada se puede emitir.
- `producer_sale` entregada o cancelada desde pantallas del Viticultor no mueve las reservas de lote, y el estado final impide corregirlo.
- Rectificar una `producer_sale` desde el listado del Viticultor solo libera la cosecha.
- Una pantalla desactualizada puede volver de `in_transit` a `pending` o sobrescribir el cobro.
- La prueba de carrera de entrega comprueba resultados, pero su barrera no garantiza la contención.
- La emisión solo tiene caso de existencias con lote de producto, no con línea de cosecha.
- **Bloquea el despliegue:** `DELETE /api/v1/account` (`AuthController::deleteAccount`) borra la cuenta sin comprobar si tiene documentos emitidos; según el código, las tablas dependientes caen en cascada (leído, no reproducido). Lo resuelve ADMIN en `ADMIN-EVOLUTION-05-B`; BILLING no implementa una solución paralela.
- Siguen abiertas D5, D6, D7, continuidad de series, exención, no sujeción, compensación agraria y rectificaciones parciales o múltiples. No se certifica cumplimiento fiscal.

## 9. Siguiente unidad propuesta

U6-B: `producer_sale` sobre el servicio común, pasando el tipo y releyendo la factura, y cierre en las pantallas del Viticultor de las operaciones sobre documentos `producer_sale` que dejan lotes reservados. Después, venta de vino (tipo `wine_sale` y decisión sobre el identificador de emisor) con su guardia de entrega.

## 10. Actualización (U6-B)

Los puntos de entrega, emisión y cobro del apartado 8 se trataron en `agro-billing-u6b-report-01.md`; el estado vigente de riesgos es el de su apartado 8.
