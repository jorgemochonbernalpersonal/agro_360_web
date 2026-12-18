# AGRO-BILLING-U1 — Consolidación de contratos de facturación (informe)

> **Estado actualizado el 18/12/2026:** este informe describe la situación al terminar U1. Las pruebas de U1 quedaron versionadas en `359b3249`; el motor (U2) en `111dd555`; ver `agro-billing-migration-plan-01.md` para el estado vigente. Se conserva el texto original como registro histórico.

Rama `staging`, HEAD `bf531697`, 2026-12-18. U1 es una unidad **de pruebas y documentación**: no se ha modificado ningún archivo de `app/`, migración, servicio, configuración ni dato; no hay commit ni push. Los archivos nuevos están **sin versionar**.

Documentos: **CONTRATOS** `agro-billing-u1-contracts-01.md` (inventario completo) · **ARQ** `agro-billing-architecture-01.md` (actualizado §0, D1, D14) · **COMP** `agro-billing-components-01.md` · **PLAN** `agro-billing-migration-plan-01.md` · **AUDIT** y **GAP**.

Etiquetas: **[EJEC]** ejecutado en esta intervención · **[LEC]** leído en código · **[DED]** deducido · **[NV]** no verificable · **[REC]** recomendación. Una deducción estática de concurrencia no es una garantía demostrada.

## 1. Estado inicial

| Elemento | Valor |
|---|---|
| Agro360 | `staging`, HEAD `bf531697`, sin cambios versionados; 29 entradas sin seguimiento (las mismas que antes de la fase de diseño; `odd/` ya era untracked) |
| Clinora | HEAD `a13b3f7b18` (el informe de referencia se auditó contra `e70e718660`) |
| Contenedores | `agro365_mariadb_test` (3308) y `agro360_admin_mariadb_test` (3318) **activos y no utilizados**; otras sesiones usan otros contenedores |
| Aislamiento de U1 | Contenedor propio `agro_billing_u1_db` (MariaDB 10.11, 768 MB, puerto 127.0.0.1:3392) con dos bases: `agro365_test` (la que admite el guardián de `Tests\TestCase`) y `agro365_u1_concurrency` (la que admite la suite de concurrencia). Solo datos sintéticos. Las ejecuciones usaron `DB_PORT=3392`; las variables de entorno del proceso prevalecen sobre `.env.testing` |

## 2. Cambios relevantes en Clinora desde la auditoría anterior

Comprobación **estática y de lectura** (`git log` y `git diff --name-only` entre `e70e718660` y `a13b3f7b18`):

- Seis commits: SEO (redirección canónica con barra final, locale público, metadatos), oferta de prueba en el registro y embudo comercial agregado, página de seguimiento terapéutico y dos reconstrucciones de `public/build`/prerender.
- Archivos de código tocados fuera de ese ámbito: `routes/web.php` (+1 línea), `app/Console/Commands/CommercialFunnel.php`, `PrerenderLanding.php`, `SitemapController`, `SetLocale`, `config/analytics.php`, `config/seo.php`, traducciones `landing`/`auth`, `RegisterForm.tsx`, `public/.htaccess`.
- **Ninguno** pertenece a `app/Services/Billing/`, a modelos o controladores de facturación, a cobros ni a numeración. Las únicas coincidencias con «billing/invoice/factur/payment» están en `public/build/assets/*` (renombrados por hash de compilación, no cambios funcionales).

**Conclusión: el cambio de HEAD no afecta a las conclusiones de facturación.** `clinora-billing-reference-01.md` y mis informes **no requieren corrección**. Límite: la comprobación fue por nombres de archivo; no se leyó cada diff de `routes/web.php`, que cambia en una línea y por su contexto (página de seguimiento terapéutico) no es de facturación [DED].

## 3. Inventario de contratos

Completo en **CONTRATOS**, con cinco marcas (VIGENTE, VIGENTE-LIMITE, PROPUESTO, ABIERTO) que separan lo existente de lo propuesto. Resumen de cobertura:

| Área | Contratos vigentes fijados | Limitaciones documentadas sin fijar | Propuestos / abiertos |
|---|---|---|---|
| Cálculos | C1–C10 | C11 (`float`), C12 (cinco puntos de cálculo) | C13, C14 |
| Numeración y series | N1–N10 | N11 (rectificativas, interbloqueo) | N12, N13 |
| Emisión y estados | E1–E7 | E8 (`sent→draft`) | E9, E10 |
| Rectificativas | R1–R7 | R8 | R9 |
| Cobros | P1–P3 | P4 | P5 |
| Autorización | A1–A3 | A4 (brechas del Viticultor/Bodega/API/Admin) | A5 |
| Snapshots | S1 | S2 (PDF con datos vivos) | S3, S4 |
| Existencias y transacciones | X1–X4 | X5 | X6 |

**Criterio:** no se ha fijado como contrato ningún comportamiento dudoso. Las limitaciones aparecen documentadas, **sin prueba que las bloquee**, para que corregirlas no obligue a reescribir tests.

## 4. Pruebas existentes reutilizables

Se ejecutaron 488 pruebas de facturación existentes **sin modificar ninguna** (§6). Las reutilizables como contrato son:

| Prueba | Contrato que sostiene |
|---|---|
| `InvoiceServiceTest` (8) | Cadenas de línea IVA e IRPF con números redondos |
| `InvoiceNumberingTest` (24), `InvoicingSettingTest` | Contadores, formato, previsualización, reinicio anual, guardas de cancelación |
| `BillingSnapshotTest` (6) | Snapshot del receptor al emitir |
| `InvoiceStatusTransitionStockTest`, `InvoiceItemStockManagementTest`, `InvoiceStockLockTest`, `HarvestSaleDeliveryStockTest`, `InventoryIntegrityTest` | Reserva, venta, liberación y bloqueo del libro de existencias |
| `ProducerInvoiceAuthorizationTest` (28), `ProducerInvoiceIntegrityTest` (10), `InvoiceOwnershipTest`, `OwnershipValidationTest` | Aislamiento del Productor, Viticultor y Bodega |
| `Concurrency/InventoryRaceTest` (27 escenarios) | Orden de bloqueo y carreras del libro de existencias |
| `Feature/Viticulturist/Invoices/InvoiceCalculationsTest` (13), `Winery/Billing/*` | Cálculos por flujo |

**No reutilizables como contrato** (los seis fallos de §6) hasta aclarar si fallan la prueba o el código.

## 5. Cobertura adicional incorporada

Todo en `tests/`, ningún cambio en `app/`. Formateado con Pint.

| Archivo | Contenido | Resultado |
|---|---|---|
| `tests/Unit/Services/InvoiceEconomicContractTest.php` | 14 pruebas, 202 aserciones. Precisión agrícola (cantidad en milésimas, precio en diezmilésimas), descuento→impuesto con intermedios sub-céntimo, medio céntimo en ambos signos, partidas grandes, retención IRPF, cabecera = suma de líneas redondeadas (casos fijos y 50 conjuntos pseudoaleatorios deterministas con semilla), línea negada = imagen de la positiva, importes en céntimos enteros | OK |
| `tests/Feature/Billing/IssuanceRectificationPaymentContractTest.php` | 13 pruebas, 43 aserciones, sobre el listado del Viticultor. Emisión (número, fecha, importes intactos, entrega intacta, doble emisión = un número, validación, factura ajena); rectificación (importes y líneas negados, original intacto, una sola vez, borrador y rectificativa no rectificables, ajena, serie `R-` que no consume el contador); cobro (fecha de pago, cancelada, ajena) | OK |
| `tests/Concurrency/NumberingRaceTest.php` + `numbering_worker.php` | 5 pruebas con **dos procesos PHP reales**: contador de `invoicing_settings`, secuencia `users.harvest_sale_seq`, `UNIQUE(user_id, invoice_number)`, rectificación simultánea de facturas distintas y de la misma factura. Bloqueo por barrera como en `InventoryRaceTest`; guardas que rechazan bases sin sufijo `_concurrency` | OK |

Los valores esperados del cálculo se obtuvieron **con aritmética decimal exacta independiente de PHP** antes de escribir las pruebas y reproducen E1 (44,77) y E2 (565,18) de ARQ §6.3. **No se hizo la comprobación rojo→verde** de cada prueba (no se puede alterar `app/`), por lo que las pruebas negativas (acceso ajeno) solo son informativas junto a la positiva que ejercita el mismo camino [limitación].

## 6. Resultados de las comprobaciones

| Comprobación | Resultado [EJEC] |
|---|---|
| Línea base de facturación existente (488 pruebas: modelos, servicios, numeración, snapshot, estados, stock, Viticultor, Productor, Bodega, API, VeriFactu) | 488 tests, 1496 aserciones, **1 error y 5 fallos**, los mismos al repetir (§CONTRATOS 10) |
| Pruebas nuevas unitarias + de funcionalidad | 27 tests, 245 aserciones, OK |
| Banco de numeración (dos procesos reales) | OK, 5 pruebas (se repitió tras formatear) |
| Suite de concurrencia completa en base desechable | 54 tests, 821 aserciones, **OK**. Resultados de pares observados: la mayoría `ok\|ok`; también `stale\|ok` (rechazo controlado de una instantánea desfasada) y un `controlled-1213` (interbloqueo traducido a mensaje público) |
| Pint sobre los 8 archivos nuevos | PASS |
| PHPStan | No ejecutado: la configuración cubre `app/` y U1 no cambia `app/` |

### Hallazgos de la ejecución

1. **Numeración de facturas y de secuencia por usuario: bien serializada** con dos procesos reales (números distintos y consecutivos, contador +2) y respaldada por la restricción única.
2. **Rectificativas simultáneas de facturas distintas del mismo usuario: una se pierde.** Observado de forma reproducible (1 de 2 creada, dos ejecuciones). El motivo registrado es un interbloqueo que la aplicación traduce a «la operación no se pudo completar porque las existencias cambiaban a la vez», aunque la factura no tiene líneas con existencias. No hay corrupción: sin duplicados ni documentos a medias, y reintentar funciona. Es un **defecto de experiencia y de numeración** en el cálculo `R-` por conteo; causa del interbloqueo **[DED]**. Se registra como limitación N11; **no se corrige** (cambiaría `app/`).
3. **La doble rectificación de la misma factura queda en una sola** (la segunda recibe «ya tiene una rectificativa asociada»): el bloqueo por factura funciona.
4. **Seis pruebas preexistentes fallan** y tres de ellas tocan reglas de negocio con consecuencias (§CONTRATOS 10): la compra de uva por API espera IVA sumado y el código deduce retención (D6); la API de Bodega deja borrar una compra pagada; y las pruebas de huella de VeriFactu no coinciden con la fórmula documentada (D4/D5).

## 7. Catálogo de componentes revisado

Contraste con el código leído en esta intervención. Los 24+6 componentes de COMP siguen siendo una **taxonomía de responsabilidades**, no 30 clases nuevas.

### 7.1 Estado real de las clases base

| Pieza | Líneas | Quién la usa en facturación |
|---|---|---|
| `Shared\AbstractIndex` (97) con `Viticulturist\` y `Winery\` | 97 / 32 / 17 | `Viticulturist\Billing\HarvestSale\Index`, `Viticulturist\Invoices\GrapePurchase\Index`, `Winery\Billing\GrapePurchase\Index`, `Winery\Billing\ProductSale\Index` |
| `Shared\AbstractCreate` (95), `AbstractEdit` (106) | 95 / 106 | **Ningún** alta o edición de factura. Todos extienden `Component` con traits `With*FormRules` |
| Listados que **no** usan la base | — | `Producer\Invoices\Index` y `Viticulturist\Invoices\Index` (`Component` + `WithPagination`), `Viticulturist\Invoices\Harvest\Index` (`WithListing`) |

`AbstractCreate::save()` valida, envuelve `performCreate()` en una transacción, avisa y redirige. Eso **no encaja** con el alta de un documento que, además de guardar, reserva existencias, asigna número y debe gestionar un rechazo concurrente con un mensaje propio. Conclusión **[REC]**: no hacer que `DocumentForm` herede de ellas; componerlo con los traits ya existentes (`WithToastNotifications`, `WithRoleAwareRedirect`, `WithOwnershipRules`) y llamar a los servicios del núcleo. `AbstractEdit` no se leyó entera (106 líneas, estructura análoga [DED]).

### 7.2 Tabla de decisiones por tipo de pieza

| Qué | Veredicto | Motivo |
|---|---|---|
| `x-agro.status-badge`, `empty-state`, `table*`, `filter-*`, `modal`, `page-header`, `pagination`, `tabs`, `search-input`, `form-actions`, `form-section`, `kpi-tile`, `card` | **Conservar y reutilizar** | Ya cubren las primitivas; COMP no crea paralelos |
| Primitivas `x-agro.billing.*` (7 de COMP) | **Ampliar solo si hay segundo consumidor.** `totals-summary`, `line-row` y `breakdown-table` están justificados (hoy cada flujo repite la tabla de líneas y totales); `status-badge` y `empty-state` específicos de facturación **probablemente innecesarios**: bastaría una variante del badge existente | Regla de reutilización real de `CLAUDE.md` §8 |
| Traits de `Concerns/` (`WithInvoiceActions`, `WithInvoiceFormRules`, `WithInvoiceHarvestItems`, `WithCorrectiveInvoice`, `WithProducerInvoiceItems`, `WithHarvestSaleFormRules`, …, ~1260 líneas) | **Absorbidos por el núcleo, no duplicados**: su lógica de dominio pasa a servicios; el trait queda como adaptador visual fino | `CLAUDE.md` §5: sin lógica de dominio en componentes |
| `DocumentList`, `DocumentFilters`, `DocumentSearch` | **Ampliar** `AbstractIndex` (filtros y búsqueda ya resueltos por `WithListing`), no crear otra base | Tres listados ya la usan |
| `LineEditor`, `LineSourcePicker`, `TaxSelector`, `ClientSelector`, `AddressSelector`, `SeriesSelector` | **Nuevos solo si se extraen de duplicación real.** `ClientSelector`/`AddressSelector`: ya existe `App\Livewire\Clients\*` role-aware y `WithInvoiceClientAddress` | Evita un segundo componente de clientes |
| `PaymentRegistration`, `PaymentHistory`, `PaymentPanel` | **Nuevos** | No existe nada equivalente (cobros hoy = `markPaid`); dependen de D12 |
| `ConfirmationModal` | **Probablemente innecesario**: `x-agro.modal` existe | |
| `DocumentView`, `PdfPreview` | **Nuevos tras U8**; `Viticulturist\Invoices\Show` es la única vista de detalle hoy | |
| `DocumentActions` | **Nuevo**, unifica `openEmitirModal`, `confirmCorrective`, `markPaid` repetidos en tres componentes | Es la duplicación real más clara |

### 7.3 Responsabilidades duplicadas (verificadas en código)

1. **Emisión:** `openEmitirModal`/`confirmEmitir` en el listado del Viticultor y rutas distintas en Productor y Bodega.
2. **Rectificación:** `WithCorrectiveInvoice` (Viticultor/Productor) frente a `WithCorrectiveModal` (Bodega), con numeración y comprobaciones **distintas** [AUDIT §5.3].
3. **Cobro:** `markPaid` en `WithInvoiceActions` frente a `persistStatuses` en el Productor.
4. **Cálculo:** cinco puntos [AUDIT §6.3].
5. **Tabla de líneas y de totales:** repetida en cada vista `create`/`edit`.

### 7.4 Diferencias por rol que se conservan

Líneas admitidas por tipo de documento (cosecha, lote de vino, concepto libre), retención IRPF frente a IVA, serie, efecto sobre existencias, quién emite en la liquidación de uva (D6) y la familia de rutas (`roleRoute()`). **No se unifican permisos ni se duplican módulos por rol**.

### 7.5 Propuestas que pueden resultar innecesarias

`ConfirmationModal`, los `status-badge`/`empty-state` de facturación y un `DocumentSearch` separado. **No hay motivo para crear una base nueva de formularios.**

## 8. Riesgos pendientes

| # | Riesgo | Evidencia |
|---|---|---|
| 1 | Rectificativas concurrentes pierden una (N11); además existe una segunda implementación en Bodega con comprobación fuera de la transacción | [EJEC] / [LEC] |
| 2 | Seis pruebas rotas en `HEAD` impiden usar sus áreas como red de seguridad (VeriFactu, compra de uva por API, edición de factura mixta) | [EJEC] |
| 3 | Posible contradicción de la regla de la compra de uva (IVA sumado frente a retención deducida) | [EJEC] / D6 |
| 4 | `float` y cinco puntos de cálculo hasta U2 | [LEC] |
| 5 | Brechas de aislamiento sin cobertura: cliente/dirección ajenos del Viticultor, factura rápida de Bodega, API de Bodega, `Admin\Duplicates` | AUDIT §12.2 [DED] |
| 6 | Falta de cobertura de PDF, API de Productor y rutas históricas | AUDIT §16 |
| 7 | La API móvil y el cliente móvil **no se han leído**; cualquier cambio de contrato (D11) está sin evaluar | [NV] |
| 8 | Los ejemplos E4–E6 de ARQ, de aritmética futura, siguen calculados a mano y sin comprobar | [LEC] |
| 9 | Las pruebas nuevas **no están versionadas**; un `git clean` las borraría | Estado de Git §12 |
| 10 | Datos históricos no investigados (decisión D8, sin acceso a datos) | [NV] |

## 9. Decisiones aprobadas y abiertas

**Aprobadas por el propietario como dirección (no como implementación):** núcleo común, componentes reutilizables, adaptadores por rol, cálculo en servidor, aritmética de precisión fija sin float, numeración transaccional, snapshots, historial de cobros, reutilización del libro de existencias, evolución incremental de tablas, preservación del histórico, sin paquete compartido con Clinora, sin VeriFactu ni envío automático, validación fiscal independiente previa. Reflejado en ARQ §0.

**Siguen abiertas** (ninguna se presenta como cerrada):

| Decisión | Por qué sigue abierta | Qué la desbloquea |
|---|---|---|
| D1 | Falta elegir entre enteros con escala, decimal exacto o céntimos y el redondeo | Validación fiscal (D5) y prueba de producción de `bcmath` [NV] |
| D2 | Política de rectificación (total/parcial/sustitutiva, causa) | Confirmación funcional y fiscal; el hallazgo de §6.2 es un dato más |
| D3 | Presupuestos y albaranes | Confirmación funcional |
| D4 | Destino de `sif_*` | Establecer su finalidad y obligaciones aplicables |
| D5 | Revisión fiscal independiente | Contratar o realizar la revisión |
| D6 | Emisor y régimen de la liquidación de uva | Confirmación funcional/fiscal; coincide con un fallo de prueba existente |
| D7 | Continuidad de series | Revisión fiscal y datos históricos |
| D8 | Históricos sin snapshot | Investigación de datos reales (requiere autorización) |
| D9 | Cifrado de datos personales | Alcance de seguridad |
| D10 | Admin | Coordinación con la iniciativa de Admin |
| D11 | API y móvil | Auditoría del cliente móvil |
| D12 | Cobros | Confirmación funcional |
| D13 | Saneamiento previo S1–S6 | Autorización expresa |
| D14 | **Dirección aprobada**; esquema concreto abierto | Autorización de migraciones, tras revisar datos históricos |

## 10. Dependencias entre unidades U1–U15

Sin cambios respecto a PLAN §4, con U1 ahora **ejecutada en su parte de caracterización y concurrencia de numeración**.

```mermaid
flowchart LR
  U1["U1 ✔ pruebas, sin commit"] --> U2[U2 Motor]
  U1 --> U4[U4 Series]
  U2 --> U5[U5 Esquema aditivo]
  U4 --> U5
  U3[U3 Pertenencia y Policy] --> U7
  U5 --> U6[U6 Interfaz de inventario]
  U6 --> U7[U7 Emisión y snapshot]
  U2 --> U7
  U4 --> U7
  U7 --> U8[U8 PDF]
  U7 --> U9[U9 Rectificativas]
  U7 --> U10[U10 Cobros]
  U8 --> U12
  U9 --> U12
  U10 --> U12
  U11[U11 UI] --> U12[U12 Adopción]
  U12 --> U13[U13 Histórico]
  U13 --> U15[U15 Retirada]
  U12 --> U14[U14 Presupuestos y albaranes]
```

Nuevas precondiciones que revela U1:

- **Antes de U9 (rectificativas):** decidir si la corrección de N11 forma parte de U4 (serie propia con número asignado bajo bloqueo de la serie) en lugar de arreglarse en el flujo actual. [REC]
- **Antes de U2 (motor):** resolver o aislar los fallos de la compra de uva por API (D6): el motor no puede heredar una regla ambigua.
- **Antes de U6/U7:** el fallo preexistente `MixedInvoiceEditTest` (300 frente a 400) afecta a existencias y debe entenderse primero.
- **U3 y S1–S6** siguen coordinados con las unidades de seguridad activas; no se tocaron archivos sensibles de `bf531697`.

## 11. Primera unidad de implementación recomendada

**U1 queda cerrada solo si el propietario autoriza el commit de las pruebas.** La siguiente unidad que recomiendo es **U2 (motor económico puro)**, porque es la que menos depende de otras, está protegida por las 14 pruebas de contrato y hace que los ejemplos E1–E6 pasen a ser pruebas ejecutables. **Su inicio exige antes: D1 (modelo concreto) y D5 (criterio de redondeo)**, por lo que mientras no se resuelvan, la alternativa sin esas dependencias es **corregir N11** (rectificación concurrente) con las dos pruebas ya escritas como red, si el propietario la aprueba como parte de D13 o de U4. No inicio nada.

## 12. Estado final de Git

| Elemento | Estado |
|---|---|
| Agro360 | `staging`, HEAD `bf531697`. **Sin cambios en archivos versionados** (`git diff` vacío, índice vacío) |
| Archivos nuevos sin versionar | `tests/Unit/Services/InvoiceEconomicContractTest.php`, `tests/Feature/Billing/IssuanceRectificationPaymentContractTest.php`, `tests/Concurrency/NumberingRaceTest.php`, `tests/Concurrency/numbering_worker.php` y los documentos de `odd/tasks/` |
| Documentos modificados (dentro de `odd/`, untracked) | ARQ (§0, estado de D1 y D14), COMP y PLAN (notas al final) |
| Commit / push | **Ninguno** |
| Recursos | Contenedor `agro_billing_u1_db` (puerto 3392, 768 MB) creado por esta intervención; se detuvo al terminar (sin eliminarlo; `docker rm agro_billing_u1_db` lo borra). No se tocó ningún contenedor de otras sesiones ni el worktree de Admin |

## 13. Qué debo aprender de esta intervención

1. **Una prueba de caracterización describe, no aprueba.** Fijar hoy un comportamiento dudoso (como `sent→draft` o `payment_status` libre) lo convertiría en contrato. Por eso el inventario distingue lo vigente legítimo de lo vigente limitado.
2. **«Está bloqueado» no siempre significa «está bien»:** la rectificación concurrente no corrompe datos, pero pierde una operación y muestra un mensaje que habla de existencias. La seguridad de datos y la experiencia son dos garantías separadas.
3. **Los valores esperados deben salir de un cálculo independiente.** Calcularlos con el mismo `round()` de PHP que se prueba solo demostraría que el código se parece a sí mismo.
4. **Aislar la base de pruebas es parte de la prueba:** un contenedor propio y un nombre de base con sufijo evitan que dos sesiones se contaminen. Las variables de entorno del proceso prevalecen sobre `.env.testing`.
5. **Las pruebas rotas de la línea base son información, no ruido.** Seis fallos preexistentes revelaron una posible contradicción de reglas (IVA sumado frente a retención) que condiciona D6 y el motor.

## 14. Límites de esta intervención

- Estático salvo lo marcado [EJEC]. Las pruebas nuevas cubren principalmente el flujo del **Viticultor**; Bodega y Productor se apoyan en pruebas preexistentes.
- No se hizo rojo→verde sobre código de producción (no se podía tocar).
- No se ejecutó la suite completa de la aplicación, solo facturación, concurrencia y las pruebas nuevas.
- No se leyó el cliente móvil, `AbstractEdit` en detalle ni el contenido de PDF.
- No hay revisión fiscal: nada de este informe certifica cumplimiento legal.
