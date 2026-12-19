# AGRO-BILLING-U5-A — Informe: numeración común, primera fase

Rama `staging`, HEAD inicial `f07e925b`. Fecha 2026-12-18. Solo pruebas y documentación: no se tocó `app/`, migraciones, configuración, motor económico, cliente móvil, Admin ni inventario; el motor sigue apagado.
Etiquetas: **[EJEC]** ejecutado en esta unidad · **[LEC]** leído · **[DED]** deducido · **[NV]** no verificable · **[REC]** recomendación · **[ABIERTO]** decisión del propietario.

## 1. Resumen ejecutivo

1. **La causa del interbloqueo de la rectificativa del viticultor está confirmada** [EJEC]. El estado del motor (`SHOW ENGINE INNODB STATUS`) muestra dos transacciones ejecutando el mismo `select count(*) … corrective … year(invoice_date) … for update` (el de `nextCorrectiveNumber`): cada una retiene el bloqueo de fila de su factura original y espera al índice que bloquea la otra. MariaDB elige víctima (1213) y `atomically()` lo traduce al mensaje de existencias. Un experimento aislado con SQL puro lo reproduce, y con una fila contador en su lugar desaparece.
2. **Cuatro defectos nuevos reproducidos** [EJEC]: (a) emisión doble desde el listado del viticultor consume dos números y deja un hueco; (b) `Edit::markAsSent` sobre una factura ya emitida le **sobrescribe el número** y consume contador; (c) dos rectificativas de bodega de la misma factura crean **dos** documentos; (d) una rectificativa se puede rectificar manipulando `correctiveId`.
3. **Garantías que sí se cumplen** [EJEC]: venta de producto y Productor bloquean la factura antes de numerar; un fallo dentro de la emisión revierte el contador; una petición API rechazada no consume número; los números históricos y el contador configurado se respetan; una serie `R-` con huecos falla de forma atómica (sin documentos a medias).
4. Las dos API de borrador (vino y uva) **consumen un número `FAC-` definitivo al crear el borrador** [EJEC].
5. Quedan 6 pruebas de aceptación nuevas y 1 anterior como `Incomplete` a propósito (§5). No se atribuye a U5-A ninguna corrección.

## 2. Estado de Git

- Inicial: `f07e925b` en `staging`; sin modificaciones en archivos versionados; solo los untracked ajenos habituales.
- Final: ver §17. Sin push, merge, amend ni cambio de rama.

## 3. Mapa definitivo de consumidores

Letras del documento de diseño (`agro-billing-numbering-design-01.md` §2). «Verif.» indica cómo se contrastó; las referencias que antes venían solo de lecturas delegadas se releyeron en el código.

| # | Flujo | Serie / contador | Momento | Estado doc. | Garantía existente | Garantía pendiente | Verif. |
|---|---|---|---|---|---|---|---|
| A | Emisión, listado del viticultor | `FAC-` · `invoicing_settings.invoice_counter` | al emitir, en transacción | draft→sent | contador bloqueado por fila | **no bloquea la factura**: doble emisión = 2 números + hueco | [EJEC] |
| B | Emisión, pantalla Edit del viticultor | igual | al emitir | draft→sent | contador bloqueado | no relee estado: sobre emitida **reescribe número** | [EJEC] |
| C | Emisión del Productor | igual | al emitir | draft→sent | bloquea factura, relee estado | — | [LEC] `WithProducerInvoiceStatuses` |
| D | Emisión de venta de producto (bodega) | igual | al emitir | draft→sent | bloquea factura, relee estado | — | [EJEC] doble emisión: 1 número |
| E | Observer `draft→sent` sin número | igual | tras el cambio de estado | draft→sent | solo si no hay número | sin bloqueo propio | [LEC] |
| F | API vino (alta) | `FAC-` | **al crear el borrador**, fuera de transacción | draft | — | consume número definitivo en borrador | [EJEC] |
| G | API compra de uva (alta) | `FAC-` | igual | draft | — | igual | [EJEC] |
| H | Rectificativa de bodega | `FAC-` (misma serie) | transacción simple | sent | `UNIQUE(user_id, invoice_number)` | comprueba «ya rectificada» **antes** de la transacción y no bloquea el original: **2 rectificativas** | [EJEC] |
| I | Venta de cosecha | `HS-` · `users.harvest_sale_seq` | al crear | — | exige transacción; bloquea `users` | — | [LEC] + [EJEC en U1] |
| J | Liquidación de uva | `GP-` · `users.grape_purchase_seq` | al crear | draft | igual | — | [LEC] |
| K | Rectificativa del viticultor | `R-` · `COUNT + 1` bajo bloqueo de rango | transacción con factura bloqueada | sent | una por factura | **interbloqueo confirmado**, huecos colisionan, no comprueba `corrective` | [EJEC] |

Restricciones comunes [LEC]: `UNIQUE(user_id, invoice_number)` (los `NULL` no colisionan), `invoicing_settings.user_id` único, `delivery_note_code` sin UNIQUE, `users.wine_sale_seq` sin uso. No se asume que los tipos documentales comparten política fiscal.

## 4. Contratos existentes (verdes)

`NumberingRaceTest` (5 verdes + 1 Incomplete preexistente), `IssuanceRectificationPaymentContractTest`, `InvoiceNumberingTest`, tests de emisión y rectificación de listado, edición, venta de producto y APIs (todos pasaron en la tanda de regresión §7).

## 5. Contratos deseados añadidos

Pruebas de **aceptación** que se cumplen hoy [EJEC]:
- `NumberingContractsTest`: emitir continúa desde el contador configurado y no toca números anteriores (`FAC-2024-0009`, `LEGACY/7`); un fallo en la emisión revierte el contador y deja el borrador intacto; una petición API rechazada no consume número.
- `EmissionRaceTest::test_double_emission_of_a_product_sale_consumes_exactly_one_number`.
- `RectificationLockDiagnosticTest::test_row_lock_on_a_counter_after_the_invoice_lock_serializes_without_deadlock`: control del diseño propuesto.

Pruebas de **aceptación pendientes** (empiezan con `markTestIncomplete`, no verdes, no omitidas): doble emisión desde el listado consume un solo número; emitir una factura ya emitida conserva número y no consume; una rectificativa nunca reutiliza un número de la serie; una rectificativa no se rectifica con un identificador manipulado; el borrador de la API no consume contador; doble rectificativa de bodega crea un solo documento. Más la preexistente de rectificaciones de facturas distintas.

Pruebas **diagnósticas** (describen el comportamiento actual, aserciones de integridad mínimas; se reemplazan o retiran al implementar U5-B): emisión doble del listado, emisión por Edit sobre emitida, rectificativa de rectificativa, hueco en la serie `R-`, APIs de borrador, año del número, doble rectificativa de bodega, y el sondeo de bloqueo.

## 6. Resultados de pruebas (todos en la base desechable, un proceso cada vez)

| Tanda | Resultado |
|---|---|
| `tests/Concurrency` completa, antes de añadir la prueba de bodega | 60 tests, 854 aserciones, exit 0, 2 Incomplete [EJEC] |
| Clases tocadas (`NumberingRaceTest`, `EmissionRaceTest`, `RectificationLockDiagnosticTest`, `WineryRectificationRaceTest`) tras el último cambio | 13 tests, 81 aserciones, exit 0, 3 Incomplete [EJEC] |
| `NumberingContractsTest` | 13 tests, 20 aserciones, exit 0, 4 Incomplete [EJEC] |
| Regresión: `Feature/Billing`, `InvoiceNumberingTest`, `Viticulturist/Invoices`, `Winery/Billing/ProductSale/IndexTest`, API de vino y de uva | 208 tests, 598 aserciones, **2 fallos** preexistentes (`GrapePurchaseInvoiceApiTest::test_store_computes_totals_from_items` y `::test_destroy_paid_invoice_returns_422`), 4 Incomplete [EJEC] |

No se volvió a ejecutar la suite de concurrencia completa tras añadir `WineryRectificationRaceTest`; `InventoryRaceTest` no usa el worker de numeración y no cambió. El último ajuste (una aserción de aceptación en un test Incomplete) solo tiene comprobación de sintaxis y estilo: su cuerpo no se ejecuta. Los seis fallos preexistentes siguen sin investigar: aquí se vieron 2; `MixedInvoiceEditTest` (1) y `VerifactuServiceTest` (3) no estaban en las tandas ejecutadas.

## 7. Diagnósticos de concurrencia

Entorno: MariaDB 10.11.18, `REPEATABLE-READ`, `innodb_lock_wait_timeout=50`, `innodb_print_all_deadlocks=ON` (solo en mi contenedor desechable), base `agro365_concurrency`.

| Observación | Dato |
|---|---|
| **Resultado observado** | Dos rectificaciones de facturas distintas: 1 de 2 se crea; el perdedor recibe «las existencias cambiaban a la vez» |
| **Diagnóstico del motor** | `LATEST DETECTED DEADLOCK`: ambas transacciones ejecutan `select count(*) … corrective … for update`; la 1 espera el registro PRIMARY de su factura retenido por la 2; la 2 espera el índice `invoices_user_id_index` retenido por la 1; **se revierte la 1** |
| **Interpretación** | El bloqueo de rango del recuento choca con el bloqueo de fila de la factura ajena, que cada transacción tomó antes (`withInvoiceLocked`). `atomically()` traduce el 1213 a un mensaje de existencias, que es engañoso |
| **Reproductor aislado** | `probe_range`: `select … where id=? for update` y luego el mismo `count(*) for update`: una recibe 1213 y la otra termina |
| **Control** | `probe_counter`: la misma fila de la factura y luego una fila contador en `invoicing_settings`: ambas terminan, contador +2 |
| **Causa confirmada** | Sí para el patrón fila de factura → recuento con rango, en este motor y aislamiento |
| **Pendiente** | El reproductor omite los bloqueos de cosechas y contenedores de `withInvoiceLocked`; con el flujo real el diagnóstico del motor muestra el mismo comando, pero no se midió con el contador nuevo porque no existe aún |

## 8. Evidencias de rectificaciones [EJEC]

- Dos facturas distintas del viticultor: 1 de 2 (causa §7).
- Misma factura del viticultor: exactamente 1; el otro recibe el mensaje de «ya rectificada».
- **Misma factura de bodega: 2 rectificativas**, con números `FAC-` distintos. Defecto nuevo. Sin contador por encima del número de la factura original, ambas fallan por `UNIQUE` y no queda nada a medias.
- Rectificativa de rectificativa por `correctiveId` manipulado (propiedad pública sin `#[Locked]`): se crea.
- Serie `R-` con huecos (`R-…0001`, `R-…0003`): el siguiente cálculo da `…0003`, choca con el `UNIQUE` y la operación falla sin documentos a medias.

## 9. Causas confirmadas e hipótesis

| Afirmación | Estado |
|---|---|
| Interbloqueo del recuento de rango tras el bloqueo de la factura | **Confirmada** [EJEC] |
| Doble emisión desde el listado numera dos veces | **Confirmada** [EJEC] (antes [DED]) |
| `markAsSent` pisa el número de una factura emitida | **Confirmada** [EJEC], solo por llamada directa a la acción Livewire: la UI oculta el botón |
| Doble rectificativa de bodega | **Confirmada** [EJEC] (antes [DED]) |
| Rectificativa de rectificativa | **Confirmada** [EJEC] (antes [LEC]) |
| Emisión del observer `E` numera dos veces | Hipótesis [DED], no probada |
| Orden de bloqueos factura → cosechas → contenedores → serie | Hipótesis de diseño: la parte factura/cosechas/contenedores está verificada en el inventario; **añadir la fila de serie al final no se ha probado** |
| Grape API (G) igual que F | [EJEC] solo el consumo en borrador; la ausencia de transacción es [LEC] |

## 10. Diseño del contador de rectificativas [REC]

- Una fila por `(user_id, serie, año)` con el siguiente número, en tabla nueva (p. ej. `document_series`). El año sale de la **fecha del documento**, como hoy en `R-`.
- Inicialización segura: en la primera asignación, `max(sufijo numérico de las rectificativas existentes de ese año) + 1`, no `count + 1`, para no colisionar con huecos ni con números históricos irregulares. Nunca se reinicia ni se renumera.
- Se toma con `SELECT … FOR UPDATE` de esa sola fila, **al final** del orden de bloqueos, dentro de la transacción del documento; el número se confirma o se revierte con ella.
- `UNIQUE(user_id, invoice_number)` queda como red de seguridad.
- Reversible: borrar la tabla; los números ya emitidos viven en `invoices.invoice_number`. `wine_sale_seq` no se toca.
- Las rectificativas de bodega (H) usan hoy `FAC-`: si pasan a una serie propia es la decisión D7 [ABIERTO]; la migración a la nueva tabla no depende de ella.

## 11. Necesidad de migración aditiva

**Sí**, una tabla nueva para el contador de series. No modifica columnas existentes ni datos. No se escribió ni se ejecutó. [ABIERTO] autorización del propietario.

## 12. Diseño del servicio común

`DocumentNumberAllocator` (servicio, no clase base): entrada `(userId, serie, fecha del documento)`; salida el número formateado; exige transacción abierta (patrón de `generateSequentialNumber`); bloquea solo la fila de la serie; no calcula impuestos, no emite ni mueve existencias. Los flujos le piden número después de bloquear su documento y sus lotes. Envuelve, no reemplaza, `invoice_counter` y `users.*_seq`. Un guardia `NumberingGuard` (estado persistido, relectura bajo bloqueo) se propone aparte para A, B y H, porque su problema es de estado de emisión, no de contador. Detalle ya en `agro-billing-numbering-design-01.md` §6–8.

## 13. Riesgos de compatibilidad

- Cambiar la API de borradores (F, G) cambia el contrato de lo que el móvil ve en `invoice_number`: **no se cambia en esta unidad**. Se necesita decidir el identificador visible de borrador (M1–M3 del documento móvil).
- Contadores retrocedibles por el usuario (`invoice_counter` con `min:1`) pueden chocar con el `UNIQUE`: caracterizado con la fixture de bodega (ambas rectificativas fallaron sin documentos a medias).
- El año del número `FAC-` sale de `now()`, no de la fecha de la factura [EJEC]; unificarlo toca la política fiscal (D7).

## 14. Revisión independiente

Mecanismo: un agente de lectura sin shell revisó el código estáticamente, sin ejecutar nada. Un primer revisor especializado no disponía de herramientas de lectura y no aportó nada; se repitió con un agente general. **Es una revisión estática, no una validación experimental.** Resultado y mi tratamiento:

- Aplicado: la aserción de aceptación de las rectificativas ahora exige que el número creado no sea uno de los existentes.
- No aplicado, con razón: el sondeo de bloqueo no depende de `app/`, así que no se pone rojo al arreglar el código; en la prueba de rollback el contador se consume **antes** del fallo (el `updating` salta tras `generateAndIncrementInvoiceCode`), por lo que la aserción sí comprueba el rollback; el listener `Invoice::updating` no contaminó los tests siguientes del mismo proceso.
- Aceptado como límite: varios diagnósticos tienen aserciones mínimas (integridad) y el resultado real solo se ve con `CONCURRENCY_VERBOSE`; el sondeo omite los bloqueos de cosechas y contenedores; la barrera por SQL no informa si el compañero agotó la espera de 3 s; la prueba del año depende del reloj; faltan casos de años distintos, usuarios distintos y el camino feliz de `R-` consecutivas.

## 15. Propuesta concreta de U5-B

Necesita autorización de la tabla nueva. Orden, cada paso con su commit:
1. **Tabla `document_series` y `DocumentNumberAllocator`**, probados aislados (inicialización con huecos, año por fecha, dos procesos).
2. **Migrar `R-` (K)** al allocator y comprobar `corrective === true`; retirar `markTestIncomplete` de las dos rectificaciones concurrentes, convertir los diagnósticos correspondientes en aceptación y repetir la suite de concurrencia.
3. **Guardia de emisión** para A y B (bloqueo de la factura y relectura del estado) y para H (relectura y bloqueo del original); retirar sus `Incomplete`.
4. Fuera de U5-B: API de borradores, serie propia de rectificativas de bodega, año del número, renumeraciones y migración de `FAC-`, `HS-`, `GP-`.

## 16. Qué debes aprender de esta intervención

1. Un interbloqueo no se «sospecha» o se «descarta» por intuición: el motor lo registra y se lee. Aquí confirmó la hipótesis con su propio texto.
2. Bloquear una fila y luego contar un rango con `FOR UPDATE` reintroduce un bloqueo que cruza a otras filas; un contador en su fila lo evita.
3. Una comprobación de estado fuera de la transacción no protege: hay que releer bajo bloqueo.
4. Un test diagnóstico describe lo que pasa hoy; el de aceptación, lo que debe pasar. Si el primero se vuelve contrato, el defecto queda fijado.
5. Una revisión estática es una segunda opinión, no una prueba.

## 17. Estado final de Git y limitaciones

Commits y estado: ver el mensaje final de la sesión. Limitaciones: pruebas solo con MariaDB 10.11.18 y `REPEATABLE-READ`; datos sintéticos; no se midió producción; los seis fallos preexistentes no se investigaron; la suite de concurrencia completa no se repitió tras la última clase añadida.

## Actualización tras U5-B (2026-12-19)

Los defectos de §8–9 que U5-B resuelve (doble emisión del listado, `Edit::markAsSent` sobre emitida, hueco en `R-`, rectificativa de rectificativa, doble rectificativa de Bodega, interbloqueo del rango) están corregidos y sus pruebas de aceptación activadas; los diagnósticos correspondientes se sustituyeron. Siguen abiertos los borradores API (F, G) y la hipótesis E.
