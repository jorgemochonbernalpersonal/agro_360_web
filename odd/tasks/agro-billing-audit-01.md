# AGRO-BILLING-AUDIT-01 — Radiografía de la facturación actual de Agro360

Rama `staging`, HEAD `bf531697`. Fecha 2026-12-18. Investigación **estática y de solo lectura**: no se ejecutó ningún test, migración ni consulta a base de datos, no se leyó ningún `.env` ni certificado, no se modificó código y no se hizo commit. Documento hermano: `agro-billing-gap-analysis-01.md` (comparación con Clinora, arquitectura objetivo y migración).

## 0. Cómo leer este documento

Etiquetas de evidencia, aplicadas a cada conclusión importante:

- **[OBS]** observado en código (archivo:línea).
- **[VER]** observado y además releído directamente por el orquestador al redactar (ver §22).
- **[DED]** deducido de lo observado; no probado.
- **[TEST]** existe un test con ese nombre; **no se ha ejecutado** y no se afirma que pase.
- **[DOC]** dicho en documentación del repositorio.
- **[HIP]** hipótesis pendiente de comprobar.
- **[NV]** no verificable sin ejecutar o sin base de datos.
- **[REC]** recomendación arquitectónica.

Las referencias de línea proceden de seis lecturas paralelas. Las marcadas [VER] se comprobaron dos veces; el resto debe contrastarse antes de decidir sobre ellas. Las migraciones de creación de `clients`, `client_addresses`, `invoice_groups`, `invoices` e `invoice_items` se leyeron sin numeración de línea exacta, por lo que se citan por archivo y columna.

## 1. Resumen ejecutivo

1. **Agro360 no tiene un sistema de facturación, tiene cinco.** Un único modelo `Invoice` sirve a cinco `invoice_type` (`wine_sale`, `harvest_sale`, `grape_purchase`, `producer_sale` y un legado de viticultor sin tipo) con cuatro familias de componentes Livewire y al menos cuatro rutas de emisión y numeración distintas. No existe un servicio único de emisión. [OBS]
2. **Ausentes:** presupuestos y proformas (en ningún rol); tabla de cobros; vencimientos (`due_date` se creó y se eliminó); albarán como entidad (son columnas de la factura); rectificativa parcial o con motivo estructurado; PDF persistido; snapshot del emisor. [OBS]
3. **Cobro = un estado.** `payment_status` (`unpaid|partial|paid|overdue`), `payment_type`, `payment_date` y `payment_details` en `invoices`. `partial` y `overdue` existen en el enum pero ningún flujo guarda un importe parcial ni calcula la mora. `payments` es de suscripciones PayPal y `pac_payments` de ayudas PAC: ninguna es de facturas. [OBS]
4. **Dinero en `float` + `round()`.** Columnas `decimal(12,3)` en cabecera y `decimal(10,3)`/`(10,4)` en líneas, pero todo cálculo PHP usa `float`. Hay varios motores en paralelo (servicio, hook de modelo, dos controladores API) con semántica de `subtotal` distinta (bruto vs neto). [OBS]
5. **La emisión es el punto de mayor deuda.** Productor y Bodega emiten bajo `lockForUpdate` con re-comprobación de estado; el Viticultor (`Index::confirmEmitir`) comprueba el estado **fuera** de la transacción [VER]. La rectificativa del Productor se numera con `COUNT(*)+1` [VER]; la de Bodega consume la serie general `FAC-`. [OBS]
6. **Lo mejor que tiene el sistema es el libro de existencias y su concurrencia:** orden global de bloqueos, fail-closed del libro, 27 escenarios reales de carrera (suite aparte) y las garantías de aislamiento de PRODUCER-INVOICE-AUTH-01. Esto es lo que una migración debe preservar. [OBS/TEST]
7. **Integridad histórica insuficiente:** no se guarda ningún PDF, el emisor sale de datos vivos (`users`+`profile`) y la plantilla no imprime el NIF del emisor. El receptor sí es snapshot (`billing_*`). [OBS/DED]
8. **VeriFactu existe pero no gobierna la emisión.** Ningún servicio de facturación lo llama; se dispara a mano. Está sin activar de facto: falta `resources/wsdl/SistemaFacturacion.wsdl` [VER]. Retirarlo no toca la emisión, sí columnas `sif_*`, una tabla, rutas, una ability, un scheduler y el QR del PDF. [OBS]
9. **Brechas de seguridad abiertas tras PRODUCER-INVOICE-AUTH-01** (hipótesis por lectura, sin reproducir): dirección y cliente ajenos en el formulario del Viticultor y en la factura rápida de Bodega; `tax_id` ajeno degrada la línea a sin IVA; lote ajeno omitido en silencio en Bodega; `confirmDeliveryStatus` repetible; API de Bodega acepta `invoice_number` y `status` del cliente. [OBS/HIP]
10. **Admin no tiene rutas de facturas**, pero `Admin\Users\Duplicates` reasigna facturas entre usuarios con `DB::table(...)->update(['user_id'])`, sin observers ni auditoría [VER].

## 2. Inventario por rol

Leyenda: EXISTENTE · PARCIAL · AUSENTE · NV.

### 2.1 Viticultor (`/viticulturist`)

| Capacidad | Estado | Evidencia |
|---|---|---|
| Factura legacy (IVA, líneas de cosecha) | EXISTENTE | `routes/viticulturist.php:333-357`; `Viticulturist\Invoices\{Index,Create,Edit,Show}`; `Invoices/Create.php:178-203` no fija `invoice_type` |
| Factura `harvest_sale` (retención IRPF, `HS-AAAA-0000`) | EXISTENTE | `viticulturist.php:344-351`; `Billing\HarvestSale\Create.php:110,125` |
| Liquidaciones `grape_purchase` recibidas (solo lectura) | EXISTENTE | `viticulturist.php:342`; `Invoices\GrapePurchase\Index.php:47,92,98` |
| Albarán de factura (PDF) | EXISTENTE | `viticulturist.php:350,356` |
| Entrega a bodega (`harvest_deliveries`) | EXISTENTE, sin vínculo a factura | `viticulturist.php:152-156`; `HarvestDelivery.php:12-40` no tiene `invoice_id` |
| Clientes y direcciones | EXISTENTE (componente compartido) | `viticulturist.php:325-331`; `Client.php:19-38` |
| Cobros | PARCIAL (solo estado) | `WithInvoiceStatusManagement.php:17-124`; `WithInvoiceActions.php:27` |
| Rectificativa | AUSENTE/NV en UI | `WithCorrectiveInvoice` solo se localizó en ProductSale y Producer; no se comprobó por completo |
| Presupuestos, vencimientos, productos/lotes en líneas | AUSENTE | — |
| API de escritura de facturas | AUSENTE | solo lectura `routes/api.php:769-776,805` |

### 2.2 Bodega (`/winery`)

| Capacidad | Estado | Evidencia |
|---|---|---|
| Venta de productos `wine_sale` (CRUD, emisión, rectificativa, estados, exportación, factura rápida) | EXISTENTE | `routes/winery.php:159-168`; `ProductSale\{Index,Create,Edit}` y traits `WithCorrectiveModal`, `WithEmitirModal`, `WithExportModal`, `WithQuickInvoiceModal` |
| Liquidación de vendimia `grape_purchase` (IRPF, `GP-AAAA-0000`) | EXISTENTE | `winery.php:170-176`; `GrapePurchaseService.php:18,55` |
| Albarán y albarán valorado (PDF) | EXISTENTE | `winery.php:164-165`; `Winery/InvoicePdfController.php:13,34,55` |
| Lotes de producto y existencias en líneas | EXISTENTE | `ProductSaleService.php:109` (`lockForUpdate` del lote); `ProductStockService`; `InvoiceStockMovement` |
| Numeración configurable (`FAC-`, `ALB-`) | EXISTENTE | `InvoicingSetting.php:127-163,188-193` |
| Exportación Excel | EXISTENTE (solo `wine_sale`) | `Exports/ProductSaleInvoiceExport.php:24-26` |
| Informes / estadísticas | EXISTENTE | `Winery\Financial\{Stats,Summary}`; `Api/Winery/EconomicSummaryController` |
| API de facturas (CRUD) | EXISTENTE | `routes/api.php:247-254`, liquidaciones `:287-298` |
| VeriFactu | EXISTENTE, sin activar | §15 |
| Presupuestos, vencimientos | AUSENTE | — |

### 2.3 Productor (`/producer`) — híbrido

El Productor reutiliza los grupos de Viticultor y Bodega con otro prefijo (`routes/producer.php:121-168`) y añade factura propia. [OBS]

- Factura mixta `producer_sale` (cosechas y vinos en el mismo documento): EXISTENTE. `Producer\Invoices\{Index,Create,Edit}`; `ProducerInvoiceService.php:18,68`; `UnifiedStockService` y `ContainerStockService::lockHarvests`.
- PDF y albarán mixto: EXISTENTE, reutilizan `Viticulturist\InvoicePdfController` (`producer.php:125-126`).
- Rectificativa mixta: EXISTENTE (`WithCorrectiveInvoice`).
- Compra de uva externa: EXISTENTE con `EnsureProducerBuysExternalGrape` (`producer.php:138-146`).
- Clientes duplicados por ruta (`/producer/clients` y `/producer/winery-clients`) que montan el mismo componente: no son dos entidades. [OBS]
- API: solo lectura `GET /producer/invoices` y `/summary` (`routes/api.php:836-837`). El resumen filtra `status = 'paid'` (`Api/Producer/InvoiceController.php:53-54`), valor que los flujos web no escriben. [DED] KPI de cobrado probablemente en 0.
- Módulos comerciales detrás de `require.ability:financial_stats` (`producer.php:76`). [OBS]

### 2.4 Admin

- Rutas de facturación: **AUSENTES**. [OBS] `routes/admin.php` no contiene ninguna.
- `InvoicePolicy` (`app/Policies/InvoicePolicy.php:15-41`) permite al admin ver, editar y borrar cualquier factura, pero ninguna UI lo ejerce; el único `authorize`/`can` sobre `Invoice` en Livewire es `Viticulturist\Invoices\Edit.php:95`. [OBS] El resto se aísla con `where('user_id', Auth::id())`.
- Agregados en dashboard y ficha de usuario: `Admin\Dashboard.php:109-115,197-201` suma `total_amount` incluyendo borradores y canceladas. [OBS]
- **Reasignación de facturas entre usuarios:** `app/Livewire/Admin/Users/Duplicates.php:36` hace `DB::table('invoices')->where('user_id', $deleteId)->update(['user_id' => $keepId])` [VER]. Cambia el emisor de documentos ya emitidos, no pasa por observers ni por `InvoiceAuditLog` y puede chocar con `UNIQUE(user_id, invoice_number)` y con los contadores de cada usuario. [DED] Sin test localizado.
- Impersonación (`routes/admin.php:5-7`): camino por el que un admin opera como otro usuario. [DED]

### 2.5 Matriz resumen

| Capacidad | Viticultor | Bodega | Productor | Admin |
|---|---|---|---|---|
| Facturas | legacy + harvest_sale | wine_sale + grape_purchase | mixta + las de ambos | AUSENTE |
| Albarán (como documento) | PDF de factura | PDF + valorado | PDF mixto | AUSENTE |
| Presupuestos | AUSENTE | AUSENTE | AUSENTE | AUSENTE |
| Rectificativas | AUSENTE/NV | EXISTENTE | EXISTENTE | AUSENTE |
| Cobros con importe | AUSENTE | AUSENTE | AUSENTE | AUSENTE |
| Vencimientos | AUSENTE | AUSENTE | AUSENTE | AUSENTE |
| Descuentos | línea | línea | línea | — |
| IVA / IRPF | ambos | ambos | ambos | — |
| Productos/lotes en línea | AUSENTE | EXISTENTE | EXISTENTE | — |
| Exportación | AUSENTE | Excel `wine_sale` | AUSENTE | — |

### 2.6 Duplicaciones y diferencias

- **Compartido de verdad:** `Clients\*` (rutas repetidas en cuatro archivos), `WithCorrectiveInvoice` (ProductSale y Producer), `ProductSale\*` y `GrapePurchase\*` (Bodega y Productor), `Viticulturist\InvoicePdfController` (Viticultor y Productor), `InvoiceService`. [OBS]
- **Copias o divergencias:** dos `InvoicePdfController` casi idénticos (`Winery/` y `Viticulturist/`); tres implementaciones de emisión; dos de rectificativa (`WithCorrectiveInvoice` frente a `ProductSale\Traits\WithCorrectiveModal`); legado de Viticultor (IVA) frente a `HarvestSale` (IRPF); dos APIs de solo lectura con criterios de estado propios. [OBS]
- **Diferencias justificadas:** IRPF frente a IVA según el sujeto (régimen agrario en compras de uva); `grape_purchase` emitido por la bodega en nombre del viticultor (`viticulturist_id`); `harvest_deliveries` tiene flujo de disputa propio y no es una factura. [DED]
- **No justificadas:** la API de Bodega crea `invoice_type = standard` por defecto (`Api/Winery/InvoiceController.php:80`) mientras la web filtra `wine_sale` (`ProductSale/Index.php:96`, `ProductSaleInvoiceExport.php:25`): **las facturas creadas por API no aparecen en la UI ni en el Excel**. [DED] Además acepta `invoice_type ∈ standard|corrective|receipt` (`StoreWineSaleInvoiceRequest.php:15`).

## 3. Arquitectura actual

### 3.1 Capas y middleware

| Capa | Hecho observado |
|---|---|
| Rutas web | `routes/{viticulturist,winery,producer,admin}.php`. Viticultor: `role:viticulturist,producer` (`:41`). Bodega: `role:winery,producer` (`winery.php:8-11`) con `winery.ability:product_sales` (`:159`) y `:grape_purchase_invoice` (`:170`). Productor: `role:producer` (`producer.php:40-42`) |
| API | `auth:sanctum` + `check.can_login` (`api.php:143`); prefijos `winery` (`:167`), `viticulturist` (`:597`), `producer` (`:826`), `admin` (`:855`) |
| Componentes | Livewire + Flux + `x-agro.*`; bases `AbstractIndex/Create/Edit`; traits `app/Livewire/Concerns/*Invoice*` |
| Servicios | `InvoiceService` (305 líneas [VER]: cálculo y numeración secuencial), `ProducerInvoiceService`, `ProductSaleService`, `GrapePurchaseService`, `UnifiedStockService` (130), `ProductStockService` (164), `ContainerStockService` (1435 [VER]), `VerifactuService` (875 [VER]) |
| Observers | `InvoiceObserver` (355 [VER]), `InvoiceItemObserver` (177) |
| Modelo | `Invoice` (297 [VER]) sin SoftDeletes; `InvoiceItem` con SoftDeletes y hook `saving` |
| Policies | `InvoicePolicy` casi sin uso; aislamiento por consulta |
| Jobs/colas | **ninguno** de facturación ni de VeriFactu |
| Integraciones | DomPDF, Maatwebsite Excel, correo (`InvoiceMail`), SOAP AEAT (sin WSDL) |

### 3.2 Dónde reside cada regla

- **Aritmética:** `InvoiceService::calculateVatLine/Totals` y `calculateIrpfLine/Totals` (`:53-108, 196-265`); hook `InvoiceItem::saving` (`:134-159` [VER]); `Api/Winery/InvoiceController::store` (`:67-72`) y `recalculateTotals` (`:153-174`); `Api/Winery/GrapePurchaseInvoiceController::recalculateInvoiceTotals` (`:306-325`); `ProductSaleService.php:46-50,88-92`. [OBS]
- **Estados e invariantes:** `InvoiceObserver::updating` (`:55-76` [VER]) y la UI; las rutas `withoutEvents` los saltan a propósito (`WithCorrectiveInvoice.php:102,137`). El dominio no protege por sí mismo la inmutabilidad tras `sent`: `Invoice::isEditable()` solo bloquea `cancelled` y `delivered` (`Invoice.php:208-212`). [OBS/DED]
- **Movimiento de stock:** `InvoiceObserver` (cosecha) + `ProductStockService` desde traits Livewire (lote de vino) + servicios. Dos vías, con riesgo de divergencia; el comentario de `InvoiceObserver.php:104-112` advierte que llamar a ambas duplica el movimiento. [OBS/DED]
- **Numeración:** cuatro mecanismos (§8).
- **Autorización:** `where('user_id', Auth::id())` repartido por consultas; Policy casi inactiva. [OBS]

### 3.3 Flujo UI → persistencia (Productor, el más completo)

1. Formulario Livewire (`Producer\Invoices\Create`) con totales en vivo como propiedades computadas que llaman a `InvoiceService::calculateVatTotals` (`WithProducerInvoiceItems.php:268-302`). No hay cálculo en JS/Alpine (grep sin resultados). [OBS]
2. `ProducerInvoiceService::createInvoice` (`:23-69`): una `DB::transaction` que cubre bloqueo de cosechas, código de albarán, `Invoice::create` (sin número de factura, `:47`), líneas con `InvoiceItem::withoutEvents` y reservas vía `UnifiedStockService::reserveOrSell`. Rollback íntegro si falla una reserva. [OBS/TEST `ProducerInvoiceIntegrityTest`]
3. Emitir (`markAsSent`, `WithProducerInvoiceStatuses.php:152-194`): transacción separada con `lockForUpdate` de la factura, re-comprobación de `status==='draft'`, número y `update`. El observer vuelve a copiar el snapshot `billing_*` (`InvoiceObserver.php:181-189`). El stock no se mueve al emitir. [OBS]
4. Entrega (`confirmDeliveryStatus`, `:93-131`): `withInvoiceLocked`; mueve lote con `ProductStockService::moveForInvoice('deliver')` y deja que el observer mueva la cosecha. [OBS]
5. **No existe una transacción única emitir + entregar + stock + cobro:** son tres operaciones independientes. [OBS]

### 3.4 Observaciones de diseño

- `InvoiceService` es corto (305 líneas), pero la lógica está en observers, traits y servicios por tipo. El problema no es un servicio monolítico, es la ausencia de uno. [DED]
- Comentarios internos contradictorios: `WithInvoiceStatusManagement.php:88` afirma que `delivery_status` es "informativo", mientras `InvoiceObserver::handleDeliveryStatusChange` mueve stock. El comportamiento real es el del observer. [OBS]

## 4. Modelo de datos

Esquema final reconciliado a partir de migraciones y modelos. No se consultó ninguna base de datos.

### 4.1 `invoices`

| Grupo | Columnas (final) |
|---|---|
| Relaciones | `user_id` (CASCADE), `client_id` (NULL, RESTRICT), `client_address_id` (NULL, SET NULL), `viticulturist_id` (NULL, SET NULL), `invoice_group_id` (NULL, SET NULL), `corrected_invoice_id` (NULL, `nullOnDelete`) |
| Tipo | `invoice_type string(20)` NULL **sin enum ni CHECK**; el código usa `wine_sale, harvest_sale, grape_purchase, producer_sale, standard`; ninguna migración menciona `harvest_sale` ni `producer_sale` |
| Numeración | `invoice_number` NULL, `UNIQUE(user_id, invoice_number)` (`2026_03_09_000001`); `delivery_note_code` NULL **sin UNIQUE**; `current_invoice_code`, `current_delivery_note_code`, `invoice_code_generated_at` |
| Fechas | `invoice_date` NULL, `delivery_note_date`, `payment_date`, `order_date` (default fijado en tiempo de migración, sobrescrito por el observer); `due_date` **eliminada** (`2025_12_24_000001`) |
| Snapshot receptor | `billing_address, _first_name, _last_name, _email, _phone, _company_name, _company_document, _postal_code, _city, _state, _country` |
| Importes | `subtotal, discount_amount, tax_base, tax_amount, total_amount decimal(12,3)`; `tax_rate decimal(5,2)` (tasa **efectiva**, sin desglose por tipo) |
| Estados | `status` enum `draft|sent|paid|cancelled|corrective`; `payment_status` `unpaid|partial|paid|overdue`; `payment_type` `cash|transfer|check|other`; `delivery_status` `pending|in_transit|delivered|cancelled`; `sif_status` `pendiente|enviado|aceptado|error` |
| Pago/banco | `payment_details`, `bank_name`, `bank_account_name`, `bank_account_number`, `bank_routing_number`, `bank_payment_status` |
| SIF | `sif_uuid`, `sif_hash`, `sif_sent_at`, `sif_response`, `sif_excluded`, `is_verified_aet` |
| Flags | `sent`, `viewed`, `delivery_viewed`, `payment_status_viewed`, `corrective`, `gift` |

- **Sin SoftDeletes** (`Invoice.php:28-30`). Solo se borran borradores desde la API, pero el borrado es duro. [OBS]
- Tres señales para rectificativa (`status='corrective'`, `corrective=true`, `corrected_invoice_id`); el flujo crea `status='sent'` con `corrective=true`, de modo que `corrective` del enum queda sin uso aparente. [OBS/DED]
- `$fillable` incluye `status`, `payment_status` y `sif_*` (`Invoice.php:32-92`): riesgo de asignación masiva. [OBS/DED]
- Índices duplicados entre `2025_12_22_235224` y `2026_02_15_174423`. [OBS/NV]

### 4.2 `invoice_items`

`invoice_id` (**CASCADE**, no restringido), `harvest_id`/`wine_lot_id`/`tax_id` (SET NULL), `container_id` (`nullOnDelete`, apunta a `harvest_containers`, **tabla antigua** mientras el resto de stock usa `containers`; `InvoiceItem` no declara relación `container()`), `marketed_harvest_id` (`nullOnDelete`); `concept_type` enum `harvest|service|product|other|wine`; `quantity (10,3)`, `unit string(20) default 'kg'`, `unit_price (10,4)`, `discount_percentage (5,2)`, `tax_name`, `tax_rate (5,2)`, importes `(10,3)`; estados por línea; `variations json`; SoftDeletes. [OBS]

### 4.3 Tablas de apoyo

| Tabla | Rasgos relevantes |
|---|---|
| `invoice_groups` | solo `user_id`, `name`, `description`; **no participa en numeración** |
| `invoice_audit_logs` | `invoice_id` **RESTRICT** (desde `2026_09_24_100001`), `action`, `changes json`, IP, user agent; sin hash ni encadenamiento; mutable por Eloquent |
| `sif_records` | `invoice_id` **RESTRICT**; `tipo_registro ALTA|ANULACION`, `huella char(64)`, XML petición/respuesta, `status WD|OK|ER` |
| `invoice_stock_movements` | `invoice_id` **CASCADE**; log de movimientos de lote de vino (`create|deliver|cancel`, `from_bucket/to_bucket`) |
| `invoicing_settings` | por usuario: prefijo, padding, contador, reset anual de factura y de albarán |
| `users.harvest_sale_seq`, `grape_purchase_seq`, `wine_sale_seq` | contadores de serie en `users`, sin reset anual en esquema |
| `clients` | tipo, NIF en `company_document`/`particular_document`, `default_discount`, `payment_method`, `balance decimal(20,2)` (sin lógica visible que lo mantenga), sin SoftDeletes |
| `client_addresses` | sin país ni NIF propio; sin SoftDeletes |
| `taxes` / `user_taxes` / `wine_lot_taxes` | `rate (5,2)`; **UNIQUE final de `taxes` ambiguo** entre `(code,rate,region)` y `code` por una migración con SQL específico de motor [NV] |
| `harvest_stocks` | libro con saldo completo tras cada movimiento (`available/reserved/sold/gifted/lost_qty`), `invoice_item_id` SET NULL, `reference_number` con el número de factura copiado en texto |
| `marketed_harvests` | `invoice_id` SET NULL; acoplamiento bidireccional con `invoice_items.marketed_harvest_id` |
| `harvest_deliveries` | sin vínculo a factura; importes `(10,3)`/`(12,3)`; dos casts (2 y 3 decimales) del mismo concepto |
| `wine_lots` (`ProductLot`) | tres cubos en la propia fila (`available/reserved/sold_quantity`) |
| `payments` / `pac_payments` | suscripciones PayPal / ayudas PAC; **no son cobros de factura** |

### 4.4 Diagrama entidad-relación

```mermaid
erDiagram
  users ||--o{ invoices : "user_id CASCADE"
  users ||--o{ clients : "CASCADE"
  users ||--|| invoicing_settings : "UNIQUE CASCADE"
  clients ||--o{ client_addresses : "CASCADE"
  clients ||--o{ invoices : "RESTRICT"
  client_addresses ||--o{ invoices : "SET NULL"
  invoices ||--o{ invoices : "corrected_invoice_id"
  invoices ||--o{ invoice_items : "CASCADE"
  invoices ||--o{ invoice_audit_logs : "RESTRICT"
  invoices ||--o{ sif_records : "RESTRICT"
  invoices ||--o{ invoice_stock_movements : "CASCADE"
  invoices ||--o{ marketed_harvests : "SET NULL"
  invoice_items }o--o| harvests : "SET NULL"
  invoice_items }o--o| wine_lots : "SET NULL"
  invoice_items }o--o| taxes : "SET NULL, tax_rate copiado"
  invoice_items ||--o{ harvest_stocks : "SET NULL"
  harvests ||--o{ harvest_stocks : "CASCADE"
  harvests ||--o{ harvest_deliveries : "nullOnDelete"
  wine_lots ||--o{ invoice_stock_movements : "SET NULL"
```

### 4.5 Snapshot frente a datos vivos

| Dato | Estado al emitir |
|---|---|
| Receptor (`billing_*`) | **Snapshot.** `populateBillingSnapshot` (`InvoiceObserver.php:314-354`) en `created` y de nuevo en la transición a `sent` (`:187`). Prioridad: dirección de la factura, dirección por defecto, datos del cliente. `billing_country` fijo "España". Si no hay cliente, no copia. No incluye `account_number`, `cae_number` ni forma de pago |
| Líneas | Snapshot de `name`, `description`, `sku`, `unit`, `unit_price`, `tax_name`, `tax_rate` e importes; `tax_id` solo trazabilidad |
| Totales | Columnas guardadas, no calculadas al leer |
| **Emisor** | **Vivo.** La plantilla lee `$user->name`, `$user->email`, `$profile->*` en render (`reports/invoice.blade.php:139-220`) |
| NIF del emisor | **No se imprime** (sin coincidencias de NIF/DNI del emisor; solo el del receptor, `:262,278`) [DED] |
| Logo y rótulos | `public/images/logo.png` fijo, "Firma y sello de la bodega" fijo aunque emita un viticultor (`:148-150,553`) |
| Cliente (FK viva) | `client_id` y `client_address_id` siguen vivos; el PDF usa `billing_*` pero también carga `client` y `clientAddress` [NV si cae a ellos] |

### 4.6 Qué ocurre al borrar

| Entidad | Efecto |
|---|---|
| Cliente | Bloqueado en la app si tiene facturas (`Clients/Index.php:52-65`); BD: RESTRICT. Direcciones en CASCADE |
| Dirección | `client_address_id` → NULL; snapshot se conserva |
| Lote de vino | `wine_lot_id` → NULL en líneas y movimientos |
| Cosecha | `invoice_items.harvest_id` → NULL; `harvest_stocks` y `marketed_harvests` **CASCADE** |
| Línea | SoftDelete; movimiento de stock pierde `invoice_item_id` solo con borrado físico |
| Factura (borrador) | Líneas y `invoice_stock_movements` CASCADE; `sif_records`/`invoice_audit_logs` lo bloquean (RESTRICT) |
| Usuario emisor | `invoices.user_id` CASCADE; frenado solo si hay `sif_records`/logs [DED, depende del motor] |
| Duplicados admin | reasignación directa sin auditoría (§2.4) |

La protección de las facturas emitidas es de aplicación (`status==='draft'`) más RESTRICT en los dos hijos fiscales; el esquema sigue permitiendo la cascada hacia líneas y movimientos. [OBS/DED]

## 5. Ciclo de vida documental

Un único registro `Invoice` hace de albarán, factura y rectificativa según estado. **No hay conversión entre documentos** (no existe presupuesto→albarán→factura): el borrador, con `delivery_note_code`, actúa de albarán; al emitir se asigna número y fecha. [OBS/DED]

### 5.1 Tres ejes de estado independientes

`status` (`draft`, `sent`, `cancelled` en la práctica; `paid` y `corrective` parecen legado, aunque `Api/Producer/InvoiceController.php:54` aún filtra `status='paid'`), `delivery_status` (gobierna el stock físico, `InvoiceObserver.php:152`) y `payment_status`. `InvoiceStateCoherence` (`app/Rules/InvoiceStateCoherence.php:30-58`) impone cuatro reglas de coherencia. [OBS]

### 5.2 Transiciones

| Transición | Comportamiento |
|---|---|
| Crear | Borrador con reserva de stock (`created`, `InvoiceObserver.php:23-49`) y snapshot |
| Editar | **Solo borrador**; los servicios cancelan stock, borran líneas, recalculan y recrean (ids de línea no estables). Solo `ProducerInvoiceService` escribe `InvoiceAuditLog('updated')` |
| `draft→sent` | Asigna número y fecha; copia snapshot; **no mueve stock**; sigue reservado [TEST `test_changing_draft_to_sent_keeps_stock_reserved`] |
| `sent→draft` | **Permitido por el observer**; solo revierte stock si ya estaba entregada (`:195-200` [VER]); el `invoice_number` no se limpia; no se vio guarda fiscal [DED] |
| `sent→cancelled` | Prohibido: "Debe crear una factura rectificativa" (`:64-68` [VER]) [TEST `test_sent_invoice_cannot_be_cancelled`] |
| `draft→cancelled` | Permitido, con o sin número; libera stock |
| `delivery pending→delivered` | reserved→sold (cosecha vía observer, lote vía servicio); fija `delivery_note_date` |
| `delivered→cancelled` (entrega) | Prohibido (`:70-75`); exige cancelar la factura |
| Borrado | Solo borrador; `deleting` libera stock salvo si ya `cancelled` (`:128-143`) |
| Cobro | `payment_status` libre: el formulario admite cualquier valor del enum; `markPaid` solo bloquea `cancelled`, **permite marcar pagado un borrador** [DED] |

### 5.3 Rectificativa (`WithCorrectiveInvoice.php`)

- Solo sobre `status==='sent'`, sin rectificativa previa, no sobre otra rectificativa (`:29-45,80-94`).
- Crea una factura nueva `corrective=true`, `status='sent'`, `delivery_status='cancelled'`, `payment_status='unpaid'`, importes y cantidades **negados**, copia el snapshot del original (`:115-131`), serie propia `R-AAAA-NNNN`.
- Siempre **total**; sin parcial, sin sustitutiva, sin causa estructurada (texto en `observations`, `:98-99`).
- La original no cambia de estado; el vínculo es `corrected_invoice_id`.
- Libera stock solo de líneas con `harvest_id`; **no restituye lotes de vino** (`wine_lot_id`) [OBS]. Brecha funcional sin test.
- La rectificativa nace `unpaid` con total negativo: un abono sobre una factura pagada no se compensa. [OBS]
- Bodega usa otra implementación (`WithCorrectiveModal.php:90-110`): `DB::transaction` simple, comprobación de rectificativa previa **fuera** de la transacción, numeración con la serie general `FAC-`. [OBS/DED]

### 5.4 Efectos sobre existencias

Ver §11. Idempotencia y atomicidad: ver §9.

## 6. Motor económico

### 6.1 Representación monetaria [OBS]

- BD: `decimal(12,3)` en cabecera, `(10,3)` en líneas, `unit_price (10,4)`, `quantity (10,3)`. Casts `decimal:3`/`decimal:2` (`Invoice.php:101-106`): se leen como string.
- PHP: **`float` con `round(x, 2)`**, sin bcmath ni céntimos enteros. Se persiste a 3 decimales valores calculados a 2.
- Consumidores de la representación: `SUM(total_amount)` en SQL (`Api/Winery/StatsController.php:31-44`, `FinancialStatsController.php:28-61`), `number_format` en exportaciones y notificaciones, `VerifactuService.php:236-237`, rectificativas copiadas como float negativo.

### 6.2 Fórmulas autoritativas

IVA (`wine_sale`, `producer_sale`, legado), `InvoiceService::calculateVatLine` (`:240-264`):

```
bruto  = round(cantidad × precio, 2)
dto    = round(bruto × dto% / 100, 2)
base   = round(bruto − dto, 2)
IVA    = round(base × tasa / 100, 2)
total  = round(base + IVA, 2)
```

Cabecera: `calculateVatTotals` (`:196-226`) suma líneas ya redondeadas; `effective_tax_rate = round(IVA/base × 100, 4)`. Redondeo por línea. **No hay desglose por tipo de IVA en cabecera.**

Retención IRPF (`grape_purchase`, `harvest_sale`), `calculateIrpfLine/Totals` (`:53-108`): `retención = round(subtotal × tasa/100, 2)`; `total = subtotal − retención`. Sin descuento. **La misma columna `tax_amount` significa "IVA a sumar" o "IRPF a restar" según `invoice_type`**; no hay campo explícito. [OBS]

Ejemplo [DED por fórmula, no ejecutado]: 33,33 × 1,11 = 36,9963 → bruto 37,00; IVA 21 % = 7,77; total 44,77. Con descuento: 2 × 100 € al 10 % y 21 % → bruto 200, dto 20, base 180, IVA 37,80, total 217,80 [TEST `test_vat_line_applies_discount_before_tax`].

### 6.3 Puntos de cálculo (todos los localizados)

| Punto | Particularidad |
|---|---|
| `InvoiceService::calculateVat*` / `calculateIrpf*` | Referencia. `subtotal` = **bruto** |
| `InvoiceItem::saving` (`:134-159` [VER]) | Recalcula en **cada** guardado: `subtotal = round(raw − descuentoRaw, 2)` = **neto**; `total` depende de `invoice_type` consultado con una query por línea. Redondeo distinto: `round(raw−dto)` frente a `round(round(raw)−round(dto))`, posibles ±0,01 en bordes [DED] |
| `ProducerInvoiceService`, `ProductSaleService` | Evitan el hook con `withoutEvents` y guardan sus valores |
| `GrapePurchaseService`, `HarvestSale` | Usan `InvoiceItem::create` con el hook activo: **el hook sobrescribe lo calculado por el servicio**; coinciden solo con descuento 0 |
| `ProductSaleService.php:46-50,88-92` | `round(x × multiplyGift, 3)` sobre valores de 2 decimales (regalo = 0 con stock) |
| `Api/Winery/InvoiceController::store` (`:67-72`) | **3 decimales** y confía en `subtotal`, `tax_rate` y `total_amount` si vienen del cliente (factura plana sin líneas) |
| `Api/Winery/InvoiceController::recalculateTotals` (`:153-174`) | Suma `subtotal` neto de líneas; no actualiza `tax_base` ni `discount_amount` |
| `Api/Winery/GrapePurchaseInvoiceController::recalculateInvoiceTotals` (`:306-325`) | Réplica de la convención IRPF con sumas float |
| `HarvestSale/Create.php:185`, `Edit.php:248` | `total_value = round(qty × precio, 2)` en `MarketedHarvest`, independiente de la factura |
| Cobrado / pendiente | **No se calculan por documento**; solo `SUM(CASE WHEN payment_status='paid' …)` agregado |

**Servidor frente a presentación:** el cálculo en vivo de los formularios es de servidor (propiedades computadas Livewire que llaman a `InvoiceService`); no hay motor en el cliente. Esto es una ventaja frente a Clinora (§ gap-analysis). [OBS]

### 6.4 Riesgos de cambiar la representación monetaria [DED/REC]

1. Conviven datos históricos con 3 decimales almacenados y valores de 2 calculados: hay que fijar una regla de lectura sin recalcular lo emitido.
2. `unit_price` a 4 decimales y `quantity` a 3: la línea no es múltiplo entero de céntimo; los céntimos enteros exigen una política explícita de redondeo por línea.
3. `SUM` SQL, exportaciones y VeriFactu leen la columna decimal directamente.
4. Alternativa de bajo riesgo: mantener `decimal` en BD y sustituir `float` por aritmética decimal exacta en PHP, conservando el redondeo por línea ya vigente.
5. No se propone modificar importes históricos; cualquier cambio exige una estrategia de conservación del valor emitido (ver gap-analysis §Migración).

### 6.5 Cobertura de tests del motor

[TEST] `Unit/Services/InvoiceServiceTest` (8: líneas IVA e IRPF, descuento antes de impuesto, defaults), `Feature/Viticulturist/Invoices/InvoiceCalculationsTest` (13: varios tipos de IVA, 100 % de descuento, precio 0, mixtos). `test_create_decimal_precision` (`:301-332`) **no es estricto**: compara con tolerancia 0,01 y su comentario habla de 3 decimales, obsoleto. Sin tests de `calculateVatTotals`/`calculateIrpfTotals` agregados, de redondeo límite (0,005), de divergencia hook-servicio ni de paridad API-web. [NV por nombres]

## 7. Impuestos, retenciones y descuentos

- IVA por línea (`tax_id` → `taxes`, con `tax_name` y `tax_rate` copiados). `tax_id` se valida solo con `exists:taxes,id`; un `tax_id` fuera de `availableTaxes` da `null` y **la línea sale sin IVA** (`ProducerInvoiceService.php:113`, `ProductSaleService.php:98`). [OBS/DED]
- IRPF en `grape_purchase` y `harvest_sale` (retención descontada). No existen: recargo de equivalencia, REAGP/compensación como concepto explícito, causas de exención, otros impuestos, vigencia de tasas. [OBS por ausencia]
- Descuento solo por línea (porcentaje). `gift` pone importes a 0 y sigue moviendo stock (`ProductSaleService`). [OBS]
- Los requisitos fiscales concretos (REAGP, exenciones, contenido obligatorio) **no se verifican aquí**: son una revisión fiscal independiente.

## 8. Numeración

### 8.1 Mecanismos observados [OBS]

| # | Mecanismo | Cuándo | Serie |
|---|---|---|---|
| A | `InvoicingSetting::generateAndIncrementInvoiceCode` (`:127-163`), `DB::transaction` + `lockForUpdate` de la fila de ajustes | Emisión (draft→sent) para viticultor legado, productor y venta de producto | `FAC-{YEAR}-0001`, prefijo con `{YEAR}/{YY}/{MONTH}/{DAY}`, reset anual |
| B | `InvoiceService::generateSequentialNumber` (`:23-43`), contadores `users.*_seq`, exige transacción activa y `lockForUpdate` de `users` | **Al crear el borrador** | `HS-2026-0001`, `GP-2026-0001` (albarán `VEN-`/`LIQ-`) |
| C | Rectificativa Productor/Viticultor: `WithCorrectiveInvoice::nextCorrectiveNumber` (`:196-208` [VER]) con `COUNT(*) … lockForUpdate()` | Al rectificar | `R-{año}-{count+1}`, sin prefijo ni padding configurables |
| D | Rectificativa Bodega (`WithCorrectiveModal.php:100`) | Al rectificar | Misma serie `FAC-` que las ordinarias |
| E | Albarán: `generateAndIncrementDeliveryNoteCode` | Creación del borrador | `ALB-{YEAR}-0001` |

### 8.2 Garantías

- UNIQUE `(user_id, invoice_number)` (`2026_03_09_000001:12-19`). Los NULL no chocan. **Sin UNIQUE en `delivery_note_code`** ni garantía de ausencia de huecos.
- Re-comprobación de `status==='draft'` bajo bloqueo antes de numerar: **Productor** (`markAsSent`, `:176-194`) y **Bodega** (`WithEmitirModal.php:67-95`).
- **Sin bloqueo:** `Viticulturist\Invoices\Index::confirmEmitir` comprueba el estado fuera de la transacción y luego genera el número [VER]; `Edit::markAsSent` (`:197-217`); `InvoiceObserver::handleStatusChange` (`:183-186`, fallback sin bloqueo propio). Un doble envío puede consumir dos números y el segundo `UPDATE` sobrescribe el primero, dejando un hueco. [DED, no probado]
- **API:** `Api/Winery/InvoiceController::store` (`:62-65`) y `GrapePurchaseInvoiceController::store` (`:92-95`) numeran **fuera** de la transacción de creación; si la creación falla, el contador ya avanzó (hueco). Aceptan `invoice_number` del cliente. [OBS/DED]
- Números `HS-`/`GP-` asignados en borrador: si el borrador se elimina, **el hueco permanece** (`invoices` sin SoftDeletes). [DED]
- `R-{año}-{count+1}` usa `count`, no `max`: un borrado o cambio de año de `invoice_date` puede repetir número; el UNIQUE lo convertiría en excepción. [DED]
- El prefijo `{YEAR}` se evalúa con `now()`, no con `invoice_date` (`InvoicingSetting.php:220-237`): una factura con fecha de diciembre emitida en enero lleva el año del día de emisión. [DED]
- Doble rectificativa posible en carrera en Bodega (comprobación fuera de transacción; sin UNIQUE sobre `corrected_invoice_id`, [NV] migración `2026_03_06_000001` no leída en detalle). [DED]

### 8.3 Tests de numeración

[TEST] `Feature/InvoiceNumberingTest` (24, **todos secuenciales y de un solo proceso**): incremento, independencia factura/albarán, reset anual, previsualización sin consumir, borrador antiguo sin número. **No hay ningún test de concurrencia de numeración**, ni de la numeración `R-`, ni de la migración UNIQUE. `Concurrency/InventoryRaceTest` (27 escenarios, dos procesos contra MariaDB desechable, fuera de la suite por defecto) cubre stock, no numeración. Las garantías de A, B y C son **deducidas del código**. [OBS/DED]

## 9. Atomicidad e idempotencia

| Operación | Transacción | Bloqueo | Idempotencia |
|---|---|---|---|
| Crear Productor | `DB::transaction` única (`ProducerInvoiceService.php:24`) | `lockHarvests` | Rollback íntegro [TEST] |
| Crear Bodega / Compra uva | `DB::transaction` | lote con `lockForUpdate` | — |
| Crear `harvest_sale` | `DB::beginTransaction()` manual (`HarvestSale/Create.php:103`) | — | — |
| Editar | `ContainerStockService::withInvoiceLocked` (`:366-379`): orden global factura → cosechas por id → contenedores por id; traduce deadlocks a `StockConcurrencyException`. `ProductSaleService::updateSaleInvoice` usa `DB::transaction` simple sin ese orden | sí (Productor) | recrea líneas |
| Emitir Productor/Bodega | sí | sí + re-check | sí |
| Emitir Viticultor | parcial | **no** | no |
| Entregar | `withInvoiceLocked` | sí | `test_25_the_same_operation_sent_twice_moves_the_stock_once` [TEST, suite aparte] |
| Repetir `confirmDeliveryStatus` | — | — | **no comprueba estado actual**; propiedad pública sin `#[Locked]`; `onDeliver` lanza si `qty > reserved`, pero repetir consumiría reservas de otras facturas del mismo lote [OBS/HIP] |
| Rectificar Productor | `withInvoiceLocked` | sí | re-check de rectificativa previa |
| Rectificar Bodega | `DB::transaction` simple | solo contador | **no** |
| API | — | — | **sin `Idempotency-Key`** [DED] |

El orden de bloqueo y la atomicidad de stock están demostrados por tests reales de dos procesos; los de numeración y cobro, no. [TEST/NV]

## 10. Cobros

- Solo columnas en `invoices` (§4.1). `WithInvoiceActions::markPaid` (`:27-49`) hace `update(['payment_status'=>'paid'])`; el observer fija `payment_date=now()` (`InvoiceObserver::handlePaymentStatusChange`, `:211-218`) y la limpia al volver a no pagada. `saveStatuses` exige `payment_date` al pasar a `paid` en el modal. [OBS]
- **No hay:** importe cobrado, saldo pendiente por documento, historial, reembolsos, multi-cobro, conciliación, vencimiento. `clients.balance` existe sin lógica visible. [OBS]
- Mapeo de datos existentes hacia un futuro libro: `paid` → un cobro por el total en `payment_date`; `partial` y `overdue` **no son migrables** sin importe ni fecha. [DED]
- `PaymentService` (`Services/PaymentService.php:17-28,64-79,183-241`) es el flujo PayPal de suscripciones: no reutilizable. Captura externa fuera de la transacción y efectos dentro; compara importe con tolerancia 0,01.
- Tests específicos de `payment_status`/`markPaid`/`persistStatuses`: **no localizados** [NV].

## 11. Facturación e inventario

### 11.1 Tres modelos de stock según el concepto de línea

| Línea | Entidad | Servicio | Cubos |
|---|---|---|---|
| `harvest` (`harvest_id`, `marketed_harvests`) | `HarvestStock` (libro), `ContainerCurrentState`, `Container` | `ContainerStockService` (1435 líneas) | available / reserved / sold / gifted / lost |
| `wine` (`wine_lot_id` → `ProductLot`, tabla `wine_lots`) | contadores en la fila + `InvoiceStockMovement` | `ProductStockService` (164, estático) | available / reserved / sold |
| `service` / `other` | ninguno | — | — |

`UnifiedStockService` (130 líneas) despacha por línea. `WineContainerStockService` (litros de depósito) **no se relaciona con facturas**; el vínculo vino a granel → lote de producto ocurre en el embotellado. `ProductLotService` solo hace CRUD. [OBS]

### 11.2 Responsabilidades

- **Núcleo de facturación (extraíble):** cabecera y líneas, cálculo, numeración, estados del documento, snapshots, PDF, rectificativas, cobro.
- **Dominio agrícola:** `marketed_harvests` y `HarvestStock`, contenedores, capacidad física, `ProductLot`, litros de depósito.
- **Acoplamiento actual** (candidato a interfaz): `UnifiedStockService` desde `ProducerInvoiceService`; `InvoiceObserver`/`InvoiceItemObserver` llamando directamente a `ContainerStockService`; traits Livewire llamando a `ProductStockService` estático; `InvoiceItem::saving` consultando `invoices.invoice_type`. [OBS]

### 11.3 Trazabilidad

`HarvestStock` es un libro de movimientos con `invoice_item_id` y saldo completo tras cada movimiento; `InvoiceStockMovement` registra factura, línea, lote, usuario, cantidad, acción y cubos. Entregas (`harvest_deliveries`) **sin vínculo a factura**; `marketed_harvests.invoice_id` sí. [OBS]

### 11.4 Garantías ya establecidas que una migración debe preservar [OBS/TEST]

1. Bloqueo en orden global y atomicidad (`ContainerStockService.php:34-44`) [TEST `ContainerStockConcurrencyTest` 9, `InvoiceStockLockTest` 4, `InventoryRaceTest` 27].
2. Fail-closed del libro [TEST `HarvestStockFailClosedTest` 15].
3. Reservado y vendido se preservan ante transferencias, ajustes de peso y cambios de contenedor [TEST `HarvestContainerTransferSoldStockTest` 19, `HarvestWeightAdjustSoldStockTest` 22].
4. **Rechazo (no omisión)** de cosecha o lote ajeno al crear (`UnifiedStockService.php:23-45`) [TEST `ProducerInvoiceAuthorizationTest` 28, `ProducerInvoiceIntegrityTest` 10].
5. Coherencia de línea: `harvest_id` exige `concept_type='harvest'`, `wine_lot_id` exige `'wine'`, no ambos (`:116-129`). Regla nueva de la fase B; podría rechazar ediciones de líneas históricas incoherentes; sin test.
6. Entrega y cancelación acotadas al propietario del lote (`ProductStockService::moveForInvoice`); si el lote es ajeno, **omite el movimiento y registra aviso** (`:43-52`), decisión deliberada para no bloquear facturas históricas ya cruzadas.
7. Numeración atómica por usuario [TEST `InvoiceNumberingTest`].
8. Snapshot de cliente al crear y al emitir [TEST `BillingSnapshotTest` 6].
9. Una rectificativa por factura (`WithCorrectiveInvoice.php:49-52,83-88`).
10. No cancelar una `sent`; no cancelar una entrega entregada (`InvoiceObserver.php:62-75`).

### 11.5 Brechas observadas

Rectificativa sin restitución de lotes de vino; emisión, entrega y cobro como tres operaciones independientes; `moveForInvoice` omite en silencio un lote ajeno y las facturas históricas cruzadas siguen sin auditar ni reparar; `Edit.php:122-123` y el PDF leen `wineLot` sin filtro en esas facturas. [OBS/DED]

## 12. Seguridad (revisión defensiva)

Sin procedimientos ofensivos ni reproducciones. Estado tras `bf531697` (8 archivos: `WithProducerInvoiceItems`, `Producer\Invoices\Create/Edit`, `InvoiceObserver`, `ProductStockService`, `UnifiedStockService` y dos tests).

### 12.1 Cerrado en el Productor [OBS/TEST, resultados no re-ejecutados]

- Dirección: `ownClientAddressRule` con `exists(...)->where('client_id', $this->client_id)` (`WithProducerInvoiceItems.php:~197-203`); `client_id` validado contra `user_id`.
- `updatedClientId` filtra con `Client::forUser(Auth::id())` (`:118-124`); `addHarvestToInvoice` filtra por `viticulturist_id=Auth::id()` (`:141-143`).
- `reserveOrSell` rechaza lote ajeno con independencia de `harvest_id`; `moveForInvoice` acota por `invoice->user_id`; `populateBillingSnapshot` resuelve la dirección vía `$client->addresses()` (`InvoiceObserver.php:328-332`).
- Facturas y PDF: `where('user_id', Auth::id())->findOrFail` (`Edit.php:72-85`; `Viticulturist/InvoicePdfController.php:~70`; `Winery/InvoicePdfController.php:78-80`). [TEST `MixedInvoicePdfTest` 4]
- API Productor: solo lectura filtrada por `user_id`. API Bodega: `findOrFail` por `user_id`, `Rule::exists('clients')->where('user_id', …)`, edición/borrado solo en borrador y `sif_status!=='aceptado'`, importes recalculados en servidor en `update`. [TEST `WineSaleInvoiceApiTest` 14]

### 12.2 Abierto o sin cubrir (hipótesis por lectura)

| Hallazgo | Evidencia | Estado |
|---|---|---|
| Viticultor: cliente y dirección ajenos al elegir (`Client::with(...)->find($id)` sin `forUser`; dirección por defecto = `addresses->first()`) | `WithInvoiceClientAddress.php:14-37` | [OBS] |
| Viticultor: reglas `required\|exists:client_addresses,id` sin pertenencia; la FK `client_address_id` ajena persistiría y el PDF carga `clientAddress.municipality` por FK | `WithInvoiceFormRules.php:22`, `WithInvoiceEditRules.php:37` | [OBS/DED], el snapshot `billing_*` queda mitigado por el observer |
| Bodega factura rápida: `Client::with('addresses')->find($value)` sin filtro; `quickClientAddressId` y `quickLotId` solo `exists`; dirección ajena guardada en `client_address_id`; **lote no propio → línea sin `wine_lot_id` y sin mover stock (omitir, no rechazar)** | `WithQuickInvoiceModal.php:64,90-92,109,137`; `ProductSaleService.php:101-103` | [OBS] |
| `tax_id` ajeno o fuera de `availableTaxes` → línea sin IVA | `ProducerInvoiceService.php:113`, `ProductSaleService.php:98` | [OBS/DED] integridad fiscal, no fuga |
| `confirmDeliveryStatus`/`pendingDeliveryStatus`: propiedad pública sin `#[Locked]`, sin comprobar estado de entrega actual | `WithProducerInvoiceStatuses.php:30,93-131` | [OBS/HIP] sin test |
| API Bodega acepta `invoice_number` y `status` `sent`/`paid` en el alta: emitir sin pasar por el flujo con snapshot ni numeración | `StoreWineSaleInvoiceRequest.php:13,16` | [OBS] |
| `InvoicePolicy` casi sin uso; Admin permite update/delete a quien debería ser solo lectura | `InvoicePolicy.php:15-41`; `ReadOnlyAdminSharedWritesTest` (8) | [DED] |
| Descargas de PDF sin Policy ni URL firmada; solo `where user_id` | controladores PDF; rutas repetidas en `winery.php:163-177`, `producer.php:125-167`, `viticulturist.php:349-356` | [OBS] |
| `Log::error` con `'exception' => $e` puede volcar trazas con datos de petición | `Create.php` | [HIP] |
| Reasignación de facturas del Admin sin auditoría | `Duplicates.php:36` | [VER] |
| PDF de borrador descargable como "factura" sin marca (usa `$invoice->id` como código) | controladores PDF | [DED/NV] |

### 12.3 Datos personales

Cliente y direcciones con NIF, correo y teléfono en claro en BD (sin cifrado observado, a diferencia de Clinora). El snapshot copia datos personales a la factura (necesario fiscalmente, pero sin política de supresión definida). [OBS/DED]

## 13. PDF y exportaciones

- DomPDF (`barryvdh/laravel-dompdf ^3.1`), `DejaVu Sans`, A4, `isRemoteEnabled=false`. Plantillas `reports/{invoice,delivery-note,delivery-note-valorado,…}.blade.php`. Cada método hace `Pdf::loadView(...)->download()` y fuerza `app()->setLocale('es')`. [OBS]
- **No se persiste ningún PDF** (sin `Storage::put`); se genera al vuelo en cada descarga y en cada correo (`InvoiceMail.php:41-77`). Sin hash. [OBS]
- Receptor snapshot, emisor vivo, NIF del emisor ausente, logo fijo (§4.5). Líneas cargan `wineLot` y `harvest.plotPlanting.grapeVariety` vivos. [OBS/DED]
- Exportación: Excel solo `wine_sale` (`ProductSaleInvoiceExport.php`); `Services/Exporters` (SIEX, SILICIE) son regulatorias de campo/vino, no de facturación. [NV si exporta anuladas o importes con signo]
- Existe en otro dominio un sistema de informes oficiales con firma y verificación (`Services/Reports/*`, `DigitalSignatureService`, `ReportVerifier`, `ReportIssuanceGuard`): patrón reutilizable, no facturación. [OBS]

## 14. Experiencia de usuario (descripción, sin rediseñar)

- Listados en tarjetas (`grid-cols-1 sm:grid-cols-2 xl:grid-cols-3`, `x-agro.card`), búsqueda con debounce 300 ms, filtros en modal con chips quitables y contador, `x-agro.pagination`, `x-agro.empty-state`, `wire:loading`. Un Index por rol con lógica compartida parcial (`AbstractIndex`, `WithInvoiceActions`). [OBS]
- Flujo albarán-primero: se guarda un borrador/albarán y se **emite después** con un modal que pide fecha y asigna número; toast "Emítelo para generar el número" (`Create.php:211`). Modal de rectificativa con fecha y motivo; duplicado con `wire:confirm`; factura rápida (`WithQuickInvoiceModal`); factura regalo. [OBS]
- Cliente: `flux:select` nativo, sin búsqueda ni alta en línea. Líneas: selector de lote y concepto manual; cuadrícula `md:grid-cols-12`. [OBS]
- Totales en vivo desde el mismo `InvoiceService` que persiste. [OBS]
- Accesibilidad: **cero `aria-*`** en las vistas de facturación; modales propios sin `role="dialog"` ni gestión de foco. [OBS/DED]
- Errores: los `RuntimeException` de dominio se muestran tal cual y el resto se sustituye por un mensaje genérico (`Create.php:223`). [OBS]

## 15. VeriFactu y modalidades de funcionamiento

### 15.1 Inventario

`VerifactuService` (875 líneas), `VerifactuCertificateService` (150), `SifRecord`, `Winery\Verifactu\Dashboard` (misma ruta en `winery.php:298-301`, `viticulturist.php:431`, `producer.php:172`), `Api/Winery/VerifactuController` (`api.php:495-500`), `InvoiceVerifiedMail`, ability `verifaktu` (`Ability.php:27,126`), scheduler diario de caducidad de certificados (`routes/console.php:102-105`), config `services.php:119-155`, columnas `invoices.sif_*`, `users.sif_cert_*`, tabla `sif_records`, docs `docs/verifactu-declaracion-responsable.md`, ~15 vistas de marketing. **No existe ningún Job**; sin cola ni reintento automático (`retry()` es manual, `:176-181`). [OBS]

Historia: `verifactu_records` se creó el 2026-03-31 y se eliminó el 2026-07-24 ("sistema paralelo que nunca llegó a declarar ante la AEAT"); el estado vive en `invoices.sif_*` + `sif_records`. `sif_records.invoice_id` pasó a RESTRICT (`2026_09_24_100001`). [OBS]

### 15.2 Funcionamiento

- `send()` (`:27-108`): `resolveChain` → `generateXml` → `signXml` → `sendToAeat` → `SifRecord` `ALTA` (`OK`/`ER`) → actualiza `invoices.sif_*` → correo. `cancel()` genera `RegistroAnulacion` (`:114-171`).
- Huella SHA-256 mayúsculas sobre `IDEmisorFactura&NumSerieFactura&FechaExpedicionFactura&TipoFactura&CuotaTotal&ImporteTotal&Huella(anterior)&FechaHoraHusoGenRegistro` (`:251-260`). Encadenamiento por NIF del emisor con `->latest()` sobre `sif_records` **sin lock ni constraint** (`:616-640`); solo registros `OK` entran en la cadena. [OBS] Bifurcación posible con envíos concurrentes (`sendAll`) [HIP].
- QR (`:436-467`) hacia `ValidarQR`, pintado solo si `is_verified_aet` (`reports/invoice.blade.php:562-600`).
- Firma XMLDSig RSA-SHA256 manual (`:475-535`); la documentación dice "XAdES"; [DED] no es XAdES-EPES. [NV] aceptación real por la AEAT.
- `sendToAeat` (`:757-792`): en `production` llama a SOAP con mTLS; en otro entorno **devuelve una respuesta simulada con CSV inventado**; si `app()->isProduction()` pero `SIF_ENVIRONMENT≠production`, lanza excepción (`:768-780` [VER]): **guarda contra falsas aceptaciones que debe preservarse**.
- **`resources/wsdl/SistemaFacturacion.wsdl` no existe** [VER]; `sendToAeatSoap` lanza "Fichero WSDL no encontrado" y `getConfig().production_ready` solo es true con certificado y WSDL. [DED] El envío real a producción no es posible hoy; [NV] si el WSDL se despliega por otra vía.
- Excluye `grape_purchase` y `harvest_sale` (`:225-227`, su `tax_rate` es retención). Rectificativas como R1 por diferencias.
- `docs/verifactu-declaracion-responsable.md:30,36` declara solo VERI*FACTU y "envío inmediato", pero el código es manual y no inmediato: documento desalineado, además borrador con campos `[PENDIENTE]`. [DOC/OBS]
- `docs/arquitectura/global/08-roadmap-consolidacion.md:40` lo clasifica C-8, riesgo alto, "al final". [DOC]

### 15.3 Acoplamiento con la emisión

`InvoiceService`, `ProductSaleService`, `ProducerInvoiceService` y `GrapePurchaseService` **no lo llaman** (solo comentarios); sin observers, listeners ni providers. Acoplamientos de lectura: QR/CSV en el PDF; la API impide editar si `sif_status==='aceptado'` (`Api/Winery/InvoiceController.php:93-97,111-113`); filtros del dashboard; `Invoice::sifRecords()`. [OBS]

### 15.4 Tres modalidades

| Modalidad | Estado en Agro360 |
|---|---|
| (a) Gestión auxiliar de cobros y documentación | Parcial: dashboard de estados, `sif_excluded`, certificado por usuario con avisos de caducidad. Los cobros son solo estado |
| (b) Emisión sin conexión automática con la AEAT | **Es el comportamiento por defecto real.** Se emite y descarga sin ningún paso VeriFactu; el PDF omite QR/CSV; `sif_status` queda `pendiente` y alimenta contadores |
| (c) Conectada con VeriFactu | Código completo pero inoperable hoy (sin WSDL, declaración en borrador, envío síncrono manual) |

### 15.5 Decisiones que requieren revisión fiscal independiente

La directriz del propietario es no incorporar conexión con VeriFactu. **Eliminar la integración externa no equivale a satisfacer los requisitos legales** (integridad, conservación, trazabilidad, registro de eventos, contenido del documento, declaración responsable). Qué obligaciones aplican a una modalidad sin conexión, y si procede mantener un registro encadenado local, es una **decisión funcional y fiscal pendiente**, no resuelta por esta auditoría. No se elimina ni modifica nada.

## 16. Cobertura de pruebas

Conteos por `function test_|#[Test]` (no ejecutados; resultados citados proceden de informes previos):

| Área | Archivos (nº de tests) |
|---|---|
| Productor | `ProducerInvoiceAuthorizationTest` 28, `ProducerInvoiceIntegrityTest` 10, `MixedInvoiceCreateTest` 8, `MixedInvoiceEditTest` 10 (**1 fallo preexistente**: `test_update_mixed_invoice_reverses_and_rereserves_both_stock_types`, 300 vs 400), `MixedInvoicePdfTest` 4, `ProducerRoutesTest` 23 |
| Viticultor | `Invoices/{Create 7, Edit 8, Delete 4, Index 7, InvoiceCalculations 13}`, `HarvestSale/{Create 7, Edit 6, Index 7}`, `InvoiceOwnershipTest` 5 |
| Bodega | `ProductSale/{Create 8, Edit 10, Index 11}`, `GrapePurchase/{Create 9, Edit 6, Index 8}`, `OwnershipValidationTest` 9 |
| API | `WineSaleInvoiceApiTest` 14, `GrapePurchaseInvoiceApiTest` 23, `HarvestSaleInvoiceApiTest` 8 |
| Numeración/snapshot/estados | `InvoiceNumberingTest` 24, `BillingSnapshotTest` 6, `InvoiceStatusTransitionStockTest` 9, `InvoiceStateCoherenceTest` 13, `InvoiceTest` (modelo) 22, `InvoiceItemTest` 13, `InvoicingSettingTest` 18, `InvoiceServiceTest` 8 |
| Stock | `InvoiceItemStockManagementTest` 7, `InvoiceStockLockTest` 4, `InventoryIntegrityTest` 14, `HarvestSaleDeliveryStockTest` 8, `ContainerStockServiceTest` 18, `ContainerStockConcurrencyTest` 9, `ProductStockServiceTest` 9, `HarvestStockTest` 17, `Concurrency/InventoryRaceTest` 27 (suite aparte), `HistoricalStockAudit*` ~70 |
| VeriFactu | `VerifactuApiTest` 9, `VerifactuServiceTest` 14, `VerifactuCertificateServiceTest` 5, `DashboardTest` 8, `NotifyExpiringVerifactuCertsTest` 4 |
| E2E | Cypress: `producer/mixed-invoices`, `viticulturist/invoices`, `winery/invoices-products`, `invoices-grape-purchase`, `flows/harvest-to-invoice` |

### Huecos detectados

1. Rectificativas: sin test dedicado de `WithCorrectiveInvoice` (lote de vino, doble envío, numeración `R-` concurrente, tras entrega).
2. Cobros: sin tests de `persistStatuses`, `markPaid`, `payment_date`.
3. Emisión: sin test de `markAsSent`, doble clic ni doble numeración en Livewire.
4. Concurrencia de **numeración**: ninguno.
5. API de Productor: sin tests.
6. PDF: solo `MixedInvoicePdfTest`; sin albarán valorado, PDF ajeno en Viticultor ni rectificativas; sin test del contenido.
7. Aislamiento de Viticultor y factura rápida de Bodega: solo parcial.
8. Entrega repetida y `pendingDeliveryStatus` manipulable.
9. Rutas históricas: línea incoherente al editar; lote ajeno en `moveForInvoice`.
10. Cálculo: redondeo 2 vs 3 decimales, invariantes suma de líneas = cabecera, IVA mixto, divergencia hook-servicio.
11. `InvoicePolicy` y `ProductLotPolicy`: casi sin tests.
12. `Admin\Users\Duplicates` sobre facturas: sin test.

## 17. Integraciones externas

DomPDF, Maatwebsite Excel, correo, SOAP/WSDL AEAT (inoperable), PayPal (suscripciones, no facturas). Sin Stripe ni pasarela de cobro de facturas. Sin Jobs de facturación. [OBS]

## 18. Riesgos priorizados

| # | Riesgo | Nivel |
|---|---|---|
| 1 | Cobros sin libro ni importes parciales | Alto |
| 2 | Numeración heterogénea y carreras (emisión Viticultor, rectificativa Bodega, API fuera de transacción) | Alto |
| 3 | PDF no persistido y emisor vivo: un emitido cambia al reimprimirse; falta NIF del emisor | Alto |
| 4 | Brechas de aislamiento abiertas en Viticultor y factura rápida de Bodega; omisión en vez de rechazo de lote ajeno | Alto |
| 5 | Múltiples motores de cálculo y `float`; semántica bruto/neto distinta; API que confía en importes del cliente | Medio-alto |
| 6 | `sent→draft` con número sin guarda fiscal visible; invariantes dependientes de observers | Medio-alto |
| 7 | Rectificativa solo total, sin restitución de lotes, sin motivo estructurado, con numeración distinta por rol | Medio |
| 8 | Reasignación de facturas del Admin sin auditoría | Medio |
| 9 | Auditoría desigual (solo `ProducerInvoiceService`) y `invoice_audit_logs` mutable | Medio |
| 10 | API de Bodega: facturas `standard` invisibles en UI y Excel | Medio |
| 11 | `invoices` sin SoftDeletes; CASCADE hacia líneas y movimientos de stock; huecos por borradores numerados (`HS-`/`GP-`) | Medio |
| 12 | Estado de VeriFactu ambiguo; documentación desalineada | Medio |
| 13 | Accesibilidad nula en facturación | Bajo-medio |
| 14 | `invoice_items.container_id` apunta a `harvest_containers` | Bajo [NV] |

## 19. Información que falta

Datos reales (distribución de `invoice_type`, facturas con tipo nulo, `partial`/`overdue`, huecos de numeración, estado `corrective`): requieren BD, fuera de alcance. Pendientes de lectura: `InvoiceItemObserver`, `HarvestStock`, `Client`/`ClientAddress` en profundidad, vistas y PDFs completos, `Supervisor\Oversight\Wineries\Show`, migración `2026_03_06_000001` (UNIQUE de `corrected_invoice_id`), driver de BD de la suite por defecto, manifiestos `aud-stock-*` y `historical-stock-audit.md` (solo identificados por nombre).

## 20. Limitaciones de esta investigación

Lectura estática; ningún test, migración o consulta ejecutados; las deducciones de carrera **no se reprodujeron**; seis lecturas delegadas con verificación directa solo de las afirmaciones marcadas [VER]; el resto de referencias de línea debe contrastarse antes de decidir sobre ellas. Los resultados de tests citados provienen de informes anteriores.

## 21. Qué debo aprender de esta investigación

1. **Un modelo con cinco tipos no es un sistema de facturación unificado.** Cuando cada tipo emite, numera y calcula por su cuenta, las garantías (bloqueo, idempotencia, auditoría) existen donde alguien las puso y faltan donde no.
2. **Existencia no es propiedad.** PRODUCER-INVOICE-AUTH-01 cerró este patrón en el Productor; el mismo defecto sigue en Viticultor y Bodega. Toda referencia entrante debe acotarse al propietario en cada paso.
3. **Rechazar es distinto de omitir.** Un lote ajeno que se ignora en silencio deja facturas incoherentes que parecen válidas.
4. **Un estado no es un libro.** `payment_status` no puede responder cuánto, cuándo ni cómo se cobró.
5. **Si no se congela, no es histórico.** Receptor con snapshot, emisor vivo y PDF sin persistir: lo emitido cambia al reimprimirse.
6. **Un test secuencial no prueba concurrencia.** Los 24 tests de numeración no demuestran la garantía que el código parece dar; el stock sí tiene pruebas reales de dos procesos.
7. **Los defectos que existen y no se ven también cuentan:** facturas de la API invisibles en la UI, KPI filtrando un estado que nadie escribe, `Duplicates` moviendo facturas sin rastro.

## 22. Verificación de conclusiones

Releídos directamente por el orquestador al redactar [VER]:

- `Admin\Users\Duplicates.php:36`: `DB::table('invoices')->where('user_id',$deleteId)->update(['user_id'=>$keepId])`.
- `InvoiceObserver.php:62-75`: guarda de cancelación de `sent` y de entrega `delivered→cancelled`; `:195-200`: la rama `sent→draft` solo revierte stock si ya estaba entregada, sin guarda fiscal en ese fragmento.
- `InvoiceItem.php:134-159`: hook `saving` con `subtotal` neto, query por línea a `invoices.invoice_type` y `total` según retención.
- `Viticulturist/Invoices/Index.php:90-112`: comprobación `status!=='draft'` antes de `DB::transaction`.
- `WithCorrectiveInvoice.php:196-208`: `COUNT(*) … lockForUpdate()` + `R-%d-%04d`.
- `VerifactuService.php:768-780`: excepción en producción con `SIF_ENVIRONMENT≠production`; `resources/wsdl` no existe.
- Tamaños: `InvoiceService` 305, `ContainerStockService` 1435, `VerifactuService` 875, `Invoice` 297, `InvoiceObserver` 355 líneas.

El resto proviene de lecturas delegadas y mantiene sus etiquetas. No se ha solicitado revisión independiente adicional: el mecanismo disponible (revisión nativa por receipts) opera sobre candidatos de código y no aplica a un informe sin diff; se deja como recomendación que un segundo lector contraste las referencias [DED]/[HIP] antes de fijar arquitectura.
