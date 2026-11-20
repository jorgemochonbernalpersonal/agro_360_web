# 01 · Inventario funcional del rol viticultor

> Estado: auditoría de solo lectura (2026-11-19) · rama staging · HEAD 864d5dee · la auditoría original no ejecutó código ni tests.
> **Estado actualizado el 20/11/2026:** S-9, S-11 e INV-11 (BUG-24) están corregidos y se anota el nuevo recuento de `#[Locked]`; el estado consolidado está en [10](10-roadmap-consolidacion.md) §3. Niveles: **L** leído, **H** hipótesis, **R** reproducido con una prueba ejecutada (definiciones en [10](10-roadmap-consolidacion.md) §3). El resto conserva el inventario del 2026-11-19.

Versión actual y verificada del inventario. No repite los informes previos: los enlaza y marca qué ha cambiado desde la base `a3aadd7c`.

- Radiografía previa (IDs **S-n** seguridad, **F-n** bugs): [../01-radiografia-viticultor.md](../01-radiografia-viticultor.md)
- Mapa de dependencias y middleware: [../02-mapa-dependencias.md](../02-mapa-dependencias.md)
- Inventario de reutilización (IDs **E-n**): [../03-inventario-reutilizacion.md](../03-inventario-reutilizacion.md) · Plan: [../05-plan-incremental.md](../05-plan-incremental.md) · Fase 0: [../06-fase0-seguridad.md](../06-fase0-seguridad.md)
- Auditoría global (IDs **G-n**): [../global/05-problemas-encontrados.md](../global/05-problemas-encontrados.md) · Componentes: [../global/03-componentes-y-servicios.md](../global/03-componentes-y-servicios.md)
- Auditoría de componentes de esta carpeta (IDs **CMP-n**): [02-auditoria-componentes.md](02-auditoria-componentes.md)

## 0. Leyenda

| Término | Significado |
|---|---|
| **EXISTE** | Verificado en código: ruta o inclusión, componente y vista presentes |
| **INCOMPLETA** | La pantalla promete algo que el código no hace (estado sin efecto, botón sin método, marca «Pronto») |
| **SIN USO** | Sin ruta, sin `@livewire`/`<livewire:>` y sin referencia PHP (búsqueda en `app`, `routes`, `resources`) |
| **PROPUESTA** | Recomendación; no existe |
| Producer «sí =» | La misma clase está registrada en `routes/producer.php` con el mismo sufijo (`producer.<sufijo>`) |
| Ruta | Nombre sin el prefijo `viticulturist.` salvo que se indique otro (`plots.*`, `remote-sensing.*`…) |
| ✔ | Hallazgo previo corregido después de `a3aadd7c` (commit indicado en §9) |
| **INV-n** | Hallazgo nuevo de este documento (§8) |

## 1. Cifras clave (medidas en HEAD)

| Métrica | Valor |
|---|---|
| Ficheros en `app/Livewire/Viticulturist` | 220: 206 clases concretas, 5 abstractas (3 bases de rol + `AbstractActivityForm/Index`), 9 traits locales · 27 773 líneas PHP |
| Vistas en `resources/views/livewire/viticulturist` | 220 ficheros · 39 739 líneas (37 337 de vistas de componente; el resto, parciales y huérfanas) |
| Clases enrutadas | 180: 177 en `viticulturist.*` y 3 solo en `remote-sensing.*`; `PlotEnvironments\Index` también en `winery.*` |
| Rutas `viticulturist.*` | 200 GET: 178 Livewire del rol, 4 `Clients\*`, 3 `Winery\*`, 15 controladores o closures. 0 rutas mutantes |
| Reutilizadas por producer | 163 vía `producer.*` + 3 vía `remote-sensing.*` + 10 embebidas en vistas compartidas = **176** |
| Exclusivas del viticultor (enrutadas) | 14 (§3, columna Producer = no) |
| Embebidas sin ruta | 15 (§4) |
| Sin uso | 11 clases (1 430 PHP + 1 671 Blade) + 6 vistas sin componente (600 líneas) + 1 trait local (§5) |
| Endpoints API `api/v1/viticulturist/*` | 110 (68 lectura, 42 escritura); 4 con `require.ability` (§7) |
| Tests | `tests/Feature/Viticulturist`: 153 ficheros, ≈1 033 casos · `tests/Feature/Producer`: 17 ficheros, ≈118 casos |
| `#[Locked]` en el rol | 1 (`Machinery\Edit`, Fase 0); 2 desde SEG-1 (`RemoteSensing\Dashboard`) |

## 2. Puertas de acceso por grupo de rutas

Todas las rutas web del rol pasan antes por `web, Authenticate, CheckCanLogin, EnsurePasswordIsChanged, RequirePasswordChange, EnsureEmailIsVerified`.

| Grupo (fichero) | Middleware de rol/plan | Rutas | Contenido |
|---|---|---|---|
| Plan básico (`routes/viticulturist.php:46-125`) | `role:viticulturist,producer` | 48 | Dashboard, calendario, entrada rápida, ajustes, soporte, campañas, cuaderno completo, fenología, plagas, acceso/solicitudes/avisos de bodega |
| Plan básico + bodega (`:116`) | `+ require.winery` | 2 | `harvests.{index,show}` (consulta de entregas) |
| Denominación (`:62`) | `+ require.supervisor` | 1 | `denomination.index` |
| Plan completo (`:128-467`) | `+ require.ability:financial_stats` | 136 | Todo lo demás: PAC, normativa, sostenibilidad, recursos, facturación, notificaciones, informes |
| Plan completo + bodega | `+ require.ability:financial_stats + require.winery` | 13 | Entregas (operaciones), cosecha comercializada, contenedores, liquidaciones, trazabilidad |
| Parcelas y clientes (`routes/plots.php:14`, `clients.php:13`) | `role:admin,supervisor,winery,viticulturist,producer` + `can:` por ruta | 9 + 5 | CRUD de parcelas y plantaciones, gestión territorial; clientes |
| SIGPAC (`routes/sigpac.php:10,27`) | lectura: ninguno; escritura: `role:admin` | 4 + 2 | Códigos y usos SIGPAC; alta/edición solo admin |
| Teledetección (`routes/remote-sensing.php:20`) | `require.ability:remote_sensing, role:viticulturist,producer,winery` | 11 | 3 Livewire + informes y exportes |
| API (`routes/api.php`) | `ApiRole:viticulturist,producer`; plan solo en 4 endpoints | 110 | Ver §7 (S-12) |

Notas: `require.ability:financial_stats` actúa como bandera genérica de «plan completo», no solo de estadísticas. En el productor, 296 de sus 349 rutas pasan por la misma puerta. `viticulturist.dashboard` admite también al productor por el grupo `role:viticulturist,producer`, aunque tenga panel propio.

## 3. Inventario por dominio funcional

Las tripletas CRUD se agrupan en una fila (`{Index,Create,Edit}`). «Sin test» significa que ningún test nombra la clase ni su ruta (detalle en [02 §4.6](02-auditoria-componentes.md)).

### 3.1 Inicio y operativa diaria

| Pantalla | Componente | Ruta | Estado | Producer | Problemas | Reutilización |
|---|---|---|---|---|---|---|
| Panel principal | `Dashboard` | `dashboard` | EXISTE | no (`Producer\Dashboard`) | E-4; sin test de componente | Específico de rol; embebe 5 componentes (§4) |
| Calendario | `Calendar` + `WithCalendar{Activities,Events,Helpers}` | `calendar` | EXISTE | sí = | F-6, E-15 | 3 traits con un único consumidor |
| Entrada rápida | `QuickEntry` | `quick-entry` | INCOMPLETA: crea la actividad sin fila de detalle | sí = | S-14, E-7 | Tercer punto de alta de actividad (formularios, API, este) |
| Notificaciones | `Notifications\Index` | `notifications.index` | EXISTE | sí = | INV-5 | Convive con la campana `App\Livewire\Notifications` y con `WineryMessages` |

### 3.2 Campañas

| Pantalla | Componente | Ruta | Estado | Producer | Problemas | Reutilización |
|---|---|---|---|---|---|---|
| Campañas (CRUD y ficha) | `Campaign\{Index,Create,Edit,Show}` | `campaign.{index,create,edit,show}` | EXISTE | sí = | E-4; ternarios de rol inline; Show sin test | `CampaignService`, Policy `Campaign` |
| Comparativa de campañas | `CampaignComparison\Index` | `campaign-comparison` | EXISTE | sí = | Consultas inline; sin test (solo barrido producer) | — |
| Documentos de campaña | `CampaignDocuments\Index` + `CampaignDocumentController@download` | `campaign-documents.{index,download}` | EXISTE | sí = | Trait deprecado; sin test | — |
| Firma y cierre | `CampaignSign\Index` | `campaign-sign.index` | EXISTE (firma y bloquea la campaña, `Index.php:112-116`) | sí = | Sin test pese a ser una acción legal | — |
| Plan de trabajos | `PlannedWorks\{Index,Create,Edit}` | `planned-works.*` | EXISTE | sí = | E-2; **0 tests** | Bases de rol |

### 3.3 Parcelas, viñedo, SIGPAC y plantaciones

| Pantalla | Componente | Ruta | Estado | Producer | Problemas | Reutilización |
|---|---|---|---|---|---|---|
| Parcelas: listado, ficha, alta, edición, mapa | `Plots\{Index,Show,Create,Edit,MapExplorer}` | `plots.{index,show,create,edit,map}` | EXISTE | sí (`producer.plots.*`; también `winery.plots.*`) | S-13/G-4 (mitigado en 35b4fd21: ya no sobrescribe la fila ajena, sigue sin `can('update')`); G-3 parcial ✔; G-8; G-15 | Compartido por 5 roles |
| Plantaciones | `Plots\Plantings\{Index,Create,Edit}` | `plots.plantings.*` | EXISTE | sí (`producer.plots.plantings.*`) | — | Compartido |
| Historial de una parcela | `Viticulturist\Plots\PlotAuditHistory` | embebido en `plots/index.blade.php:426` | EXISTE | sí (vista compartida) | INV-8; sin test | Clase de rol dentro de una vista de 5 roles |
| SIGPAC (consulta) | `Sigpac\{CodesIndex,UsesIndex}` + `MunicipalityMapController` | `sigpac.{codes,uses,municipality-map}` | EXISTE | sí (compartida) | — | Escritura solo admin (`sigpac.codes.{create,edit}`) |
| Gestión territorial | `Settings\TerritorialManagement` | `plots.territory` | EXISTE | sí (compartida) | 357 líneas | Compartido |
| Mapa unificado | `MapController` | `map`, `map.municipality` | EXISTE | sí | — | Controlador compartido |
| Entorno de parcelas | `PlotEnvironments\{Index,Create,Edit}` | `plot-environments.*` | EXISTE | sí = | F-2, F-3, E-2; **INV-2** (uso desde bodega) | `Index` también en `winery.plot-environments.index` |
| Explotación SIEX/REA y DGC | `Exploitations\{Index,Create,Edit}` | `exploitations.*` | EXISTE | sí = | F-2, E-2; trait deprecado en Index | — |

### 3.4 Cuaderno de campo

| Pantalla | Componente | Ruta | Estado | Producer | Problemas | Reutilización |
|---|---|---|---|---|---|---|
| Hub del cuaderno | `DigitalNotebook` | `digital-notebook` | EXISTE | sí = | — | `AgriculturalActivityRepository` |
| Tratamientos fitosanitarios | `TreatmentIndex`, `CreatePhytosanitaryTreatment`, `EditPhytosanitaryTreatment` | `digital-notebook.treatment.{index,create,edit}` | EXISTE | sí = | S-10, F-4, F-9, E-3, E-11 | Base de dominio `AbstractActivityForm/Index` |
| Fertilización, riego, labores, observación, poda, post-vendimia | `{Fertilization,Irrigation,CulturalWork,Observation,Pruning,PostHarvest}Index` + `Create*`/`Edit*` | `digital-notebook.{fertilization,irrigation,cultural,observation,pruning,post-harvest}.{index,create,edit}` | EXISTE | sí = | S-10, F-9, E-3; sus 6 Index sin test propio | 18 subclases; una vista de listado compartida (`activity-index`) |
| Rendimientos estimados | `DigitalNotebook\EstimatedYields\{Index,Create,Edit}` | `digital-notebook.estimated-yields.*` | EXISTE | sí = | Ternario de rol inline; Index sin test | Trait `WithEstimatedYieldForm` |
| Fenología | `Phenology\{Index,Create,Edit}` | `phenology.*` | EXISTE | sí = | S-11 (API); trait deprecado; `abort` inline | — |
| Actividades de campo (agregado) | `Winery\FieldActivities\Index` | `field-activities.index` | EXISTE | sí (`producer.field-activities.index`) | — | Componente de bodega con rama «solo viticultor» |
| Historial de una actividad | `DigitalNotebook\ActivityAuditHistory` | — | SIN USO | — | — | Gemelo de `PlotAuditHistory`, que sí se usa |

### 3.5 Vendimia, cosechas y entregas

| Pantalla | Componente | Ruta | Estado | Producer | Problemas | Reutilización |
|---|---|---|---|---|---|---|
| Cosecha en el cuaderno | `CreateHarvest`, `ShowHarvest`, `EditHarvest` | `digital-notebook.harvest.{create,show,edit}` | EXISTE | sí = | S-10, E-11 | `WithHarvestFormFields`, `WithHarvestControlPanel`, `HarvestNotebookService` |
| Mis entregas (consulta) | `Harvests\{Index,Show}` | `harvests.{index,show}` | EXISTE | sí = | Show sin test | Policy `viewHarvestSummary` |
| Entregas: alta, edición, PDF, albarán | `Harvests\{CreateDelivery,EditDelivery}` + `HarvestsPdfController`, `HarvestDeliveryAlbaranController` | `harvests.{delivery.create,delivery.edit,export-pdf,delivery.albaran}` | EXISTE | sí = | G-13/E-8; alta sin Policy | — |
| Declaración de vendimia | `HarvestDeclarations\{Index,Create,Edit}` | `harvest-declarations.*` | EXISTE (registro; no genera documento) | sí = | S-15, F-2 | Piloto propuesto ([05 §4](../05-plan-incremental.md)) |
| Subproductos de vendimia | `HarvestByproducts\{Index,Create,Edit}` | `harvest-byproducts.*` | EXISTE | sí = | F-2, E-2 | — |
| Cosecha comercializada | `MarketedHarvests\{Index,Create,Edit}` | `marketed-harvests.*` | EXISTE | sí = | F-2, E-2 | — |
| Trazabilidad de uva | `GrapeTraceability\Index` | `grape-traceability` | EXISTE | sí = | Sin test (solo barrido producer) | — |
| Contenedores de vendimia | `Containers\{Index,Create,Edit,Show}` | `containers.*` | EXISTE | no | `ContainerPolicy` sin usar; Show sin test | — |

### 3.6 PAC y declaraciones

| Pantalla | Componente | Ruta | Estado | Producer | Problemas | Reutilización |
|---|---|---|---|---|---|---|
| Resumen PAC | `Pac\Dashboard` | `pac.dashboard` | EXISTE | sí = | — | — |
| Superficies elegibles | `Pac\Surfaces\Index` | `pac.surfaces.index` | EXISTE | sí = | — | Base de rol |
| Declaraciones PAC y PDF | `Pac\Declarations\{Index,Create,Edit,Show}` + `PacDeclarationPdfController` | `pac.declarations.{index,create,edit,show,pdf}` | EXISTE | sí = | S-4 ✔, S-7 ✔ (declaraciones); CMP-8 | `PacDeclarationService` |
| Eco-regímenes | `Pac\EcoSchemes\Index` | `pac.eco-schemes.index` | EXISTE | sí = | — | — |
| Historial de ayudas | `Pac\Payments\Index` (alta y edición en modal) | `pac.payments.index` | EXISTE | sí = | S-7 abierto en pagos (`declaration_id` con `exists` global, `Payments/Index.php:156`) | — |
| Cumplimiento del cuaderno | `PacComplianceDashboard` | `pac-compliance` | EXISTE | sí = | Vista de 375 líneas | `PacComplianceValidator`, `WithdrawalPeriodValidator` |
| Exportaciones CUE/SIEX | `CueExports\{Index,Create,Edit}` | `cue-exports.*` | INCOMPLETA: «generada/enviada» solo cambia el estado | sí = | F-8, F-2 | — |

### 3.7 Sanidad vegetal, insumos y almacén

| Pantalla | Componente | Ruta | Estado | Producer | Problemas | Reutilización |
|---|---|---|---|---|---|---|
| Gestión de plagas (catálogo) | `PestManagement\{Index,Show}` | `pest-management.{index,show}` | EXISTE | sí = | INV-9 | Catálogo global |
| Alertas fitosanitarias | `PhytosanitaryAlerts\{Index,Create,Edit}` | `phytosanitary-alerts.*` | EXISTE | sí = | E-2 | — |
| Productos fitosanitarios | `PhytosanitaryProducts\{Index,Create,Edit}` | `phytosanitary-products.*` | EXISTE | sí = | E-2 (vistas que difieren en 6 líneas) | Sin base (propiedad `user_id`) |
| Almacén de insumos (hub y compras) | `Warehouse\Index` + `WithSupplyPurchase` | `warehouse.index` | EXISTE | sí = | S-6, E-6; sin test (solo barrido producer) | — |
| Stock fitosanitario y exportación | `Inventory\{CreateStock,EditStock,ConsumeStock,Movements,Analytics}` + `InventoryExportController` | `warehouse.stock.{create,edit,consume,movements,analytics,export}` | EXISTE | sí = | S-5, F-4, E-6; Movements sin test | `InventoryAnalyticsService` |
| Insumos y almacenes | `Supplies\{Create,Edit}`, `Warehouses\{Create,Edit}` | `warehouse.{supplies,warehouses}.{create,edit}` | EXISTE | sí = | Edit sin test | — |

### 3.8 Maquinaria, equipos y personal

| Pantalla | Componente | Ruta | Estado | Producer | Problemas | Reutilización |
|---|---|---|---|---|---|---|
| Maquinaria | `Machinery\{Index,Create,Edit,Show}` | `machinery.*` | EXISTE | sí = | S-3 ✔; Show sin test | Policy `Machinery` |
| Equipos de aplicación (ITEAF) | `FieldEquipment\{Index,Create,Edit}` | `field-equipment.*` | EXISTE | sí = | F-2 | — |
| Aplicadores ROPO | `FieldApplicators\{Index,Create,Edit}` | `field-applicators.*` | EXISTE | sí = | F-2 | — |
| Personal (cuadrillas y viticultores) | `Personal\{UnifiedIndex,Create,Show,Edit}` | `personal.{index,create,show,edit}` + redirección `personal.workers` | EXISTE | sí = | Show/Edit sin test | Policy `Crew` |
| Sub-viticultores | `Viticulturists\{Create,Edit}` | `personal.viticulturist.{create,edit}`, `viticulturists.create` + redirección `viticulturists.index` | EXISTE | no | S-9 | Tres implementaciones de invitación ([03 §1.8](../03-inventario-reutilizacion.md)) |
| Subcontratación | `Subcontracting\{Index,Create,Edit}` | `subcontracting.*` | EXISTE | sí = | — | — |
| (restos) | `Personal\Index`, `Personal\Workers\Index`, `Viticulturists\Index` + `Traits\WithViticulturistInvitation` | — | SIN USO | — | §5 | — |

### 3.9 Teledetección y clima

| Pantalla | Componente | Ruta | Estado | Producer | Problemas | Reutilización |
|---|---|---|---|---|---|---|
| Panel ejecutivo | `RemoteSensing\ExecutiveDashboard` + `HasSummaryCards` | `remote-sensing.dashboard` | EXISTE | sí (ruta compartida, también bodega) | S-2 ✔; G-11 (caché por parcela sin usuario) | — |
| Análisis avanzado (13 pestañas) | `RemoteSensing\Dashboard` + 4 traits `Has*` | `remote-sensing.{advanced,detail}` | EXISTE | sí (compartida) | Sin test de componente | 14 servicios de `Services/RemoteSensing` |
| Análisis por parcela | `RemoteSensing\PlotAnalysis` | `remote-sensing.plot` | EXISTE | sí (compartida) | — | `authorize('view')` |
| Tarjetas embebidas (9) | §4 | — | EXISTE; `PlotIrrigationCard` INCOMPLETA (INV-1) | sí | Ninguna con test | 2 de ellas en `plots/show` (5 roles) |
| Tarjetas sin uso (4) | `AdvancedAnalysisCard`, `AlertsWidget`, `DashboardWidget`, `VigorMapCard` | — | SIN USO | — | §5 | — |
| Informes y exportes | closures `remote-sensing.report.{plot,global}`, `RemoteSensingExportController`, `Api\RemoteSensingController` | `remote-sensing.{report.*,export.*,api.*}` | EXISTE | sí | Lógica en closures de `routes/remote-sensing.php:39-62` | — |
| Meteorología | `Winery\Meteorology\Index` | `meteorology.index` | EXISTE | no (`Producer\Meteorology`, copia G-19) | G-19 | Componente de bodega usado por el viticultor |

### 3.10 Facturación, clientes y costes

| Pantalla | Componente | Ruta | Estado | Producer | Problemas | Reutilización |
|---|---|---|---|---|---|---|
| Facturas y albaranes | `Invoices\{Index,Create,Edit,Show}` + `InvoicePdfController` | `invoices.{index,create,edit,show,pdf,delivery-note-pdf}` | EXISTE (sin entrada de menú, INV-6) | sí = | F-1, E-10, G-18; Show sin test | `InvoiceService`, 7 traits |
| Facturar cosecha | `Invoices\Harvest\Index` | `invoices.harvest.index` | EXISTE (sin menú) | sí = | — | — |
| Facturas de venta de cosecha | `Billing\HarvestSale\{Index,Create,Edit}` + PDF y albarán | `invoices.harvest-sale.*` | EXISTE | sí = | F-5, G-15 | `WithHarvestSale*` |
| Liquidaciones de bodega | `Invoices\GrapePurchase\Index` | `invoices.grape-purchase.index` | EXISTE | no | Sin test | Base de rol |
| Clientes | `Clients\{Index,Create,Show,Edit}` | `viticulturist.clients.*` y `clients.*` | EXISTE | sí (`producer.clients.*`) | — | Compartido por 5 roles |
| Estadísticas financieras | `FinancialStats` | `financial-stats` | EXISTE | sí (`producer.financial-stats.index`, sufijo distinto) | F-7, G-15 | — |
| Costes por parcela | `PlotCosts\{Index,Create,Edit}` | `plot-costs.*` | EXISTE | sí = | INV-11 | — |
| VeriFactu | `Winery\Verifactu\Dashboard` | `verifactu.index` | INCOMPLETA: el menú lo marca «Pronto» con la ruta activa | sí (`producer.verifactu.index`) | INV-3 | Componente de bodega |

### 3.11 Cuenta, soporte y relación con bodegas

| Pantalla | Componente | Ruta | Estado | Producer | Problemas | Reutilización |
|---|---|---|---|---|---|---|
| Configuración (pestañas) | `Settings` + `<livewire:notification-preferences>` | `settings` + redirecciones `/settings/{taxes,invoicing}` | EXISTE | no (`Producer\Settings`, copia) | G-19, E-14; sin test | 5 traits `WithSettings*` compartidos con producer |
| Ajustes antiguos | `Settings\{Invoicing,Taxes}` | — | SIN USO | — | §5 | — |
| Perfil y suscripción | `Profile\Edit`, `Subscription\Manage` | `profile.edit`, `subscription.manage` | EXISTE | sí (compartidas) | PayPal inline | Compartidos |
| Soporte | `Support\{Index,CreateTicket}` | `support.{index,create}` | EXISTE | sí = | S-1 ✔; CreateTicket sin test | — |
| Acceso de bodegas al cuaderno | `WineryAccess\Index` | `winery-access.index` | EXISTE | no | E-12 | — |
| Solicitudes de bodega | `WineryRequests\Index` | `winery-requests.index` | EXISTE (sin menú; solo enlace de notificación) | no | INV-6; sin test; afectado por el rediseño de vinculaciones ([../global/11](../global/11-diseno-vinculaciones-con-consentimiento.md)) | — |
| Comunicación con bodega | `WineryMessages\Index` | `winery-messages.index` | EXISTE (bandeja de solo lectura) | no | INV-4 | — |
| Avisos de bodegas | `Announcements\Index` | `announcements` | EXISTE | no | Sin test | Base de rol |
| Mi denominación | `Denomination\Index` | `denomination.index` | EXISTE | no | E-12 | — |

### 3.12 Normativa e informes

| Pantalla | Componente | Ruta | Estado | Producer | Problemas | Reutilización |
|---|---|---|---|---|---|---|
| Informes oficiales, descarga y vista previa | `OfficialReports\{Index,Create}` + 3 traits locales + `OfficialReportController` | `official-reports.{index,create,download,preview}` | EXISTE | sí = | S-8 | `OfficialReportService`, `GenerateOfficialReportJob` |
| Certificaciones y sellos | `Certifications\{Index,Create,Edit}` | `certifications.*` | EXISTE | sí = | F-2 | Citada como referencia en `CONVENTIONS.md`, pero con F-2 |
| Autorizaciones comerciales | `CommercialAuthorizations\{Index,Create,Edit}` | `commercial-authorizations.*` | EXISTE | sí = | F-2 | — |
| Asesorías técnicas | `AdvisoryMemberships\{Index,Create,Edit}` | `advisory-memberships.*` | EXISTE | sí = | F-2 | — |
| Seguros agrarios | `AgriInsurance\{Index,Create,Edit}` | `agri-insurance.*` | EXISTE | sí = | INV-11 | `indexRoute()` con sufijo correcto |

### 3.13 Sostenibilidad: agua, energía, residuos, biodiversidad y suelos

Las 8 tripletas extienden las bases de rol, tienen test y el productor las reutiliza; se diferencian solo en el modelo.

| Pantalla | Componente | Ruta | Estado | Producer | Problemas |
|---|---|---|---|---|---|
| Registro de agua y concesiones | `WaterConcessions\{Index,Create,Edit}` | `water-concessions.*` | EXISTE | sí = | F-2, E-2 |
| Consumo energético y huella | `EnergyUsages\{…}` | `energy-usages.*` | EXISTE | sí = | F-2, E-2 |
| Gestión de residuos | `ResidueManagements\{…}` | `residue-managements.*` | EXISTE | sí = | F-2, E-2 |
| Análisis de residuos | `ResidueAnalyses\{…}` | `residue-analyses.*` | EXISTE | sí = | F-2, E-2 |
| Biodiversidad y cubiertas | `BiodiversityRecords\{…}` | `biodiversity-records.*` | EXISTE | sí = | E-2 |
| Análisis de suelo | `SoilAnalyses\{…}` | `soil-analyses.*` | EXISTE | sí = | E-2 |
| Plan de fertilización | `FertilizationPlans\{…}` | `fertilization-plans.*` | EXISTE | sí = | F-2 |
| Envases fitosanitarios (SIGFITO) | `ContainerReturns\{…}` | `container-returns.*` | EXISTE | sí = | F-2 |

## 4. Componentes embebidos sin ruta (15)

| Componente | Se incluye en | PHP / Blade | Visible para |
|---|---|---|---|
| `OnboardingWelcome`, `OnboardingChecklist` | `viticulturist/dashboard.blade.php` | 45/124 · 175/108 | Viticultor (el productor tiene su clon, G-19) |
| `AnnouncementsBanner` | ídem | 35/33 | Viticultor |
| `PlotsDashboard`, `PlantingsDashboard` | ídem | 88/68 · 186/205 | Viticultor |
| `Plots\PlotAuditHistory` | `plots/index.blade.php:426` | 177/117 | 5 roles |
| `RemoteSensing\PlotNdviCard`, `PlotWeatherCard` | `plots/show.blade.php` | 128/241 · 128/193 | 5 roles (dependencia compartido → rol) |
| `RemoteSensing\PlotIrrigationCard`, `PlotYearComparison`, `PlotImageHistory` | `remote-sensing/plot-analysis.blade.php` | 37/116 · 62/214 · 50/141 | Viticultor, productor, bodega |
| `RemoteSensing\SpectralBandsCard`, `OfficialLaiCard` | `remote-sensing/tabs/satellite.blade.php` | 145/124 · 133/169 | ídem |
| `RemoteSensing\SmapSoilCard`, `ThermalStressCard` | `tabs/soil`, `tabs/thermal` | 148/126 · 167/161 | ídem |

Ninguno de los 15 tiene un test que lo nombre. El panel `Dashboard` que embebe los cinco primeros solo aparece en tests de redirección de autenticación.

## 5. Capa sin uso (verificada)

| Elemento | PHP / Blade | Evidencia |
|---|---|---|
| `Personal\Index` | 100/150 | Sin ruta; **tiene test propio** (`tests/Feature/Viticulturist/Personal/IndexTest.php`), que habría que retirar con él |
| `Personal\Workers\Index` | 270/188 | Sin ruta; `personal.workers` redirige a `personal.index` (`routes/viticulturist.php:296`) |
| `Viticulturists\Index` + `Traits\WithViticulturistInvitation` (110) | 205/149 | Sin ruta; `viticulturists.index` es una redirección (`:286`) |
| `Settings\Invoicing`, `Settings\Taxes` | 135/221 · 116/130 | Sin ruta; las URL redirigen a pestañas de `Settings` (`:52-57`) |
| `DigitalNotebook\ActivityAuditHistory` | 159/125 | Sin ruta ni inclusión |
| `UnderConstruction` | 35/105 | Sin ruta ni inclusión (su gemelo de Winery sí se usa) |
| `RemoteSensing\VigorMapCard` | 196/165 | Retirada de la pestaña de satélite en `7b117767`; la clase quedó |
| `RemoteSensing\AdvancedAnalysisCard`, `AlertsWidget`, `DashboardWidget` | 81/269 · 39/66 · 94/103 | Sin inclusión; las dos primeras llaman además a `loadData`, que no existe |
| Vistas sin componente | 389 + 108 + 103 | `digital-notebook/containers/{index,create,edit}`, `field-applicators/_form`, `field-equipment/_form`, `personal/viticulturist/create` |

Corrección a los documentos previos: `PlotAuditHistory` **sí** se usa (doc 02 §5 y doc 03 §4 lo daban por huérfano) y los parciales `_form` de aplicadores y equipos **no** se incluyen en ninguna vista (doc 03, Parte II, decía que sí).

## 6. Funcionalidades incompletas

| Funcionalidad | Qué promete | Qué hace | Evidencia | ID |
|---|---|---|---|---|
| Exportaciones CUE/SIEX | Generar y enviar el fichero al MAPA | Solo cambia `status` a `generated`/`sent` | `CueExports/Index.php:12-36` | F-8 |
| Entrada rápida | Registrar una actividad del cuaderno | Crea la actividad sin detalle ni validación de tipo | `QuickEntry.php:44-69` | S-14 |
| Bloqueo automático de actividades | La UI anuncia bloqueo por antigüedad | `activities:lock-old` existe pero no está programado | `AbstractActivityForm.php:154-156`; `routes/console.php` | F-9 |
| Botón «Actualizar» de riego | Recargar la recomendación | `wire:click="loadData"`; el método es `reloadData` | `plot-irrigation-card.blade.php:6`; `PlotIrrigationCard.php:28` | INV-1 |
| VeriFactu del viticultor | Menú: «Pronto» | Ruta activa con envío real a la AEAT | `ViticulturistMenu.php:120`; `routes/viticulturist.php:431` | INV-3 |
| Comunicación con bodega | Comunicación bidireccional | Bandeja de 4 tipos de notificación, sin respuesta | `WineryMessages/Index.php:23-49` | INV-4 |
| Enlace de poda en el calendario | Editar la poda | Lleva a `cultural.edit`, que exige tipo `cultural` | `calendar.blade.php:308` | F-6 |

## 7. API móvil por dominio (`api/v1/viticulturist/*`)

| Dominio | Endpoints | Lectura / escritura | Recursos | Sin equivalente en API |
|---|---|---|---|---|
| Inicio | 1 | 1/0 | `dashboard` | calendario, entrada rápida |
| Campañas | 9 | 6/3 | `campaigns` (incl. `lock`), `campaign-documents`, `planned-works` | firma de campaña, comparativa |
| Parcelas | 12 | 9/3 | `plots` (incl. `PUT`), `plantings`, `plot-environments`, `exploitations` | alta de parcela y de plantación |
| Cuaderno | 11 | 5/6 | `notebook` (CRUD + por tipo), `notebook/estimated-yields`, `phenology` | — (alta sin transacción, E-7) |
| Vendimia | 8 | 5/3 | `harvest-declarations`, `harvest-byproducts`, `marketed-harvests`, `harvests/picker`, `grape-traceability` | entregas a bodega, contenedores |
| PAC | 4 | 4/0 | `pac-declarations`, `pac-payments`, `compliance`, `cue-exports` | alta/edición de declaraciones |
| Sanidad e insumos | 8 | 5/3 | `pests`, `phytosanitary-alerts`, `phytosanitary-products`, `warehouse` | stock (consumo, movimientos) |
| Recursos | 10 | 5/5 | `machinery`, `crews`, `field-applicators`, `field-equipment`, `subcontracting` | sub-viticultores |
| Teledetección y clima | 4 | 4/0 | `ndvi`, `remote-sensing`, `plots/{plot}/ndvi`, `weather` | — |
| Facturación | 7 | 5/2 | `harvest-sale-invoices`, `grape-purchase-invoices`, `clients`, `financial-stats`, `plot-costs` | CRUD de facturas, ajustes de facturación |
| Cuenta y bodegas | 11 | 6/5 | `notifications`, `announcements`, `winery-access`, `winery-messages`, `denomination`, `support-tickets` | aprobar/revocar acceso, solicitudes de bodega |
| Normativa | 9 | 5/4 | `official-reports`, `certifications`, `commercial-authorizations`, `advisory-memberships`, `agri-insurances` | generar informes oficiales |
| Sostenibilidad | 16 | 8/8 | los 8 recursos, `index` + `store` | edición y borrado |
| **Total** | **110** | **68/42** | 56 segmentos, 1 controlador por recurso | |

Solo `financial-stats`, `ndvi`, `remote-sensing` y `plots/{plot}/ndvi` aplican `require.ability` (S-12). Casi toda la escritura es solo alta (`store`); el cuaderno es el único recurso con `update` y `destroy`.

## 8. Hallazgos nuevos (INV-n)

Verificación: **E** = lectura estática con evidencia; **H** = hipótesis fuerte que conviene confirmar con un test.

| ID | Hallazgo | Evidencia | Ver. |
|---|---|---|---|
| INV-1 | El botón «Actualizar» de `PlotIrrigationCard` invoca un método inexistente: error de Livewire al pulsarlo | `plot-irrigation-card.blade.php:6` (`loadData`) frente a `PlotIrrigationCard.php:28` (`reloadData`) | E |
| INV-2 | `winery.plot-environments.index` reutiliza `Viticulturist\PlotEnvironments\Index` sin adaptarlo: (a) la vista llama `roleRoute('viticulturist.plot-environments.create')` sin guardia; para una bodega pura no existe `winery.*`, `hasViticulturistAccess()` es falso y acaba en `route('plot-environments.create')`, que no existe → excepción al renderizar; (b) filtra por `viticulturist_id = id de la bodega`, no por sus viticultores; (c) `mount()` crea una campaña para la bodega | `routes/winery.php:65`; `WineryMenu.php:111`; `plot-environments/index.blade.php:10,72,140`; `PlotEnvironments/Index.php:17,40`; `helpers.php:351-366`; `User.php:168-176` | H (500 probable; sin test) |
| INV-3 | VeriFactu aparece como «Pronto» (`'wip' => true`) pero la ruta está activa y envía facturas | `ViticulturistMenu.php:120`; `sidebar.blade.php:654`; `Winery/Verifactu/Dashboard.php:25-43` | E |
| INV-4 | `WineryMessages::markAllRead()` marca como leídas **todas** las notificaciones del usuario, no solo los 4 tipos que muestra la bandeja | `WineryMessages/Index.php:13-16` frente a `:25-33` | E |
| INV-5 | Menú y plan no coinciden: «Notificaciones» se muestra sin candado aunque su ruta exige plan completo; el paso de onboarding «Añade productos» lleva a una ruta de pago | `ViticulturistMenu.php:23,326`; `routes/viticulturist.php:390` | E |
| INV-6 | Pantallas sin entrada de menú: facturas/albaranes (`invoices.{index,create,show}`, `invoices.harvest.index`) solo se alcanzan desde la miga «Facturación» de las facturas de cosecha; `winery-requests.index`, solo desde el enlace de una notificación | `BreadcrumbHelper.php:596-602`; `WineryJoinRespondedNotification.php:35` | E |
| INV-7 | 6 vistas sin componente (600 líneas) y parciales `_form` sin incluir (§5) | búsqueda de nombres de vista en `app` y `resources` | E |
| INV-8 | `PlotAuditHistory` está en uso (corrige los docs 02 y 03 previos) | `plots/index.blade.php:426` | E |
| INV-9 | `PestManagement\Show` carga todas las observaciones y tratamientos de todos los usuarios solo para contarlos, sin acotar por usuario | `PestManagement/Show.php:14`; `pest-management/show.blade.php:159-169` | E |
| INV-10 | El trait `@deprecated` `WithViticulturistValidation` recibió código nuevo en la Fase 0 (`abortUnlessPlotsOwned`) | `86aa18f7`; `WithViticulturistValidation.php:74` | E |
| INV-11 | El productor tiene un parámetro de ruta distinto del que espera `mount()` en dos ediciones: `producer/agri-insurance/{record}/edit` frente a `mount(AgriInsurance $insurance)` y `producer/plot-costs/{record}/edit` frente a `mount(PlotCost $cost)`. Livewire enlaza por nombre: el modelo llega vacío y `authorizeOwnership()` respondería 403 | `routes/producer.php:679,707`; `AgriInsurance/Edit.php:38`; `PlotCosts/Edit.php:33` | H → **R**; **CORREGIDO** (`22164f1e`, BUG-24) |

## 9. Estado en HEAD de los hallazgos previos

| ID | Estado | Commit / evidencia |
|---|---|---|
| S-1 (Support) | ✔ cerrado, con comentarios internos ocultos | `61f33669`, `4385dcc9` |
| S-2 (teledetección) | ✔ cerrado; la caché sin usuario sigue abierta (G-11) | `ce173107` |
| S-3 (maquinaria) | ✔ cerrado, con `#[Locked]` | `721032db` |
| S-4 (estado PAC) | ✔ cerrado | `f0141d25` |
| S-7 (parcelas ajenas en PAC) | ✔ cerrado en declaraciones; **abierto** en pagos | `86aa18f7`; `Pac/Payments/Index.php:156` |
| S-13 / G-4 (`Plots\Show::saveEnvironment`) | Mitigado: la clave incluye `viticulturist_id = Auth::id()`; sigue sin `can('update')` | `35b4fd21`; `Plots/Show.php:79-100` |
| G-3 (admin de solo lectura) | Cerrado en Policies de Plot, PlotPlanting y Client; SIGPAC no tocado | `c0d1331c` |
| S-5, S-6, S-8, S-10, S-12, S-14, S-15 | Abiertos, sin cambios | Releídos: `Movements.php:15`, `WithSupplyPurchase.php:11`, `OfficialReports/Create.php:31`, `QuickEntry.php:47`, `HarvestDeclarations/Edit.php:90` |
| S-9, S-11 | **Corregidos el 2026-11-20** (identidad; fenología); pendientes S-9b, S-11b y S-11c | `145cb812`, `81780a1d`; releído antes de corregir `Viticulturists/Edit.php:22-62`; [10](10-roadmap-consolidacion.md) §3.1.1 |
| F-1, F-2, F-3, F-6, F-8, F-9 | Abiertos | `Invoices/Index.php:222,224`; 34 `indexRoute()` con nombre completo; `PlotEnvironments/Create.php` sin `unique`; `calendar.blade.php:308`; `CueExports/Index.php:22,36`; sin programación de `activities:lock-old` |
| F-4, F-5, F-7 | No re-verificados en esta auditoría | Ver doc 01 previo |

## Límites de esta auditoría

- La auditoría original no ejecutó la aplicación, ni tests, ni consultas a la base de datos. INV-2 sigue siendo una hipótesis fuerte sacada de la lectura del código: un test de humo la confirmaría. INV-11 se confirmó después con tests (**R**, BUG-24).
- «SIN USO» se basa en búsquedas literales de clase, alias Livewire y nombre de vista. No detecta referencias construidas en tiempo de ejecución; no se encontró ningún `@livewire($variable)` ni `livewire:dynamic-component` en `resources/views`.
- «Sin test» cuenta tests que nombran la clase o su ruta. Un nombre de ruta en un test puede ser solo una redirección esperada. El barrido `ProducerNavigationIntegrityTest` renderiza como productor todas las rutas `producer.*` sin parámetros y no aparece en esas cuentas.
- El reparto por dominio funcional es una decisión de este documento; el menú agrupa algunas pantallas de otra forma.
- Los recuentos de casos de test son aproximados: cuentan `it(`, `test(`, `function test_` y `#[Test]`.
- Las líneas se miden como saltos de línea + 1, una más que `wc -l`.

## Metodología de medición

Scripts de solo lectura en el scratchpad de la sesión (Python 3.12, `python -I`), sobre el árbol de trabajo en `864d5dee`:

```bash
php artisan route:list --json > routes.json             # 1 304 rutas: nombre, URI, acción y middleware efectivo
python -I measure.py        # por clase de app/Livewire/Viticulturist: extends, traits, servicios, patrones de autorización,
                            # vista (view('…') o derivada del namespace), rutas por acción, @livewire/<livewire:>, tests
python -I routes_summary.py # rutas viticulturist.*/producer.* agrupadas por middleware de rol/plan; controladores
python -I api_summary.py    # api/v1/viticulturist/* por segmento, verbo, controlador y middleware
python -I views.py          # vistas del rol, > 400 líneas, sin componente y sin referencia literal
python -I actions.py        # wire:click/wire:submit sin método en la clase, sus traits o sus padres
python -I menu.py           # entradas de ViticulturistMenu frente a la puerta de plan de su ruta
python -I params.py         # parámetros de URI viticulturist.* frente a producer.* para la misma clase
```

Comprobaciones manuales con `grep`, `git log -S` (historia de los huérfanos) y `git show --stat` (commits de la Fase 0), y lectura directa de los ficheros citados como evidencia.
