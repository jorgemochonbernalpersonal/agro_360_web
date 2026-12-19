# AGRO-BILLING-NUMBERING-DESIGN-01 — Diseño de la numeración común y contrato de emisión

Rama `staging`, HEAD `41dcce82`. Fecha 2026-12-18. **Diseño y preparación: no se implementó numeración ni emisión, no se tocó `app/`, tests, migraciones ni configuración, y no se ejecutó nada contra la base de datos.** Se apoya en `agro-billing-architecture-01.md` §8, `agro-billing-rectification-integrity-01.md` y `tests/Concurrency/NumberingRaceTest.php`; no repite esas investigaciones.

Etiquetas: **[LEC]** leído · **[DED]** deducido · **[EJEC]** ejecutado en una unidad anterior · **[NV]** no verificable · **[REC]** recomendación · **[ABIERTO]** decisión del propietario.

## 1. Resumen

1. **Existen tres mecanismos de numeración y tres criterios de año**; funcionan los tres cuando se llaman correctamente. **No se propone sustituirlos de golpe**: se propone un único punto de entrada (`allocator`) que los envuelva y que haga cumplir las reglas comunes (transacción activa, bloqueo, año de la fecha del documento) [REC].
2. **Solo la numeración de rectificativas del viticultor (`R-`) tiene un defecto concreto**: usa `COUNT … FOR UPDATE` sobre un rango de `invoices` en lugar de un contador. Es sospechosa del interbloqueo de la prueba Incomplete, pero la causa **no está demostrada** (§5).
3. **Hay vías que consumen número antes de tiempo** (API de vino y de uva asignan `FAC-` al crear el borrador, fuera de transacción) y vías de emisión que **no bloquean la factura** (modal de lista, pantalla de edición, observer) [LEC].
4. **La numeración común puede implementarse sin esperar a las decisiones del motor ni a D5/D6.** Depende solo de D7 (política de series) y, para `R-`, de una migración aditiva que necesita autorización [REC].
5. **Siguiente unidad propuesta:** `AGRO-BILLING-U5 NUMERACION-COMUN` (§9).

## 2. Inventario actual [LEC]

Ámbito común: siempre `user_id` del emisor.

| # | Flujo | Método | Formato | Contador | Año |
|---|---|---|---|---|---|
| A | Emisión Viticultor (lista) | `InvoicingSetting::generateAndIncrementInvoiceCode()` (`Viticulturist/Invoices/Index.php:109-118`) | `FAC-{YEAR}-0001` (prefijo configurable) | `invoicing_settings.invoice_counter` | `now()->year` |
| B | Emisión Viticultor (Edit) | `Edit.php:206-213` | igual | igual | igual |
| C | Emisión Productor | `WithProducerInvoiceStatuses.php:177-193`; bloquea antes la factura | igual | igual | igual |
| D | Emisión Bodega, venta de producto | `WithEmitirModal.php:66-90`; bloquea la factura y luego el contador | igual | igual | igual |
| E | Observer `draft → sent` sin número | `InvoiceObserver.php:181-186` | igual | igual | igual |
| F | API Bodega, alta de venta de vino | `Api/Winery/InvoiceController.php:64-68`; **consume número al crear el borrador**, fuera de transacción | igual | igual | igual |
| G | API Bodega, compra de uva | `GrapePurchaseInvoiceController.php:91-95`; fuera de la transacción | `FAC-` | igual | igual |
| H | Rectificativa Bodega | `ProductSale/Traits/WithCorrectiveModal.php:97-100`; transacción simple | `FAC-` (misma serie) | `invoice_counter` | `now()` |
| I | Venta de cosecha | `InvoiceService::generateSequentialNumber` (`:28-48`), llamado desde `HarvestSale/Create.php:104-110` | `HS-{año}-0000` y `VEN-` | `users.harvest_sale_seq` | `now()->year` |
| J | Compra de uva (liquidación) | `GrapePurchaseService.php:20-24` | `GP-{año}-0000` y `LIQ-` | `users.grape_purchase_seq` | `now()->year` |
| K | Rectificativa Viticultor | `WithCorrectiveInvoice::nextCorrectiveNumber()` (`:196-208`) | `R-{año}-0000` | **no hay contador**: `COUNT(correctivas) + 1` | año de la fecha de la rectificativa |

- `users.wine_sale_seq` existe (`2026_03_06_000003_add_three_bucket_stock_system.php:22-26`) y **no se usa**: `rg wine_sale_seq app` sin resultados [LEC].
- `delivery_note_code` solo tiene índice, **no UNIQUE** (`2025_12_22_235224…:39`) [LEC].
- El productor crea con `invoice_number = null` y recibe número en la emisión C; el viticultor igual (A/B) [LEC].
- Los usuarios editan prefijo, relleno y contador en `Winery/Settings.php`, `Viticulturist/Settings/Invoicing.php` y `WithSettingsInvoicing.php` (`invoice_counter` con `min:1`, y reinicio a 1). **Retroceder el contador puede chocar con el `UNIQUE`** [DED].

## 3. Restricciones y bloqueos

**UNIQUE reales** [LEC]: `invoices_user_invoice_number_unique` sobre `(user_id, invoice_number)` (`2026_03_09_000001_fix_invoice_number_unique_per_user.php:13-19`). Los `NULL` no colisionan, así que los borradores sin número son válidos. `invoicing_settings` tiene `unique(user_id)`. **No existe** UNIQUE sobre `(serie, número)`, ni sobre `delivery_note_code`, ni sobre `corrected_invoice_id`: «una rectificativa por factura» solo está garantizada por lógica de aplicación bajo bloqueo [DED].

**Mecanismos de bloqueo** [LEC]:

- `generateAndIncrementInvoiceCode()` abre `DB::transaction` propia (se anida si existe una externa), bloquea la fila de `invoicing_settings`, recarga, calcula (con `checkYearReset`) e incrementa (`InvoicingSetting.php:127-141`). No exige transacción externa.
- `generateSequentialNumber` lanza `RuntimeException` si `DB::transactionLevel() === 0` y bloquea la fila de `users`.
- Orden global de existencias (`ContainerStockService.php:42-44, 384`): factura, cosechas por id, contenedores por id, libro. `atomically` traduce los errores de concurrencia de PDO a `StockConcurrencyException` («las existencias cambiaban a la vez»), sin reintento.
- Orden en HS-/GP-: cosechas y luego `users`.
- K: `withInvoiceLocked` y, dentro, `COUNT … FOR UPDATE` de rango sobre `invoices`.
- H: transacción simple, **sin** `withInvoiceLocked`: la comprobación «ya rectificada» (`exists`, `:88`) ocurre **antes** de la transacción; el riesgo de doble rectificativa es [DED].
- A, B y E: **no bloquean la factura**; una doble emisión concurrente de la misma factura podría numerarla dos veces [DED, no reproducido].

## 4. Garantías verificadas por concurrencia real [LEC + EJEC en U1]

`tests/Concurrency/NumberingRaceTest.php` lanza dos procesos PHP reales con barrera:

1. HS-/GP-: dos procesos, números distintos, sufijos `before+1` y `before+2`, sin saltos.
2. `invoicing_settings`: dos procesos, códigos distintos, contador `before+2`.
3. Inserción duplicada: `UNIQUE(user_id, invoice_number)` deja una fila.
4. Rectificaciones de facturas distintas: tolera perder una; exige integridad (sin documentos a medias, números únicos).
5. **`test_acceptance_two_rectifications_of_different_invoices_both_succeed`: Incomplete.** Exige `['ok','ok']` y dos rectificativas. Su primera línea es `markTestIncomplete(...)` (`:84`).
6. Dos rectificativas de la misma factura: exactamente una.

**No cubierto:** F, G, H, A/B/E ni la doble emisión de la misma factura; reinicio de año; huecos tras fallo; reutilización tras borrar. El resultado de U4: 6 pruebas, 5 correctas y 1 Incomplete [EJEC].

## 5. Rectificación concurrente (AGRO-BILLING-RECTIFICATION-INTEGRITY-01)

- **Demostrado [EJEC en U1]:** con dos facturas distintas del mismo usuario se crea 1 de 2; el perdedor recibe el mensaje de existencias; no hay documentos a medias ni duplicados.
- **Hipótesis [DED], no confirmada:** ambas transacciones toman el bloqueo de su factura y después `COUNT … FOR UPDATE` bloquea un rango de índice que abarca las dos filas, produciendo un interbloqueo (1213), que `atomically` traduce al mensaje de existencias. El documento dice textualmente que la cadena «NO está demostrada»; no se leyó `SHOW ENGINE INNODB STATUS`.
- **No se da por confirmada la causa**. La unidad de implementación debe empezar con un experimento sobre una base aislada: reproducir y leer el estado del motor antes de cambiar nada.
- **Hallazgos abiertos [LEC]:** `confirmCorrective` no comprueba `corrective === true` (solo lo hace `openCorrectiveModal`); sin contador, borrar una rectificativa puede repetir un número (frenado por el `UNIQUE` con error genérico); el año sale de la fecha de la rectificativa.
- **Dos series de rectificativas:** Viticultor `R-`, Bodega `FAC-` compartida con las ordinarias. La nota «`R-` no consume `FAC-`» vale solo para el viticultor.

### Requisitos de aceptación (la nueva implementación debe satisfacer la prueba Incomplete)

| Propiedad | Cómo se comprueba |
|---|---|
| Ambas rectificativas se crean (`['ok','ok']`) | retirar `markTestIncomplete` y que pase |
| Integridad documental | cada rectificativa con todas sus líneas y vínculo al original |
| Unicidad | números distintos; una sola rectificativa por factura original |
| Atomicidad | un fallo no consume número ni deja líneas |
| Orden coherente de bloqueos | documentado y probado (§6) |
| Compatibilidad | las rectificativas existentes siguen siendo legibles y con su número |
| Mensajes | error de numeración distinto del de existencias |

## 6. Diseño propuesto [REC]

### 6.1 Principios

1. **Conservar lo que funciona**: `invoicing_settings.invoice_counter` (FAC-) y `users.*_seq` (HS-/GP-) están verificados por concurrencia real y no se sustituyen.
2. **Un único punto de entrada** para pedir número, con reglas comunes obligatorias: transacción activa (como ya exige `generateSequentialNumber`), bloqueo de la fila de serie, año tomado de la **fecha del documento** (D7 abierta), y devolución del número solo si la transacción llega a confirmarse.
3. **El número se asigna al emitir**, nunca al crear un borrador (corrige F y G).
4. **Una sola serie por (emisor, tipo de documento)** con contador propio; cada flujo mantiene su prefijo actual: no se renumera nada.

### 6.2 Componentes (sin monolito)

| Pieza | Responsabilidad única |
|---|---|
| `DocumentSeries` (lectura) | resolver qué contador y prefijo corresponden al emisor y tipo |
| `DocumentNumberAllocator` | bajo transacción y bloqueo de la fila de serie, devolver el siguiente número; no escribe documentos |
| Adaptadores de serie | uno por mecanismo existente (settings, `users.*_seq`); el de `R-` pasa a usar un contador |
| `NumberingGuard` | rechazar `invoice_number` aportado por el cliente, comprobar `UNIQUE` y traducir los fallos a errores de numeración propios |

Cada pieza ≤ 250 líneas; los servicios son el patrón del proyecto; **no se crean repositorios, interfaces ni clases base**.

### 6.3 Contador de `R-`

- **Opción 1 (recomendada, requiere autorización):** columna aditiva en `invoicing_settings` para el contador de rectificativas por usuario y año; sin tocar los números existentes.
- **Opción 2:** `COUNT` sin `FOR UPDATE` de rango más reintento ante `UNIQUE` duplicado (sin migración, más frágil).
- **Opción 3:** unificar con `FAC-` como en la bodega (cambia la numeración visible; depende de D7).

Se recomienda la 1. **Antes**, un experimento aislado (§5) confirma o descarta la hipótesis del interbloqueo; el diseño no depende de que se confirme: un contador de una sola fila bloqueada es correcto en cualquier caso.

### 6.4 Orden de bloqueos [REC, DED]

Orden global propuesto: **factura → cosechas por id → contenedores por id → fila de serie (último) → escrituras**. Con el contador siempre al final y una sola fila por usuario, dos transacciones del mismo usuario se serializan en esa fila sin formar ciclo, porque todas adquieren los recursos anteriores en el mismo orden. Hay que probarlo con dos procesos reales, no solo razonarlo.

### 6.5 Reglas por flujo

| Flujo | Cambio propuesto |
|---|---|
| A, B, C, D, E | bloquear la factura y comprobar que sigue en borrador **antes** de pedir número |
| F, G | no numerar al crear el borrador; numerar al emitir; rechazar `invoice_number` del cliente |
| H | bloquear la factura original y repetir la comprobación «ya rectificada» dentro del bloqueo |
| I, J | conservar; pasar por el punto de entrada |
| K | sustituir `COUNT` por contador (opción 1) |
| `wine_sale_seq` | decidir si se elimina (unidad de esquema posterior) |

## 7. Contrato de emisión común (se construirá después de la numeración)

Emitir un documento es una transición `draft → sent` que ocurre dentro de **una** transacción. Responsabilidades, cada una en su pieza:

| # | Responsabilidad | Pieza existente o futura | Depende de |
|---|---|---|---|
| 1 | Autorización | `InvoicePolicy` | — |
| 2 | Bloqueo de la factura y comprobación de estado | `withInvoiceLocked` | 1 |
| 3 | Validación | `EconomicItemRules` y reglas del tipo | 2 |
| 4 | Cálculo económico | `InvoiceEconomicsAdapter` (motor) | 3 |
| 5 | Existencias | servicios de libro (`ContainerStockService`, `ProductStockService`) | 2 |
| 6 | Numeración | `DocumentNumberAllocator` | 2, 5 (el contador va último) |
| 7 | Snapshots (cliente, tipos, convención, importes) | `InvoiceSnapshotBuilder` (futuro, unidad de esquema) | 4, 6 |
| 8 | Persistencia | modelos con importes ya calculados (`economicsPrecomputed`) | 4, 6, 7 |
| 9 | Transición de estado | `Invoice` y observer, sin recalcular | 8 |
| 10 | Auditoría | `invoice_audit_logs` | 9 |
| 11 | Generación documental | PDF **fuera** de la transacción, sobre el documento ya confirmado | 9 |

Dependencias: 2 antecede a todo; 6 va **después** de existencias para mantener el orden de bloqueos; 11 nunca ocurre dentro de la transacción. **No se crea un servicio único `InvoiceService` que lo haga todo**: un orquestador delgado llama a las piezas en este orden y falla de forma atómica. VeriFactu queda fuera: el documento emitido no se envía a la AEAT.

## 8. Componentes reutilizables hasta U4

Ver `agro-billing-components-01.md`. Piezas disponibles: motor económico (`Services/Billing/Economics`), adaptador `InvoiceEconomicsAdapter`, `EconomicDecimal` y `EconomicItemRules`, `EconomicInputMessages`, protección del observer (`InvoiceItem` solo recalcula si cambia una entrada) y selector temporal `BillingEngineSelector`. Reutilizables en: validación (3), cálculo (4), persistencia (8). El selector es temporal y no debe sobrevivir a la retirada de las fórmulas antiguas.

## 9. Respuestas al criterio de parada

1. **¿Cliente móvil compatible?** Sí, con condiciones (`agro-billing-mobile-compatibility-01.md`).
2. **Cambios necesarios:** ninguno obligatorio; mejoras opcionales en su repositorio.
3. **Estrategia histórica:** A + B + C, D para emitidos, E solo como marca aditiva.
4. **Comprobaciones reales pendientes:** P1–P13 del documento histórico.
5. **Bloqueos de activación:** verificación en dispositivo, regla B para datos antiguos, `sql_mode`, convenciones de `subtotal` en PDF y exportaciones, 6 fallos preexistentes, prueba Incomplete, revisión fiscal, D5/D6.
6. **¿Numeración sin esperar?** Sí. Solo la opción 1 de `R-` necesita autorización de migración y la política de serie D7.
7. **Unidad siguiente:** **U5 NUMERACIÓN COMÚN**, en tres pasos:
   1. Pruebas de caracterización sin cambiar comportamiento: doble emisión de la misma factura (A/B/E), huecos de F/G, doble rectificativa en H, `confirmCorrective` sin `corrective`.
   2. Experimento aislado para confirmar o refutar el interbloqueo de K (`SHOW ENGINE INNODB STATUS`).
   3. `DocumentNumberAllocator` y migración de flujos uno a uno, empezando por K (retirando `markTestIncomplete`). Sin renumerar, sin migrar datos y sin activar el motor.

## 10. Decisiones pendientes

| Id | Pregunta | Quién |
|---|---|---|
| D7 | Política de series: ¿rectificativas con serie propia o compartida?, ¿año de la fecha del documento?, ¿reinicio anual? | propietario |
| N1 | ¿Se autoriza la columna aditiva del contador de rectificativas (opción 1)? | propietario |
| N2 | ¿Se numera solo al emitir (los borradores de API dejan de consumir número)? Cambia el comportamiento de la API móvil: el borrador no tendría número hasta emitir | propietario |
| N3 | ¿Se bloquea que el cliente aporte `invoice_number`? | propietario |
| N4 | ¿Se elimina `wine_sale_seq`? | propietario |
| N5 | ¿Se retira la edición libre del contador? | propietario |

## 11. Riesgos

- N2 cambia lo que ve el cliente móvil (número en borrador); debe verificarse antes con el cliente (`mobile-compatibility` §9).
- Quitar el número del borrador de la API puede afectar a los flujos que lo buscan por número (`Api/Viticulturist/*InvoiceController`).
- El orden de bloqueos es razonado, no probado.
- Los huecos históricos se documentan, no se rellenan.

## 12. Qué debes aprender

1. **Una restricción UNIQUE detecta el duplicado; no lo evita.** La unicidad de una serie se consigue serializando en una fila de contador.
2. **Consumir el número demasiado pronto crea huecos.** Numerar al emitir, dentro de la transacción, hace que un fallo no lo gaste.
3. **El orden de bloqueos es parte del diseño.** El recurso más disputado se toma el último.
4. **Una hipótesis no es una causa.** Antes de cambiar el código se reproduce el interbloqueo y se lee el estado del motor.
5. **No hay que reescribir lo que funciona.** Un único punto de entrada puede envolver los contadores verificados sin sustituirlos.

## Actualización tras U5-B (2026-12-19)

El diseño de §6–8 se implementó para la serie `R-` (flujo K): `document_series` + `DocumentNumberAllocator` (inicialización por máximo sufijo, no por recuento) y `InvoiceEmissionGuard` para los flujos A, B, D, H y K. Matriz de consumidores actualizada: A, B, C/D (D ya bloqueaba), H y K con relectura bajo bloqueo del estado persistido; K con serie común; E (observer) queda protegido frente a sobrescritura pero su doble numeración sigue siendo hipótesis; F, G, I, J sin cambios. D7 sigue abierta.

## Actualización tras U5-C (2026-12-19)

**Matriz de consumidores (estado real)**

| Flujo | Contador | Guardia de emisión | Estado |
|---|---|---|---|
| A viticultor, listado | `invoicing_settings` (`FAC-`) | `lockDraftForEmission` | protegido |
| B viticultor, `Edit::markAsSent` | `FAC-` | `lockDraftForEmission` | protegido |
| C Productor, `markAsSent` | `FAC-` | `lockDraftForEmission` (tipo `producer_sale`) | protegido en U5-C |
| D Bodega, venta de producto | `FAC-` | `lockDraftForEmission` | protegido |
| E fallback del observer | `FAC-` | no | pendiente |
| F, G API de Bodega | `FAC-` al crear borrador | no | pendiente |
| H rectificativa Bodega | `FAC-` | `lockForRectification` | guardia sí, serie propia pendiente (D7) |
| I `HS-`, J `GP-` | `users.*_seq` | transacción propia | pendiente |
| K rectificativa viticultor | `document_series` (`R-`) | `assertRectifiable` | migrado en U5-B |

El allocator solo se usa en K: los demás contadores son contadores del emisor, no series por año con inicialización por máximo histórico, y cambiarlos altera el formato o la continuidad. No se migraron.

**D7, rectificativas de Bodega (diseño, sin activar)**
- Formato actual: comparten `FAC-AAAA-NNNN` con las facturas normales y consumen el mismo contador.
- Dependencias: `invoicing_settings.invoice_counter`, `UNIQUE(user_id, invoice_number)`, `WithCorrectiveModal`, el PDF y las exportaciones que muestran el número.
- Continuidad histórica: las rectificativas existentes quedan con su `FAC-`; no se renumera.
- Alternativa de transición: nuevas rectificativas de Bodega con `document_series` serie `R-` (o prefijo propio) desde una fecha de corte; el código ya la soporta con `DocumentNumberAllocator::next(userId, 'R-', year)` sin duplicar lógica. Hasta una decisión, no se activa.
- Requisitos fiscales pendientes: si la serie rectificativa debe ser distinta, si puede compartir la de otro rol del mismo emisor y qué continuidad se exige. No decididos.

**Identificador visible de borradores (solo diseño)**
- Hoy los borradores API (F, G) consumen `FAC-` al crearse, y un borrador descartado deja hueco.
- Propuesta: tres identidades. Interna: `invoices.id`. Visible de borrador: referencia no documental, por ejemplo `BOR-{id}` derivada del identificador interno (no consume contador y no puede colisionar). Definitivo: `invoice_number`, asignado solo al emitir por el servicio común.
- Compatibilidad: la API móvil devuelve `invoice_number` en borradores; mientras exista el contrato actual se mantiene el comportamiento. La transición exige versionar el campo o añadir `draft_reference` de forma aditiva y que el cliente móvil lo acepte (M1 a M3). No se modifica contrato ni cliente.
- Impacto a revisar antes de implementar: PDF, listados, exportaciones, búsquedas por número, integraciones y documentos históricos con número ya consumido.
