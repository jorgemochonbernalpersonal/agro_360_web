# 05 — Auditoría de lógica de negocio del rol viticultor

> Estado: auditoría de solo lectura (2026-11-19) · rama staging · HEAD 864d5dee · no se ha ejecutado código ni tests.

Documentos previos (no se repiten aquí, se enlazan): [01 radiografía](../01-radiografia-viticultor.md) (F-n, S-n e informes B/C/D), [03 inventario](../03-inventario-reutilizacion.md) (E-n), [04 arquitectura objetivo](../04-arquitectura-objetivo.md) §3, [global/03 servicios](../global/03-componentes-y-servicios.md), [global/05 problemas](../global/05-problemas-encontrados.md) (G-n). Los defectos concretos están en [07 auditoría de bugs](./07-auditoria-bugs.md) (BUG-n).

**Niveles.** **L** = confirmado leyendo el código con el camino completo. **H** = hipótesis (falta ejecución o una decisión de negocio). Las rutas `ruta:línea` son de HEAD.

## 0. Alcance y punto de partida

- Ámbito: `app/Livewire/Viticulturist/**`, traits de `app/Livewire/Concerns` que usan, `app/Services`, `app/Observers`, modelos y `app/Http/Controllers/Api/Viticulturist`.
- Desde la base `a3aadd7c` solo han cambiado 23 ficheros de `app/` (`git diff --name-only a3aadd7c HEAD -- app/`). En el ámbito de este documento solo cambió PAC: **S-4/S-7 CORREGIDOS** (`f0141d25`, `86aa18f7`). También están corregidos S-1/S-1b (`61f33669`, `4385dcc9`), S-2 (`ce173107`), S-3 (`721032db`) y G-2/G-3/G-4 (`94720439`, `c0d1331c`, `35b4fd21`). El resto de referencias de los documentos previos sigue siendo válido salvo donde se indica.
- Quedan fuera las vinculaciones F1-2 (`LinkRequestService`, `LinkRecordStore`, `Api/Winery/ViticulturistController`); su estado está en [10](10-roadmap-consolidacion.md) §7.

## 1. Servicios del dominio: qué existe y quién lo usa

| Servicio / pieza | Responsabilidad real | Consumidores (grep) | Hueco detectado | Nivel |
|---|---|---|---|---|
| `NotebookActivityService` (34 L) | Solo envuelve `DB::transaction(create actividad + callback)` | 14 formularios del cuaderno web | No lo usan la API (`NotebookController`) ni `QuickEntry`; el detalle por tipo se construye en cada componente | L |
| `HarvestNotebookService` (76 L) | Alta/edición de cosecha + fenología + `swapContainer` | `CreateHarvest`, `EditHarvest` | La API crea actividades `harvest` sin pasar por él | L |
| `CampaignService` (96 L) | `create`/`update` con activación | `Campaign/Create`, `Campaign/Edit` | Activación desde `Campaign/Index::toggleActive` y `getOrCreateActiveForYear` van por el modelo; firma/cierre sin servicio | L |
| `PacDeclarationService` (76 L) | `create`/`update` transaccionales | `Pac/Declarations/{Create,Edit}` | No tiene `submit()`: `Index.php:14-33` y `Show.php:24-41` duplican la presentación | L |
| `InvoiceService` (305 L) | IVA/IRPF, numeración HS, albarán, ownership de cosecha | Facturas, HarvestSale, Winery | La emisión (`draft→sent` + número) vive en `Invoices/Index.php:107-117` y `Edit.php:196-221`; `ProducerInvoiceService` ya encapsula create/update para producer | L |
| `ContainerStockService` (1 043 L, 28 `Auth::id()`) | Stock de cosecha reservar/confirmar/liberar | 28 ficheros | HarvestSale vende con un trait paralelo (NEG-8) | L |
| `OfficialReportService` (186 L) vs `GenerateOfficialReportJob` (494 L) | Generación síncrona vs en cola | Componente + job + controller | Dos caminos de generación con validaciones distintas | L |
| `InventoryAnalyticsService` | Estadísticas de inventario | Solo `Inventory/Analytics` | `Warehouse/Index.php:207-214` recalcula sus propias estadísticas | L |
| `WithdrawalPeriodValidator` | Plazo de seguridad a fecha de cosecha | `PacComplianceDashboard`, `PacComplianceValidator` | El formulario de cosecha usa otro cálculo (NEG-5) | L |
| **Sin servicio** | Stock fitosanitario, insumos, vinculación entrega↔recepción, acceso al cuaderno, estadísticas financieras, firma de campaña | — | Ver NEG-1, 2, 7, 10, 12, 13 | L |

## 2. Hallazgos de lógica de negocio

| ID | Dominio | Hallazgo | Evidencia | Nivel |
|---|---|---|---|---|
| NEG-1 | Stock fitosanitario | **Seis escritores de `ProductStock` sin servicio, sin transacción y sin `lockForUpdate`**: `ProductStock::consume/addStock` (modelo, con `Auth::id()` dentro), `CreateStock` (`firstOrCreate`+`addStock`), `EditStock` (update + movimiento manual), `ConsumeStock`, observer y `Warehouse::deactivateStock`. El observer solo reacciona a `total_dose`: no a cambio de producto, ni a borrado (cascada SQL sin eventos) | `Models/ProductStock.php:104-148`; `Inventory/CreateStock.php:70-89`; `Inventory/EditStock.php:89-131`; `Inventory/ConsumeStock.php:49-82`; `Observers/PhytosanitaryTreatmentObserver.php:22-34,94-112`; `Warehouse/Index.php:165-169` | L |
| NEG-1b | Stock fitosanitario | Todos los motivos de baja (pérdida, caducidad, donación, ajuste) se registran como `movement_type='consumption'`, igual que el gasto en tratamientos; solo la nota los distingue | `Models/ProductStock.php:115`; `Inventory/ConsumeStock.php:64-79` | L (impacto en informes: H) |
| NEG-2 | Insumos (`Supply`) | `current_stock` solo sube (observer de `SupplyPurchase`) o se sobrescribe a mano; ninguna actividad lo consume; no hay libro de movimientos; la compra se suma sin convertir la unidad elegida en el modal | `Models/SupplyPurchase.php:52-62`; `Supplies/Edit.php:69,99`; `Concerns/WithSupplyPurchase.php:57-73,85` | L |
| NEG-3 | Cuaderno | **Tres entradas con reglas distintas para el mismo registro oficial** (tabla §2.1) | `AbstractActivityForm.php:210-240`; `Requests/Api/Viticulturist/StoreNotebookRequest.php:48-128`; `QuickEntry.php:44-65` | L |
| NEG-4 | Cuaderno | `NotebookActivityService` es un envoltorio de transacción: el *payload* de detalle se arma en 14 componentes y otra vez en `NotebookController::createDetails/updateDetails`. `activityData()` crea el `CrewMember` (`firstOrCreate`) **antes** de abrir la transacción | `Services/NotebookActivityService.php:14-33`; `Api/Viticulturist/NotebookController.php:231-353`; `AbstractActivityForm.php:247-257,274` | L |
| NEG-5 | Plazo de seguridad | **Ocho cálculos** con tres referencias temporales: `now()` (`Plot::activeWithdrawalPeriods`, panel de cosecha, `PlotQueryBuilder`), fecha de cosecha y solo último tratamiento (`WithdrawalPeriodValidator`), fecha de actividad (accessor del modelo, comando y listener) | `Models/Plot.php:402-423`; `Concerns/WithHarvestControlPanel.php:73-90`; `Models/Builders/PlotQueryBuilder.php:257-258`; `Validators/WithdrawalPeriodValidator.php:37-45,155-172`; `Models/PhytosanitaryTreatment.php:105-122`; `SendWithdrawalPeriodAlertsCommand.php:63`; `Listeners/CheckWithdrawalPeriodAlerts.php:36` | L |
| NEG-6 | Límite de cosecha | El hogar existe (`PlotPlanting::effectiveHarvestLimitKg`) y lo usan el formulario, `Harvests\Index` y `Harvests\Show`; `ShowHarvest` usa el límite bruto `harvest_limit_kg` y agrega por `campaign_id` en lugar de por añada | `ShowHarvest.php:58-66`; `WithHarvestControlPanel.php:166`; `Harvests/Index.php:144`; `Harvests/Show.php:118` | L |
| NEG-7 | Entregas | **Regla entrega↔recepción en tres copias** (alta de entrega, alta de recepción, recálculo) con umbral `> 5` literal ×3; normalización del ticket distinta (`strtolower(trim)` frente a `where` exacto); la copia del observer no excluye entregas descalificadas; editar una entrega desvincula sin re-vincular; alta sin transacción | `Harvests/CreateDelivery.php:106-156,225-276`; `Observers/HarvestObserver.php:164-205,215-262`; `Harvests/EditDelivery.php:130-158` | L |
| NEG-8 | Venta de uva | **Dos implementaciones del stock de vendimia**: reserva y liberación por `ContainerStockService` (observers), venta por el trait `WithHarvestSaleStock` (filas `HarvestStock` sin `container_id`) → F-5. La venta HS numera en borrador (`generateSequentialNumber` al crear) mientras las facturas normales numeran al emitir | `Billing/HarvestSale/Index.php:73-85`; `Concerns/WithHarvestSaleStock.php:106-131`; `Services/ContainerStockService.php:551-611`; `Billing/HarvestSale/Create.php:104-106` | L |
| NEG-9 | Facturas | La emisión existe dos veces (`Index::emitir` con guarda de borrador, `Edit::markAsSent` sin ella) más el número de respaldo del observer; cabecera y líneas se persisten en el componente. `InvoiceService::getInvoicingFormData` sigue sin consumidores | `Invoices/Index.php:100-117`; `Invoices/Edit.php:196-221`; `Observers/InvoiceObserver.php:175-183`; `Services/InvoiceService.php:287` | L |
| NEG-10 | Estadísticas financieras | Web y API calculan los KPI con criterios distintos (canceladas, año, cobro, clientes activos, meses) y sin servicio común (F-7) | `Viticulturist/FinancialStats.php:33-100`; `Api/Viticulturist/FinancialStatsController.php:21-60` | L |
| NEG-11 | PAC | Estados ya en lista blanca (S-4 CORREGIDO). Falta `PacDeclarationService::submit()`: la presentación está en `Index` y `Show` con la misma guarda copiada | `Pac/Declarations/Index.php:14-33`; `Show.php:24-41` | L |
| NEG-12 | Campañas | `getOrCreateActiveForYear` (39 llamadas) mezcla resolver, crear y **reactivar**: deshace activaciones manuales de otros años (BUG-3) e ignora `locked_at`. La firma/cierre (`CampaignSign`) escribe campos sueltos sin servicio; el cierre web y el de la API divergen (BUG-4) | `Models/Campaign.php:132-187`; `CampaignSign/Index.php:56-121`; `Api/Viticulturist/CampaignController.php:103-117` | L |
| NEG-13 | Acceso al cuaderno | Aprobar/rechazar/revocar en dos componentes con efectos distintos (revocación que reescribe todo el historial frente a solo `pending/approved`; una notifica y la otra no), sin transacción y sin API de escritura (E-12) | `WineryAccess/Index.php:19-140`; `Denomination/Index.php:19-50`; `Api/Viticulturist/WineryAccessController.php:12` | L |
| NEG-14 | Informes oficiales | Dos caminos de generación (cola y síncrono) con validaciones en acciones distintas; el job notifica fallo en cada intento antes del reintento | `OfficialReports/Create.php:136-191,193-246`; `Jobs/GenerateOfficialReportJob.php:24,346-383` | L |
| NEG-15 | Responsabilidades | Piezas con demasiadas responsabilidades: `ContainerStockService` (12 métodos públicos, estado oculto vía `Auth::id()`), `InvoiceObserver` 345 L (numeración, snapshot, stock), `HarvestObserver` 287 L (stock, estimaciones, enlace, notificaciones), `GenerateOfficialReportJob` 494 L (PDF, firma, estadísticas) | Ficheros citados | L |
| NEG-16 | Persistencia en componentes | Componentes que conocen el detalle de la persistencia: `WithHarvestSaleStock` calcula los cubos `available/reserved/sold`; `EditStock` escribe movimientos a mano; `WineryAccess` escribe pivotes y solicitudes; `CampaignSign` escribe campos de firma; `Harvests\Index::render` agrega 5 fuentes en 200 líneas | `WithHarvestSaleStock.php:15-43`; `EditStock.php:119-131`; `WineryAccess/Index.php:43-66`; `CampaignSign/Index.php:76-117`; `Harvests/Index.php:57-261` | L |

### 2.1 Divergencias del cuaderno entre entradas (NEG-3)

| Aspecto | Web (14 formularios) | API (`NotebookController`) | `QuickEntry` |
|---|---|---|---|
| Transacción | Sí (`NotebookActivityService`) | No (`:122-134`, `:156-160`) | Una sola escritura, sin detalle |
| Parcela | `plotOwnershipRule` (columna `viticulturist_id`) | `Plot::where('viticulturist_id')` (`:112`) | `plotOwnershipRule` |
| Plantación | Obligatoria si la parcela tiene plantaciones (`AbstractActivityForm.php:214-228`) | No se acepta | No se acepta |
| Estadio fenológico | `required` | `nullable` | No existe |
| Campos PAC del tratamiento | `required` (`CreatePhytosanitaryTreatment.php:196-200`) | `nullable` (`StoreNotebookRequest.php:72-74`) | No existen |
| Campaña | `getOrCreateActiveForYear` (crea/reactiva) | Igual, o la indicada | Activa o `null` (`QuickEntry.php:54-61`) |
| Tipos | 8 tipos con detalle | Admite `harvest` y `phenology` sin detalle (`:304`) | Cualquier cadena (`:47`) |
| Poda | `work_type='poda'` (`CreatePruning.php:57`) | `work_type='pruning'` (`:277`) | — |
| Cuadrilla/maquinaria | Sí (con `exists:` global, S-10) | No | No |

## 3. Operaciones con varias escrituras y sin transacción

| Operación | Escrituras | Evidencia | Efecto si falla a mitad | Nivel |
|---|---|---|---|---|
| Alta de actividad por API | actividad + detalle | `NotebookController.php:122-134` | Actividad sin detalle (registro PAC incompleto) | L |
| Edición de actividad por API | actividad + detalle (+ observer de stock) | `NotebookController.php:156-160` | Cabecera cambiada con detalle antiguo | L |
| Alta de lote fitosanitario | lote + movimiento | `CreateStock.php:70-89` → `ProductStock.php:126-148` | Cantidad cambiada sin movimiento | L |
| Ajuste de lote | update + movimiento | `EditStock.php:105-131` | Ídem | L |
| Consumo manual | save + movimiento, sin bloqueo | `ConsumeStock.php:49-79` → `ProductStock.php:104-121` | Pérdida de actualización en envíos concurrentes (H) | L/H |
| Compra de insumo | compra + `increment` en observer | `WithSupplyPurchase.php:57-73`; `SupplyPurchase.php:55-57` | Compra sin stock o al revés | L |
| Alta de entrega | entrega + notificaciones + enlace | `CreateDelivery.php:106-156` | Entrega notificada a bodega sin enlazar | L |
| Aprobar/revocar acceso | pivote + solicitud(es) + notificación | `WineryAccess/Index.php:43-72,96-140`; `Denomination/Index.php:33-45` | Acceso concedido con solicitud pendiente | L |
| `CrewMember` de trabajo individual | `firstOrCreate` fuera de la transacción del servicio | `AbstractActivityForm.php:253-256,274` | Fila de cuadrilla huérfana | L |
| Documento de campaña | fichero + fila | `CampaignDocuments/Index.php:79-97,104-111` | Fichero huérfano o perdido | L |
| Firma de campaña | comprobación + update sin bloqueo | `CampaignSign/Index.php:100-117` | Doble firma con doble clic. Estado actualizado el 23/11/2026: reproducida con dos procesos (dos firmas, firma y cierre API, dos cierres API) y corregida con transacción y `lockForUpdate` (DV-10), aplicado en `409487bc`; la línea citada es la del estado anterior, hoy `signMidValidation`, `signFinalValidation` y `sign()` de `CampaignSign/Index.php` | R |

Bien resueltos (referencia): `HarvestNotebookService`, `PacDeclarationService`, `HarvestSale` (`DB::transaction` en Create/Edit/Index), emisión de facturas y `Shared\Abstract*::save()`.

## 4. Validaciones a centralizar y su hogar natural

| Validación duplicada | Copias | Hogar natural (existente o mínimo) | Nivel |
|---|---|---|---|
| Reglas del detalle de cada tipo de actividad | Create/Edit ×8 (idénticas) + `StoreNotebookRequest`/`UpdateNotebookRequest` | Un origen por tipo consumible por Livewire y FormRequest (método en `NotebookActivityService`, no un trait Livewire, porque la API no puede usarlo) | L |
| Reglas de entrega de cosecha | `CreateDelivery.php:187-215` ≡ `EditDelivery` | Trait `WithHarvestDeliveryFormRules` en `app/Livewire/Concerns` (patrón de los 6 `With*FormRules`) | L |
| Reglas de lote fitosanitario | inline en `CreateStock.php:53-61` frente a `$rules` en `EditStock` (unidad `in:` frente a `exists:`) | `WithProductStockFormRules` o, mejor, el servicio de NEG-1 | L |
| Reglas de declaración PAC (ítems) | `Pac/Declarations/Create` ≡ `Edit` (doc 01, D §2.11) | Trait `WithPacDeclarationForm` | L |
| Cliente de factura (closure de propiedad) | `WithInvoiceFormRules` y `WithInvoiceEditRules` | `WithOwnershipRules::clientOwnershipRule()` | L |
| Propiedad de almacén/producto/aplicador | `exists:` global en ≥15 formularios | `WithOwnershipRules` (E-5) | L |
| Unicidad (planting, campaña, evento) en fenología | Solo la BD | `Rule::unique` en `Phenology/Edit` (BUG-11) | L |
| Contador de facturas ≥ último emitido | Ninguna | `WithSettingsInvoicing::saveInvoicing` (doc 01, D §2.5) | L |

## 5. Propuestas por caso de uso

Criterio (doc 04 §3): si el dominio ya tiene servicio, el caso de uso es un método suyo; un servicio nuevo solo con ≥2 entradas y divergencia demostrada.

| Caso de uso | Entradas actuales | Hogar propuesto | Transacción | Riesgo | Evidencia |
|---|---|---|---|---|---|
| Crear/editar actividad del cuaderno | 14 formularios, API store/update, `QuickEntry` | `NotebookActivityService::create(User, type, activity, detail)` y `update(...)`, con el `match` de detalle de la API movido al servicio; `QuickEntry` limitado a `observation` o por el mismo método | Sí, incluido `CrewMember` | Medio: cambia reglas de la API móvil (campos PAC) | NEG-3, NEG-4 |
| Movimiento de stock fitosanitario | 6 escritores | `PhytosanitaryStockService` (E-6): `receive`, `consume` (FIFO, `lockForUpdate`), `adjust`, `archive` y `syncForTreatment` (diferencia real, cambio de producto, reposición) | Sí | Medio-alto (cantidades reales); tests existentes en `tests/Feature/Viticulturist/Inventory` y `PhytosanitaryTreatmentObserverTest` | NEG-1, F-4 |
| Compra/ajuste de insumo | `WithSupplyPurchase`, `Supplies/Edit` | Método `Supply::registerPurchase()` o en el servicio anterior si se decide un libro común | Sí | Bajo | NEG-2 |
| Vincular entrega↔recepción | `CreateDelivery`, `HarvestObserver` ×2 | `HarvestDeliveryLinker` (E-8): `linkFromDelivery`, `linkFromReception`, `resync`, constante del umbral, mismo filtro de descalificadas | Sí | Medio (notificaciones a bodega) | NEG-7 |
| Confirmar entrega de venta de uva | `HarvestSale/Index::markDelivered` | Dejar solo el observer → `ContainerStockService::confirmSale`; retirar `sellHarvestStock` | Ya existe | Bajo-medio | NEG-8, F-5 |
| Emitir factura | `Invoices/Index::emitir`, `Edit::markAsSent`, observer | `InvoiceService::issue(Invoice, date)` con guarda `draft` | Sí | Bajo | NEG-9, BUG-1 |
| Estadísticas financieras | `FinancialStats`, `FinancialStatsController` | `FinancialStatsService::forUser(User, int $year)` (nuevo: 2 entradas con divergencia verificada) | No aplica | Bajo (solo lectura; cambia cifras del móvil) | NEG-10, F-7 |
| Presentar declaración PAC | `Declarations/Index`, `Show` | `PacDeclarationService::submit()` | Sí | Bajo | NEG-11 |
| Resolver/activar/cerrar campaña | 39 llamadas, `Campaign/Index`, `CampaignSign`, API `lock` | `CampaignService::activeFor(User)` (solo lectura), `activate()`, `signMid()`, `close()`; `getOrCreate` solo en escrituras | Sí | Medio (toca 39 sitios; hacerlo por oleadas) | NEG-12, E-4 |
| Aprobar/rechazar/revocar acceso al cuaderno | `WineryAccess`, `Denomination` | `NotebookAccessService` (E-12) | Sí | Bajo | NEG-13 |
| Solicitar informe oficial | `confirmAndGenerateReport`, `generateReport`, job | `OfficialReportService::request()` (valida y despacha); retirar el camino síncrono | Sí | Medio | NEG-14 |
| Plazo de seguridad a una fecha | 8 cálculos | `WithdrawalPeriodValidator` (todos los tratamientos, no solo el último) apoyado en `PhytosanitaryTreatment::safeHarvestDate` | No aplica | Bajo | NEG-5 |
| Límite de cosecha | 4 pantallas | `PlotPlanting::effectiveHarvestLimitKg` (existe) también en `ShowHarvest` | No aplica | Bajo | NEG-6 |

## 6. Lo que no se propone

- Repositories ni una Action por entidad: el patrón vivo es Service (doc 04 §3) y las 5 Actions existentes no tienen llamadores (`DeleteActivityAction` incluido).
- Unificar facturas de viticultor y productor en una base: la convención las excluye; solo se propone extraer la emisión.
- Mover lógica de stock de bodega (`ContainerStockService`) a nuevos servicios en esta fase: su tamaño es deuda (G-14), pero el riesgo de tocarlo supera el beneficio hasta tener tests de contenedor.

## 7. Límites de esta auditoría

- No se ha ejecutado código, tests, consultas ni la aplicación; los efectos en ejecución (pérdida de actualización, 500, notificaciones) se deducen del código.
- Los recuentos (39 llamadas, 28 `Auth::id()`, 14 consumidores) son por `grep`: no incluyen referencias dinámicas.
- No se han releído los dominios de recursos (Containers, Machinery, RemoteSensing) ni los informes de cuenta/suscripción; para ellos rigen los informes C y D del doc 01.
- Las decisiones de negocio (si un viticultor puede marcar una declaración como aceptada, si cerrar campaña debe bloquear el cuaderno, si la baja por pérdida cuenta como consumo) están marcadas H y requieren al propietario.
