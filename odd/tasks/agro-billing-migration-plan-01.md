# AGRO-BILLING-MIGRATION-PLAN-01 — Plan incremental de implementación y migración

Rama `staging`, HEAD `bf531697`. Fecha 2026-12-18. **Plan de diseño: no se ha implementado, ejecutado ni modificado nada.** Documentos hermanos: `agro-billing-architecture-01.md` (**ARQ**), `agro-billing-components-01.md` (**COMP**), `agro-billing-audit-01.md` (**AUDIT**), `agro-billing-gap-analysis-01.md` (**GAP**). Todas las unidades requieren **autorización expresa posterior**; este documento no autoriza ninguna.

Etiquetas: **[OBS]** observado · **[VER]** releído · **[DED]** deducido · **[NV]** no verificable · **[REC]** recomendación. Los plazos no se estiman: dependen de decisiones del propietario.

## 1. Resumen

1. **Migración por unidades pequeñas e independientes**, cada una con su commit(s), pruebas, criterio de aceptación y vía de reversión. Ninguna sustituye masivamente el sistema.
2. **Dos pistas**: una de **saneamiento** del sistema actual (cierra defectos baratos y objetivos; independiente de la arquitectura nueva) y una de **núcleo nuevo** (aditiva, detrás de interruptor por rol y tipo de documento).
3. **Orden real por dependencias**, no el orden de la lista del encargo: primero lo que **protege** (pruebas de caracterización y banco de concurrencia), luego lo **puro** (motor), luego lo **persistente** (series, esquema), luego el **flujo** (inventario, emisión, PDF, rectificativa, cobros), luego **interfaz**, luego **adopción por tipo**, y al final **retirada** de lo duplicado.
4. **Primera unidad propuesta: U1, pruebas de caracterización y banco de concurrencia de numeración.** No cambia comportamiento, no necesita decisiones de negocio y reduce el riesgo de todo lo posterior (§4).
5. **Nada se recalcula, renumera ni borra.** Los documentos emitidos conservan sus importes y números; los antiguos se leen con un adaptador de solo lectura.
6. **Hay decisiones que bloquean unidades concretas** (§3): D1 y D5 para el motor, D14 para el esquema, D2 para rectificativas, D12 para cobros, D3 para presupuestos y albaranes, D4/D5 para retirar VeriFactu, D6 para liquidación de uva, D11 para la API.

## 2. Reglas de ejecución y coordinación

| Regla | Detalle |
|---|---|
| Autorización | Cada unidad se autoriza por separado; la fase 0 (saneamiento) también (D13) |
| Una rama por unidad | Rama de funcionalidad desde `staging`; no se trabaja sobre la rama por defecto. Commits en español, Conventional Commits, sin atribución de IA, identidad verificada, sin `git add .` |
| Tamaño | Commits de unos 400 cambios autorizados como referencia, con tests y documentación al lado del comportamiento; una unidad de **riesgo alto** va en su propio commit |
| Sin push ni despliegue | Toda publicación requiere autorización explícita |
| Pruebas | Primero las específicas de la unidad; ampliar solo con motivo técnico (`CLAUDE.md` §9). Base de datos de test en Docker (`agro365_mariadb_test`, puerto 3308), **nunca en paralelo**. La suite de concurrencia, aparte y con MariaDB desechable |
| Línea base | Antes de cada unidad se anotan los fallos preexistentes (`MixedInvoiceEditTest::test_update_mixed_invoice_reverses_and_rereserves_both_stock_types`, 6 fallos de `GrowersShow`/`ToggleAccess` según memoria del proyecto, 3 de `Api/Winery`) para separarlos de errores nuevos |
| Coordinación con seguridad | Hay unidades de seguridad **activas o sin cerrar** (p. ej. líneas SEG-CAMPAÑAS, SEG-PHYTO, consentimiento de vinculaciones, auditoría histórica de existencias). Las unidades de facturación **no tocan** sus archivos sin acordarlo; las dependencias de archivo se declaran en cada unidad. Los 8 archivos de `bf531697` (`WithProducerInvoiceItems`, `Producer\Invoices\Create/Edit`, `InvoiceObserver`, `ProductStockService`, `UnifiedStockService` y dos tests) son **sensibles** |
| Admin | Se mantiene separada la iniciativa de Admin (`agro360-admin-worktree`, rama `improvement/admin-evolution`); ninguna unidad modifica rutas de `admin.php` sin coordinarlo |
| Evidencia | Una unidad se da por cerrada solo con resultados observados; los fallos se informan |
| Datos reales | Ninguna unidad consulta producción. Las consultas del §16.2 de GAP requieren autorización y copia de datos |

## 3. Decisiones previas por unidad

| Unidad | Decisiones que la bloquean |
|---|---|
| S1–S6 (saneamiento) | D13 (autorización); S4 además D11 |
| U1 caracterización | ninguna (solo autorización) |
| U2 motor | D1, D5 (criterio de redondeo) |
| U3 pertenencia y Policy | ninguna; coordinada con seguridad |
| U4 series y numeración | D7; D5 para correlación/reinicio |
| U5 esquema | D14, D1 |
| U6 inventario | D3 (momento del movimiento) |
| U7 emisión y snapshot | D2, D5, D6, D8, D14 |
| U8 PDF | D8, D5 |
| U9 rectificativas | D2, D5 |
| U10 cobros | D12 |
| U11 componentes | ninguna estructural |
| U12 adopción | D6 (uva), D5 (retención), D11 (API) |
| U13 compatibilidad histórica | D8 |
| U14 presupuestos y albaranes | D3 |
| U15 retirada | D4, D5 |

## 4. Orden de unidades y dependencias

```mermaid
flowchart LR
  S[S1-S6 Saneamiento] -.coordinar.- U3
  U1[U1 Caracterización y concurrencia] --> U2[U2 Motor económico]
  U1 --> U4[U4 Series y numeración]
  U2 --> U5[U5 Esquema aditivo]
  U4 --> U5
  U3[U3 Pertenencia y Policy] --> U7
  U5 --> U6[U6 Interfaz de inventario]
  U6 --> U7[U7 Emisión y snapshot]
  U2 --> U7
  U4 --> U7
  U7 --> U8[U8 PDF persistente]
  U7 --> U9[U9 Rectificativas]
  U7 --> U10[U10 Cobros]
  U8 --> U12
  U9 --> U12
  U10 --> U12
  U11[U11 Componentes UI] --> U12[U12 Adopción por rol y tipo]
  U12 --> U13[U13 Compatibilidad histórica]
  U13 --> U15[U15 Retirada de duplicados y VeriFactu]
  U12 --> U14[U14 Presupuestos y albaranes]
```

Por qué este orden frente al del encargo: la consolidación de contratos y pruebas va primero porque **protege todo lo demás**; el motor y la numeración son **puros o aislados** y se pueden probar sin tocar flujos; el esquema es **aditivo** y se hace cuando ya se sabe qué guardar; la fachada de inventario precede a la emisión porque la emisión la necesita; los componentes de interfaz precisan servicios estables; la retirada del código duplicado es lo último.

## 5. Pista de saneamiento (fase 0, independiente)

Cada unidad es pequeña, con pruebas de rojo/verde y su propia autorización. **Ninguna cambia importes históricos.** Se cierran defectos [OBS/HIP por lectura, sin reproducir] de AUDIT §12.2 y §8.2.

| Unidad | Objetivo | Archivos previsibles | Riesgo | Pruebas | Aceptación | Reversión |
|---|---|---|---|---|---|---|
| S1 Pertenencia de cliente y dirección en Viticultor | `client_id` y `client_address_id` ajenos se rechazan | `WithInvoiceClientAddress`, `WithInvoiceFormRules`, `WithInvoiceEditRules` | Medio (regla de validación compartida con otros consumidores: ítem 3 de riesgo) | A (ajeno/propio), L | Rojo previo → verde; consumidores directos verdes | Revertir commit |
| S2 Pertenencia en factura rápida de Bodega y rechazo de lote e impuesto ajenos | Cliente, dirección, lote, `tax_id` ajeno → error; hoy lote ajeno se omite | `WithQuickInvoiceModal`, `ProductSaleService` | Medio-alto (cambia omitir por rechazar) | A, L | Idem; **no** altera `moveForInvoice` histórico | Revertir |
| S3 Emisión del Viticultor bajo bloqueo | `confirmEmitir`/`markAsSent` re-comprueban `status` bajo `lockForUpdate` dentro de la transacción | `Viticulturist\Invoices\Index/Edit`, `InvoiceObserver::handleStatusChange` | **Alto** (concurrencia, ítem 4) | C (dos procesos), L | Un solo número para doble emisión | Revertir |
| S4 API de Bodega: `invoice_number`, `status` y totales del cliente | Rechazar o ignorar según acuerdo con la app móvil | `StoreWineSaleInvoiceRequest`, `Api/Winery/InvoiceController` | **Alto** (contrato público, D11) | A, API | Compatibilidad móvil confirmada por el propietario | Revertir |
| S5 Entrega repetida | `confirmDeliveryStatus` comprueba estado actual y es idempotente | `WithProducerInvoiceStatuses`, traits de estado | Alto (stock, concurrencia) | C, L | `test_25_…` sigue verde; nueva prueba de repetición | Revertir |
| S6 Admin: fusión de usuarios | Bloquear la fusión con facturas emitidas y registrar auditoría (D10) | `Admin\Users\Duplicates` | Medio | L, A | Sin reasignación silenciosa | Revertir |

**Coordinación**: S1–S2 tocan trazas cercanas a `bf531697` (Productor); S5 toca `WithProducerInvoiceStatuses`, que ya fue modificado por la fase B. Cada una se revisa contra `git log` de esos archivos antes de empezar. [REC]

## 6. Unidades del núcleo nuevo

Cada unidad indica: **Objetivo · Alcance · Dependencias · Archivos previsibles · Riesgo · Pruebas · Criterios de aceptación · Reversión · Compatibilidad**. Los archivos son conceptuales (ARQ §15.2) y los nombres, provisionales.

### U1 — Contratos y pruebas de caracterización *(primera unidad propuesta)*
- **Objetivo:** fijar con pruebas **el comportamiento actual** relevante y construir el **banco de concurrencia** para numeración, sin cambiar código de producción.
- **Alcance:** (a) pruebas de caracterización de los cinco puntos de cálculo (`InvoiceService`, hook `InvoiceItem::saving`, dos controladores de API, `ProductSaleService`) con los ejemplos de ARQ §6.3 y los bordes `0,005` y negativos; (b) pruebas de transiciones y de la rama `sent→draft` actual; (c) banco de dos procesos para emisión del Viticultor, Productor y Bodega, rectificativa `R-` y entrega repetida, **marcando como esperados los fallos que hoy se deducen** y sin corregirlos; (d) pruebas que documentan las brechas de pertenencia abiertas (AUDIT §12.2).
- **Dependencias:** autorización; coordinación con unidades de seguridad (solo añade archivos de test, no toca su código).
- **Archivos previsibles:** nuevos en `tests/Feature/Billing/Characterization/` y `tests/Concurrency/Billing/`; **ningún** archivo de aplicación. Los tests de caracterización existentes sin versionar de otras unidades **no se tocan**.
- **Riesgo:** bajo (solo tests). Riesgo operativo: contención de la base de test; se ejecutan **de uno en uno**.
- **Pruebas:** son la propia unidad. Los tests de carrera exigen MariaDB desechable y suite aparte, como `InventoryRaceTest` (27 escenarios).
- **Aceptación:** (1) cada hipótesis de AUDIT §8.2 y §9 queda confirmada o descartada **por ejecución** (cambia [DED] a evidencia observada); (2) los tests que documentan un defecto están marcados explícitamente como caracterización, no como especificación; (3) cero cambios en `app/`.
- **Reversión:** borrar los tests nuevos.
- **Compatibilidad:** total; no cambia el sistema.
- **Por qué primera:** convierte deducciones en hechos antes de diseñar sobre ellas, da la red de seguridad para U2–U9 y no requiere ninguna decisión del propietario salvo autorizarla. **No** se propone empezar por el motor ni por el esquema porque ambos dependen de decisiones abiertas (D1, D5, D14).

### U2 — Motor económico puro
- **Objetivo:** una clase pura de cálculo con aritmética entera (ARQ §6) y el valor monetario con signo.
- **Alcance:** línea, documento, desglose por tipo, retención como campo propio, versión del motor; límites de dominio y detección de desbordamiento; **sin cablear** a ningún flujo.
- **Dependencias:** U1, **D1**, **D5**.
- **Archivos previsibles:** `app/Services/Billing/Pricing/*`; `tests/Unit/Billing/Pricing/*`. `App\ValueObjects\Money` no se modifica (sin usos de producción [VER]).
- **Riesgo:** medio (fiscal): el criterio de redondeo debe validarse.
- **Pruebas:** U exhaustivas: E1–E6, bordes 0,005, negativos, descuento 100 %, precio 0, varios tipos de IVA, retención, límites; invariantes `Σ líneas = cabecera`; **paridad** contra el motor actual en un corpus de casos para documentar divergencias.
- **Aceptación:** divergencias frente al actual enumeradas y aceptadas por el propietario; ninguna dependencia de `bcmath`.
- **Reversión:** el motor no está cableado; eliminar archivos.
- **Compatibilidad:** total; los flujos antiguos siguen usando su cálculo.

### U3 — Pertenencia de referencias y Policy única
- **Objetivo:** reglas reutilizables de pertenencia (cliente, dirección del cliente, serie, impuesto, cosecha, lote) que **rechazan** y una `BillingDocumentPolicy` (view, update, issue, discard, rectify, registerPayment, download) con Admin de solo lectura.
- **Dependencias:** U1 (caracterización de brechas), coordinación con S1–S2.
- **Archivos previsibles:** `app/Rules/Billing/*`, `app/Policies/BillingDocumentPolicy.php`; tests de Policy por rol.
- **Riesgo:** medio-alto (seguridad, ítem 2). **Pruebas:** A por rol: Viticultor, Bodega, Productor, Admin, invitado; propio y ajeno.
- **Aceptación:** matriz rol × acción × propietario cubierta; ningún rol pierde un permiso que hoy tiene (comparar con `ReadOnlyAdminSharedWritesTest` y `ProducerInvoiceAuthorizationTest`).
- **Reversión:** la Policy se registra al adoptar; revertir el registro.
- **Compatibilidad:** `InvoicePolicy` se mantiene hasta U15.

### U4 — Series y numeración
- **Objetivo:** series por emisor y tipo, asignación al emitir bajo bloqueo con `UNIQUE(serie, número)`, exigiendo transacción.
- **Alcance:** modelo y servicio; siembra de series desde `InvoicingSetting` y contadores `users.*_seq`; sin cablear a emisión.
- **Dependencias:** U1, **D7**.
- **Archivos previsibles:** migración **aditiva** de series y del índice único en documentos; `app/Services/Billing/Numbering/*`; `app/Models/BillingSeries.php`.
- **Riesgo:** **alto** (concurrencia, datos). **Pruebas:** secuenciales **y** de dos procesos (ARQ §8.4, casos 1-7); prueba de orden de bloqueos documento → serie → stock.
- **Aceptación:** sin duplicado ni hueco en los escenarios de carrera; rollback no consume número; fallo claro si no hay transacción.
- **Reversión:** tablas nuevas sin uso; revertir migración (sin datos operativos).
- **Compatibilidad:** las numeraciones existentes siguen intactas; la siembra solo lee contadores.

### U5 — Esquema aditivo del documento
- **Objetivo:** columnas y tablas nuevas **sin retirar nada**: tipo de documento explícito, serie y número, vencimiento, causa de rectificación, estado documental, `snapshot_status`, `content_hash`, snapshots JSON; tablas de cobros, eventos y ficheros; tabla de idempotencia de inventario.
- **Dependencias:** U2, U4, **D14**, **D1**.
- **Archivos previsibles:** migraciones aditivas; modelos nuevos; `$fillable` restringido en el camino nuevo.
- **Riesgo:** **alto** (datos persistidos, ítem 1): se hace **expand-only**; ninguna migración destructiva se ejecuta automáticamente (`CLAUDE.md` §10).
- **Pruebas:** migración arriba/abajo en la base de test; FKs `RESTRICT` para fiscales (a diferencia del `CASCADE` actual hacia líneas y movimientos); tests de escritura exclusiva por casos de uso.
- **Aceptación:** esquema compatible con el código legado (nada lo rompe); sin cambios en importes existentes.
- **Reversión:** `down()` de las migraciones aditivas; al ser vacías, sin pérdida.
- **Compatibilidad:** `invoices` antiguas siguen válidas; columnas nuevas nulas.

### U6 — Interfaz de inventario
- **Objetivo:** interfaz `reserve/confirmDelivery/release/restore` con referencias opacas y la tabla de idempotencia, implementada **delegando** en `UnifiedStockService`, `ContainerStockService` y `ProductStockService` sin reescribirlos.
- **Dependencias:** U5, **D3** (momento del movimiento).
- **Archivos previsibles:** `app/Services/Billing/Inventory/*`; **no** se modifican `ContainerStockService` ni `ProductStockService` salvo lo estrictamente necesario y con las suites de stock como puerta.
- **Riesgo:** **alto** (existencias, concurrencia, ítems 1 y 4). **Pruebas:** las 10 garantías de AUDIT §11.4 como regresión (`ContainerStockConcurrencyTest`, `InvoiceStockLockTest`, `HarvestStockFailClosedTest`, `HarvestContainerTransferSoldStockTest`, `HarvestWeightAdjustSoldStockTest`, `InvoiceStatusTransitionStockTest`, `InventoryRaceTest`) + idempotencia por (línea, operación) + rechazo de referencia ajena.
- **Aceptación:** todas las suites de stock verdes; la fachada exige transacción y no abre otra; ninguna llamada nueva rompe el orden de bloqueos.
- **Reversión:** la fachada no se usa hasta U7; eliminarla.
- **Compatibilidad:** el observer y los traits actuales siguen siendo la vía de los flujos antiguos; convivencia controlada por tipo (ARQ §11.2.5).

### U7 — Emisión, snapshot y eventos
- **Objetivo:** servicio de emisión transaccional (ARQ §4.4) para **un tipo de documento**, con congelación de snapshot, evento y matriz de transiciones bajo bloqueo; detrás de interruptor por rol y tipo.
- **Dependencias:** U2, U3, U4, U5, U6; **D2, D5, D6, D8, D14**.
- **Archivos previsibles:** `app/Services/Billing/Issuance/*`, `Lifecycle/*`, `Snapshots/*`; evento `DocumentIssued`.
- **Riesgo:** **alto** (todos los ítems de alto riesgo: datos, seguridad, concurrencia). Va en su propio commit.
- **Pruebas:** U (matriz), L, A, C (doble emisión, emisión + entrega concurrentes, fallo a mitad con rollback), snapshot inmutable tras cambiar emisor/cliente/producto, idempotencia por clave.
- **Aceptación:** documentos nuevos emitidos con número único, snapshot completo y evento; ningún documento antiguo modificado; el flujo antiguo sigue funcionando con el interruptor apagado.
- **Reversión:** apagar el interruptor; los documentos ya emitidos por el núcleo **permanecen válidos** (los números no se devuelven ni se reutilizan).
- **Compatibilidad:** columnas legado (`status`, `payment_status`) siguen escritas por una capa de traducción **solo si** el código antiguo lo requiere y se prueba.

### U8 — PDF persistente
- **Objetivo:** generar el PDF **una vez** tras el commit desde el snapshot y conservarlo con SHA-256 y versión del generador.
- **Dependencias:** U7, **D8**, D5.
- **Archivos previsibles:** `app/Services/Billing/Documents/*`, listener de `DocumentIssued`, plantilla que lee el snapshot e **imprime el NIF del emisor**; un solo controlador de descarga.
- **Riesgo:** medio-alto (conservación, seguridad de descarga). **Pruebas:** mismo fichero al reimprimir, hash estable, contenido (NIF del emisor, desglose), PDF ajeno denegado, PDF pendiente y reintento, borrador marcado.
- **Aceptación:** un cambio posterior del emisor no altera el PDF emitido.
- **Reversión:** los ficheros ya generados se conservan; se vuelve al generador al vuelo para los tipos aún no adoptados.
- **Compatibilidad:** los documentos antiguos se sirven con el renderizador actual.

### U9 — Rectificativas
- **Objetivo:** servicio único de rectificación que reutiliza la emisión: importes negados del original, tope de importe, causa estructurada, restitución explícita por línea vía la fachada, serie propia.
- **Dependencias:** U7, U6, **D2, D5**.
- **Riesgo:** **alto**. **Pruebas:** importes negados exactos (E6), enlace, doble rectificativa simultánea, no rectificar borrador ni rectificativa, restitución de cosecha **y de lote de vino** (hoy solo cosecha, AUDIT §5.3), numeración, rectificativa tras entrega.
- **Aceptación:** `Σ original + rectificativas` cuadra; stock coherente.
- **Reversión:** interruptor; las rectificativas ya emitidas permanecen.
- **Compatibilidad:** las rectificativas existentes (`R-`, `FAC-`) se leen sin cambios.

### U10 — Cobros
- **Objetivo:** libro de cobros append-only, saldo y mora derivados, idempotencia por clave, reembolsos.
- **Dependencias:** U7, **D12**.
- **Riesgo:** medio-alto. **Pruebas:** parciales acumulados, reembolso con tope, anulación por movimiento inverso, idempotencia (`PaidInvoiceCannotBePaidTwiceTest` de Clinora como especificación), doble envío concurrente, derivación de estado y mora, documento no emitido sin cobros.
- **Aceptación:** el saldo no depende de ningún estado escrito.
- **Reversión:** interruptor; el libro no se borra.
- **Compatibilidad:** `paid` de legado → movimiento sintético **solo en lectura** (no se escribe en la tabla a menos que el propietario lo apruebe); `partial`/`overdue` sin migración.

### U11 — Componentes reutilizables de interfaz
- **Objetivo:** los componentes de COMP sobre servicios estables.
- **Dependencias:** U3, U7 (y U8–U10 para sus paneles).
- **Riesgo:** medio. **Pruebas:** L, A, R, E (COMP §8).
- **Aceptación:** guardarraíles existentes verdes; sin `@if(role)` en vistas nuevas.
- **Reversión:** las pantallas antiguas siguen disponibles hasta U12.
- **Compatibilidad:** rutas antiguas intactas.

### U12 — Adopción progresiva por rol y tipo
Un tipo cada vez; cada paso con interruptor, un solo escritor, canary por usuario y fecha de corte propia.

| Orden | Tipo | Rol | Razón del orden | Bloqueos |
|---|---|---|---|---|
| 12a | `wine_sale` | Bodega | Solo IVA; emisión ya con bloqueo y re-comprobación; mejor cobertura (`ProductSale` 29 tests, API 14) | D14 |
| 12b | `harvest_sale` | Viticultor | Retención IRPF; su emisión actual es la más débil (S3) | D5 |
| 12c | `grape_purchase` | Bodega | Emisor en nombre de un tercero | D6, D5 |
| 12d | `producer_sale` | Productor | Mixta; lotes y cosechas; la más compleja | todas las anteriores |
| 12e | tipo nulo/`standard` del Viticultor | Viticultor | Uso real desconocido [NV]: **investigar antes** | datos reales |

- **Aceptación por paso:** un ciclo completo (crear, emitir, entregar, cobrar, rectificar) sin incidencias en un grupo reducido; sin documentos duplicados ni números repetidos; PDF persistido.
- **Reversión por paso:** apagar interruptor; documentos ya emitidos válidos y legibles; los borradores se cierran o se convierten por decisión del propietario.
- **Compatibilidad:** las listas de cada rol muestran antiguos y nuevos con el adaptador de lectura (U13).

### U13 — Compatibilidad histórica
- **Objetivo:** adaptador de **solo lectura** que normaliza estados de legado (`sent`→emitida, `paid`/`corrective` en lectura), marca documentos `legacy_unfrozen` y sirve su PDF con el renderizador actual.
- **Dependencias:** U7, **D8**. **Riesgo:** medio (no escribe). **Pruebas:** lectura y reimpresión de emitidos históricos; las numeraciones previas no se reutilizan; ningún cambio de importes.
- **Aceptación:** `SELECT` de importes y números idéntico antes y después. **Reversión:** quitar el adaptador.

### U14 — Presupuestos y albaranes *(solo si D3 los aprueba)*
- **Objetivo:** documentos nuevos que comparten el esquema de línea, con conversión única bajo bloqueo; el albarán referencia los movimientos de existencias.
- **Dependencias:** U12 estable, **D3**. **Riesgo:** alto si cambia el momento del movimiento de stock. **Pruebas:** conversión, bloqueo de doble conversión, entrega parcial, no consumo de numeración fiscal por el presupuesto.
- **Reversión:** interruptor; los presupuestos no tienen valor fiscal.

### U15 — Retirada de duplicados y de VeriFactu
- **Objetivo:** eliminar el código duplicado ya sustituido (dos controladores de PDF, dos rectificativas, cuatro rutas de emisión, cinco cálculos, observers de stock para documentos nuevos) y, **solo tras D4/D5**, decidir el destino de `sif_*`.
- **Dependencias:** U12 completo y un periodo estable por tipo, **D4, D5**.
- **Riesgo:** alto si se toca VeriFactu sin criterio fiscal. **Regla:** se retira código **solo cuando ninguna ruta lo usa** (comprobado con las pruebas y el interruptor), nunca antes.
- **Reversión:** commits separados por elemento retirado; se pueden revertir de forma individual.
- **Compatibilidad:** `sif_records`, `invoice_audit_logs` e `invoices.sif_*` **no se eliminan** sin decisión fiscal.

## 7. Estrategia transversal

### 7.1 Interruptores y convivencia

| Elemento | Propuesta [REC] |
|---|---|
| Alcance del interruptor | Por **rol y tipo de documento**, con lista de usuarios piloto |
| Un solo escritor | Para un tipo y un usuario, escribe **el núcleo o el flujo antiguo**, nunca ambos |
| Corte de numeración | La serie nueva se siembra con el contador vigente en el momento del corte; durante el corte el tipo no admite emisión antigua |
| Borradores existentes | Se migran o se cierran por decisión del propietario; no tienen valor fiscal |
| Lectura | Listados mezclan antiguos y nuevos vía el adaptador de U13 |

### 7.2 Datos históricos

- **No recalcular** importes ni impuestos emitidos. La nueva representación solo se aplica a documentos nuevos.
- **No renumerar ni reutilizar números.** Los huecos de `HS-`/`GP-` y las numeraciones `R-` se documentan, no se rellenan.
- **No inventar datos** del emisor histórico; `legacy_unfrozen`.
- **Cobros:** `paid` → movimiento sintético solo en lectura; `partial`/`overdue` marcados sin detalle.
- **Referencias externas** (`marketed_harvests.invoice_id`, `harvest_stocks.invoice_item_id`, `corrected_invoice_id`, `sif_records.invoice_id`, `invoice_stock_movements`) se conservan porque los ids no cambian (D14 opción B).
- **Información que falta** (distribución real de `invoice_type`, huecos, `partial`/`overdue`, facturas con lote ajeno, volumen por rol y año, uso de `clients.balance` e `invoice_groups`) requiere consultas de solo lectura sobre una copia de datos, **fuera de alcance de esta fase** (GAP §16.2).

### 7.3 Compatibilidad con la API móvil

La forma externa de los endpoints no cambia sin acuerdo (D11). Cada endpoint se reencamina a los casos de uso; los campos que hoy se aceptan pero deben dejar de aceptarse (`invoice_number`, `status`, totales) se tratan con una estrategia de compatibilidad (aceptar e ignorar, o rechazar con versión) acordada con el propietario y la app. [NV: no se ha leído el cliente móvil]

### 7.4 Pruebas como contratos

Las pruebas listadas en ARQ §16.2 forman la **puerta de entrada** de cada unidad: ninguna unidad se cierra si empeora una línea base de Agro360, y los casos de Clinora se **reescriben** como especificaciones del motor, la numeración, la rectificativa y los cobros. La suite de concurrencia (dos procesos) es obligatoria para U4, U6, U7, U9 y U10.

## 8. Riesgos del plan

| # | Riesgo | Nivel | Mitigación |
|---|---|---|---|
| 1 | Decisiones abiertas retrasan unidades (D1, D5, D14) | Alto | U1 y la pista S no dependen de ellas; D5 se solicita pronto |
| 2 | Perder garantías de stock durante U6/U7 | Alto | Suites de stock como puerta; cambios mínimos en `ContainerStockService` |
| 3 | Duplicar números en el corte | Alto | Un solo escritor; siembra en el corte; `UNIQUE`; pruebas de carrera |
| 4 | La base de datos de test no representa la producción (motor, orden de bloqueos) | Medio | Suite de concurrencia con MariaDB desechable; **[NV]** comportamiento real |
| 5 | Interbloqueos nuevos por la serie | Alto | Orden único documento → serie → stock y prueba específica |
| 6 | Colisión con unidades de seguridad activas | Medio | Declarar archivos compartidos por unidad; revisar `git log` antes de empezar |
| 7 | Alcance excesivo de la pista de interfaz | Medio | U11 solo tras servicios estables; no rediseño |
| 8 | Documentación obsoleta del repositorio tomada como especificación | Medio | Contrastar con código |
| 9 | Presión por completar y tocar VeriFactu antes de D5 | Alto | U15 al final y bloqueada |
| 10 | Desviación de las normas de `CLAUDE.md` (250 líneas, sin comentarios, sin capas extra) | Bajo-medio | Revisión por unidad |

## 9. Qué no se hace en este plan

No se implementa ninguna unidad, no se crean migraciones, no se modifican tests, no se consulta base de datos alguna, no se accede a datos reales, no se crean commits, no se hace push ni despliegue, no se instalan dependencias y no se altera ningún otro worktree. La implementación posterior exige autorización por unidad.

## 10. Verificación y limitaciones

- **Releído [VER] en esta fase:** estructura de `app/` y `app/Services`, `ValueObjects/Money.php`, `InvoiceService.php`, `ContainerStockService.php` (bloqueos), `composer.json`; el resto procede de AUDIT/GAP con sus etiquetas.
- **No verificable:** estado real de los datos, comportamiento de producción, cliente móvil, `bcmath` en producción, contenido íntegro de `AbstractIndex/Create/Edit`.
- **Estimación:** no se dan plazos ni líneas de código; el tamaño real se conocerá en cada unidad.
- **Revisión independiente:** no solicitada (el mecanismo disponible revisa candidatos de código, no documentos); se recomienda un segundo lector y una validación fiscal de las unidades U2, U7, U8, U9 y U15.

## 11. Qué debo aprender de este plan

1. **Se migra primero lo que protege, no lo que luce.** Pruebas de caracterización y de concurrencia antes que el nuevo motor: convierten suposiciones en hechos.
2. **Aditivo antes que destructivo.** Un esquema nuevo que convive con el antiguo permite revertir con un interruptor; borrar o renombrar primero no.
3. **Un solo escritor por tipo.** Dos sistemas escribiendo el mismo documento es la fuente típica de duplicados y números repetidos.
4. **Cada unidad con su vía de salida.** Si no sabes cómo deshacerla, no está lista para empezar.
5. **El orden lo marcan las dependencias, no la lista de deseos.** El PDF persistente y los cobros dependen de la emisión; la retirada del código viejo, de que nada lo use.
6. **Las decisiones fiscales y funcionales no se resuelven programando.** D1, D2, D3, D5, D6 y D12 deben cerrarse antes de las unidades que dependen de ellas.

## Estado tras AGRO-BILLING-U1 (2026-12-18)

U1 se ejecutó **solo con pruebas y documentación**, sin tocar `app/`, migraciones ni servicios y sin commit. Entregó: pruebas de contrato económico (`tests/Unit/Services/InvoiceEconomicContractTest.php`), de emisión, rectificación y cobro (`tests/Feature/Billing/`) y un banco de numeración con dos procesos reales (`tests/Concurrency/NumberingRaceTest.php` + `numbering_worker.php`). Resultados y límites en `agro-billing-u1-report-01.md`; contratos en `agro-billing-u1-contracts-01.md`. **Las pruebas siguen sin commit y requieren autorización.** Las unidades U2–U15 y S1–S6 no se han iniciado ni autorizado.

## Estado tras el cierre de U1 (2026-12-18)

- Tests de U1 consolidados en un commit local (sin push). U2 NO autorizada.
- Dependencias de U2: D1 (representación; ver `agro-billing-economic-contract-01.md`), D5 (redondeo), D6 (retención vs IVA en compra de uva; ver `agro-billing-fiscal-questions-01.md`), límites de magnitud de negocio, y decisión sobre `AGRO-BILLING-RECTIFICATION-INTEGRITY-01`.

## Preparación de U2 (2026-12-18)

Diseño: `agro-billing-u2-design-01.md`. Aceptación: `agro-billing-u2-acceptance-01.md`. El motor matemático puede implementarse sin esperar a D5/D6 (diseño §11); D6 bloquea solo la adaptación de compra de uva y venta de cosecha. Pendientes del propietario: límite de cabecera y de líneas, alcance del límite de línea a todos los importes, líneas negativas en documentos ordinarios.

## Estado tras AGRO-BILLING-U2 (2026-12-18)

U2 implementó el motor económico en `app/Services/Billing/Economics/` (13 archivos, sin dependencias de Laravel) con pruebas en `tests/Unit/Services/Billing/`. No se conectó a ningún flujo, no hay interruptores ni cambios de configuración y no se tocaron modelos, servicios, migraciones ni el esquema. Detalle, evidencias y divergencias con el cálculo anterior en `agro-billing-u2-report-01.md`.

Siguiente unidad recomendada y sus dependencias: ver §18 del informe de U2. Siguen pendientes del propietario: límite de cabecera y de líneas (constantes provisionales en `BillingLimits`), alcance del límite de línea a todos los importes, líneas negativas en documentos ordinarios, confirmación del `sql_mode` de producción, y D5/D6 con el asesor fiscal para adaptar compra de uva y venta de cosecha.

## Estado tras AGRO-BILLING-U4 (2026-12-18)

U4 (encargo) conectó al adaptador común el Productor (`producer_sale`, solo cálculo) y la API móvil de venta de vino (`product_sale`, documentos planos), centralizó las validaciones de entrada y protegió los importes del motor frente a recalculos del observador. Equivale a completar 12a (`wine_sale`: web + API) y a la parte económica de 12d (`producer_sale`); emisión, numeración, PDF, cobros y rectificación de esos tipos **no** se tocaron. Commits `974a5ef4`, `cb91f20f`, `513ece89`, `f8c3bda1`, `20b2735f` y el documental. Detalle, matriz de consumidores y requisitos de activación en `agro-billing-u4-report-01.md`. Motor apagado por defecto; sin activación en datos reales. Siguen pendientes: verificación del cliente móvil, datos antiguos que el motor rechazaría, `sql_mode` de producción, D5/D6, revisión fiscal independiente. `product_sale` conmuta a la vez la venta de producto web y la API móvil.

## Estado tras AGRO-BILLING-U3 (2026-12-18)

U3 del encargo (adaptador e integración controlada) **no es la U3 de este plan** (pertenencia y Policy): corresponde a la primera integración del motor de U2 y se solapa con U12 (adopción por tipo) para los tipos `wine_sale` (venta de producto) y el tipo nulo/`standard` del Viticultor, que este plan marcaba como 12a y 12e. Quedaron en `staging`, sin push:

- `e190f251`: endurecimiento de los constructores públicos del motor (hallazgos de la revisión de U2).
- `7e009253`: versionado de los 14 documentos de facturación de `odd/tasks/`.
- `36b7a256`: adaptador `InvoiceEconomicsAdapter`, selector `BillingEngineSelector` (apagado por defecto, solo `standard_invoice` y `product_sale`), marcador `economicsPrecomputed` en `InvoiceItem`, y los cinco consumidores. Detalle, cifras y limitaciones en `agro-billing-u3-report-01.md`.

Siguen sin migrar (calculan con la fórmula antigua): Productor (`producer_sale`), compra de uva, venta de cosecha y la API móvil `Api\Winery\InvoiceController`. Requisitos antes de activar en datos reales: `sql_mode` de producción [NV], alineación de reglas de formulario con las escalas, migración de la API móvil de venta de vino, decisión sobre `tax_id` inexistente, límites y líneas negativas [ABIERTO], D5/D6 para compra de uva y venta de cosecha. Retirada del interruptor: ver §9 del informe de U3.

## U5-PREP (2026-12-18) — Compatibilidad móvil, datos históricos y numeración común

Investigación y diseño, sin cambios en `app/`, tests ni datos. Documentos: `agro-billing-mobile-compatibility-01.md`, `agro-billing-historical-compatibility-01.md`, `agro-billing-numbering-design-01.md`.

| Encargo | Plan original | Contenido | Estado |
|---|---|---|---|
| U1–U4 ejecutadas | ver `agro-billing-u4-report-01.md` §3 | caracterización, motor, adaptador, Productor, API móvil, validaciones | cerradas, motor apagado |
| U5-PREP | preparación de U4 (series) y U13 (histórico) | cliente móvil, estrategia histórica, diseño de numeración y emisión | **este documento** |
| Siguiente propuesta: **U5 numeración común** | U4 del plan (series y numeración) | caracterización, experimento del interbloqueo, `DocumentNumberAllocator`, migración de flujos | sin autorizar |
| Después | U7 emisión y snapshot; U13 compatibilidad histórica (reglas A–D) | emisión transaccional; conversión de borradores | sin autorizar |

Hallazgos que cambian el plan: el cliente móvil es compatible con el contrato actual (no requiere versionar la API); la regla de recalcular solo si cambia una entrada económica (B) debe entrar antes de activar `product_sale`; la numeración puede avanzar sin esperar al motor ni a D5/D6.

## U5-A (2026-12-18) — Numeración común, primera fase

Pruebas y documentación, sin cambios en `app/`. Informe: `agro-billing-u5a-report-01.md`. La causa del interbloqueo de la rectificativa del viticultor queda confirmada (recuento con rango tras el bloqueo de la factura) y se reproducen cuatro defectos más (doble emisión desde el listado, `markAsSent` sobre emitida, doble rectificativa de bodega, rectificativa de rectificativa). Siguiente: U5-B, tabla de series y `DocumentNumberAllocator`, empezando por `R-` y la guardia de emisión; necesita autorizar la migración aditiva.

## U5-B (2026-12-19) — Numeración común: tabla de series, serie R- y guardia de emisión

Implementado: migración aditiva `2026_12_18_100001_create_document_series_table`, `DocumentNumberAllocator`, `InvoiceEmissionGuard`, serie `R-` del Viticultor sobre el allocator, protección de emisión única (listado, edición, venta de producto), protección del número definitivo en el observer y creación única de rectificativas de Bodega (que sigue en la serie `FAC-`). Pruebas de aceptación de U5-A activadas (sin `markTestIncomplete` salvo el de borradores API, fuera de alcance). Pendiente fuera de U5-B: borradores API, serie propia de rectificativas de Bodega (D7), año del número, migrar `FAC-`/`HS-`/`GP-`, retirada de contadores. Detalle y estrategia de despliegue en `agro-billing-u5b-report-01.md`.

## Actualización tras U5-C (2026-12-19)

**Matriz de consumidores y requisitos de activación**: ver la matriz de `agro-billing-numbering-design-01.md` (sección «Actualización tras U5-C»). El Productor emite ya con la guardia común; sigue pendiente el resto de consumidores.

**Requisitos de activación del nuevo mecanismo** (sin cambios en BILLING_ENGINE_FLOWS, que permanece apagado): migración `document_series` aplicada sin datos; informe previo de solo lectura de irregularidades `R-` por emisor; decisiones D5, D6, D7 y política de series (continuidad entre años) cerradas por el propietario antes de activar series nuevas; revisión fiscal independiente; procedimiento de recuperación cuando existe un número mayor que `last_number` (el allocator se niega a avanzar). Numeración y guardia funcionan con independencia del motor económico.

**Siguiente unidad**: servicio común de emisión que reutilice motor, adaptador, validaciones, allocator, guardia y libro de existencias; unidad separada `PRODUCER-INVOICE-DELIVERY-INTEGRITY-01` para la entrega repetida.

## Actualización tras U6 (2026-12-19)

El identificador «U6» del plan original era la interfaz de inventario. La unidad ejecutada con ese nombre es el servicio común de emisión, parte de la U7 original; el inventario y el snapshot siguen pendientes.

Matriz de consumidores de emisión:

| Consumidor | Usa el servicio | Guardia | Numeración |
|---|---|---|---|
| Viticultor, listado y edición | Sí | Sí | `FAC-` |
| Productor, edición | No (siguiente candidato) | Sí | `FAC-` |
| Bodega, venta de vino | No | Sí | `FAC-` |
| API compra de uva | No | No | Conserva `GP-` |
| Fallback de `InvoiceObserver` | No | No | `FAC-` si no hay número |

Contratos documentales: emitir asigna número y fecha y captura los datos de cliente; no cobra, no entrega y no mueve existencias.

Requisitos para activar el motor económico: sin cambios respecto a U4; U6 no lo toca.

Backlog:

1. Productor y venta de vino sobre `InvoiceEmissionService`.
2. Guardia de entrega en la venta de vino (listado y modales) y en la API.
3. Liberación de la reserva de lotes al rectificar, cancelar o editar desde pantallas de Viticultor una factura `producer_sale`.
4. Sobrescritura del cobro desde una pantalla obsoleta.
5. Decidir si emitir un borrador `HS-` desde el listado debe conservar su número (hoy se sustituye por `FAC-`).
6. API que edita o borra facturas sin filtrar por tipo (visto en revisión; sin comprobar el acceso de cada rol).

## Actualización tras U6-B (2026-12-19)

Matriz de emisión: Viticultor y Productor usan `InvoiceEmissionService`; la venta de vino usa solo la guardia; la API de compra de uva y el observador siguen aparte.

Del backlog de U6 quedan resueltos los puntos 2 (en web), 3, 4 y 5 (una liquidación de uva ya no se emite desde el listado). Siguen: venta de vino sobre el servicio de emisión y API sin filtro por tipo.

Requisitos pendientes antes de desplegar o activar: auditoría de solo lectura de facturas cuya entrega no coincide con su lote; borrado de cuentas (ADMIN); D5, D6, D7; `document_series` como en U5-B. El motor sigue apagado.
