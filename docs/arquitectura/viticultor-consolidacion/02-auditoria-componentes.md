# 02 · Auditoría de componentes del rol viticultor

> Estado: auditoría de solo lectura (2026-11-19) · rama staging · HEAD 864d5dee · la auditoría original no ejecutó código ni tests.
> **Estado actualizado el 20/11/2026:** CMP-3 y CMP-3b (BUG-24) están corregidos y se anota el nuevo recuento de `#[Locked]` (CMP-16); el estado consolidado está en [10](10-roadmap-consolidacion.md) §3. Niveles: **L** leído, **H** hipótesis, **R** reproducido con una prueba ejecutada (definiciones en [10](10-roadmap-consolidacion.md) §3).

Complementa el [inventario funcional](01-inventario-funcional.md): aquel dice **qué pantallas hay**; este, **cómo están construidas** y qué conviene hacer con ellas. Contexto previo: [../03-inventario-reutilizacion.md](../03-inventario-reutilizacion.md) (IDs **E-n** y criterio de «≥ 3 usos»), [../global/03-componentes-y-servicios.md](../global/03-componentes-y-servicios.md), [../global/05-problemas-encontrados.md](../global/05-problemas-encontrados.md) (IDs **G-n**) y [../05-plan-incremental.md](../05-plan-incremental.md) (fases y piloto). Hallazgos nuevos: **CMP-n** (§7).

## 0. Clasificación usada

| N.º | Clase | Criterio |
|---|---|---|
| 1 | Reutilizable global | Lo usan varios roles a través de una vista o ruta compartida |
| 2 | Reutilizable de dominio | Base o trait compartido dentro de un dominio |
| 3 | Específico de rol | Solo tiene sentido para el viticultor |
| 4 | Reutilizable mediante configuración | Una clase sirve a varios roles según el usuario o la ruta |
| 5 | Duplicado | Copia casi literal de otro componente (similitud ≥ 0,70 o diff de vista ≤ 12 líneas) |
| 6 | Excesivamente acoplado | Mezcla UI con stock, facturación o lógica que existe también en otro sitio |
| 7 | Demasiado grande | PHP > 250 o vista > 400 líneas |
| 8 | Candidato a eliminación | 0 consumidores demostrados (doc 01 §5) |
| 9 | Correcto sin cambios | Sigue el patrón vigente y no presenta defectos medidos |

## 1. Cifras

| Métrica | Valor |
|---|---|
| Ficheros / líneas PHP | 220 / 27 773 (206 clases concretas, 5 abstractas, 9 traits locales) |
| Vistas de componente | 37 337 líneas (+ 2 402 en parciales, la vista común `activity-index` y vistas sin componente) |
| Index/Create/Edit | 160: 80 sobre `Viticulturist\Abstract*`, 21 sobre `AbstractActivityForm/Index`, **59 sobre `Component`** |
| PHP > 250 / vistas > 400 | 17 / 14 en el rol (más 12 PHP y 4 vistas compartidas que usa el rol) |
| Parejas Create/Edit | 47; 35 con similitud PHP ≥ 0,70 (18 143 líneas PHP + Blade); 21 con vistas que difieren en ≤ 12 líneas |
| Componentes vivos sin test que los nombre | 42 de 195 (12 los cubre solo el barrido de rutas del productor) |
| `abort*` inline / métodos `updating*` / `getOrCreateActiveForYear` | 46 / 95 / 29 llamadas en `app/Livewire` (25 ficheros del rol) |

## 2. Tabla por dominio

Autorización: **P** = Policy (`can`/`authorize`) · **O** = `authorizeOwnership` (403) · **F** = `findOwned` (404) · **W** = `where(propietario)` · **A** = `abort` inline. Tests = ficheros que nombran alguna clase del dominio / casos en esos ficheros.

| Dominio | Fich. | PHP / Blade | Base | Traits y servicios principales | Autorización | Tests | Producer | Clasif. |
|---|---|---|---|---|---|---|---|---|
| Inicio | 9 | 1 048 / 1 509 | 9 `Component` | `WithCalendar*` ×3 (1 consumidor), `DashboardAlertsService`, `PacEligibilityValidator` | W | 1 / 17 | 2 de 9 | 3; 6 (`Calendar`) |
| Campañas | 10 | 1 228 / 1 775 | 7 Cmp, 3 Vit | `WithListing`, `CampaignService` | P+A, O/F, comparación inline | **2 / 5** | 10/10 | 5 (C/E), 9 |
| Parcelas (rol) | 7 | 819 / 895 | 6 Vit, 1 Cmp | — | O/F; P (`PlotAuditHistory`) | 6 / 28 | 6/7 + 1 vía vista compartida | 4 (`PlotEnvironments\Index`), 5 |
| Cuaderno | 31 | 3 792 / 5 579 | 21 `AbstractActivity*`, 10 Cmp | `WithViticulturistValidation` (deprecado), `WithUserFilters`, `NotebookActivityService` | P (`AgriculturalActivity`) + `authorizeCreateActivityForPlot` (A) | 25 / 243 | 28/31 | 2 (bases), 5 (vistas), 7 |
| Vendimia | 21 | 3 252 / 5 294 | 11 Cmp, 10 Vit | `WithHarvestFormFields` (290), `WithHarvestControlPanel`, `HarvestNotebookService` | P (Harvest, HarvestDelivery, PlotPlanting), O/F, W | 17 / 148 | 17/21 | 6 (`CreateDelivery`), 5, 9 |
| PAC | 12 | 1 448 / 1 812 | 8 Cmp, 4 Vit | `PacDeclarationService`, `PacComplianceValidator`, `WithdrawalPeriodValidator` | W + A + lista blanca de estado | 10 / 53 | 12/12 | 9 tras la Fase 0; 3 |
| Sanidad e insumos | 18 | 1 833 / 2 846 | 14 Cmp, 4 Vit | `WithRoleAwareRedirect` ×9, `WithSupplyPurchase`, `InventoryAnalyticsService` | rol + W en `mount` + 13 A | 11 / 65 | 18/18 | 6 (stock sin servicio), 5 |
| Recursos | 23 | 2 653 / 3 364 | 11 Vit, 11 Cmp, 1 trait | `WithCrewManagement`, `WithViticulturistOperations`, `WithUserFilters` | P (Machinery, Crew), A, O/F | 19 / 112 | 17/23 | 5, 3, 8 (3 huérfanos) |
| Teledetección | 21 | 3 408 / 3 276 | 16 Cmp, 5 traits | 5 traits `Has*` locales; 14 servicios `RemoteSensing\*` | `Plot::forUser`, `authorize('view')`; las tarjetas reciben la parcela del padre | **1 / 8** | 3 rutas compartidas + 9 embebidas | 7, 6, 8 (4) |
| Facturación | 13 | 2 593 / 3 302 | 8 Cmp, 5 Vit | 9 traits `WithInvoice*`/`WithHarvestSale*`, `InvoiceService`, `ContainerStockService` | W (`forUser`, `user_id` + tipo), P (`Invoice` en Edit) | 12 / 79 | 12/13 | 6, 7, 5 (forks G-18) |
| Cuenta y bodegas | 11 | 1 153 / 2 287 | 10 Cmp, 1 Vit | `WithSettings*` ×5, `WithVerifactuCertificate` | W (`Auth::id()`), sin Policies | 6 / 62 | 3/11 | 3; 5 (`Settings`); 8 (2) |
| Normativa | 17 | 1 675 / 1 871 | 12 Vit, 2 Cmp, 3 traits | `WithOfficialReport{Batch,Summary}`, `OfficialReportService` | O/F; W | 14 / 101 | 14/17 | 9 (CRUD); 7 (`OfficialReports\Create`) |
| Sostenibilidad | 24 | 2 760 / 3 870 | 24 Vit | — | O/F (sin Policy) | 24 / 120 | 24/24 | 5 (C/E), 9 |
| Bases de rol | 3 | 111 / — | `Shared\Abstract*` | `WithOwnershipRules` heredado | O, F | indirectos | — | 2; contrato roto (CMP-4) |

### Ficheros relevantes

| Componente | PHP / Blade | Clasif. | Motivo medido |
|---|---|---|---|
| `RemoteSensing\Dashboard` + 4 traits | 413 + 758 / 218 + 8 pestañas | 7, 6 | 1 171 líneas PHP para un componente; 14 servicios; sin test de componente |
| `RemoteSensing\ExecutiveDashboard` + `HasSummaryCards` | 306 + 284 / 584 | 7 | Cálculo de tarjetas en un trait de un solo consumidor |
| `Invoices\Edit` / `Create` | 377 / 686 · 280 / 443 | 7, 6, 5 | 7 traits; similitud con Create 0,42 PHP y 0,47 Blade (603 líneas de diff): el editor de líneas está duplicado (E-10) |
| `Billing\HarvestSale\Edit` / `Create` | 336 / 243 · 270 / 218 | 6, 7 | `save()` de 123 líneas (G-15); stock vía trait y servicio (F-5) |
| `Harvests\CreateDelivery` / `EditDelivery` | 278 / 276 · 273 / 321 | 6 | Vinculación entrega↔recepción duplicada con `HarvestObserver` (E-8) |
| `OfficialReports\Create` | 305 / 230 | 7 | Asistente con 2 traits de 164 y 157 líneas |
| `DigitalNotebook\AbstractActivityForm` | 300 | 2, 7 | Base de dominio válida (14 subclases); usa el trait deprecado |
| `Warehouse\Index` + `Inventory\*` | 260 / 599 · 488 / 618 | 6 | Escrituras de stock sin servicio ni bloqueo (E-6, F-4) |
| `Settings` | 52 / 677 | 5, 7 | Vista 0,95 igual a `producer/settings` (G-19) |
| `Viticulturist\PlotEnvironments\Index` | 73 / 159 | 4 mal adaptado | Reutilizado por bodega sin adaptar (CMP-1) |
| `RemoteSensing\PlotNdviCard`, `PlotWeatherCard`, `Plots\PlotAuditHistory` | 128 / 241 · 128 / 193 · 177 / 117 | 1 | Clases del rol dentro de vistas de 5 roles |
| `Certifications`, `AgriInsurance`, `FieldApplicators` y similares | 50–120 por fichero | 9 (+5 en C/E) | Bases de rol, test por fichero; solo arrastran F-2 y la duplicación C/E |

## 3. Listas medidas

### 3.1 PHP > 250 líneas

Del rol (17): `RemoteSensing\Dashboard` 413 · `Invoices\Edit` 377 · `RemoteSensing\Traits\HasHistoricalAnalysis` 342 · `Billing\HarvestSale\Edit` 336 · `RemoteSensing\ExecutiveDashboard` 306 · `OfficialReports\Create` 305 · `DigitalNotebook\AbstractActivityForm` 300 · `RemoteSensing\Traits\HasSummaryCards` 284 · `Invoices\Create` 280 · `Harvests\CreateDelivery` 278 · `Harvests\EditDelivery` 273 · `Billing\HarvestSale\Create` 270 · `Personal\Workers\Index` 270 (huérfano) · `Harvests\Index` 263 · `DigitalNotebook\AbstractActivityIndex` 262 · `Warehouse\Index` 260 · `DigitalNotebook\EditPhytosanitaryTreatment` 252.

Compartidos que usa el rol: `Sigpac\Create` 380, `Settings\TerritorialManagement` 357, `Concerns\WithOwnershipRules` 348, `Plots\Index` 347, `Plots\Edit` 321, `Concerns\WithHarvestFormFields` 290, `Sigpac\CodesIndex` 283, `Clients\Edit` 280, `Sigpac\EditGeometry` 280, `Plots\Create` 278, `Sigpac\Edit` 277, `Profile\Edit` 257.

### 3.2 Vistas > 400 líneas

`invoices/edit` 686 · `settings` 677 · `digital-notebook/edit-harvest` 643 · `create-harvest` 610 · `warehouse/index` 599 · `remote-sensing/executive-dashboard` 584 · `create-phytosanitary-treatment` 507 · `edit-phytosanitary-treatment` 507 · `show-harvest` 502 · `invoices/index` 474 · `invoices/create` 443 · `personal/unified-index` 425 · `harvests/index` 409 · `calendar` 406. Compartidas: `plots/show` 778, `plots/plantings/index` 468, `plots/index` 440, `winery/verifactu/dashboard` 425.

### 3.3 Index/Create/Edit que no extienden base (59) y motivo

| Grupo | Componentes | ¿Motivo legítimo? |
|---|---|---|
| Facturación (6) | `Invoices\{Index,Create,Edit}`, `Invoices\Harvest\Index`, `Billing\HarvestSale\{Create,Edit}` | **Sí**: excluidos por `CONVENTIONS.md` (numeración, estados, stock) |
| Asistente (2) | `OfficialReports\{Create,Index}` | **Sí**: flujo de varios pasos con modales |
| Bandejas y paneles no CRUD (14) | `Notifications`, `WineryAccess`, `WineryRequests`, `WineryMessages`, `Denomination`, `CampaignSign`, `CampaignComparison`, `CampaignDocuments`, `Pac\EcoSchemes`, `Pac\Payments`, `Warehouse`, `Harvests`, `Support` (todos `\Index`) y `Personal\UnifiedIndex` | **Sí**: no siguen el ciclo `baseQuery → paginate` de `AbstractIndex` |
| Formularios con estado o traits propios (10) | `CreateHarvest`, `EditHarvest`, `EstimatedYields\{Index,Create,Edit}`, `Harvests\{CreateDelivery,EditDelivery}`, `Pac\Declarations\{Index,Create,Edit}` | **Parcial**: la base no admite redirección con parámetros ni hook posterior al guardado; `Pac\Declarations\Index` (71 líneas) sí encajaría |
| Propiedad por `user_id` (12) | `PhytosanitaryProducts\{Index,Create,Edit}`, `Supplies\{Create,Edit}`, `Warehouses\{Create,Edit}`, `Inventory\{CreateStock,EditStock}`, `Containers\{Index,Create,Edit}` | **No** en Create/Edit (`ownerColumn()` es sobrescribible); en Index sí hay bloqueo real: `findOwned()` está cableado a `viticulturist_id` (`Viticulturist/AbstractIndex.php:30`) |
| Autorización por Policy (7) | `Campaign\{Index,Create,Edit}`, `Machinery\{Index,Create,Edit}`, `Personal\Edit` | **No**: la Policy puede llamarse desde `mount()` con la base |
| Sin motivo técnico (6) | `Phenology\{Index,Create,Edit}`, `Viticulturists\{Create,Edit}`, `Support\CreateTicket` | **No** |
| Huérfanos (2) | `Personal\Workers\Index`, `Viticulturists\Index` | Eliminar (§6) |

En total, **25 sin motivo legítimo** (propiedad por `user_id`, Policy y sin motivo técnico). `Personal\Create` extiende la base y su `Edit` no.

### 3.4 Parejas Create/Edit (47)

`diff` = líneas añadidas + eliminadas entre Create y Edit. «sim» = `difflib.SequenceMatcher` sobre líneas normalizadas. `rules() =` indica si el cuerpo de `rules()` es idéntico. Bases: Vit = `Viticulturist\Abstract*`, Act = `AbstractActivityForm`, Cmp = `Component`.

| Pareja | Base | PHP C/E | diff PHP | sim PHP | Blade C/E | diff Blade | sim Blade | rules() = |
|---|---|---|---|---|---|---|---|---|
| BiodiversityRecords | Vit | 83/93 | 26 | 0.82 | 90/90 | 6 | 0.96 | sí |
| CueExports | Vit | 91/106 | 37 | 0.81 | 59/59 | 6 | 0.94 | sí |
| EnergyUsages | Vit | 131/142 | 33 | 0.86 | 115/115 | 6 | 0.97 | sí |
| Exploitations | Vit | 86/106 | 34 | 0.80 | 105/105 | 6 | 0.97 | sí |
| HarvestByproducts | Vit | 83/90 | 29 | 0.80 | 87/87 | 6 | 0.96 | sí |
| MarketedHarvests | Vit | 113/127 | 30 | 0.86 | 112/112 | 6 | 0.97 | sí |
| PhytosanitaryProducts | Cmp | 102/121 | 37 | 0.79 | 182/182 | 6 | 0.98 | sí |
| PlotCosts | Vit | 95/100 | 35 | 0.77 | 88/88 | 6 | 0.96 | sí |
| PlotEnvironments | Vit | 111/122 | 75 | 0.72 | 110/110 | 6 | 0.97 | no |
| ResidueAnalyses | Vit | 94/104 | 32 | 0.81 | 89/89 | 6 | 0.96 | sí |
| ResidueManagements | Vit | 106/116 | 32 | 0.83 | 117/117 | 6 | 0.97 | sí |
| SoilAnalyses | Vit | 115/133 | 34 | 0.83 | 165/165 | 6 | 0.98 | sí |
| WaterConcessions | Vit | 93/105 | 32 | 0.81 | 105/105 | 6 | 0.96 | sí |
| AgriInsurance | Vit | 99/114 | 33 | 0.82 | 107/106 | 7 | 0.96 | sí |
| Subcontracting | Vit | 110/120 | 38 | 0.79 | 109/108 | 7 | 0.96 | sí |
| DN Fertilization | Act | 142/173 | 61 | 0.79 | 251/251 | 8 | 0.98 | no |
| DN Irrigation | Act | 115/139 | 58 | 0.74 | 290/290 | 8 | 0.99 | no |
| Certifications | Vit | 78/85 | 31 | 0.77 | 97/95 | 12 | 0.92 | sí |
| FieldEquipment | Vit | 72/88 | 28 | 0.81 | 77/77 | 12 | 0.91 | sí |
| PhytosanitaryAlerts | Vit | 84/94 | 28 | 0.81 | 110/108 | 12 | 0.93 | sí |
| PlannedWorks | Vit | 89/99 | 28 | 0.82 | 106/106 | 12 | 0.93 | sí |
| CommercialAuthorizations | Vit | 89/100 | 29 | 0.82 | 82/82 | 14 | 0.90 | sí |
| DN PhytosanitaryTreatment | Act | 216/252 | 82 | 0.82 | 507/507 | 14 | 0.99 | no |
| Warehouses | Cmp | 60/70 | 28 | 0.71 | 36/43 | 15 | 0.79 | no |
| AdvisoryMemberships | Vit | 71/85 | 28 | 0.80 | 70/70 | 16 | 0.87 | sí |
| FieldApplicators | Vit | 72/88 | 28 | 0.81 | 73/73 | 16 | 0.87 | sí |
| Supplies | Cmp | 95/106 | 37 | 0.75 | 98/98 | 18 | 0.90 | no |
| Campaign | Cmp | 98/103 | 37 | 0.75 | 129/134 | 19 | 0.92 | sí |
| FertilizationPlans | Vit | 139/140 | 57 | 0.78 | 209/219 | 22 | 0.95 | no |
| ContainerReturns | Vit | 118/119 | 45 | 0.77 | 128/126 | 24 | 0.89 | sí |
| DN Pruning | Act | 100/108 | 64 | 0.62 | 198/201 | 25 | 0.94 | sí |
| DN CulturalWork | Act | 98/123 | 51 | 0.72 | 252/234 | 30 | 0.94 | sí |
| DN PostHarvest | Act | 119/131 | 66 | 0.67 | 201/203 | 30 | 0.92 | sí |
| DN EstimatedYields | Cmp | 129/149 | 72 | 0.68 | 234/256 | 34 | 0.92 | — (trait) |
| Personal | Vit/Cmp | 84/108 | 94 | 0.47 | 65/63 | 40 | 0.90 | no |
| Billing/HarvestSale | Cmp | 270/336 | 312 | 0.71 | 218/243 | 43 | 0.92 | — (trait) |
| Phenology | Cmp | 135/120 | 81 | 0.68 | 105/94 | 45 | 0.79 | sí |
| DN Observation | Act | 116/115 | 73 | 0.63 | 258/219 | 47 | 0.90 | no |
| Viticulturists | Cmp | 134/77 | 117 | 0.37 | 85/42 | 55 | 0.55 | no |
| Harvests Delivery | Cmp | 278/273 | 249 | 0.52 | 276/321 | 57 | 0.89 | sí |
| HarvestDeclarations | Vit | 136/142 | 76 | 0.70 | 121/147 | 62 | 0.76 | no |
| Containers | Cmp | 214/181 | 115 | 0.66 | 201/157 | 86 | 0.75 | no |
| Machinery | Cmp | 152/181 | 57 | 0.80 | 279/283 | 88 | 0.86 | sí |
| Pac/Declarations | Cmp | 172/161 | 73 | 0.73 | 158/127 | 139 | 0.78 | no |
| Inventory Stock | Cmp | 116/150 | 148 | 0.27 | 108/102 | 146 | 0.37 | — |
| DN Harvest | Cmp | 149/216 | 197 | 0.40 | 610/643 | 237 | 0.81 | no |
| Invoices | Cmp | 280/377 | 343 | 0.42 | 443/686 | 603 | 0.47 | no |

`rules()` es idéntico en 29 de 44 parejas y `viewData()` en 19 de 23. Ninguna de las 21 parejas con ≤ 12 líneas de diff en Blade usa un parcial `_form` ni un trait `With*FormRules`.

### 3.5 Traits de `app/Livewire/Concerns` usados por el rol

| Trait | Líneas | Consumidores (total; por rol) | Nota |
|---|---|---|---|
| `WithToastNotifications` | 43 | 162; V 71 | Base de todo; conservar |
| `WithRoleAwareRedirect` | 54 | 48; V 34, W 13, P 1 | Tercer mecanismo de redirección por rol (E-1) |
| `WithOwnershipRules` | 348 | 23 directos (W 17, S 3, 2 bases `Shared`, 1 trait); en el rol, vía las 49 Create/Edit con base y vía el trait deprecado | > 250; mezcla reglas de viticultor, bodega y vínculo |
| `WithViticulturistValidation` `@deprecated` | 123 | 13, todos V | Sigue creciendo (CMP-8) |
| `WithListing` | 88 | 13; V 6 | Uno de los 4 mecanismos de listado (CMP-11) |
| `WithUserFilters` | 157 | 7; V 5 (uno huérfano), Plots 2 | Mezcla consultas de 3 roles |
| `WithCalendarActivities` / `Events` / `Helpers` | 104 / 199 / 74 | 1 cada uno (`Calendar`) | Partido por tamaño, no por reutilización |
| `WithHarvestFormFields` / `WithHarvestControlPanel` | 290 / 208 | 2 / 2 (`CreateHarvest`, `EditHarvest`) | Correcto como trait de dominio; el panel contiene la lógica del plazo de seguridad (E-11) |
| `WithEstimatedYieldForm` | 194 | 2 | Trait de dominio que ya comparte Create/Edit: modelo a imitar |
| `WithHarvestSaleFormRules` / `WithHarvestSaleStock` | 28 / 133 | 2 / 3 | El segundo escribe stock en paralelo a `ContainerStockService` |
| `WithInvoiceFormRules` / `EditRules` / `ClientAddress` / `HarvestItems` / `StatusManagement` | 42 / 73 / 41 / 122 / 133 | 4 / 2 / 2 / 2 / 1 (V+P) | Fork de los `WithProducerInvoice*` (G-18) |
| `WithInvoiceActions` / `WithCorrectiveInvoice` | 108 / 205 | 4 (V 2, W 2) / 1 | El segundo numera al margen de `InvoiceService` |
| `WithOfficialReportBatch` / `Summary` | 164 / 157 | 1 / 1 | Solo `OfficialReports\Create` |
| `WithCrewManagement` / `WithViticulturistOperations` | 140 / 134 | 1 / 1 | Solo `Personal\UnifiedIndex` |
| `WithSupplyPurchase` | 104 | 1 | S-6 |
| `WithSettings{Fieldbook,Fiscal,Invoicing,Signature,Taxes}` | 68 / 68 / 113 / 167 / 35 | 2 cada uno (V 1, P 1) | Se comparte el PHP; la vista está copiada |
| `WithVerifactuCertificate` | 82 | 3 (V, P, W) | — |

Compartidos que el rol consume vía `Plots`, `Clients` y `Sigpac`: `WithPlotFormRules` 61, `WithRoleBasedFields` 89, `WithClientFormRules` 42, `WithSigpacFormRules` 33, `WithGeoFiltering` 71, `GeneratesCatastroGeometry` 93, `WithUserPreferences` 28. Traits locales del rol: `RemoteSensing\Traits\Has*` (5; 1 042 líneas, 1 consumidor cada uno), `OfficialReports\Traits\*` (3; 227 líneas) y `Viticulturists\Traits\WithViticulturistInvitation` (110, huérfano).

### 3.6 Componentes vivos sin test

- **Sin ningún test que nombre la clase ni su ruta (30):** los 9 `Show`/`Edit` con parámetro (`Campaign\Show`, `Containers\Show`, `Harvests\Show`, `Invoices\Show`, `Machinery\Show`, `Personal\{Show,Edit}`, `PlannedWorks\Edit`, `Supplies\Edit`), `Warehouses\Edit`, `Inventory\Movements`, `Settings`, `WineryRequests\Index`, `Announcements\Index`, `Invoices\GrapePurchase\Index`, los 5 embebidos del panel y los 9 embebidos de teledetección más `PlotAuditHistory`.
- **Solo el barrido del productor sin parámetros (12):** `CampaignComparison`, `CampaignDocuments`, `CampaignSign`, `PlannedWorks\{Index,Create}`, `EstimatedYields\Index`, `GrapeTraceability`, `Inventory\Analytics`, `Supplies\Create`, `Support\CreateTicket`, `Warehouse\Index`, `Warehouses\Create`.
- **Solo un nombre de ruta en algún test (15):** `Dashboard` y `Calendar` (redirecciones y menú), los 6 Index de tipo del cuaderno, `Harvests\Index`, `Invoices\Harvest\Index`, `Pac\Declarations\Show`, `RemoteSensing\{Dashboard,PlotAnalysis}`, `WineryMessages`, `Campaign\Index`.

## 4. Create/Edit: qué compartir y qué no

**Separación de permisos que hay que conservar.** En el patrón vigente, `Create` no autoriza en `mount()`: la base sella `ownerColumn()` con `Auth::id()` y las reglas de `WithOwnershipRules` validan las claves ajenas. `Edit` autoriza en `mount()` (`authorizeOwnership`, una Policy o un estado). Compartir campos no debe mover esa comprobación: cada clase conserva su `mount()`, `performCreate()`/`performUpdate()` y su mensaje.

**Qué se puede compartir sin abstracción nueva:**

1. **Parcial Blade `_form.blade.php` por dominio** en las 21 parejas con ≤ 12 líneas de diff: solo cambian título, descripción y botón. Unas 2 500 líneas de Blade menos (una copia por pareja). Es la decisión de menor riesgo: no toca PHP ni permisos.
2. **Reglas y opciones de formulario** en las 29 parejas con `rules()` idéntico (19 con `viewData()` idéntico): un trait de dominio como `WithEstimatedYieldForm` o un `With<Dominio>FormRules`, el patrón ya aprobado en 6 traits. Alternativa: un Form Object de Livewire 3 (E-2). Elegir **uno** en el piloto de [05 §4](../05-plan-incremental.md) y no mezclar ambos.
3. **Servicio** solo donde ya hay lógica de negocio: `PacDeclarationService`, `HarvestNotebookService`, `NotebookActivityService`, `InvoiceService`.

**Diferencias legítimas (no unificar):**

| Pareja | Diferencia que justifica dos clases |
|---|---|
| `HarvestDeclarations`, `FertilizationPlans` | `status`, `submission_date` y rechazo solo en Edit (S-15 decide quién puede fijarlos) |
| `Pac\Declarations` | Create elige año; Edit exige borrador y lista blanca de estados (Fase 0) |
| Cuaderno (7 tipos) | Edit: Policy `update` y bloqueo PAC; Create: `authorizeCreateActivityForPlot`; Observación elige plaga solo al crear |
| `DN Harvest` | Edit reasigna contenedor (`original_container_id`) y notas de edición |
| `Supplies`, `Inventory Stock` | Create fija el stock inicial y su movimiento; Edit no toca el stock |
| `Containers` | Create puede crear la sala (`room_name`, `room_description`) |
| `Viticulturists` | Create elige bodega; Edit cambia el email (S-9) |
| `Invoices`, `Billing/HarvestSale` | Numeración, estados, modal de pago y stock solo en Edit (excluido por convención; E-10 en revisión) |

## 5. Show y detalle

| Show | PHP / Blade | Autorización | Test |
|---|---|---|---|
| `Campaign\Show` | 87 / 209 | `can('view')` + `abort(403)` en `mount` | No |
| `Machinery\Show` | 41 / 230 | `can('view')` + `abort(403)` | No |
| `Personal\Show` | 81 / 162 | `can('view', $crew)` + `abort(403)` | No |
| `Harvests\Show` | 142 / 372 | `$this->authorize('viewHarvestSummary', $planting)`: el único `authorize()` | No |
| `Pac\Declarations\Show` | 55 / 136 | Comparación inline `viticulturist_id !== Auth::id()` + `abort(403)` | Solo ruta |
| `Containers\Show` | 108 / 156 | Consulta acotada `where('user_id')` → 404; `ContainerPolicy` existe y no se usa | No |
| `Invoices\Show` | 41 / 82 | `Invoice::forUser()` → 404 | No |
| `DigitalNotebook\ShowHarvest` | 95 / 502 | `whereHas('activity', viticulturist_id)` en cada carga; `$harvest_id` público pero se vuelve a acotar | Sí |
| `PestManagement\Show` | 23 / 177 | Ninguna (catálogo global); carga relaciones de todos los usuarios (INV-9) | Sí |

Cinco estilos para la misma necesidad y 6 de 9 sin test. Una clase base para Show **no** compensa: son 9 componentes pequeños sin flujo común. Lo que sí conviene es unificar el criterio: Policy `view` donde exista la Policy y consulta acotada (404) donde no.

## 6. Recomendaciones

| # | Acción | Qué | Evidencia | Riesgo |
|---|---|---|---|---|
| R-1 | INVESTIGAR → corregir | Test de humo de `winery.plot-environments.index` con una bodega pura; después, decidir si la bodega debe ver los entornos de sus viticultores (consulta propia de solo lectura) o retirar la ruta y su entrada de menú | CMP-1 | Bajo |
| R-2 | CORREGIR | `wire:click="loadData"` → `reloadData` en `plot-irrigation-card`, con un test | CMP-2 | Muy bajo |
| R-3 | CORREGIR | Alinear `{record}` con `{insurance}`/`{cost}` en `routes/producer.php`; test de las rutas con parámetros del productor. **Hecho** (`22164f1e`) | CMP-3 | Muy bajo |
| R-4 | CONSOLIDAR | Contrato único de `indexRoute()` (sufijo sin rol) en 34 retornos y 2 bases (E-1, Fase 1) | CMP-4 | Bajo, mecánico |
| R-5 | ELIMINAR | 11 clases, 6 vistas, `WithViticulturistInvitation` y `Personal/IndexTest.php` en un commit `chore` aparte; regenerar la baseline de PHPStan | CMP-5 | Bajo |
| R-6 | EXTRAER (sin capa nueva) | Parcial `_form.blade.php` en las 21 parejas con ≤ 12 líneas de diff, por oleadas y empezando por el piloto | CMP-6 | Bajo |
| R-7 | CONSOLIDAR | Reglas compartidas Create/Edit con un único mecanismo elegido en el piloto, solo en las 29 parejas con `rules()` idéntico y al tocar cada dominio | CMP-6 | Medio |
| R-8 | CONSOLIDAR | Llevar a las bases los 25 sin motivo: primero `Warehouses`, `Supplies`, `Phenology` (CRUD pequeños), después `Campaign` y `Machinery` (Policy en `mount`). Antes, parametrizar `findOwned()` con `ownerColumn()` (doc 03, Parte II, C §T2) | §3.3 | Medio |
| R-9 | DIVIDIR | Mover a servicios el cálculo de `HasSummaryCards` y `HasHistoricalAnalysis`, en vez de repartirlo en más traits; `Calendar`: consultas a un servicio (E-15) | CMP-9, CMP-14 | Medio |
| R-10 | EXTRAER | Stock fitosanitario en un servicio (E-6) y vinculación entrega↔recepción (E-8): las dos fuentes de acoplamiento con defectos | CMP-10 | Alto: tocar con tests previos |
| R-11 | CONSERVAR | Sostenibilidad y normativa sobre las bases de rol; `AbstractActivityForm/Index` como base de dominio; `Plots`/`Clients`/`Sigpac` compartidos; pantallas de relación con bodega como específicas del rol | §2 | — |
| R-12 | CONSERVAR y documentar | Clases de un rol reutilizadas por otro por ruta (`Winery\Meteorology`, `FieldActivities`, `Verifactu`; `Viticulturist\RemoteSensing\Plot*Card`, `PlotAuditHistory`). Moverlas de namespace solo cuando se toquen | CMP-13 | — |
| R-13 | DETENER deuda | No añadir más código a `WithViticulturistValidation`; trasladar `abortUnlessPlotsOwned` y `validatePacDeclaredAreas` a `PacDeclarationService` o `WithOwnershipRules` la próxima vez que se toque PAC | CMP-8 | Bajo |
| R-14 | TESTS | Ampliar el barrido de navegación a rutas con parámetros, para viticultor y productor, con fixtures propios. Prioridad: `CampaignSign`, `Settings`, `WineryRequests`, `Supplies`/`Warehouses\Edit`, los `Show` | CMP-14 | Bajo |
| R-15 | INVESTIGAR | `PestManagement\Show` (conteos globales), `WineryMessages::markAllRead`, VeriFactu «Pronto», candado de «Notificaciones» | CMP-15…17 | Bajo |

No se propone: una base para Show, una capa Repository o Action, ni un sistema genérico de formularios configurables. Ninguno tiene 3 usos con un defecto que lo justifique.

## 7. Hallazgos (CMP-n)

| ID | Hallazgo | Evidencia | Clasif. |
|---|---|---|---|
| CMP-1 | `Viticulturist\PlotEnvironments\Index` servido a la bodega sin adaptación: `roleRoute()` sin guardia (excepción probable para una bodega pura), consulta por el id de la bodega y alta de campaña en `mount()` | Doc 01, INV-2 | 4 (mal configurado) |
| CMP-2 | Acción inexistente en `PlotIrrigationCard` (`loadData`); el mismo patrón aparece en dos tarjetas huérfanas | `actions.py`: 3 casos en 206 componentes | Corrección |
| CMP-3 | Parámetros de ruta del productor que no coinciden con `mount()` en `AgriInsurance\Edit` y `PlotCosts\Edit` | `params.py`: 2 diferencias en 163 clases compartidas | **Corregido** (`22164f1e`) |
| CMP-3b | **Ampliado en la síntesis ([07 BUG-24](07-auditoria-bugs.md)):** al comparar la URI con `mount()` (no solo V frente a P), aparece además `HarvestDeclarations\Edit` en **ambos** paneles (`{harvestDeclaration}` frente a `$declaration`) y tres casos fuera del viticultor (bodega/productor). El mecanismo (modelo vacío inyectado → 403 al dueño) se ha confirmado leyendo el código de enlace de Livewire y Laravel y, después, con tests HTTP (**R**) | `routes/viticulturist.php:378`, `routes/producer.php:547` | **Corregido** (`22164f1e`; los tres casos de bodega y productor, en `88f88e59`), con guardarraíl `6d867b45` |
| CMP-4 | F-2 sigue abierto: `indexRoute()` 34 con nombre completo, 8 con `rolePrefix()` y 7 con sufijo → redirección errónea del productor en 17 dominios | `grep "function indexRoute" -A2` | Contrato |
| CMP-5 | Capa muerta: 11 clases (3 101 líneas PHP + Blade), 6 vistas (600 líneas) y 1 trait (110). `VigorMapCard` se retiró de la vista en `7b117767` y la clase quedó. Corrige dos afirmaciones previas (`PlotAuditHistory` en uso; `_form` sin uso) | Doc 01 §5 | 8 |
| CMP-6 | Duplicación Create/Edit medida: §3.4 | `audit2.py`, `pairs_detail.py` | 5 |
| CMP-7 | 59 I/C/E sin base; 25 sin motivo legítimo | §3.3 | — |
| CMP-8 | `WithViticulturistValidation` está `@deprecated` y sigue siendo la base de 13 componentes; la Fase 0 le añadió `abortUnlessPlotsOwned()` | `86aa18f7`; `WithViticulturistValidation.php:9,74` | Deuda |
| CMP-9 | Teledetección: 21 ficheros, 3 408 PHP y 1 fichero de test. `Dashboard` suma 1 171 líneas con sus traits, y los 5 traits `Has*` tienen un solo consumidor | §2, §3.1 | 7, 6 |
| CMP-10 | Acoplamiento con integridad de datos: stock en `Warehouse`/`Inventory` sin servicio, `HarvestSale` con dos caminos de stock y `CreateDelivery` duplicando el observer | E-6, E-8, F-4, F-5 | 6 |
| CMP-11 | Cuatro mecanismos de listado: `Viticulturist\AbstractIndex` (31), `WithListing` (6), `AbstractActivityIndex` (7) y `Component` + `WithPagination` ad hoc. 95 métodos `updating*` en el rol | `grep` | 5 |
| CMP-12 | 9 Show con 5 estilos de autorización; `ContainerPolicy` sin uso | §5 | — |
| CMP-13 | Cruce de namespaces por ruta o inclusión: 4 clases de `Viticulturist` sirven a otros roles y 3 de `Winery` sirven al viticultor | Doc 01 §3, §4 | 1, 4 |
| CMP-14 | Brecha de tests: 30 componentes vivos sin ninguna referencia. El dominio Campañas tiene 10 componentes y 2 ficheros de test (5 casos); `CampaignSign`, que firma y bloquea, no tiene ninguno | §3.6 | — |
| CMP-15 | Menú y plan incoherentes (INV-3, INV-5) | Doc 01 §8 | — |
| CMP-16 | `#[Locked]`: 1 uso en el rol (2 desde SEG-1: `RemoteSensing\Dashboard`). Siguen públicos y usados por acciones `Movements::$stockId` (S-5) y `purchaseSupplyId` (S-6) | `grep "#\[Locked\]"` | Seguridad (abierto) |
| CMP-17 | `PestManagement\Show` y `WineryMessages` (INV-9, INV-4) | Doc 01 §8 | — |

## Límites de esta auditoría

- Solo lectura estática en la auditoría original: no se ejecutó la aplicación, ni tests, ni PHPStan. CMP-3 se confirmó después con tests (**R**, BUG-24); CMP-1 sigue siendo una hipótesis fuerte pendiente de un test que la confirme.
- La similitud y el `diff` son textuales: un código reordenado puntúa peor aunque sea equivalente. «`rules()` idéntico» compara el cuerpo normalizado del método, no su efecto.
- La detección de traits, servicios y autorización es por patrones (`use`, `->can(`, `authorizeOwnership(`…). No sigue llamadas indirectas: por ejemplo, la autorización dentro de un servicio no se ve.
- La resolución de métodos para `wire:click` sigue padres y traits por nombre: un `__call` mágico daría falsos positivos (no hay ninguno en los 3 casos encontrados).
- No se ha medido la calidad visual ni la conformidad con el Design System ([../global/07-design-system-propuesto.md](../global/07-design-system-propuesto.md)).
- Los recuentos de tests no distinguen tests de componente de tests HTTP; no incluyen los Dusk de `tests/Browser`, salvo como referencia de ruta.

## Metodología de medición

Mismos scripts del [doc 01](01-inventario-funcional.md#metodología-de-medición), más:

```bash
python -I audit2.py         # PHP > 250, base por tipo (Index/Create/Edit/Show), I/C/E sin base,
                            # parejas Create/Edit: diff (difflib.unified_diff, n=0) y similitud (SequenceMatcher)
python -I pairs_detail.py   # igualdad de cuerpos rules()/viewData(), propiedades exclusivas, autorización en mount()
python -I traits.py         # traits de app/Livewire/Concerns: líneas, consumidores por rol, @deprecated
python -I domains.py        # agregados por dominio: ficheros, líneas, bases, traits, servicios, autorización,
                            # ficheros y casos de test, reutilización por producer
python -I shared.py         # Plots/Clients/Sigpac/Settings/Profile/Subscription y Winery usados por el rol
grep -rn -A2 "function indexRoute" app/Livewire/Viticulturist   # estilos de contrato (F-2)
grep -rn "#\[Locked\]\|getOrCreateActiveForYear\|abort(\|updating[A-Z]" app/Livewire/Viticulturist
git show --stat 86aa18f7 35b4fd21 c0d1331c ; git log -S"remote-sensing.vigor-map-card"
```
