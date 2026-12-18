# AGRO-BILLING-GAP-ANALYSIS-01 — Comparación con Clinora, arquitectura objetivo preliminar y riesgos de migración

Rama `staging`, HEAD `bf531697`. Fecha 2026-12-18. Investigación **estática y de solo lectura**; nada se ejecutó, modificó ni commiteó. Documento hermano: `agro-billing-audit-01.md` (radiografía de Agro360, de aquí en adelante **AUDIT**; sus secciones se citan como `AUDIT §N`). Referencia: `clinora_web/docs/clinora-billing-reference-01.md` (de aquí en adelante **REF**), commit de Clinora `e70e718660`, que a su vez es una lectura estática.

Etiquetas: **[OBS]** observado en código · **[VER]** releído además por el orquestador · **[DED]** deducido · **[TEST]** existe test con ese nombre (no ejecutado) · **[DOC]** documentado · **[HIP]** hipótesis · **[NV]** no verificable · **[REC]** recomendación arquitectónica. Las conclusiones arquitectónicas son [REC], no garantías experimentales.

## 1. Resumen ejecutivo

1. **La referencia es útil pero no es el modelo a copiar.** Clinora tiene, por defecto, un sistema auxiliar de cobros y justificantes (`BILLING_MODE=auxiliary`, `config/billing.php:44` [VER por contraste]) y solo en modo `sif` actúa como emisor. Lo reutilizable es su **diseño** de cálculo, numeración, rectificativa y estados, no su código ni su producto. El propio REF recomienda reimplementar (REF §23, §27).
2. **Agro360 ya supera a Clinora en cuatro áreas que no deben perderse:** libro de existencias con bloqueo global y pruebas de carrera reales (AUDIT §11), snapshot del receptor (`billing_*`) frente a ninguno en Clinora, cálculo 100 % de servidor sin réplica en cliente (AUDIT §6.3), y aislamiento por propietario reforzado en PRODUCER-INVOICE-AUTH-01. [OBS/TEST]
3. **Clinora supera a Agro360 en seis áreas:** series con emisor XOR y UNIQUE por serie; cálculo en céntimos enteros con una fuente conceptual; rectificativa con bloqueo y más separación; estados con matriz explícita (`STATUS_TRANSITIONS`); recálculo íntegro en servidor con tests de que el cliente no manda totales; export a asesoría seguro. [OBS por REF y contraste]
4. **Los dos sistemas comparten los mismos tres huecos graves:** sin libro de cobros, sin snapshot del emisor ni PDF inmutable, y numeración cuya concurrencia no está probada por tests. Resolverlos es el núcleo del valor de la migración.
5. **No hay presupuestos ni albaranes como entidad en ninguno de los dos.** Hay que diseñarlos (presupuesto → albarán → factura) y es la mayor novedad funcional; el REF lo confirma como "nada que migrar" (REF §13).
6. **VeriFactu es opcional y desacoplable en Agro360** (AUDIT §15.3): la emisión no lo invoca. Pero **la ausencia de conexión no elimina obligaciones de integridad y registro**; eso requiere una revisión fiscal independiente antes de fijar la arquitectura (§12).
7. **Recomendación:** reimplementar un **módulo interno de facturación** en Agro360 (REF alternativas 2 + 3), por fases, con una **fachada de inventario** que preserve las garantías del libro de stock, portando casos de prueba de Clinora y los tests defensivos de Agro360. **No** crear paquete compartido con Clinora (§14).
8. **Antes de nada hay que decidir** (§17): modelo de dinero, política de documentos emitidos y rectificación, qué hacer con `sif_*`, alcance de tipos de documento, tratamiento fiscal agrícola, y qué se hace con los números ya asignados.

## 2. Capacidades comparadas (matriz obligatoria)

Clasificación: **CA** Conservar Agro360 · **AC** Adaptar Clinora · **CS** Combinar soluciones · **RE** Reimplementar · **DE** Descartar · **IN** Investigar · **RD** Requiere decisión del propietario. Riesgo: B bajo, M medio, A alto. Las referencias a Agro360 son de AUDIT; las de Clinora, de REF y del contraste del orquestador (§20).

| Capacidad | Agro360 actual | Clinora actual | Arquitectura objetivo propuesta | Decisión pendiente | Riesgo | Clase |
|---|---|---|---|---|---|---|
| Modelo de documento | Un `Invoice` con 5 tipos y flags (`corrective`, `gift`, `status=corrective`) (AUDIT §4.1) | `Invoice` con `type invoice\|credit_note` (REF §12) | Un modelo de documento con **tipo explícito** (presupuesto, albarán, factura, rectificativa), línea común y relaciones entre documentos | ¿Una tabla con `type` o tablas por documento? ¿Qué pasa con los 5 `invoice_type` actuales? | A | RE |
| Presupuestos | AUSENTE (AUDIT §2) | AUSENTE (REF §13) | Documento propio, convertible a albarán/factura con relación y bloqueo de doble conversión | ¿Se quieren presupuestos en esta migración? ¿vigencia, aceptación? | M | RD |
| Albaranes | Columnas de la factura (`delivery_note_*`); borrador = albarán (AUDIT §5) | AUSENTE (columnas eliminadas, REF §13) | Documento propio ligado a movimientos de existencias; factura puede agrupar albaranes | ¿Albarán como documento independiente o como fase de la factura? ¿entrega parcial y facturación posterior? | A | RD |
| Factura ordinaria | Cinco flujos (AUDIT §2) | Solo en modo `sif` (REF §1) | Un servicio de emisión único; tipos como estrategia de cálculo (IVA/retención) | ¿Se unifican `harvest_sale` y `grape_purchase` (autofacturación con retención)? | A | RE |
| Factura simplificada | AUSENTE | AUSENTE como tipo | Fuera de alcance salvo decisión | ¿Se necesita? | B | IN |
| Rectificativa | Total, solo `sent`, una por factura; serie `R-` distinta por rol; no restituye lotes de vino (AUDIT §5.3) | Documento negativo, bajo `lockForUpdate`, una por factura (REF §12) | Documento nuevo con tipo (por diferencias/por sustitución), causa estructurada, varias permitidas con tope de importe, restitución de stock mediante la fachada de inventario | ¿Rectificación parcial y sustitutiva? ¿causas? ¿serie propia por emisor? | A | CS |
| Estados | Tres ejes sin matriz formal; `sent→draft` permitido (AUDIT §5.2) | `STATUS_TRANSITIONS` constante, validación fuera de transacción (REF §7) | **Matriz explícita** de transiciones, validada **bajo `lockForUpdate`** dentro de la transacción; eje de entrega separado del documental | ¿Se mantiene el eje de entrega? ¿Se prohíbe `sent→draft`? | A | CS |
| Numeración | 5 mecanismos, huecos, carreras (AUDIT §8) | Series con emisor XOR + `lockForUpdate` + UNIQUE; sin test concurrente (REF §8) | **Serie por emisor y tipo de documento**, número asignado en la emisión bajo bloqueo, `UNIQUE(serie, número)`, **tests de concurrencia reales** | ¿Qué hacer con números `HS-`/`GP-` asignados en borrador y con `R-`? ¿reset anual por fecha de documento? | A | AC |
| Motor económico | `float`+`round`, varios motores, `subtotal` bruto/neto (AUDIT §6) | Céntimos enteros, IVA por línea, motor duplicado en TS (REF §9) | **Una clase pura de cálculo** en servidor, única fuente, sin réplica en cliente; política de redondeo explícita por línea | ¿Céntimos enteros o decimal exacto? ¿precisión de `unit_price` (4 dec.) y cantidades (3 dec.)? | A | CS |
| Impuestos | IVA por línea; IRPF como retención; sin desglose por tipo en cabecera (AUDIT §7) | IVA/IGIC por región; IRPF por factura (REF §10) | Desglose por tipo impositivo persistido; retención con campo propio (no reutilizar `tax_amount`); catálogo de causas de exención | ¿REAGP/compensación agrícola, exenciones, otros impuestos? **Revisión fiscal** | A | RD/IN |
| Descuentos | Solo por línea (porcentaje) | Solo por línea | Línea; global solo si hay requisito | ¿Descuento global o por importe? | B | CA |
| Retenciones | IRPF en `grape_purchase`/`harvest_sale` | IRPF único por factura | Campo explícito de retención y base | — | M | CS |
| Cobros | Solo `payment_status`; `partial`/`overdue` sin importe (AUDIT §10) | Sin tabla; `amount_paid` sobrescrito (REF §14) | **Libro de cobros** (`payments`): importe, fecha, método, referencia, usuario, clave de idempotencia; estado y pendiente **derivados** | ¿Métodos, reembolsos, anticipos, cobros sin documento? | A | RE |
| Vencimientos | AUSENTE (`due_date` eliminada) | `due_date`; `overdue` derivado (REF §2) | Fecha de vencimiento en el documento; mora derivada, sin escribir estado | ¿Condiciones de pago por cliente? | M | RD |
| Clientes y direcciones | `clients`/`client_addresses` compartidos; brechas de propiedad en Viticultor y Bodega (AUDIT §12.2) | `Patient`; sin cliente empresarial con NIF (REF §2) | Se **conserva** el modelo de clientes de Agro360 (con NIF empresarial); toda referencia entrante acotada al propietario | Cifrado de datos personales | M | CA |
| Snapshot del receptor | `billing_*` copiado al crear y emitir (AUDIT §4.5) | **Ausente** (REF §5) | Snapshot **completo e inmutable** del receptor (incl. NIF, forma de pago) en la emisión | — | B | CA |
| Snapshot del emisor | **Ausente**; NIF no impreso (AUDIT §4.5) | Ausente (REF §5, §15) | **Snapshot del emisor** (razón social, NIF, domicilio, identidad) al emitir | — | A | RE |
| Líneas y catálogo | Líneas con `harvest_id`/`wine_lot_id`/`concept_type`; copia de `name/sku/unit/precio/tax` | Líneas **sin** enlace al catálogo (REF §2) | Línea con referencia **opaca** al dominio agrícola + copia de descriptor e importes | ¿Qué descriptor se congela del lote/cosecha? | M | CA |
| Inventario | `UnifiedStockService`, libro con bloqueo global, tres modelos de stock (AUDIT §11) | Sin equivalente (REF §24) | **Fachada de inventario** transaccional y idempotente, fuera del núcleo de facturación (§10) | ¿Qué momento mueve stock: emisión, entrega o ambas? | A | CA |
| Entregas | `delivery_status` en la factura; `harvest_deliveries` sin vínculo | — | Entrega como documento/evento ligado a movimientos | Vínculo entrega↔factura de uva | M | RD |
| PDF | Al vuelo, sin persistir, emisor vivo (AUDIT §13) | Persistido pero **regenerado con datos vivos** y sobrescrito (REF §15) | PDF generado **una vez al emitir desde el snapshot**, almacenado con hash; reimpresión = el mismo fichero | ¿Dónde y cuánto tiempo conservar? | A | RE |
| Plantillas / identidad | Una plantilla, logo fijo, rótulos fijos de bodega | Dos plantillas (fiscal / no fiscal), logo de Clinora fijo | Plantilla por tipo de documento; identidad del emisor desde el snapshot | ¿Marca por emisor? | B | CS |
| Descarga / seguridad | `where user_id`, sin Policy ni URL firmada | URL firmada de 10 min (REF §15, §17) | Policy `view` única + URL firmada de corta duración para enlaces; sin enlace permanente | — | M | CS |
| Exportaciones | Excel `wine_sale`; SIEX/SILICIE aparte | Export a asesoría CSV con token SHA-256 y escape de fórmulas; tope 5000 en memoria (REF §2) | Export contable seguro (escape de fórmulas) sin tope en memoria (cursor/chunk); todos los tipos | ¿Formato para la asesoría? | M | AC |
| Auditoría | `InvoiceAuditLog` solo en un servicio; mutable | `HasAuditTrail` sin valores (REF §19) | Historial de estados y de cambios con valor anterior/posterior, también para procesos sin usuario; append-only | ¿Política de retención? | M | RE |
| Autorización | Scoping manual; Policy sin uso; brechas abiertas | Scoping + Policy + `exists`; lagunas listadas (REF §17) | **Una sola puerta**: Policy por documento y por referencia entrante, probada por rol | — | A | CS |
| VeriFactu | Código completo, apagado, desacoplado (AUDIT §15) | Integración AEAT completa, acoplada a 9 puntos (REF §11) | **Sin conexión**; módulo de integridad local a decidir con asesoría fiscal; `sif_*` inerte o retirado | **Revisión fiscal** (§12) | A | RD |
| Registro de eventos | Ausente | Ausente (REF §11) | Registro append-only de eventos de documento si la revisión fiscal lo exige | Alcance normativo | A | IN |
| Admin | Sin rutas; `Duplicates` reasigna facturas sin rastro | — | Admin de solo lectura sobre documentos; fusión de usuarios con política explícita y auditoría | ¿Se permite fusionar usuarios con documentos emitidos? | M | RD |
| UX | Tarjetas, filtros con chips, albarán-primero, sin a11y | Listado con pestañas, borrador/emitir con confirmación única, avisos accionables (REF §16) | Patrones: borrador vs emitir con confirmación solo al emitir, avisos accionables; sin rediseño en esta fase | Prioridad de accesibilidad | B | CS |
| Pruebas | Sólidas en stock y aislamiento; sin concurrencia de numeración, cobros, rectificativas | ~100 archivos; sin concurrencia, sin PDF, sin paridad (REF §21) | Cobertura de §15 | — | M | CS |

## 3. Qué conservar de Agro360 (no negociable en la migración) [REC]

1. **El libro de stock y su disciplina de concurrencia**: orden global de bloqueos, `StockConcurrencyException`, fail-closed, 27 escenarios reales (AUDIT §11.4).
2. **El rechazo (no omisión) de cosecha y lote ajenos** y la coherencia de línea (`harvest_id` ⇒ `concept_type='harvest'`, etc.) (AUDIT §11.4 puntos 4-5).
3. **Snapshot del receptor al crear y al emitir** (`BillingSnapshotTest`).
4. **Cálculo solo en servidor** con totales en vivo como propiedades computadas del mismo servicio.
5. **Guarda contra falsas aceptaciones de la AEAT** (`VerifactuService.php:768-780` [VER]) si algún mecanismo fiscal se mantiene.
6. **Inmutabilidad de lo emitido**: prohibición de cancelar una `sent` (obliga a rectificar) y de cancelar una entrega entregada (`InvoiceObserver.php:62-75` [VER]).
7. **RESTRICT en `sif_records` y `invoice_audit_logs`** (`2026_09_24_100001`).
8. **El patrón de clientes compartido** (`App\Livewire\Clients\*`) y los componentes `x-agro.*` del Design System.
9. **Las diferencias funcionales legítimas**: IRPF frente a IVA por sujeto, autofactura de la bodega por compra de uva, flujo de disputa de entregas (AUDIT §2.6).

## 4. Qué tomar de Clinora y qué no [REC]

### 4.1 Tomar (como diseño, reescrito y con tests)

| Patrón | Fuente (REF/contraste) | Adaptación necesaria |
|---|---|---|
| Aritmética en céntimos enteros con IVA por línea | `InvoiceService.php:1770-1862` | Pasar a una clase pura; fijar precisión de `unit_price`/`quantity` de Agro360; añadir tests de límite |
| Serie por emisor con XOR (CHECK en BD), tipo de serie y `UNIQUE(serie, número)` | `InvoiceSeries`, migraciones `2026_07_02_000002`, `2026_07_06_115151`, `2026_07_23_010000` | Emisor = usuario de rol Viticultor/Bodega/Productor; `emitNumber` debe **abrir su propia transacción** o exigirla (en Clinora no la abre, depende del llamador: `InvoiceService.php:403,502,664,844,958`) |
| Número asignado al emitir, no en borrador | REF §8 | Resuelve los huecos de `HS-`/`GP-` y de la API |
| Guardas cronológicas por serie (no futura, no anterior a la última emitida) | `InvoiceNumbering.php:441,448-452` | Decidir si Agro360 las quiere (facturas de campaña con fechas retroactivas) |
| `STATUS_TRANSITIONS` como constante | `Invoice.php:87-97` | Validar **bajo bloqueo** (en Clinora se valida fuera: `InvoiceService.php:658` frente a `:664`) |
| Rectificativa como documento nuevo en negativo bajo `lockForUpdate` del original | `InvoiceService.php:833-889` | Añadir tipo y causa, varias por factura con tope, restitución de stock |
| `replicateInvoiceBase` con lista explícita de exclusiones | REF §7 | Para duplicar documentos |
| Idempotencia por `UPDATE … WHERE status` | `StripeInvoiceSettlement` | Patrón para cobros y emisión repetida (no el código de Stripe) |
| Export a asesoría con token SHA-256 y escape de fórmulas | `AccountingExport`, `CsvExporter` | Quitar el tope en memoria |
| Dos plantillas (fiscal / no fiscal), descarga firmada | REF §15 | Con snapshot |
| Test de "el cliente no manda totales" | REF §3.5 | Replicar para API y Livewire |
| Claims con token y UPDATE condicionado para recordatorios | `OverdueReminderSchedule`, 7 tests de concurrencia | Patrón de test concurrente |

### 4.2 No trasladar (REF §18, contrastado)

| Defecto de Clinora | Relevancia en Agro360 | Qué hacer en Agro360 |
|---|---|---|
| PDF regenerado con datos vivos y sobrescrito (`GenerateInvoicePdf.php:42`, put en `~96-104`; **el REF cita 78-79, que no es exacto** [contraste]) | **Ya presente** en Agro360 (ni siquiera se persiste) | Snapshot del emisor + PDF único con hash |
| FK `CASCADE` desde paciente/profesional hacia `invoices` (la protección real es de aplicación: `ProfessionalDeletionKeepsDocumentationTest`) [contraste] | **Parcialmente presente**: `invoices.user_id` CASCADE; `invoice_items` y `invoice_stock_movements` CASCADE; solo `sif_records` y audit RESTRICT | RESTRICT y soft delete para documentos fiscales; borrar usuario con documentos emitidos debe ser imposible por esquema |
| Sin historial individual de cobros (`amount_paid` sobrescrito) | **Presente y peor** (ni importe) | Libro de cobros |
| Transiciones validadas fuera de transacción y con estado en memoria | **Presente** (Viticultor `confirmEmitir`, rectificativa Bodega) | Matriz + bloqueo |
| Cálculos duplicados (PHP, TS, otros servicios) | **Presente en variante**: varios motores PHP y hook de modelo | Un solo motor |
| `InvoiceService` de 1922 líneas | **No aplica**: el de Agro360 mide 305 [VER]; el problema es la ausencia de servicio | No concentrar; separar por responsabilidad |
| Concurrencia no demostrada experimentalmente | **Presente** (24 tests secuenciales) | Tests de dos procesos para numeración y cobros, como los de stock |
| Validación `exists` sin pertenencia (`tax_rate_id` fuera de alcance → 0 %, `items.*.id`, `appointment_id`) | **Presente** (`tax_id` → línea sin IVA, `client_address_id`, `client_id` en Viticultor/Bodega) | Rechazar, no degradar; propiedad en cada referencia |
| Dependencia de servicios externos en el ciclo fiscal (VeriFactu en 9 puntos de `InvoiceService`) | **No presente**: Agro360 lo tiene desacoplado | Mantener el desacoplamiento |
| Auditoría sin valores, solo con usuario autenticado | **Presente** (y más desigual) | Historial con valores anterior/posterior |
| Dualidad de producto (`BILLING_MODE`) en casi todo el flujo | No presente | No introducirla |

### 4.3 Matices del contraste que cambian el REF

- `emitNumber` **no abre transacción**: depende del llamador. Cualquier diseño que lo copie debe documentar y probar esa precondición.
- La garantía de carrera de la numeración es **deducida**, no demostrada: el comentario del único test dice "same guarantee that the lock provides" pero solo prueba secuencia.
- La cascada es de esquema; la protección es de aplicación. No asumir "Clinora ya lo resuelve".
- `createPartialCreditNote` (`InvoiceService.php:952`) no tiene test directo; sus importes llegan ya repartidos y se escriben sin recalcular la cuota, con una sola línea con el IVA de la primera línea del original.
- En `partially_paid` solo cabe un parcial manual y el segundo sobrescribe el primero (`InvoiceService.php:690-699`, validación `Base/InvoiceController.php:997-998`).
- Redondeo: `Math.round` (JS) y `round()` (PHP) difieren en negativos y medios exactos; sin test de paridad.
- La referencia dice que un fixed-dto 0,5 céntimo y múltiples tipos de IVA no están cubiertos por test.

## 5. Estado de las diferencias entre roles en la facturación objetivo [REC]

El objetivo no es "una factura para todos", sino un **núcleo común y variantes legítimas**:

| Variante | Qué la distingue | Qué comparte con el núcleo |
|---|---|---|
| Venta de producto/vino (Bodega, Productor) | Línea con lote de producto, IVA | Cabecera, numeración, estados, cobros, PDF, rectificativa |
| Venta de cosecha (Viticultor, Productor) | Línea con cosecha y `marketed_harvest`, retención IRPF | ídem |
| Liquidación de compra de uva (Bodega → Viticultor) | Emisor en nombre de un tercero (`viticulturist_id`), retención IRPF | ídem; define quién es "emisor" y quién "propietario" |
| Factura mixta (Productor) | Cosechas y vinos en el mismo documento | ídem |

La pregunta de diseño central es **quién es el emisor fiscal y quién el propietario del documento** en la liquidación de uva; hoy `user_id` hace de ambos y `viticulturist_id` hace de destinatario. [DED] Esto afecta al snapshot del emisor, a la serie y a la Policy.

## 6. Arquitectura objetivo preliminar [REC]

Se separan **conceptualmente** nueve responsabilidades. No se convierten automáticamente en nueve servicios ni paquetes: la separación es de contratos y pruebas, no de despliegue.

```mermaid
flowchart LR
  UI[Livewire / API] --> EM[Emisión: orquestador transaccional]
  EM --> CAL[Cálculo: clase pura]
  EM --> NUM[Numeración: serie + bloqueo]
  EM --> EST[Estados: matriz + bloqueo]
  EM --> SNAP[Snapshot emisor/receptor/líneas]
  EM --> INV[Fachada de inventario]
  EM --> AUD[Auditoría append-only]
  SNAP --> PDF[PDF único + hash]
  COB[Cobros: libro] --> EST
  AUTH[Autorización: Policy] --> UI
  INV --> STOCK[(Libro de stock actual)]
```

| Responsabilidad | Contrato mínimo | Notas |
|---|---|---|
| **Motor económico** | Entrada: líneas con cantidad, precio, descuento, tasa, tipo de retención. Salida: importes por línea, desglose por tipo, retención, total. Sin E/S | Clase pura, testable; es la única fuente; política de redondeo documentada |
| **Documentos** | Cabecera + líneas inmutables tras emitir; relaciones (corrige, convierte, agrupa) | Un modelo con tipo explícito; sin flags paralelos |
| **Numeración** | `emitir(serie, fecha) → número` bajo bloqueo con UNIQUE | Abre o exige transacción; test de dos procesos |
| **Estados** | Matriz de transiciones validada bajo `lockForUpdate` | Estados documental, de entrega y de cobro **derivado** |
| **Cobros** | `registrar(documento, importe, método, fecha, clave)`; saldo derivado | Libro append-only; idempotente por clave |
| **Snapshots** | Copia congelada de emisor, receptor, líneas e importes al emitir | Fuente de verdad del PDF y de las reimpresiones |
| **PDF** | `generar(documento emitido) → fichero + hash` una vez | Reimpresión devuelve el mismo fichero |
| **Autorización** | Policy `view/update/issue/cancel/rectify` + propiedad de cada referencia | Una sola puerta, probada por rol |
| **Auditoría** | Evento con valor anterior/posterior y actor (incluido "sistema") | Append-only; no se traga fallos en operaciones fiscales |
| **Integración con inventario** | Interfaz `reservar/confirmar/liberar/restituir` por línea con referencia opaca | Idempotente por (documento, línea, operación); misma transacción que la emisión |

### 6.1 Principios

1. La emisión es **una transacción** que asigna número, congela el snapshot, mueve (o confirma) la reserva y registra el evento; el PDF se genera después desde el snapshot y se adjunta; un fallo del PDF no revierte la emisión pero queda pendiente y reintentable. [REC]
2. Tras emitir, **ningún** campo económico ni de snapshot es editable; los hooks de modelo que recalculan (`InvoiceItem::saving`) se retiran o se bloquean para documentos emitidos (AUDIT §6.3).
3. Ningún `exists` sin propiedad. Una referencia ajena **se rechaza**, nunca se degrada (tasa a 0 %, lote omitido).
4. La API y Livewire usan los mismos casos de uso; ninguna ruta escribe `invoice_number`, `status` ni totales provenientes del cliente.

## 7. Alternativas de estructura

| Alternativa | Descripción | Ventajas | Inconvenientes | Valoración |
|---|---|---|---|---|
| 1. Adaptar código de Clinora | Copiar `InvoiceService`/`InvoiceNumbering` | Rápido | Hereda 1922 líneas, Stripe, bonos, `BillingMode`, comentarios largos (incumple CLAUDE.md), PDF mutable | Descartar |
| 2. Reimplementar con Clinora como referencia | Diseño nuevo, tests portados | Sin deuda, ajuste a roles y existencias | Más trabajo inicial | **Recomendada** |
| 3. Módulo interno acotado en Agro360 | Un directorio de dominio con contratos explícitos | Cohesión, testabilidad, un repo | Requiere diseño previo | **Recomendada con la 2** |
| 4. Paquete compartido Clinora↔Agro360 | Una fuente de verdad | Reutilización teórica | Dominios y reglas fiscales distintos, ciclos de release, dos consumidores | **No justificada** (REF §23; coincide con CLAUDE.md §2: no abstraer sin reutilización demostrada) |
| 5. Evolucionar el sistema actual in situ | Arreglar cada flujo | Menor riesgo inmediato, sin migración | Mantiene 5 sistemas; no resuelve snapshot, cobros ni numeración de forma uniforme | Válida como **etapa previa** de saneamiento (§16, fase 0), no como destino |

Alineación con CLAUDE.md: Services como patrón, sin Actions/Repositories por defecto, archivos de ≤250 líneas, sin clases base genéricas sin reutilización real. El módulo propuesto debe respetar esto; "módulo" aquí significa agrupación por dominio, no una capa nueva. [REC]

## 8. Seguridad: diferencias y obligaciones

Revisión defensiva por lectura; sin reproducciones.

| Tema | Agro360 | Clinora | Conclusión |
|---|---|---|---|
| Pertenencia de factura | `where user_id` + findOrFail | Query-scoping + Policy (autor estricto para escribir) | Equivalentes en lectura; unificar en Policy |
| Cliente y dirección | Cerrado en Productor; abierto en Viticultor y factura rápida de Bodega | `PatientOfVisibleProfessional`; `appointment_id` sin coherencia con paciente | Aplicar el patrón del Productor a todos |
| Lote/cosecha | Rechazo en Productor; **omisión** en Bodega | No aplica | Rechazo en todos; reparar históricas por separado |
| Impuesto | `tax_id` ajeno → sin IVA | `tax_rate_id` ajeno → 0 % | **Mismo defecto**; rechazar |
| Series | Sin series | Regla de serie filtra por `professional_id`; series de centro rechazadas [DED] | Diseñar emisor XOR con la regla correcta |
| `$fillable` | Incluye `status`, `payment_status`, `sif_*` | Incluye `status`, `invoice_number`, `total` | Misma exposición; cerrar con casos de uso |
| Policy | Casi sin uso; admin puede escribir | Distribuida; `show` web no usa Policy `view` | Una sola puerta |
| PDF | `where user_id`; sin URL firmada | URL firmada 10 min; **la firma es la única autorización** | URL firmada solo para enlaces; sesión + Policy para descarga interna |
| Datos personales | NIF/correo/teléfono en claro | NIF, dirección y DNI con `EncryptedCast` | Evaluar cifrado en la migración |
| Auditoría | Parcial, mutable | Sin valores; solo con usuario | Append-only con valores |
| Enlace público de pago | No existe | Firma sin caducidad, decisión documentada | No introducir sin caducidad |

**No se considera Clinora más segura por proceder de otro proyecto**: comparte `tax_rate_id` degradado, `$fillable` amplio y TOCTOU de estado. Su única ventaja real es el cifrado de datos fiscales y la URL firmada. [OBS por REF y contraste]

Hipótesis de seguridad pendientes (sin reproducir): bifurcación de la cadena SIF con envíos concurrentes; repetición de `confirmDeliveryStatus`; efecto del `$fillable` en rutas no revisadas; PDF de borrador descargable como factura. Todas [HIP] y requieren pruebas aisladas antes de cualquier corrección.

## 9. PDF y snapshots históricos

| Aspecto | Agro360 | Clinora | Objetivo |
|---|---|---|---|
| Generación | Al vuelo (`Pdf::loadView(...)->download()`) | `GenerateInvoicePdf` (job con `dispatchSync`, síncrono en la petición) | Al emitir, desde el snapshot |
| Almacenamiento | Ninguno | Disco `private`, `invoices/{emisor}/{número}.pdf`, **sobrescrito** | Fichero inmutable con hash y referencia en BD |
| Datos del emisor | Vivos, sin NIF | Vivos (relaciones cargadas) | Snapshot, con NIF |
| Datos del receptor | Snapshot `billing_*` | Vivos | Snapshot (mantener) |
| Rectificativa | Copia snapshot del original | Documento nuevo | PDF propio con referencia al original |
| Descarga | Sesión + `where user_id` | URL firmada 10 min | Policy; enlace firmado de corta duración |
| Identidad | Logo y rótulos fijos | Logo fijo | Desde el snapshot del emisor |

Trasladables de Clinora: patrón de dos plantillas (documento fiscal / justificante no fiscal) y almacenamiento por emisor. **No trasladar** la regeneración con datos vivos.

Estrategia de reimpresión de documentos **ya emitidos** antes de la migración: no tienen snapshot del emisor; hay que decidir (a) congelar a partir de ahora y marcar los antiguos como "sin snapshot", o (b) reconstruir el emisor a la fecha de emisión desde histórico inexistente, lo que **no es posible** con los datos actuales. [DED/RD]

## 10. Facturación e inventario

Agro360 es donde la facturación toca el negocio. Principios [REC]:

1. **Separar sin perder atomicidad:** el núcleo de facturación no conoce `HarvestStock`, `ContainerCurrentState` ni `ProductLot`. Habla con una interfaz `Inventario` (reservar, confirmar entrega, liberar, restituir) con **referencia opaca por línea** (`concept_type` + id). La implementación vive en el dominio agrícola y reutiliza `UnifiedStockService`, `ContainerStockService` y `ProductStockService` tal como están. La atomicidad se conserva porque la emisión y las llamadas a la fachada comparten **la misma `DB::transaction`** y el mismo orden de bloqueos que ya demuestran los tests.
2. **Una sola vía de movimiento.** Hoy hay dos (observer para cosecha, servicio para lote) con riesgo de duplicar (`InvoiceObserver.php:104-112`). La fachada debe ser la única; los observers de stock se retiran del flujo de documentos.
3. **Idempotencia** por (documento, línea, operación): la repetición de `confirmDeliveryStatus` no debe mover stock dos veces ni consumir reservas ajenas.
4. **Restitución en rectificativa para ambos tipos de línea** (hoy solo cosecha): cierra la brecha de lotes de vino (AUDIT §11.5).
5. **Rechazar, no omitir**, referencias ajenas; la migración de facturas históricas con lote ajeno es un trabajo aparte (las que ya existen siguen sin auditar).
6. **Qué evento mueve stock** es una decisión funcional: hoy reserva al crear borrador, vende al entregar, y emitir no mueve stock. Con presupuesto → albarán → factura, la entrega (albarán) debería ser el hecho generador del movimiento y la factura solo lo referencia. [RD]
7. Se preservan las 10 garantías de AUDIT §11.4; sus tests son especificaciones de aceptación (§15).

El REF no ofrece equivalente (REF §24): no se presupone que Clinora tenga solución para reservas, entregas o trazabilidad.

## 11. Cobros

Evaluación conceptual del registro individual frente a importe acumulado:

| Criterio | Importe acumulado (Clinora) / solo estado (Agro360) | Libro de movimientos |
|---|---|---|
| Parciales sucesivos | El segundo sobrescribe el primero / sin importe | Cada uno se conserva |
| Historial y auditoría | Perdido | Completo (quién, cuándo, método) |
| Reembolsos y anulaciones | `refunded` pone a 0 | Movimiento inverso con referencia |
| Idempotencia ante reintentos | Solo por estado condicionado | Clave de idempotencia por movimiento |
| Conciliación | Imposible | Posible |
| Estado y pendiente | Almacenados, pueden desincronizarse | **Derivados** del libro |
| Coste | Bajo | Una tabla y reglas de derivación |
| Migración de históricos | — | `paid` → un cobro por el total en `payment_date`; `partial` y `overdue` **no migrables** sin dato (AUDIT §10) |

[REC] Libro de cobros con: documento, importe, fecha, método (`cash, transfer, check, card, sepa, other` ya existen en `clients.payment_method`), referencia, usuario, clave de idempotencia, estado (válido/anulado). La mora se **deriva** de vencimiento y saldo; no se escribe. Decisiones: reembolsos, anticipos, cobros contra varios documentos, tolerancias.

## 12. VeriFactu y modalidades de funcionamiento

La directriz del propietario es **no incorporar conexión con VeriFactu en la arquitectura objetivo.** Este documento no la cuestiona y la separa de la cuestión fiscal:

1. **Desacoplar es barato**: la emisión actual no invoca VeriFactu (AUDIT §15.3). Lo que lo toca: columnas `invoices.sif_*`, `users.sif_cert_*`, tabla `sif_records` (RESTRICT desde `2026_09_24_100001`), `VerifactuService`/`SifRecord`, dashboard, rutas en tres roles, ability `verifaktu`, scheduler de certificados, QR/CSV en la plantilla, correo `InvoiceVerifiedMail`, bloqueo de edición por `sif_status==='aceptado'` en la API, ~15 vistas de marketing y `lang/*.json` que lo mencionan como producto. Las vistas de marketing podrían prometer algo que no se cumple [NV].
2. **Desacoplar no resuelve el cumplimiento.** Sin conexión automática siguen siendo cuestiones abiertas: integridad e inalterabilidad de los registros, conservación, trazabilidad, registro de eventos, contenido obligatorio del documento, formato de numeración, declaración responsable del productor de software, y si procede o no mantener un encadenamiento local por huella. **Esta auditoría no las determina**; requieren **revisión fiscal independiente** antes de fijar el diseño de registro y de la retirada de `sif_*`.
3. **Reutilizable sin AEAT** (REF §11 y AUDIT §15): huella SHA-256 y sus tests con vectores oficiales (si se opta por registro), builder XML, QR, esquema de `sif_records`, y la guarda anti-aceptación simulada. Carencias a no heredar: encadenamiento sin lock ni constraint (`resolveChain`), huella solo de registros `OK`, `sif_records` mutable y borrable, documentación obsoleta del propio repositorio.
4. **Tres modalidades**, claramente separadas:

| Modalidad | Qué incluye | Estado objetivo |
|---|---|---|
| Gestión auxiliar de cobros y documentación | Cobros, justificantes, export a asesoría | Cubierta por el libro de cobros y el export |
| Emisión sin conexión automática con la AEAT | Numeración, snapshot, PDF inmutable, rectificativas, auditoría | **Objetivo** |
| Conectada con VeriFactu | Envío AEAT, certificado, cadena | **Fuera de la arquitectura objetivo** por directriz |

5. **Decisiones fiscales pendientes** (§17): qué obligaciones legales aplican a la modalidad sin conexión; qué registro local es exigible; qué hacer con facturas ya registradas en `sif_records`/`invoices.sif_*`; si la retirada implica comunicación o declaración alguna. No se elimina ni modifica ningún mecanismo durante la auditoría.

## 13. Experiencia de usuario: patrones trasladables

| Patrón de Clinora | Aplicación en Agro360 | Observación |
|---|---|---|
| Borrador separado de "Guardar y emitir"; **solo emitir pide confirmación** por ser irreversible | Ya existe el modal de emisión con fecha; unificar el criterio en todos los roles | Hoy cada rol emite distinto |
| Avisos accionables (borradores pendientes, errores) con enlace al filtro | Añadir a listados | Sin rediseño ahora |
| Pestañas Todas/Anuladas/Estadísticas con filtros conservados | Valorar | Agro360 ya tiene filtros con chips |
| Total en vivo | Ya existe, y mejor (servidor) | Mantener |
| Estado vacío accionable | Ya existe (`x-agro.empty-state`) | — |
| Cobro parcial pide solo importe (defecto) | No copiar: el libro pide importe, fecha, método | — |

Particularidades que conservar: albarán-primero, factura mixta, factura regalo, factura rápida. Deuda a atender: accesibilidad (cero `aria-*`), selector de cliente sin búsqueda. **No se rediseña nada en esta fase.**

## 14. Estrategia de código compartido

Un paquete compartido Clinora↔Agro360 **no se recomienda hoy**: dos consumidores con dominios y reglas fiscales distintos (sanitaria frente a agrícola-vitivinícola), ciclos de release independientes y coste de gobierno (REF §23). La reutilización vendrá de **portar casos de prueba** y patrones, no de compartir código. Se revisará si, tras estabilizar el módulo interno, aparece un núcleo (cálculo, series) cuyo contrato sea idéntico en ambos; hasta entonces sería abstracción prematura (CLAUDE.md §2, §8).

## 15. Propuesta de cobertura de aceptación (no se escribe ni ejecuta nada)

Cada grupo indica la fuente aprovechable. Los tests de Clinora son **especificaciones**, no se copian. Los tests defensivos de Agro360 son **líneas base que no pueden empeorar**.

| Grupo | Casos | Fuente |
|---|---|---|
| Cálculo | cantidad × precio, descuento antes de impuesto, tope 100 %, IVA exento, varias líneas, IRPF, IRPF 0, **redondeo en 0,005 y negativos**, varios tipos de IVA, precisión de `unit_price` a 4 decimales, **paridad API-web**, suma de líneas = cabecera | Clinora `InvoiceServiceTest.php:140-249`; Agro360 `InvoiceServiceTest`, `InvoiceCalculationsTest` |
| Impuestos | `tax_id` ajeno rechazado; retención con campo propio; exención con causa | Defensivos nuevos; Clinora `:412,431` |
| Numeración | secuencia, reset anual por fecha de documento, serie ajena/inactiva rechazada, borrador no consume, guardas de fecha | Clinora `:265,282,301,579-655,1154-1215`; Agro360 `InvoiceNumberingTest` |
| **Concurrencia (nueva)** | dos emisiones simultáneas sin duplicado ni hueco, con la técnica de dos procesos de `InventoryRaceTest`; doble clic; API fuera de transacción; rectificativa doble | Patrón Clinora `SendOverdueInvoiceReminderCadenceTest.php:233,248` y Agro360 `InventoryRaceTest` |
| Autorización | por rol: Viticultor, Bodega, Productor y Admin (solo lectura); cliente, dirección, serie, impuesto, lote y cosecha ajenos **rechazados**; PDF ajeno | Agro360 `ProducerInvoiceAuthorizationTest` (28), `InvoiceOwnershipTest`, `OwnershipValidationTest`; Clinora `InvoiceTest.php:484,516,645,844,982,1122,1184` |
| Integridad y atomicidad | rollback íntegro si falla la reserva; emisión y stock en la misma transacción | Agro360 `ProducerInvoiceIntegrityTest`, `InvoiceStockLockTest` |
| Idempotencia | emitir dos veces, entregar dos veces, rectificar dos veces, cobrar con la misma clave | `test_25_the_same_operation_sent_twice_moves_the_stock_once`; Clinora `PaidInvoiceCannotBePaidTwiceTest.php:98,133` |
| Snapshots históricos | tras emitir, cambiar emisor, cliente, producto, tasa y verificar que PDF y datos no varían | Nuevo; ver `BillingSnapshotTest` |
| Rectificativas | importes negados, enlace, ya rectificada, no rectificar borrador ni rectificativa, **restitución de stock de cosecha y de lote**, parcial y sustitutiva si se aprueban, numeración | Clinora `InvoiceServiceTest.php:696,722,762,776,793`; `createPartialCreditNote` **sin test** en Clinora |
| Cobros | parciales acumulados, reembolso, idempotencia, saldo derivado, mora derivada | Clinora `:954,992,1012,887,930`; nuevo |
| PDF | mismo fichero al reimprimir, hash, contenido (NIF emisor, desglose), borrador marcado, descarga ajena denegada | Nuevo (en Clinora el contenido tampoco se prueba) |
| Reservas y movimientos | las 10 garantías de AUDIT §11.4 | `HarvestStockFailClosedTest`, `HarvestContainerTransferSoldStockTest`, `HarvestWeightAdjustSoldStockTest`, `InvoiceStatusTransitionStockTest`, `InventoryRaceTest` |
| Presupuestos y albaranes | conversión, bloqueo de doble conversión, entrega parcial | Nuevo (sin equivalente) |
| Compatibilidad con documentos existentes | lectura y reimpresión de emitidos históricos; numeraciones previas no reutilizadas | Nuevo |
| Seguridad transversal | mass assignment, API sin `invoice_number`/`status`/totales del cliente | Clinora "no acepta totales de cabecera"; Agro360 hoy no cumple en `Api/Winery/InvoiceController::store` |

## 16. Estrategia de migración recomendada (sin scripts) [REC]

La propuesta es **por fases, con convivencia temporal y sin recalcular lo emitido**. No se diseñan scripts ejecutables.

**Fase 0 — Saneamiento del sistema actual, sin migrar.** Cierra lo que hoy es un defecto objetivo y barato: pertenencia de cliente/dirección/lote/impuesto en Viticultor y Bodega (patrón del Productor), numeración de emisión del Viticultor bajo bloqueo, `Api/Winery` sin `invoice_number`/`status`/totales del cliente, guardia de entrega repetida, tests de concurrencia de numeración. Cada punto es una unidad aparte, con su propia autorización.

**Fase 1 — Diseño y decisiones.** Resolver §17; revisión fiscal; contrato de la fachada de inventario; esquema.

**Fase 2 — Núcleo nuevo en paralelo.** Motor de cálculo puro, series y numeración, estados, libro de cobros, snapshot y PDF, detrás de la API de un módulo interno. Activación por rol y por tipo de documento (un tipo cada vez, empezando por el de menor riesgo y mayor comprensión).

**Fase 3 — Convivencia.** Los documentos nuevos usan el núcleo; los antiguos se leen con un adaptador de solo lectura. Las series nuevas **no reutilizan** números ya asignados.

**Fase 4 — Retirada de lo viejo** solo cuando un tipo lleve un ciclo completo sin incidencias, y tras decisión sobre `sif_*`.

### 16.1 Riesgos de sustituir progresivamente

| Aspecto | Riesgo | Mitigación [REC] |
|---|---|---|
| Documentos históricos | Sin snapshot del emisor ni PDF; no reconstruibles | Marcarlos como "emitido pre-migración"; conservar y servir su PDF actual; no regenerar |
| Numeraciones | Cuatro series con formatos distintos y huecos | Continuar cada serie existente en su formato o abrir serie nueva; nunca reasignar |
| Series | `HS-`/`GP-` asignadas en borrador | Decisión: conservar lo ya asignado; a futuro numerar al emitir |
| Importes | 3 decimales almacenados, 2 calculados; `float` | **No recalcular emitidos**; la nueva representación solo aplica a documentos nuevos; fijar regla de lectura |
| Impuestos | Tasa efectiva en cabecera, sin desglose | Documentos históricos sin desglose; no inventarlo |
| Cobros | Solo estado | `paid` → un movimiento sintético marcado como "migrado"; `partial`/`overdue` sin dato: dejarlos sin saldo derivado y marcados |
| Estados | `status=paid`/`corrective` de legado | Normalizar solo en lectura |
| Rectificativas | Serie `R-` con `count+1`; sin causa | Mantener su numeración; nuevas con serie propia |
| PDFs | No persistidos | Ver arriba |
| Referencias externas | `marketed_harvests.invoice_id`, `harvest_stocks.reference_number` (texto), `corrected_invoice_id` | Conservar los ids; no renumerar |
| Existencias | Tres modelos de stock; facturas históricas con lote ajeno | Mantener el libro; reparación aparte |
| Compatibilidad temporal | Dos sistemas escribiendo | Un solo escritor por tipo de documento; flag por rol |
| Borradores | Se pueden convertir o descartar | Los borradores no tienen valor fiscal: decidir migrarlos o cerrarlos al corte |
| Admin `Duplicates` | Mueve facturas entre usuarios | Bloquear la fusión con documentos emitidos hasta definir política |
| `sif_*` | Campos y registros ya existentes | No borrar; dejar inertes hasta la revisión fiscal |

### 16.2 Información adicional necesaria

Distribución real de `invoice_type`, facturas con tipo nulo o `standard`, `partial`/`overdue`, huecos de numeración, estados `corrective`, volumen por rol y por año, cuántas facturas tienen `sif_records`, facturas con lote ajeno, uso real de `clients.balance` y de `invoice_groups`. **Requiere consultas a base de datos, fuera de alcance** de esta fase.

## 17. Decisiones pendientes

| # | Decisión | Quién | Por qué bloquea |
|---|---|---|---|
| D1 | Modelo de dinero: céntimos enteros, decimal exacto o mantener `decimal` con aritmética exacta; precisión de precio y cantidad | Propietario + técnico | Condiciona esquema, tests y compatibilidad |
| D2 | Política de documentos emitidos: inmutabilidad total, qué se puede rectificar y cómo (total, parcial, sustitutiva, causas) | Propietario + fiscal | Define estados y numeración |
| D3 | Presupuestos y albaranes: ¿entidades propias? ¿entrega parcial? ¿qué evento mueve stock? | Propietario | Define el flujo y la fachada de inventario |
| D4 | Qué hacer con `sif_*`, `sif_records`, certificados y UI de VeriFactu | Propietario + fiscal | Retirada o aislamiento |
| D5 | **Revisión fiscal independiente**: obligaciones aplicables sin conexión; registro local; REAGP/compensación; exenciones; contenido del documento; conservación | Asesoría fiscal | Cumplimiento |
| D6 | Emisor y propietario en la liquidación de uva (`grape_purchase`) | Propietario | Snapshot, serie y Policy |
| D7 | Continuidad de series y formatos existentes; numerar siempre al emitir | Propietario | Migración de numeración |
| D8 | Tratamiento de históricos sin snapshot del emisor | Propietario + fiscal | Reimpresión |
| D9 | Cifrado de datos personales (NIF, correo, teléfono) | Propietario | Seguridad / RGPD |
| D10 | Admin: solo lectura de documentos; política de fusión de usuarios | Propietario | Seguridad e integridad |
| D11 | Alcance de la API (¿escritura de facturas desde móvil?) y compatibilidad del cliente móvil | Propietario | Contrato público (alto riesgo si cambia) |
| D12 | Cobros: métodos, reembolsos, anticipos, cobro contra varios documentos | Propietario | Esquema del libro |
| D13 | Fase 0 de saneamiento: ¿se autoriza antes de la migración? | Propietario | Orden de trabajo |

## 18. Riesgos de la migración (resumen)

1. **Alto — pérdida de garantías de stock** si la fachada no reutiliza la disciplina de bloqueo y no hay tests de dos procesos que la protejan.
2. **Alto — recalcular o reinterpretar importes emitidos** al cambiar la representación monetaria.
3. **Alto — duplicidad o reutilización de números** en la convivencia de series.
4. **Alto — retirada de VeriFactu sin revisión fiscal.**
5. **Medio-alto — brechas de propiedad** copiadas al código nuevo por reutilizar traits existentes.
6. **Medio — contrato de API móvil** (la API de Bodega/Viticultor/Productor se consume desde la app).
7. **Medio — dos sistemas escribiendo** el mismo tipo de documento.
8. **Medio — volumen de trabajo de pruebas nuevas**, en particular concurrencia.
9. **Medio — documentación obsoleta** del propio repositorio (declaración VeriFactu, `docs/facturacion.md` de Clinora) tomada como especificación.

## 19. Plan de verificación posterior

Antes de cualquier implementación: (1) un lector independiente contrasta las referencias [DED]/[HIP] de AUDIT; (2) consultas de solo lectura a una copia de datos, autorizadas, para §16.2; (3) reproducción aislada de las hipótesis de carrera (emisión del Viticultor, rectificativa de Bodega, entrega repetida) como tests de caracterización, en sus propias unidades; (4) revisión fiscal D5.

## 20. Verificación de esta investigación

- **Observado en código y releído por el orquestador:** `Duplicates.php:36`; guardas de `InvoiceObserver.php:62-75`; rama `sent→draft` (`:195-200`); hook `InvoiceItem::saving`; `Index::confirmEmitir` fuera de transacción; `nextCorrectiveNumber` con `count()+1`; guarda anti-aceptación simulada y ausencia de `resources/wsdl`; tamaños de archivos de Agro360.
- **Contrastado en Clinora por una lectura independiente** (commit `e70e718660`): `BILLING_MODE` por defecto `auxiliary`; `emitNumber` lanza fuera de `sif` y no abre transacción; `lockForUpdate` + UNIQUE; numeración sin test concurrente; PDF sin snapshot y sobrescrito; `STATUS_TRANSITIONS` y validación fuera de transacción; motor en céntimos; `tax_rate_id` ajeno a 0 %; CASCADE de esquema con guarda de aplicación; sin tabla de cobros y `amount_paid` sobrescrito; rectificativa única; tamaños `InvoiceService` 1922, `Base/InvoiceController` 1202, `Invoice` 877. Correcciones al REF: línea del PDF `~96-104`, `emitNumber` sin transacción, `createPartialCreditNote` sin test.
- **Delegado sin releer:** inventario por rol, modelo de datos, VeriFactu/PDF/UX, seguridad y tests, ciclo y numeración de Agro360. Mantienen sus etiquetas y deben contrastarse antes de decisiones críticas.
- **Revisión independiente adicional:** no solicitada. El mecanismo nativo de revisión opera sobre candidatos de código con diff, no sobre informes; no se simula. Se recomienda un segundo lector humano o de sesión aparte para §2 y §16.
- **Alcance respetado:** ningún archivo de código, test, configuración ni migración de ninguno de los dos repositorios fue modificado; sin consultas a BD, sin ejecución de tests, sin commit, sin push. Los dos únicos archivos nuevos son estos informes en `odd/tasks/`.

## 21. Qué debo aprender de esta investigación

1. **Reutilizar es copiar el diseño, no el código.** El valor de Clinora está en sus decisiones (céntimos, número al emitir, rectificativa como documento nuevo), y en sus tests como especificación; su código arrastra un dominio y una deuda que no son los de Agro360.
2. **Compara también lo que el otro sistema no hace.** Clinora no tiene inventario ni reservas ni trazabilidad; Agro360 sí, y es lo más valioso que hay que proteger.
3. **Los defectos se heredan por omisión.** Clinora y Agro360 comparten el mismo trío (sin libro de cobros, sin snapshot del emisor, concurrencia de numeración sin probar) y el mismo patrón "existe ≠ es mío". Si no se diseña explícitamente contra ellos, el sistema nuevo los repetirá.
4. **Un informe estático no es una garantía.** Hasta el informe de referencia tenía una línea mal citada y omitía que `emitNumber` no abre transacción. Toda decisión crítica debe contrastarse con el código y, cuando se trate de concurrencia, con una prueba real.
5. **Quitar una integración no resuelve una obligación.** Desacoplar VeriFactu es técnicamente sencillo; saber qué exige la ley sin él no lo es, y exige un especialista.
6. **Separar responsabilidades no es crear servicios.** La arquitectura objetivo separa contratos (cálculo, numeración, estados, cobros, snapshot, inventario) y pruebas, pero mantiene el módulo pequeño y dentro de las normas del proyecto (Services, ≤250 líneas, sin capas por defecto).
7. **Saneamiento antes que migración.** Varias brechas (propiedad, numeración del Viticultor, API que acepta número y estado) se pueden cerrar hoy, con riesgo bajo y pruebas pequeñas, y reducen el riesgo de la migración.
