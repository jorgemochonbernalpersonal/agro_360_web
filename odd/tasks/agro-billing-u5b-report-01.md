# AGRO-BILLING-U5-B — Informe: numeración común y garantías de emisión

Fecha: 2026-12-19. Rama `staging`, partida `477bba70`. Etiquetas: [EJEC] ejecutado, [LEC] leído, [DED] deducido, [NV] no verificable, [REC] recomendación, [ABIERTO] decisión abierta.

## 1. Resumen ejecutivo

Se implementó el núcleo común de numeración: tabla aditiva `document_series`, `DocumentNumberAllocator` e `InvoiceEmissionGuard`. La serie `R-` del Viticultor usa el allocator; las rectificaciones simultáneas de facturas distintas dejaron de interbloquearse y las de una misma factura crean un único documento. La emisión de borradores (listado, edición, venta de producto) y la rectificativa de Bodega releen y bloquean el estado persistido antes de numerar. El número de una factura ya emitida no se puede cambiar desde el modelo. Motor económico apagado; sin tocar API, móvil, inventario ni datos reales. Las pruebas de aceptación de U5-A quedaron activas, salvo la de borradores API (fuera de alcance, sigue `Incomplete`).

## 2. Git

Inicial: `477bba70` (staging, sin cambios ajenos versionados). Final: ver §17 y el mensaje de cierre; commits locales, sin push, amend, merge ni cambio de rama.

## 3. Migración implementada

`2026_12_18_100001_create_document_series_table`: solo `create` / `dropIfExists`. No altera tablas existentes ni datos. [EJEC] aplicada solo en bases sintéticas de mi contenedor desechable (migración completa en cada ejecución de phpunit). Reversión: `down()` elimina la tabla; es válido **antes** de usar la funcionalidad. Una vez emitidas rectificativas con ella, los números viven en `invoices.invoice_number` y el contador puede reconstruirse con el máximo sufijo; no se propone borrar contadores usados como rollback automático.

## 4. Modelo de series

`document_series(id, user_id→users cascade, series varchar(16), year smallint unsigned, last_number int unsigned, timestamps)`, `UNIQUE(user_id, series, year)`. Mínimo necesario: el emisor, el prefijo, el año (el año sale de la fecha del documento, como hoy en `R-`) y el último número. No se añadieron tipo documental, reinicios fiscales ni columnas especulativas; `created_at/updated_at` dan trazabilidad básica. Una evolución futura (más series, otros roles) no exige tablas nuevas: basta otra `series`.

## 5. Servicio común

`DocumentNumberAllocator::next(userId, series, year)` [LEC/EJEC]:
- exige transacción abierta (si no, `DocumentNumberException`);
- localiza o crea la fila: si no existe, la crea con el **mayor sufijo numérico** de `{serie}{año}-NNNN` ya emitido (regex estricta, escapada), nunca por recuento; ignora otros años, otros emisores, otras series y formatos irregulares;
- toma la fila con `FOR UPDATE`, calcula `last_number+1`, comprueba que el número no exista ya y, si existe, **rechaza sin avanzar** (política de irregularidad: no se auto-corrige ni se inventa; hay que revisar a mano);
- traduce errores de concurrencia del motor a `DocumentNumberException::busy` (mensaje de numeración, no de existencias).

Fronteras: el consumidor posee la transacción y la reversión (el número se confirma o se revierte con ella); el allocator no calcula importes, impuestos ni PDF, no cobra, no mueve existencias y no autoriza.

## 6. Guardia de emisión

Clase pequeña `InvoiceEmissionGuard` (decisión: clase propia porque la comparten cuatro consumidores y el observer no puede bloquear filas de forma segura): `lockDraftForEmission` (bloquea la factura del emisor, exige `draft`), `lockForRectification` y `assertRectifiable` (emitida, no rectificativa, sin rectificativa asociada). No es el servicio de emisión completo.

## 7. Consumidores migrados

| Flujo | Cambio |
|---|---|
| A Listado Viticultor `confirmEmitir` | bloquea y relee el borrador antes de numerar |
| B `Edit::markAsSent` | idem; una emitida ya no se renumera |
| D Venta de producto (bodega) | sustituye su bloqueo inline por la guardia (mismo comportamiento) |
| H Rectificativa de bodega | bloquea y relee el original; creación única; sigue en serie `FAC-` |
| K Rectificativa del Viticultor | allocator `R-`; comprobación de `corrective`, estado y duplicado bajo bloqueo; número asignado **tras** restaurar existencias |
| Observer `updating` | impide cambiar el número de una factura que no es borrador y ya lo tiene |

Sin migrar: C (Productor), E (observer, doble numeración sigue hipótesis), F/G (borradores API), I/J (`HS-`, `GP-`).

## 8. Defectos corregidos [EJEC]

Doble emisión del listado (consumía 2 números y dejaba hueco), renumeración de una emitida por `Edit`, hueco en `R-` (colisión), rectificativa de rectificativa por identificador manipulado, doble rectificativa de bodega, interbloqueo 1213 entre rectificaciones de facturas distintas (causado por `count … for update` sobre un rango, ya no presente). El mensaje de error de numeración ya no se atribuye a existencias.

## 9. Garantías preservadas

`UNIQUE(user_id, invoice_number)` intacta; atomicidad de la rectificación (fallo ⇒ sin documentos a medias); contadores `invoice_counter`, `*_seq`, `wine_sale_seq` sin tocar; orden de bloqueos de inventario sin modificar (factura → cosechas → contenedores; la serie, al final). Servicios de inventario no modificados.

## 10. Continuidad histórica

Ningún número, importe, fecha ni estado histórico se modifica; la inicialización solo **lee** facturas. Casos probados [EJEC]: huecos (`0001, 0003, 0007` ⇒ siguiente `0008`), otros años/emisores/series/formatos (`R-2026-ABC`, `R-2026-0004-bis`, `XR-…`), contador existente que no se reinicia aunque se borre una factura, colisión rechazada. Límite conocido: un número manual por encima del contador bloquea el año hasta intervención; no se auto-repara. No se ejecutó ninguna inicialización sobre datos reales.

## 11. Resultados de concurrencia [EJEC]

Entorno: MariaDB 10.11.18, `REPEATABLE-READ`, `innodb_lock_wait_timeout=50`, contenedor propio, dos procesos PHP reales. Mejora del arnés: cada trabajador informa `peer_arrived` y `waited_ms`; la prueba falla si un proceso agota su espera sin que llegue el compañero (`assertOverlapped`), comprueba los códigos de salida de ambos procesos y exige la barrera. La espera pasó de 3 a 10 s tras observarse un falso rojo por arranque lento del segundo proceso (el arnés lo detectó y no lo dio por válido).

Hallazgos de la revisión aplicados: (1) leer la fila con bloqueo de hueco antes de crearla provoca interbloqueo en la primera asignación; (2) crearla con `insert ignore` y tomarla después puede interbloquear si ya existe. Solución: lectura simple previa, creación solo si falta y luego bloqueo. Se comprobó con dos pruebas (serie nueva y serie existente) [EJEC].

Resultados finales: ver §13. Limitación: la barrera comprueba el solapamiento antes de entrar en la sección crítica (primera lectura de facturas), no la retención simultánea de bloqueos; la contención se evidencia por el resultado (un solo documento, números consecutivos sin 1213) y por el diagnóstico `RectificationLockDiagnosticTest`, que se conserva. Una ejecución verde no se considera prueba definitiva: se repitió 5 veces el subconjunto (4 verdes y 1 rojo por tiempo de espera del arnés, con la espera de 3 s) y después se repitió la suite completa.

## 12. Pruebas de aceptación activadas

`NumberingContractsTest`: emisión de ya emitida, rectificativa con hueco (`R-2026-0004`), rectificativa de rectificativa, continuidad por año y emisor, número definitivo inmutable. Concurrencia: doble emisión del listado, doble rectificación (Viticultor y Bodega), dos rectificaciones de facturas distintas con números consecutivos (serie nueva y serie existente). `DocumentNumberAllocatorTest`: 8 casos. Permanece `Incomplete` solo: «un borrador API no consume contador» (fuera de alcance). Se sustituyeron por su versión de aceptación los diagnósticos que describían el defecto.

## 13. Regresiones [EJEC]

Resultados de la pasada final: ver bloque «Resultados finales» al final de este informe.

## 14. Calidad estática

Pint sobre lista explícita de archivos propios; PHPStan sin errores sobre los archivos de aplicación modificados; `php -l` y `git diff --check` limpios (ver cierre).

## 15. Revisión independiente

Revisión **estática** de un agente de lectura (no experimental). Aplicado: interbloqueo de la fila de serie (#1), orden «serie última» (#2: el número se asigna tras restaurar existencias), cálculo del máximo solo al inicializar (#4). Aceptado como límite: #3 (alcance de la barrera, §11), #5 (conflicto sin autocuración, §10), #8 (el Productor, flujo C, no usa aún la guardia). Observer: sin flujos de aplicación bloqueados encontrados; los tests y la suite no mostraron regresión.

## 16. Limitaciones

Datos sintéticos; una sola versión de MariaDB; el arnés no mide producción; los seis fallos preexistentes (`GrapePurchaseInvoiceApiTest` ×2 reproducidos en estas pasadas, `MixedInvoiceEditTest`, `VerifactuServiceTest` ×3) no se tocan ni se investigan; el observer es una garantía de aplicación, no de base de datos (`withoutEvents`/`updateQuietly` la omiten); no hay restricción única sobre `corrected_invoice_id` a propósito (compatibilidad con rectificaciones parciales futuras).

## 17. Riesgos pendientes

Interbloqueo residual muy poco probable en la primera creación de una serie por tres o más transacciones simultáneas (el resultado es un error «ocupada, reintenta», sin corrupción) [DED]; borradores API consumen número (F/G); serie propia de rectificativas de Bodega (D7); año del número desde `now()`; Productor sin guardia; hipótesis E sin resolver; la revisión fiscal independiente sigue siendo necesaria (D5/D6 abiertas).

## 18. Estrategia futura de despliegue (no ejecutada) [REC]

1. Desplegar migración vacía (inocua) antes del código. 2. Desplegar código: la fila de cada `(emisor, R-, año)` se crea en su primera rectificación, inicializada con el máximo histórico. 3. Antes, informe de solo lectura de irregularidades `R-` por emisor (números fuera de patrón, contador manual). 4. Rollback de código sin borrar la tabla: el código anterior (recuento) seguiría funcionando solo si no hay huecos; documentarlo. 5. No usar el borrado de la tabla como rollback una vez usada.

## 19. Siguiente unidad propuesta

U5-C: Productor (C) con la guardia, decisión D7 sobre la serie de rectificativas de Bodega, y diseño del identificador visible de borradores API con el equipo móvil (M1–M3). Una unidad por consumidor.

## 20. Qué debes aprender

1. Un contador en su propia fila convierte una carrera de rangos en una cola: se serializa sin interbloqueo.
2. Releer el estado **bajo bloqueo** es lo que protege; la comprobación previa es solo comodidad.
3. Un `SELECT … FOR UPDATE` de una fila inexistente bloquea el hueco del índice y puede interbloquear al insertar; un `INSERT IGNORE` sobre una existente toma un bloqueo compartido. Se resuelve con lectura simple, creación y bloqueo.
4. Una barrera en una prueba de concurrencia debe poder fallar: si el compañero no llega, la prueba lo dice.
5. Una revisión estática encuentra riesgos; solo la ejecución los confirma o descarta.

## Resultados finales [EJEC]

Pasada final con el código definitivo, en un contenedor propio (MariaDB 10.11.18, REPEATABLE-READ), en procesos secuenciales:

- Funcionalidad (`tests/Feature/Billing`, `InvoiceNumberingTest`, `Viticulturist/Invoices`, `InvoiceOwnershipTest`, `Winery/Billing/ProductSale`, `WineSaleInvoiceApiTest`, `GrapePurchaseInvoiceApiTest`): 238 tests, 705 aserciones, 2 fallos, 1 Incomplete, 0 errores, 0 omitidos. Los 2 fallos son los preexistentes `GrapePurchaseInvoiceApiTest::test_store_computes_totals_from_items` y `::test_destroy_paid_invoice_returns_422`. El Incomplete es el de borradores API (fuera de alcance).
- Suite completa de concurrencia: 60 tests, 899 aserciones, exit 0, 0 Incomplete, 0 omitidos.
- Subconjunto de numeración repetido 5 veces con la espera antigua de 3 s: 4 verdes y 1 rojo por espera agotada del compañero (arnés, no datos). Antes de ampliar la espera a 10 s, dos pasadas intermedias fallaron por la inicialización de la serie (interbloqueo real que corrigió la lectura simple previa).
- No se ejecutaron en esta unidad: `MixedInvoiceEditTest`, `VerifactuServiceTest` (preexistentes), suite del Productor, compra de uva web, API móvil de viticultor, regresiones de inventario salvo `InventoryRaceTest` (incluido en la suite de concurrencia). No se afirma ausencia de regresiones fuera de lo ejecutado.
- Pint (`--test`): 18 archivos limpios. PHPStan: sin errores en los archivos de aplicación modificados. `php -l` limpio.

## Cierre de U5-B (2026-12-19) [EJEC]/[LEC]

**Dictamen independiente del diff posterior al dictamen anterior** (agente de solo lectura, `c867a5b9`; es lectura, no ejecución): sin bloqueantes.

- Importante 1: posible interbloqueo con 3 o más transacciones al crear la misma serie. **Confirmado por ejecución** (ver abajo); recuperable, sin pérdida de integridad.
- Importante 2: la barrera `from .invoices.` demuestra solapamiento de arranque, no colisión en la sección crítica. **Aceptado y acotado**: una barrera tras una sentencia que bloquea no puede existir con este diseño (el segundo proceso nunca "llega" porque queda bloqueado; se comprobó con el test del Productor). Para las pruebas de rectificación de facturas distintas la barrera pasó a `from .document_series.` (lectura previa al bloqueo de la serie, más cercana al punto crítico).
- Importante 3: el orden de bloqueos de la emisión incluye `invoicing_settings` antes de cosechas y contenedores (ver más abajo). Documentado.
- Importante 4: la rectificativa de Bodega sigue en `FAC-`; consta como pendiente (D7), no como migrada.
- Menores: el observer solo protege desde un estado distinto de `draft`; no hay test unitario de `busy` ni de `noTransaction`.

**Concurrencia de inicialización, 3 procesos** (`NumberingRaceTest::test_three_processes_creating_the_same_series_never_duplicate_or_lose_the_counter`, MariaDB 10.11.18, REPEATABLE-READ, base desechable `agro365_concurrency`): un proceso recibió `DocumentNumberException` ("numeración ocupada, reintenta") y los otros dos obtuvieron `R-2026-0001` y `R-2026-0002`. Invariantes comprobadas: una única fila de serie, `last_number` igual al número de documentos creados, números consecutivos sin duplicados, ningún documento parcial (el proceso fallido hizo rollback completo). Clasificación: **incidencia recuperable de concurrencia, no pérdida de integridad**. No se añadieron reintentos automáticos: repetirían efectos secundarios (liberación de existencias) y el usuario puede reintentar. Corrección inmediata: no necesaria; posterior: valorar un reintento solo de la asignación en el servicio común de emisión, con la transacción completa repetida, no un reintento parcial.

**Fiabilidad del arnés**: códigos de salida de cada participante asertados (0), `peer_arrived` y `waited_ms` registrados, un compañero que no llega falla con mensaje explícito. Un fallo de infraestructura (espera agotada) se distingue del funcional porque las invariantes se evalúan solo si todos llegaron. Repeticiones tras los últimos cambios: 4 pasadas del subconjunto (EmissionRace, 3 procesos, rectificaciones) en verde y una pasada con `exit=0` (7 tests, 89 aserciones). Una espera de 10 s no prueba estabilidad por sí sola; solo reduce falsos rojos.

**Regresiones pendientes ejecutadas** (grupo único, contenedor propio): `tests/Feature/Producer` + `tests/Feature/Billing` (266 tests, 1 fallo, 1 Incomplete); `GrapePurchase` web, `GrapePurchaseInvoiceApiTest`, `HarvestSaleInvoiceApiTest`, `VerifactuServiceTest`, `VerifactuApiTest` (77 tests, 5 fallos, 1 error de `VerifactuServiceTest`). Los **seis fallos preexistentes** siguen siendo los mismos: `MixedInvoiceEditTest::test_update_mixed_invoice_reverses_and_rereserves_both_stock_types`, tres de `VerifactuServiceTest` (fórmula de huella, encadenado y NIF de compra de uva) y dos de `GrapePurchaseInvoiceApiTest`. Ninguno toca código de U5-B. `VerifactuServiceTest` solo valida huella y cadena en local; no hay comunicación externa.

**Alcance real de la protección del observer** [LEC]: protege contra `save`/`update` con eventos del modelo. No cubre `withoutEvents`, `updateQuietly`, SQL directo ni restricciones de persistencia. Escritores de `invoice_number` localizados: Index y Edit del viticultor, Productor, Bodega (venta de producto y rectificativa), rectificativa del viticultor (`R-`), `HarvestSale\Create` (`HS-`), `GrapePurchaseService` (`GP-`), fallback del observer (`InvoiceObserver::updated`), API de Bodega (`InvoiceController`, `GrapePurchaseInvoiceController`, que además aceptan `invoice_number` en la petición). Futuro servicio común: debe ser la única vía de escritura y valorar una restricción de persistencia con autorización.

**Política de series y `year`**: `year` es la identidad interna del contador, igual al año de la fecha del documento, y el formato visible `R-AAAA-NNNN` lo repite. Consecuencia: cada año nuevo crea una fila nueva inicializada con el máximo histórico de ese año, es decir, empieza en 1. Es el comportamiento que ya tenía el recuento anterior (por año de `invoice_date`), no una novedad de U5-B, pero **no está aprobado como política**: la continuidad entre años y el reinicio anual siguen abiertos (decisión fiscal). El contador nunca se reinicia dentro de un año, no se renumera nada y no se aplica ningún criterio fiscal anual nuevo.

**Orden de bloqueos definitivo observado** [LEC, no medido]:
- Rectificativa viticultor: factura → cosechas → contenedores (`withInvoiceLocked`/`lockForInvoice`) → fila de serie.
- Emisión (viticultor, Productor, Bodega): factura (guardia) → `invoicing_settings` → al actualizar, el observer toma cosechas → contenedores.
- Rectificativa de Bodega: factura → `invoicing_settings`.
No hay camino que sostenga cosecha o contenedor y pida después `invoicing_settings` o la serie, por lo que no se ve un ciclo concreto; no se declara eliminado todo posible interbloqueo.
