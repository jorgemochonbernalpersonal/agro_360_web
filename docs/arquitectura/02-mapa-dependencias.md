# 02 — Mapa de dependencias del rol Viticultor

> **Estado:** propuesta para revisión (documento descriptivo, solo lectura). **Fecha:** 2026-11-19 · **Commit base:** `a3aadd7c`.
> **Leyenda:** **EXISTE** = comprobado en código · **PROPUESTA** = no existe todavía.
> Los inventarios pantalla→componente→modelo→servicio por módulo están en el documento 01 (Parte II). Este documento cubre la **estructura que los conecta**: capas, roles, rutas, middleware, Policies, servicios, modelos y efectos secundarios.

## 1. Capas reales (EXISTE)

```mermaid
flowchart TD
    subgraph WEB["Web (Livewire 3.7)"]
        R["routes/viticulturist.php<br/>200 GET · role:viticulturist,producer"]
        C["Componentes Livewire<br/>app/Livewire/Viticulturist/** (220)"]
        B["Bases: Shared\\Abstract* ← Viticulturist\\Abstract*<br/>+ AbstractActivityForm/Index (paralelas)"]
        T["Traits: app/Livewire/Concerns (54)<br/>+ Traits/ por módulo (24)"]
        V["Vistas Blade (220)<br/>x-agro.* · roleRoute()"]
    end
    subgraph API["API (Sanctum, api/v1)"]
        AR["routes/api.php<br/>≈110 endpoints viticultor"]
        AC["Controllers Api/Viticulturist/** (56)<br/>validación inline · casi todo store-only"]
    end
    subgraph DOM["Dominio"]
        S["Services (≈36)<br/>patrón real: Service, no Action"]
        O["Observers / Events / Jobs"]
        M["Models Eloquent<br/>propiedad: viticulturist_id | user_id | derivada"]
        P["Policies (10 relevantes)<br/>+ authorizeOwnership / findOwned"]
    end
    DB[("MariaDB")]

    R --> C --> B --> T
    C --> V
    C -->|"mayoría"| S
    C -->|"stock fitosanitario, entregas"| M
    AR --> AC
    AC -->|"solo WeatherService"| S
    AC --> M
    S --> M
    M --> O --> M
    M --> DB
    C -. "autoriza en mount()" .-> P
    AC -. "reimplementa autorización" .-> P
```

Rasgos que el diagrama no muestra y que importan:

- **La API no reutiliza los servicios** del dominio viticultor (solo `WeatherService`). `NotebookController.php:122,231` crea actividad y detalle sin transacción, duplicando `NotebookActivityService` (auditoría E §3, hallazgo 2).
- **Los componentes del stock fitosanitario** (`Inventory/*`, `Warehouse/Index`) escriben contra `ProductStock` y su observer sin servicio ni lock (auditoría C §3.1).
- **Hay dos jerarquías de base paralelas dentro del viticultor:** `Shared\Abstract*` (80 componentes) y `AbstractActivityForm`/`AbstractActivityIndex` (14+7), que **no** extiende `Shared` (auditoría E §1.1).

## 2. Resolución de rol (EXISTE)

El **producer** es un rol que "es ambos": usa `viticulturist_id = Auth::id()` y `user_id = Auth::id()` (docblock de `Concerns/WithOwnershipRules.php:11-20`) y `PlotQueryBuilder::forUser` lo trata como viticultor (`:23-24`).

```mermaid
flowchart LR
    subgraph VISTAS["En vistas Blade"]
        RR["roleRoute('x.index')<br/>app/Helpers/helpers.php:336-367"]
    end
    subgraph PHP["En PHP de componentes (4 mecanismos)"]
        M1["Viticulturist\\Abstract*::resolveIndexRoute()<br/>(antepone rolePrefix)"]
        M2["Shared\\Abstract*::resolveIndexRoute()<br/>(winery. → producer.)"]
        M3["WithRoleAwareRedirect<br/>(navigate: true)"]
        M4["ternarios inline"]
    end
    RR -->|"quita prefijo winery|viticulturist|producer"| A["¿isProducer? → producer.&lt;sufijo&gt;"]
    A -->|"no existe"| B["¿hasWineryAccess? → winery.*"]
    B -->|"no existe"| C["viticulturist.*"]
    C -->|"no existe"| D["ruta compartida"]
```

Defecto conocido (**EXISTE**, ✔ verificado): `Viticulturist\AbstractCreate::resolveIndexRoute()` (`app/Livewire/Viticulturist/AbstractCreate.php:30-37`) espera un sufijo sin rol y antepone `producer.`. Pero 34 de 49 `indexRoute()` devuelven `viticulturist.<x>.index` completo (p. ej. `Certifications/Create.php:68`). Resultado: `producer.viticulturist.certifications.index` no existe y el producer cae a `viticulturist.certifications.index`. `ProducerNavigationIntegrityTest` cubre solo GET sin parámetros, no redirects tras guardar.

## 3. ¿Panel independiente o compartido? Evidencia

Respuesta: **híbrido** (auditoría E §7.1, completa más abajo). Cifras:

| Métrica | Valor |
|---|---|
| Clases `Livewire\Viticulturist\*` | 220 (177 enrutadas) |
| Reutilizadas por producer (`routes/producer.php`) | 163 (92 %) |
| Exclusivas del viticultor | 14: `Dashboard`, `Settings`, `Announcements\Index`, `Containers\{Create,Edit,Index,Show}`, `Denomination\Index`, `Invoices\GrapePurchase\Index`, `Viticulturists\{Create,Edit}`, `WineryAccess\Index`, `WineryMessages\Index`, `WineryRequests\Index` |
| Reutilizadas por Winery | 1 (`routes/winery.php:65`, `PlotEnvironments\Index`) |
| Reutilizadas por Supervisor/Admin | 0 |
| Clases propias del Producer | 12 (algunas casi duplicadas: `Producer\OnboardingChecklist` ≈ `Viticulturist\OnboardingChecklist`; `Producer\Invoices\*` fork de los traits de factura) |
| Estrato compartido a 5 roles | `Plots\*` (8), `Clients\*` (5), `Sigpac\*` (5) |
| Dependencia compartido → viticultor | `resources/views/livewire/plots/show.blade.php:511,514` embebe `<livewire:viticulturist.remote-sensing.plot-ndvi-card>` y `plot-weather-card` |

## 4. Matriz de dependencias entre módulos (resumen)

Dependencias cruzadas relevantes encontradas en las auditorías (**EXISTE**):

| Origen | Depende de | Naturaleza | Evidencia |
|---|---|---|---|
| Casi todos los formularios del cuaderno y de campaña | `Campaign::getOrCreateActiveForYear()` | Escritura en `mount()` | `Models/Campaign.php:132-157` |
| `Harvests\CreateDelivery` | `HarvestObserver` | Lógica duplicada (umbral 5 %) | `CreateDelivery.php:225-276` ≡ `HarvestObserver.php:215-251` |
| `Billing\HarvestSale`, `Invoices` | `InvoiceObserver` → `ContainerStockService` | Doble mecanismo de stock | `HarvestSale/Index.php:74-85`; `InvoiceObserver.php:157-166` |
| `Inventory/*`, tratamientos fitosanitarios | `ProductStock` + `PhytosanitaryTreatmentObserver` | Stock sin servicio | `Models/ProductStock.php:104-146`; `PhytosanitaryTreatmentObserver.php` |
| Cuaderno (14 formularios) | `WithViticulturistValidation` (`@deprecated`) | Shim usado por 14 componentes | `Concerns/WithViticulturistValidation.php:9`; `AbstractActivityForm.php:33` |
| `Pac\*`, `OfficialReports`, `Campaign` | `PacDeclarationService`, `OfficialReportService`, `CampaignService` | Servicio + lógica residual en componente | auditoría D §2.10-2.11 |
| `WineryAccess`, `Denomination`, `WineryRequests`, `Viticulturists` | modelo de relación viticultor↔bodega (pivotes) | Sin Policy; revocación duplicada y divergente | `WineryAccess/Index.php:20-72,96-140` vs `Denomination/Index.php:19-47` |
| Vista compartida de parcela | componentes `Viticulturist\RemoteSensing\*` | Compartido → rol | `plots/show.blade.php:511,514` |
| Controllers API viticultor | modelos directamente | Sin servicios | auditoría E §3.2 |

## 5. Efectos secundarios y capa dormida

Verificado por la auditoría E §5. Antes de refactorizar un componente, comprobar si pasa por alguno de estos:

- **Observers activos** registrados en `app/Providers/AppServiceProvider.php:218-234` ✔ (verificado): `Harvest`, `Invoice`, `InvoiceItem`, `AgriculturalActivity`, `Plot`, `PlotPlanting`, `Campaign`, `PhytosanitaryProduct`, `PhytosanitaryTreatment`, `WineLoss`, `PlotRemoteSensing`, `User`, `WineryViticulturist`, `MultipartPlotSigpac`. Sus efectos (stock, estado) ocurren **dentro** de la transacción que abre `Shared\AbstractCreate::save()`. Además, el incremento de `current_stock` al comprar insumos vive en el propio modelo (`Models/SupplyPurchase.php:55-57`, según la auditoría C), no en un observer registrado.
- **Sin disparo:** 4 de 5 eventos, 5 listeners, 5 jobs (`ExportDataJob`, `GenerateRemoteSensingDataJob`, `GenerateReportJob`, `ProcessSatelliteImageJob`, `SendBulkNotificationsJob`), 4 ValueObjects, 3 Enums, `PlotRepository`, `ActivityFiltersData`.
- **Listener vacío que corre en cada login:** `EnsureViticulturistSelfRecord` (`handle()` vacío).
- **Código huérfano sin ruta:** `Personal\Index` + `Personal\Workers\Index` (≈800 líneas con `orWhere` sin agrupar y IDOR latente), `Settings\Invoicing`, `Settings\Taxes`, `Viticulturists\Index`, `UnderConstruction`, `ActivityAuditHistory`/`PlotAuditHistory`, y los métodos `reserve/release` de `WithHarvestSaleStock`.
- **Middleware muerto:** `require.complete`, `CustomCors`, `LogCriticalActions`, `ApiRateLimiter` (auditoría A §1.4).

## 6. Mapa pantalla → Policy → propiedad (resumen)

| Estado de autorización | Dominios | Mecanismo |
|---|---|---|
| **Con Policy** | Plot, PlotPlanting, Campaign, AgriculturalActivity (cuaderno), Crew, Machinery, Client, Invoice, Harvest, HarvestDelivery | `authorize('update', $m)`, `->can()` |
| **Sin Policy, por propiedad** | ~32–35 modelos: HarvestDeclaration, PlotCost, PlotEnvironment, SoilAnalysis, WaterConcession, EnergyUsage, Warehouse, ProductStock, PhytosanitaryProduct, SupportTicket, PacDeclaration, OfficialReport… | `authorizeOwnership` (403) en Edit, `findOwned` (404) en Index |
| **Sin ninguna comprobación en la acción** | ver hallazgos S-1…S-15 en el documento 01 | — |

`$policies` en `app/Providers/AppServiceProvider.php:113` es **inerte** (la clase extiende `ServiceProvider`, no `AuthServiceProvider`); las Policies funcionan por auto-discovery por nombre.

---

# PARTE II — Detalle de las auditorías (texto original)

> Encabezados bajados un nivel. Orígenes: auditoría A (rutas, middleware, API, Policies, helpers, hallazgos de autorización) y auditoría E §3–§5 y §7 (servicios, modelos, efectos secundarios y panel).


## Auditoría A — Rutas, middleware, API, Policies, helpers y autorización


Repo: `<raíz del repo>` (branch staging). Solo lectura. Todo lo marcado EXISTE está verificado leyendo el código; lo marcado PROPUESTA es recomendación. Rutas relativas a la raíz del repo.
Método: lectura estática (no se ejecutó `artisan route:list` ni tests). Las conclusiones de "no existe X" se basan en grep global.

Convenciones declaradas relevantes (`CONVENTIONS.md:7-25`): Policies en `app/Policies/`, "no uses `abort_if`/`abort_unless` en controllers ni Livewire"; API → `FormRequest` (`WineryApiRequest`) y `Model::forUser()->findOrFail()`; Edit: `authorize('update',$m)` si hay Policy, si no `authorizeOwnership($m)` (`CONVENTIONS.md:73-76`).

---------------------------------------------------------------------------------------------------

### 1. RUTAS

#### 1.1 Cadena de middleware efectiva (EXISTE)

`routes/web.php:196` → grupo `['auth','check.can_login','password.changed','require.password.change','verified']` que hace `require` de: plots, clients, map, sigpac, profile, subscription, payment (`web.php:214-221`), `admin/supervisor/winery/viticulturist/producer/remote-sensing/do` (`web.php:229-235`). `config.php` está comentado (`web.php:218`) → muerto.
`routes/viticulturist.php:41-44`: `role:viticulturist,producer` + prefix `viticulturist` + name `viticulturist.`. Es decir **el producer también entra en `/viticulturist/*`** además de `/producer/*` (`routes/producer.php:40-42`, `role:producer`).

Tres niveles de acceso dentro del fichero:

| Bloque | Líneas | Middleware adicional | Significado |
|---|---|---|---|
| Plan básico (free) | `viticulturist.php:46-125` | ninguno (o `require.winery` / `require.supervisor` por subgrupo) | dashboard, quick-entry, calendar, settings, winery-access/requests, announcements, soporte, campañas, cuaderno digital, fenología, plagas |
| Plan completo | `viticulturist.php:128-467` | `require.ability:financial_stats` | **TODO** lo demás (PAC, ROPO, facturas, almacén, informes, etc.) |
| Subgrupos con bodega | 116, 152, 174, 276, 342, 465 | `require.winery` (redirect a dashboard con warning, `RequireWinery.php:14-24`) | entregas, contenedores, trazabilidad, liquidaciones, cosecha comercializada |
| DO | 62 | `require.supervisor` (`RequireSupervisor.php:14-24`) | denominación |

#### 1.2 Tabla ruta → componente → middleware (viticulturist.php; 200 `Route::get`, 0 POST/PUT/DELETE: todo mutante es Livewire o API)

Prefijo de nombre `viticulturist.`; middleware base `role:viticulturist,producer`. "FC" = `require.ability:financial_stats`.

| Ruta (prefijo `/viticulturist`) | Componente / Controller | Extra | Línea |
|---|---|---|---|
| `/dashboard` | `Viticulturist\Dashboard` | — | 47 |
| `/quick-entry` | `Viticulturist\QuickEntry` | — | 49 |
| `/calendar` | `Calendar` | — | 50 |
| `/settings` | `Settings` | — | 51 |
| `/settings/taxes`, `/settings/invoicing` | **closure redirect, sin nombre** | — | 52-57 |
| `/winery-access`, `/winery-requests` | `WineryAccess\Index`, `WineryRequests\Index` | — | 59-60 |
| `/announcements` | `Announcements\Index` | — | 61 |
| `/denomination` | `Denomination\Index` | `require.supervisor` | 62 |
| `/support`, `/support/create` | `Support\Index`, `Support\CreateTicket` | — | 64-67 |
| `/campaign` CRUD (4) | `Campaign\{Index,Create,Show,Edit}` | — | 69-74 |
| `/digital-notebook` + 11 tipos (index/create/edit) + harvest(show/edit) + estimated-yields | `DigitalNotebook\*` | — | 76-107 |
| `/phenology` CRUD | `Phenology\*` | — | 109-113 |
| `/harvests`, `/harvests/planting/{planting}` | `Harvests\Index/Show` | `require.winery` | 116-119 |
| `/pest-management`, `/{pest}` | `PestManagement\*` | — | 122-125 |
| `/financial-stats`, `/pac-compliance` | `FinancialStats`, `PacComplianceDashboard` | FC | 131-134 |
| `/pac/*` (dashboard, superficies, eco-regimenes, ayudas, declaraciones CRUD + `/pdf` controller) | `Pac\*`, `PacDeclarationPdfController` | FC | 137-148 |
| `/harvests/export/pdf`, `/create-delivery`, `/{delivery}/edit-delivery`, `/{delivery}/albaran` | `HarvestsPdfController`, `Harvests\CreateDelivery/EditDelivery`, `HarvestDeliveryAlbaranController` | FC + `require.winery` | 152-157 |
| `/field-applicators`, `/field-equipment` CRUD | `FieldApplicators\*`, `FieldEquipment\*` | FC | 160-171 |
| `/marketed-harvests` CRUD | `MarketedHarvests\*` | FC + `require.winery` | 174-178 |
| `/residue-analyses`, `/residue-managements`, `/advisory-memberships` CRUD | idem | FC | 181-199 |
| `/campaign-documents`, `/{document}/download` | `CampaignDocuments\Index`, `CampaignDocumentController@download` | FC | 202-205 |
| `/campaign-sign` | `CampaignSign\Index` | FC | 208-210 |
| `/planned-works` CRUD | `PlannedWorks\*` | FC | 213-217 |
| `/warehouse/*` (index, stock analytics/export/create/edit/consume/movements, supplies, warehouses) | `Warehouse\Index`, `Inventory\*`, `Supplies\*`, `Warehouses\*`, `InventoryExportController` | FC | 220-232 |
| `/energy-usages`, `/commercial-authorizations`, `/exploitations`, `/cue-exports`, `/plot-environments` CRUD | idem | FC | 235-267 |
| `/meteorology`, `/field-activities` | **`Winery\Meteorology\Index`, `Winery\FieldActivities\Index`** (componentes de otro rol) | FC | 270, 273 |
| `/containers` CRUD (`/{id}` sin binding) | `Containers\*` | FC + `require.winery` | 276-281 |
| `/viticulturists` (closure redirect) + `/create` | closure / `Viticulturists\Create` | FC | 285-290 |
| `/personal` index/create/workers(closure redirect)/viticulturist create+edit/`{crew}` show+edit | `Personal\*`, `Viticulturists\Create/Edit` | FC | 292-308 |
| `/machinery` CRUD, `/phytosanitary-products` CRUD | `Machinery\*`, `PhytosanitaryProducts\*` | FC | 311-323 |
| `/clients` CRUD (sin `can:`) | `App\Livewire\Clients\*` | FC | 326-331 |
| `/invoices` (+harvest, grape-purchase[`require.winery`], harvest-sale CRUD+2 PDFs, `{invoice}` edit/pdf/albaran/show) | `Invoices\*`, `Billing\HarvestSale\*`, `InvoicePdfController` | FC | 334-358 |
| `/container-returns`, `/harvest-byproducts`, `/harvest-declarations` CRUD | idem | FC | 361-379 |
| `/official-reports` + `/{report}/download|preview` | `OfficialReports\*`, `OfficialReportController` | FC | 382-387 |
| `/notifications`, `/winery-messages` | `Notifications\Index`, `WineryMessages\Index` | FC | 390-394 |
| `/subcontracting`, `/agri-insurance`, `/certifications`, `/plot-costs`, `/water-concessions`, `/fertilization-plans`, `/phytosanitary-alerts`, `/soil-analyses`, `/biodiversity-records` CRUD | idem | FC | 397-459 |
| `/verifactu` | **`Winery\Verifactu\Dashboard`** | FC (no `verifaktu`) | 431 |
| `/campaign-comparison` | `CampaignComparison\Index` | FC | 462 |
| `/grape-traceability` | `GrapeTraceability\Index` | FC + `require.winery` | 465 |

#### 1.3 Rutas compartidas (otros ficheros)

| Fichero:línea | Rutas | Middleware | Autorización real |
|---|---|---|---|
| `routes/plots.php:14` | `/plots` index/map/territory/plantings/create/{plot}/edit… | `auth`, `role:admin,supervisor,winery,viticulturist,producer`; `can:update,plot` en edit (28), `can:create,Plot` (26), `can:update,PlotPlanting,planting` (24-25), `can:create,PlotPlanting,plot` (30-32) | **`/plots/{plot}` (27) sin `can:view` en ruta**: lo hace `Plots\Show::mount` (`app/Livewire/Plots/Show.php:51-54`) |
| `routes/clients.php:13` | `/clients` index/create/insights/{client}/edit | `role:admin,supervisor,winery,viticulturist,producer`; `can:view/update/create` | **Duplica** `viticulturist.php:326-331` (mismos componentes, sin `can:` en la versión viticultor; compensado en `Clients\Show::loadClient`/`Edit::mount`) |
| `routes/map.php:6` | `/map/{id}`, `/map/municipality/{id}` | `auth`,`verified` (sin `role`) | `MapController` usa `authorize('view',$plot)` (`MapController.php:50,111,133,156`) |
| `routes/sigpac.php:10-33` | `/sigpac/*` lectura todos; escritura `role:admin` | closure redirect (14) | catálogo; `municipality-map` filtra por `Plot::forUser` |
| `routes/remote-sensing.php:21` | `/remote-sensing/*` | `require.ability:remote_sensing`, `role:viticulturist,producer,winery`; `->can('view','plot')` en 38,70,73 | closures en 43-65: `report/plot/{plot}` hace `abort_unless(can view)` (44); **`report/global` y `api/plots/ndvi` sin checks propios** (scoped por `Plot::forUser`) |
| `routes/profile.php:6`, `subscription.php:6,14`, `payment.php:6` | profile/subscription/payment | `auth`,`verified` | comunes a todos los roles |
| `routes/config.php`, `routes/do.php` | — | — | `config.php` no se carga (`web.php:218`); `do.php` vacío (3 líneas) |
| `routes/web.php:224` | `/producer/dashboard` | `role:producer` | — |

#### 1.4 Hallazgos de rutas (EXISTE)

- **Closures**: `viticulturist.php:52,55,286,296` (4 redirects; 2 sin nombre), `remote-sensing.php:43,56`, `sigpac.php:14`, `subscription.php:15`, `profile.php:10`, 15+ en `web.php`. Impiden `php artisan route:cache`.
- **Un único gate de plan** para ~85 % del fichero: `require.ability:financial_stats` (`viticulturist.php:128`). Las abilities granulares de `config/plans.php:30-37` (`PAC`, `HARVEST_OPERATIONS`, `ROPO_APPLICATORS`, `VERIFAKTU`, `NOTEBOOK_ACCESS`) **no se usan en ninguna ruta** (grep `Ability::PAC|ROPO|HARVEST_OPERATIONS|VERIFAKTU` en app/resources/routes: 0 usos de gating). `/viticulturist/verifactu` se gatea con `financial_stats`, no con `verifaktu`.
- **Deriva plan↔rutas**: `config/plans.php:14-24` declara en el plan `free` `INVOICING`, `CELLAR_MANAGEMENT`, `HARVEST_RECEPTION`, `WINE_PROCESS`; pero en rutas viticultor facturas (`:334`) y contenedores (`:276`) están dentro del bloque de pago.
- **Prefijo `harvests` duplicado** en dos grupos (`:116` y `:152`) con distinto gate: correcto, pero frágil (mismo `name('viticulturist.harvests.')`).
- **Componentes de otro rol reutilizados** bajo `viticulturist.*`: `Winery\Meteorology\Index` (270; scoped por `Plot::where('viticulturist_id',Auth::id())`, `Meteorology/Index.php:29,50,88,124`), `Winery\FieldActivities\Index` (273), `Winery\Verifactu\Dashboard` (431; scoped por `Invoice::where('user_id')`, `Dashboard.php:170,180`). Aceptable pero rompe el principio "un namespace por rol".
- **Rutas duplicadas funcionales**: `viticulturists/create` (289) y `personal/viticulturist/create` (299) → mismo `Viticulturists\Create`; `invoices/harvest-sale/{id}/pdf` (349) y `invoices/{invoice}/pdf` (355) → mismo `InvoicePdfController@invoice`; `clients.*` (clients.php) vs `viticulturist.clients.*`.
- **Componentes huérfanos** (no enrutados ni embebidos; grep 0 refs): `Viticulturist\Personal\Workers\Index`, `Viticulturist\Viticulturists\Index`, `Viticulturist\Personal\Index`, `OnboardingWelcome`, `AnnouncementsBanner` (código muerto; ver §6 por IDOR latente en Workers\Index).
- Middleware huérfano/dead: `require.complete` (`RequireCompleteAccess`), `api.check.beta`, `check.beta` (solo en `config.php` no cargado), `LogCriticalActions`, `ApiRateLimiter`, `CustomCors` (no registrados ni referenciados).

---------------------------------------------------------------------------------------------------

### 2. MIDDLEWARE

Aliases en `bootstrap/app.php:62-76`; globales `ForceHttps`, `SecurityHeaders`, `BotDefense`, `ImpersonationTimeout` (`:38-56`), `SetLocale` en grupo web (`:60`).

| Alias | Clase | Qué hace (leído) |
|---|---|---|
| `role` | `CheckRole.php:12-36` | `in_array($user->role, $roles)`; si no, `SecurityLogger::logAccessDenied` + `abort(403)`. Sin roles → pasa. **Comprueba `users.role` literal**: producer no cuenta como viticulturist salvo que se liste (`role:viticulturist,producer`) |
| `api.role` | `ApiRole.php:12-33` | rol vivo ∈ roles **y** (si hay token real) `tokenCan($r)` para algún rol. Tokens se crean con ability `[$user->role]` (`AuthController.php:199,272,383,573,673`). Sin token (sesión/test) basta rol |
| `require.ability:X` | `RequireAbility.php:19-56` | `$user->hasPlanAbility(X)`; si no: JSON 403 `upgrade_required`; viticultor/producer (`hasBasicFreeAccess`) → redirect `subscription.manage` con flash; resto → `pricing` |
| `winery.ability:X` | `CheckWineryAbility.php:27-62` | exige `hasWineryAccess()`; si `!abilities_configured` → solo plan; si configurado → plan **y** override DO (cache 60 s `winery:{id}:granted_abilities`). **No aplica al viticultor puro** (`hasWineryAccess` = winery|producer, `User.php:173-176`); solo se usa en `routes/winery.php` y en el bloque `/winery` de la API |
| `require.winery` | `RequireWinery.php:14-24` | `hasViticulturistAccess() && hasWinery()` (cache 300 s, `HasHierarchy.php:176-193`); si no → redirect dashboard + warning |
| `require.supervisor` | `RequireSupervisor.php:14-24` | `hasViticulturistAccess() && hasSupervisor()` (cache 300 s, `HasHierarchy.php:122-137`) |
| `check.can_login` | `CheckCanLogin.php` | `!can_login` → borra tokens, 403 JSON / logout web (permite impersonación) |
| `password.changed` / `require.password.change` | `EnsurePasswordIsChanged.php`, `RequirePasswordChange.php` | `password_must_reset` → `/password/force-reset`; `needsPasswordChange()` (cache en sesión) → `auth.change-password-required`. **Solo web**: la API protegida usa únicamente `['auth:sanctum','check.can_login']` (`api.php:143`) y `AuthController` no consulta `password_must_reset` (solo lo pone a false, `:351`) |
| `winery`-only | `RedirectProducerToViticulturistPlots`, `EnsureProducerBuysExternalGrape` | específicos producer |

#### Cómo se resuelve el plan efectivo del viticultor (EXISTE, `app/Models/Traits/HasBetaAccess.php`)

1. `hasActiveAccess()` (`:95-113`): cubierto por DO (solo bodega) **o** beta activo no expirado **o** suscripción activa.
2. `effectivePlan()` (`:170-192`): sin acceso activo → `free`; supervisor → `do`; winery-only → `winery`; producer → `producer`; resto (viticultor) → `vit_pro`.
3. `planAbilities()` (`:200-220`) resuelve `config/plans.php` con prefijos `@plan`. `vit_pro` = `@free` + `REMOTE_SENSING, VERIFAKTU, PAC, HARVEST_OPERATIONS, FINANCIAL_STATS, ROPO_APPLICATORS, NOTEBOOK_ACCESS` (`plans.php:30-37`). Free **no** incluye `FINANCIAL_STATS` → todo el bloque `viticulturist.php:128+` redirige a `subscription.manage` en plan free.
4. `hasPlanAbility($code)` (`:234-246`): excepción producer para `GRAPE_PURCHASE_INV`/`VITICULTURIST_PANEL` (requiere `compra_uva_externa`).
5. `hasBasicFreeAccess()` (`:119-122`) = `hasViticulturistAccess()` → solo selecciona el mensaje de upgrade.

Observación: la comprobación de plan para la **web** es un único ability (`financial_stats`) que actúa como "interruptor Pro"; las demás abilities son decorativas en el router.

---------------------------------------------------------------------------------------------------

### 3. API (`routes/api.php`, 883 líneas, prefix `api/v1`: `bootstrap/app.php:14`)

#### 3.1 Estructura (EXISTE)

- Públicas con throttle: login/register/google/apple/forgot/reset/claim/verify (`api.php:132-139`); refresh con `auth.refresh` (127).
- Protegido: `['auth:sanctum','check.can_login']` (`:143`). Sin `verified`, sin `password.changed`.
- Grupo viticultor: `Route::prefix('viticulturist')->middleware(['api.role:viticulturist,producer'])` (`:597-823`), ~110 endpoints, controllers `app/Http/Controllers/Api/Viticulturist/*` (54 ficheros), Resources `app/Http/Resources/Api/*` (56).
- **Solo 4 rutas del grupo viticultor llevan `require.ability`**: `/plots/{plot}/ndvi` (649), `/ndvi` (650), `/financial-stats` (779), `/remote-sensing` (798). El resto (~100) **no tiene gate de plan**.
- FormRequests viticultor (`app/Http/Requests/Api/Viticulturist/`): `ViticulturistApiRequest` (base, `authorize()` = `hasViticulturistAccess`) + `IndexContainerReturnRequest`, `IndexHarvestSaleInvoiceRequest`, `IndexNotebookRequest`, `IndexTypedNotebookRequest`, `StoreContainerReturnRequest`, `StoreNotebookRequest`, `UpdateNotebookRequest` = **7 de 54 controllers**; los otros 47 validan inline con `$request->validate()` (p.ej. `PlotCostController.php:60`). `CONVENTIONS.md:34-35` solo exige FormRequest para `Api/Winery`.
- Autorización en controllers viticultor: 0 `authorize()`/`Gate::`/`->can(`; scoping manual `where('viticulturist_id',$user->id)` o `forViticulturist()` (87 ocurrencias). Los modelos con Policy (Plot, Campaign, AgriculturalActivity, Crew, Machinery, Client, Invoice, Harvest…) **no se consultan en la API** (se reimplementa el criterio). Única excepción: `Api\RemoteSensingController` usa `AuthorizesRequests` (`:25`).

#### 3.2 Casos de uso UI (Livewire) vs API

| Caso de uso | UI viticultor | API viticultor | Notas |
|---|---|---|---|
| Parcelas: listar/ver/geometrías/plantaciones | `Plots\Index/Show` | GET `/plots*` (602-607) | UI: `PlotPolicy` (incluye parcelas de **pares de la misma bodega**, ver H-8); API: solo propias |
| Parcela: crear/borrar/plantaciones CRUD | `Plots\Create/Edit`, `Plantings\*` | **no existe** (solo `PUT /plots/{id}` con 4 campos, 608) | solo UI |
| Campañas | CRUD + activate + sign (mid/final) | list/active/compare/activities/`lock` (611-615) | `lock` API (`CampaignController.php:103-119`) ≠ UI `CampaignSign` (mid+final validation, `CampaignSign/Index.php:55-118`): dos caminos de cierre con reglas distintas |
| Cuaderno digital | 8 tipos Create/Edit/Index/delete | CRUD genérico + typed (621-639) | lógica duplicada: UI usa `NotebookActivityService` (transacción), API `NotebookController::createDetails` sin transacción (`store` crea actividad `:127-137`, luego detalles) |
| Estimaciones de rendimiento | CRUD | list+store (621-622) | |
| Fenología, costes, energía, decl. cosecha, docs campaña, suelo, biodiversidad, residuos, planes trabajo, fertilización, alertas fito, agua, subcontratación, entorno, maquinaria, fitosanitarios, cuadrillas, aplicadores, equipos, cosecha comercializada, subproductos, certificaciones, autorizaciones, seguros, explotaciones, envases | CRUD completo (index/create/edit/delete) | **solo GET index + POST store** (653-766) | API sin update/delete (salvo notebook, plots) |
| Almacén/insumos | stock create/edit/consume/movements/export, supplies, warehouses | `GET /warehouse` + `POST /warehouse` (crea almacén, no stock) (713-714) | |
| Facturas (venta, harvest-sale), PAC declaraciones (create/edit/submit/pdf), informes oficiales (generar/descargar/firma), Verifactu, entregas a bodega (create/edit/dispute/albarán), contenedores, clientes edit/delete | sí | solo lectura de `harvest-sale-invoices`, `grape-purchase-invoices`, `pac-declarations`, `pac-payments`, `official-reports`; clientes list+store | emisión/anulación fiscal solo UI |
| Notificaciones, anuncios, mensajes bodega | sí | list + markRead (812-822) | |
| Soporte | `Support\Index/CreateTicket` | `support-tickets` list+store scoped (808-809) | la API está bien scoped; la UI no (H-2) |
| Teledetección | dashboards + exports | `/ndvi*`, `/remote-sensing` | |
| Meteorología | `Winery\Meteorology\Index` | `/weather` (618) | |
| Quick-entry, calendario, onboarding, ajustes fiscales/firma/impuestos, winery-requests (join), winery-access approve/reject/revoke, denominación revoke, personal/invitar viticultores | sí | **no existe** (solo `GET /winery-access`, `/denomination`) | |
| Push, `/me`, feedback, catálogos | — | sí | solo API |

#### 3.3 Gating de plan UI vs API (EXISTE) — divergencia

Web: ~85 % del módulo detrás de `require.ability:financial_stats`. API: ~100 endpoints equivalentes sin ability (p.ej. `plot-costs` 657, `energy-usages` 661, `machinery` 717, `field-applicators` 729 [ROPO], `marketed-harvests` 738, `official-reports` 762, `clients` 769, `harvest-sale-invoices` 773, `pac-declarations` 804, `cue-exports` 795, `compliance` 646…). El propio `RequireAbility.php:33-36` documenta el fallo ("un plan free consumía módulos de pago sin límite") y solo se corrigió en 4 rutas. Un viticultor **free** puede consumir/crear esos módulos por API.
Tampoco se aplica `require.winery` en la API (`grape-traceability` 782, `grape-purchase-invoices` 776, `marketed-harvests` 738): devuelven vacío, no es fuga.

---------------------------------------------------------------------------------------------------

### 4. POLICIES (35 ficheros en `app/Policies/`)

#### 4.1 Registro (EXISTE)

`app/Providers/AppServiceProvider.php:106` declara `class AppServiceProvider extends ServiceProvider` y en `:113-149` un `protected $policies = [...]`. **Esa propiedad solo funciona en `AuthServiceProvider`**; en un `ServiceProvider` plano es código muerto (no hay `registerPolicies()`/`Gate::policy` en todo `app/` ni `bootstrap/`, grep). Las policies funcionan por **auto-discovery** de Laravel (`App\Models\X` → `App\Policies\XPolicy`), válido porque los 35 nombres siguen la convención. Riesgo: si un modelo se renombra, la policy deja de aplicarse en silencio y el array engaña.

#### 4.2 Tabla Policy → modelo → quién autoriza

| Policy | Modelo | Habilidades | Quién (leído) |
|---|---|---|---|
| `PlotPolicy` | Plot | viewAny, view, create, update, delete | admin todo; supervisor/winery por `WineryViticulturist`; **viticulturist/producer**: view = propias **+ `Plot::forViticulturist`** (propias, de viticultores creados por él, de **pares del mismo supervisor y de pares de sus bodegas**, `PlotQueryBuilder.php:71-115`); update = propias o viticultores creados por él (`PlotPolicy.php:134-148`) |
| `PlotPlantingPolicy` | PlotPlanting | viewAny, view, create(?Plot), update, delete, viewHarvestSummary | derivada de Plot; `viewHarvestSummary` = admin o dueño de parcela |
| `CampaignPolicy` | Campaign | viewAny, view, create, update, delete, activate, sign | solo `viticulturist_id === user.id`; update/delete/activate exigen `!locked_at`; `sign` (23/11/2026) solo exige propiedad, porque las firmas pendientes se completan tras un cierre por API (DV-10). **No tiene `lock`** (la API lo hace inline, bajo `lockForUpdate`) |
| `AgriculturalActivityPolicy` | AgriculturalActivity | viewAny, view, create(?Plot), update, delete | dueño; update/delete exigen `!is_locked` |
| `CrewPolicy` | Crew | viewAny, view, create, update, delete | líder (`viticulturist_id`); delete solo sin actividades |
| `MachineryPolicy` | Machinery | viewAny, view, create, update, delete | dueño viticultor |
| `ClientPolicy` | Client | viewAny, view, create, update, delete | admin / `user_id` (viticulturist, producer, winery) |
| `InvoicePolicy` | Invoice | viewAny, view, create, update, delete | admin / `user_id` |
| `HarvestPolicy` | Harvest | viewAny, view, create, update, delete, manageAsWinery | winery dueña (`winery_id`) o viticultor vía `activity.viticulturist_id`; supervisor lectura |
| `HarvestDeliveryPolicy` | HarvestDelivery | view, update, delete | admin / `viticulturist_id` (sin viewAny/create) |
| `WinePolicy`, `WineTransfer/Loss/FermentationControl/Analysis/Bottling/Labeling/TastingNote/Cost`, `Container`, `ContainerRoom`, `CellarOperation`, `LabelBatch`, `ProductLot`, `Oenologist`, `Supplier`, `SanitaryRegistration`, `BottlingAuthorization`, `EcoCertification`, `ExternalGrape`, `WineryDocument`, `WinerySupply` | modelos de bodega | update/delete (+ view/create en algunas) | winery/producer (fuera de ámbito viticultor) |
| `DoLabel`, `DoInspection`, `DoQualification` | DO | CRUD | supervisor/admin |

#### 4.3 Modelos del viticultor SIN Policy (EXISTE; grep `viticulturist_id` en `app/Models`)

AdvisoryMembership, AgriInsurance, BiodiversityRecord, CampaignDocument, Certification, CommercialAuthorization, CueExport, EnergyUsage, EstimatedYield, Exploitation(+Dgc), FertilizationPlan, FieldApplicator, FieldEquipment, HarvestByproduct, HarvestDeclaration, MarketedHarvest, OfficialReport, PacDeclaration, PacPayment, PhenologyObservation, PhytosanitaryAlert, PhytosanitaryContainerReturn, PhytosanitaryProduct, PlannedWork, PlotCost, PlotEnvironment, ResidueAnalysis, ResidueManagement, SoilAnalysis, Subcontracting, Supply, Warehouse, ProductStock, WaterConcession, WineryJoinRequest, NotebookAccessRequest, SupportTicket.

Estos dependen de `authorizeOwnership()` (25 `Edit` que heredan de `Viticulturist\AbstractEdit`, `Shared/AbstractEdit.php:75-80`, strict `!==`), de `findOwned()` (`Viticulturist/AbstractIndex.php:23-26`) o de `where('viticulturist_id')` manual (API, controllers `CampaignDocumentController.php:13`, `OfficialReportController.php:14,25`, `PacDeclarationPdfController.php:14` con `abort(403)` inline). Es **coherente con `CONVENTIONS.md:74-76`** (permite `authorizeOwnership` si no hay Policy) pero deja sin test/guardarraíl central: `PhytosanitaryProduct`, `Warehouse`, `ProductStock`, `Supply`, `SupportTicket` (donde están los defectos H-2/H-3/H-5).

#### 4.4 Cumplimiento de CONVENTIONS en Livewire viticultor (EXISTE)

- 43 `abort(...)`/`abort_if`/`abort_unless` en `app/Livewire/Viticulturist` (grep) vs `CONVENTIONS.md:10` ("no uses abort_if/abort_unless"). La mayoría son `if (! Auth::user()->can(...)) abort(403)` (usan Policy pero no `$this->authorize`). Solo 4 llamadas `->authorize(`: `Harvests/EditDelivery.php:64,171`, `Harvests/Show.php:28`, `RemoteSensing/PlotAnalysis.php:50`. Comprobaciones con rol/propiedad inline sin Policy: `Inventory/ConsumeStock.php:39-43`, `Inventory/Movements.php:24-31`, `Inventory/EditStock.php:65-69`, `Supplies/Create.php:40`, `Supplies/Edit.php:42`, `Warehouses/*`, `Pac/Declarations/Edit.php:29`, `Phenology/Edit.php:43`, `PhytosanitaryProducts/Edit.php:41-45`.
- Edit/Create que **no** extienden la base de rol (`CONVENTIONS.md:64`): `Machinery/{Create,Edit}`, `Containers/{Create,Edit}`, `Inventory/{CreateStock,EditStock}`, `Invoices/{Create,Edit}`, `Billing/HarvestSale/{Create,Edit}`, `DigitalNotebook/EstimatedYields/Edit`, `Harvests/{CreateDelivery,EditDelivery}`, `Pac/Declarations/*`, `Supplies/*`(parcial). Son los lugares donde aparecen la mayoría de los defectos.

---------------------------------------------------------------------------------------------------

### 5. HELPERS ROLE-AWARE (EXISTE)

| Helper | Ubicación | Uso |
|---|---|---|
| `roleRoute($suffix,$params)` | `app/Helpers/helpers.php:336-366` (autoload `composer.json:45-48`) | Producer → `producer.*` (con alias `producerRouteSuffix`, `helpers.php:290-324`, solo `campaigns→winery-campaigns`), luego `winery.*`, `viticulturist.*`, último recurso nombre limpio. **830 usos en 321 ficheros** (vistas Blade) |
| `roleRouteIs(...$patterns)` | `helpers.php:382-399` | `routeIs` consciente de producer; 104 usos |
| `producerRouteSuffix` | `helpers.php:290-324` | alias de sufijos |
| `WithRoleAwareRedirect` (`roleRedirect`, `viticulturistRoleRedirect`) | `app/Livewire/Concerns/WithRoleAwareRedirect.php:25-48` | prefijo `producer`/`winery`/`viticulturist` + `navigate:true`; 58 llamadas `viticulturistRoleRedirect`, 97 referencias al trait |
| `Viticulturist\AbstractCreate/Edit::resolveIndexRoute/rolePrefix` | `Viticulturist/AbstractEdit.php:21-35`, `AbstractCreate.php` | producer→`producer.*` si `Route::has`; si no, nombre sin prefijo |
| `Shared\AbstractEdit::resolveIndexRoute` | `Shared/AbstractEdit.php:90-103` | winery→producer |

Riesgos: (a) `roleRoute` cae por defecto a `route($cleanSuffix)` sin prefijo → `RouteNotFoundException` si falta; (b) resolución por `Route::has` es dinámica y cara en vistas (830 usos); (c) hay **tres** implementaciones de la misma idea (helper, trait, `resolveIndexRoute` ×2). Hay tests guardarraíl (`tests/Feature/Producer/ProducerNavigationIntegrityTest.php`).

---------------------------------------------------------------------------------------------------

### 6. HALLAZGOS DE AUTORIZACIÓN

Leyenda: cada ítem verificado leyendo el código citado. Impacto asume atacante = viticultor/producer autenticado (plan con acceso a esa pantalla) manipulando peticiones Livewire/API.

#### ALTA

**H-1 · `ExecutiveDashboard` de teledetección: `selectedPlotId` público sin scoping (IDOR lectura + abuso de jobs)**
`app/Livewire/Viticulturist/RemoteSensing/ExecutiveDashboard.php:21` (`public ?int $selectedPlotId`), `:62-65` (`updatedSelectedPlotId()` → `loadSummary()` sin validar), `:101-108` (`Plot::select(...)->find($this->selectedPlotId)` **sin `forUser`**; resultado cacheado por id `:119`), `:160-175` (`generateData()` → `Plot::find()` sin scoping y encola `UpdatePlotSentinel2Job` para cualquier parcela), `:83-98` (`saveAlertSettings` escribe `PlotAlertPreference` para cualquier plot_id). `selectPlot()` (`:67-71`) sí valida, pero el hook por `wire:model`/`$set` lo evita. Contraste: el `Dashboard` hermano sí lo parchea ("Prevent IDOR", `Dashboard.php:158-163`).
Impacto: lectura de resumen NDVI/agua/temperatura/vendimia de parcelas ajenas (IDs secuenciales) y encolado ilimitado de jobs Sentinel-2 (coste externo).
Fix (PROPUESTA): `#[Locked]` en `selectedPlotId` o validar contra `$this->plots` en `updatedSelectedPlotId`/`loadSummary`/`generateData`; `can('view',$plot)`.

**H-2 · `Viticulturist\Support\Index::selectTicket` sin scoping + `addComment` (IDOR lectura/escritura)**
`app/Livewire/Viticulturist/Support/Index.php:32-37` → `SupportTicket::with(['user','comments.user','assignedTo'])->findOrFail($ticketId)` (copia del componente admin, sin `forUser`). `:45-70` `addComment()` crea comentario en `$this->selectedTicket` (cualquier ticket). La vista pinta todos los comentarios (`resources/views/livewire/viticulturist/support/index.blade.php:162-166`, sin filtrar `is_internal`). Ruta en plan **free** (`viticulturist.php:64-67`). La API equivalente sí está scoped (`Api/Viticulturist/SupportTicketController.php:20` `forUser`).
Impacto: leer tickets/comentarios (incl. internos de soporte) de cualquier usuario y comentar en ellos como atacante.
Fix: `SupportTicket::forUser(Auth::id())->findOrFail()`; Policy `SupportTicketPolicy` (PROPUESTA).

**H-3 · `Inventory\Movements`: `stockId` público, ownership solo en `mount()` (IDOR lectura)**
`app/Livewire/Viticulturist/Inventory/Movements.php:15` (`public $stockId`), `:20-33` (mount valida `user_id`), `:50-59` `render()` usa `ProductStock::findOrFail($this->stockId)` y `ProductStockMovement::where('stock_id',$this->stockId)` sin re-validar. Cambiando `stockId` desde el cliente se leen stock y movimientos (tratamientos, parcelas, notas, usuario) de otro tenant. Todo el repo tiene solo 7 `#[Locked]` (ninguno en Viticulturist; grep).
Fix: `#[Locked] public int $stockId` (o `public ProductStock $stock` con policy).

**H-4 · API: `campaign_id`/`plot_planting_id`/FKs aceptados con `exists:` sin comprobar propietario (IDOR escritura y fuga de lectura)**
- `PhenologyObservationController.php:52-77`: `plot_planting_id` solo `exists:plot_plantings,id`; luego `updateOrCreate([plot_planting_id,campaign_id,event], [...$validated,'viticulturist_id'=>$user->id])` y respuesta con `plotPlanting.plot`, `grapeVariety`, `campaign` (`:78`). Permite crear/sobrescribir observaciones sobre plantaciones ajenas (si coincide `campaign_id` ajeno, **reasigna `viticulturist_id`** del registro de la víctima) y filtra nombre de parcela/variedad/campaña.
- `campaign_id` ajeno aceptado (solo `exists:campaigns,id`, el `if(empty())` solo rellena el caso vacío) en: `AdvisoryMembershipController.php:34`, `BiodiversityRecordController.php:62`, `EnergyUsageController.php:54`, `FertilizationPlanController.php:48`, `FieldApplicatorController.php:53`, `HarvestByproductController.php:59`, `HarvestDeclarationController.php:50`, `MarketedHarvestController.php:81`, `PlannedWorkController.php:71`, `PlotCostController.php:62`, `PlotEnvironmentController.php:44`, `ResidueAnalysisController.php:48`, `ResidueManagementController.php:53`, `SoilAnalysisController.php:53`, `SubcontractingController.php:62`, `WaterConcessionController.php:48`, `CampaignDocumentController.php:53`, `Requests/.../StoreContainerReturnRequest.php:10`. Solo `NotebookController.php:119` y `EstimatedYieldController.php:93` verifican propietario. Los recursos (`PlotCostResource`, `…`) cargan `campaign` → nombre/fechas de campaña ajena.
- Otros FKs sin scoping: `EnergyUsageController.php:55` (`machinery_id`), `MarketedHarvestController.php:80` (`harvest_id`; de otro tenant), `StoreNotebookRequest.php:121` (`product_id` post-harvest sin filtro por `user_id`; el de phytosanitary sí lo filtra `:66`).
Contraste: `plot_id` sí se verifica en casi todos (p.ej. `PlotCostController.php:72-74`).
Fix (PROPUESTA): helper `ownedCampaignRule()` en `ViticulturistApiRequest` análogo a `WithOwnershipRules::campaignOwnershipRule` (`Concerns/WithOwnershipRules.php:30-43`); migrar a FormRequests.

**H-5 · API sin gate de plan (bypass de monetización)**: ver §3.3 (`routes/api.php:597-823`, solo 4 rutas con `require.ability`). Severidad alta a nivel negocio; un viticultor free usa por API PAC/ROPO/facturas de venta de cosecha/CUE/informes, etc., que la web bloquea (`viticulturist.php:128`).

#### MEDIA

**H-6 · `WithInvoiceClientAddress::updatedClientId` carga cliente ajeno (IDOR lectura PII)**
`app/Livewire/Concerns/WithInvoiceClientAddress.php:11-37` → `Client::with('addresses…')->find($value)` sin `user_id`; asigna `$availableAddresses = $client->addresses` y se renderiza (`resources/views/livewire/viticulturist/invoices/create.blade.php:35`, `edit.blade.php:189`). Usado por `Viticulturist\Invoices\Create/Edit`. Además `client_address_id` se valida solo con `exists:client_addresses,id` (`Concerns/WithInvoiceFormRules.php:22`, `WithInvoiceEditRules.php:37`) y se guarda (`Invoices/Create.php:178`, `Edit.php:322`) → la factura/PDF puede imprimir dirección de un cliente ajeno. (La validación de `client_id` sí es correcta, `WithInvoiceFormRules.php:12-21`, pero el hook ya ejecutó.)

**H-7 · `Machinery\Edit`: borrado arbitrario de ficheros del disco público vía `current_image` público**
`app/Livewire/Viticulturist/Machinery/Edit.php:48` (`public $current_image`), `:75` (se rellena en mount), `:94-101`: al subir imagen nueva `Storage::disk('public')->exists($imagePath)` → `delete($imagePath)` con valor **controlado por el cliente**. Permite borrar cualquier fichero del disco `public` (fotos de contenedores, avatares, imágenes de otros tenants) saltándose `Flysystem` solo en traversal. No hay `#[Locked]`. Fix: leer `$this->machinery->image`.

**H-8 · `Plots\Show::saveEnvironment` escribe sobre parcelas que el usuario solo puede VER (pares de bodega)**
`app/Livewire/Plots/Show.php:81-108`: solo `hasViticulturistAccess()`; no hay `can('update',$plot)`; `env_campaign_id` público (`:26`) sin validar (`:86-92`). Combinado con `PlotPolicy::view` (viticultor ve parcelas de otros viticultores **de su misma bodega** con source own/viticulturist, `PlotPolicy.php:112-124` + `PlotQueryBuilder.php:104-114`) permite crear/sobrescribir `PlotEnvironment` de parcelas ajenas y reasignar `viticulturist_id` del registro (`:98`). Además esa regla de `view` por pares (acceso `/plots/{plot}`, mapas, exportes RS) **no se refleja en la API** (`PlotController.php:23,168` solo propias): divergencia UI/API y posible exposición entre viticultores competidores en la misma bodega. Verificar si es intencional (PROPUESTA: acotar `forViticulturist` o añadir flag de consentimiento).

**H-9 · Selectores `exists:` sin ownership en formularios Livewire (cross-tenant FK)**
- `AbstractActivityForm.php:233` `crew_id` → `exists:crews,id` (existe `crewOwnershipRule()` `Concerns/WithOwnershipRules.php:69-80` pero **solo se usa en `EditHarvest.php:210`**); `:234` y `CreateHarvest.php:144-145`, `EditHarvest.php:211` `crew_member_id` → `exists:users,id` (cualquier usuario) y `resolveCrewMemberId` hace `CrewMember::firstOrCreate` con él (`:247-256`).
- `product_id` → `exists:phytosanitary_products,id` sin filtrar por `user_id` (modelo tenant-owned, `PhytosanitaryProduct.php:38-41`): `CreatePhytosanitaryTreatment.php:187`, `EditPhytosanitaryTreatment.php:226`, `CreatePostHarvest.php:109`, `EditPostHarvest.php:121`, `Inventory/CreateStock.php:54`; `field_applicator_id` `CreatePhytosanitaryTreatment.php:197` / `Edit…:235`.
- `warehouse_id`: `Inventory/CreateStock.php:60,67-74`, `Inventory/EditStock.php:51`, `Supplies/Create.php:91`, `Supplies/Edit.php:102`.
- `machinery_id`: `EnergyUsages/Create.php:86,97`, `Edit.php:99,109`. `phytosanitary_product_id`: `ContainerReturns/Create.php:63,~75`, `Edit.php:66`. `declaration_id`: `Pac/Payments/Index.php:78,156`.
- `Exploitations/Index.php:49-62` `saveDgc`: `dgc_plot_planting_id` sin regla (`dgcRules` `:93-99` solo plot_id/área).
Correctos (para contraste): `CommercialAuthorizations/Create.php:50-52`, `CueExports/Create.php:48-50`, `MarketedHarvests/Create.php:71-73` revalidan en `performCreate`.
Impacto: enlazar/ver nombres de productos, aplicadores o almacenes ajenos en registros PAC/ROPO; contamina informes oficiales.

**H-10 · `OfficialReports\Create::confirmAndGenerateReport` no valida `campaignId` (ruta de cola)**
`Viticulturist/OfficialReports/Create.php:136-190`: sin `validate()` de reglas del informe; `Campaign::find($this->campaignId)` sin `forViticulturist` (`:150-156`, nombre en `report_metadata`) y el Job hace `Campaign::findOrFail($campaignId)` sin scoping (`app/Jobs/GenerateOfficialReportJob.php:189-190`). La ruta síncrona `generateReport` sí usa `campaignOwnershipRule` (`:196-201`). Fuga de nombre/fechas de campaña ajena; `reportType` no validado en esta ruta.

**H-11 · Cierre de campaña/actividades no inmutable**
`CampaignSign\Index::signFinalValidation` y `Api CampaignController::lock` ponen `campaign.locked_at` pero ningún formulario de actividad/coste/etc. comprueba campaña bloqueada (grep `locked_at`: solo `Models`, `Observers`, `CampaignSign:116`, `PacComplianceDashboard:166`); `AgriculturalActivityPolicy::update` mira solo `is_locked`. El bloqueo por 7 días lo hace el comando `activities:lock-old` (`app/Console/Commands/LockOldActivities.php:15`) que **no está programado** en `routes/console.php` (grep: 0 referencias) — la UI promete bloqueo automático (`AbstractActivityForm.php:154-156`). Además `Edit*::update()` (`EditPruning.php:56-62`, `EditHarvest.php:127`) no re-chequea `isLocked`/Policy (solo en `mount`): TOCTOU.

**H-12 · API: `password_must_reset` / cambio de contraseña obligatorio no se aplican**
Grupo protegido `api.php:143` sin `password.changed`/`require.password.change`; `AuthController` no lo comprueba. Un usuario forzado a cambiar contraseña conserva acceso API completo.

**H-13 · `QuickEntry::save` crea actividades de cualquier tipo sin detalle ni Policy**
`Viticulturist/QuickEntry.php:44-69`: `activityType` solo `required|string` (sin `in:`), crea `AgriculturalActivity` sin fila de detalle (phytosanitary/harvest sin ROPO/producto/dosis) y sin `can('create')`; no comprueba campaña bloqueada. Disponible en plan free (`viticulturist.php:49`). Rompe validaciones PAC y puede insertar tipos inválidos.

#### BAJA

- **H-14** `Personal\Workers\Index` (huérfano, `Personal/Workers/Index.php:175-205`): `removeWorker(CrewMember)` y `assignToCrew` (`CrewMember::find` sin `assigned_by`) permitirían borrar/robar trabajadores ajenos; inalcanzable hoy (sin ruta ni embed) pero sería IDOR si se re-enlaza. Borrar o corregir.
- **H-15** `Containers\Edit.php:58-59,100` y `Create.php:61`: `existingPhotos` público no validado se persiste en `photos` (rutas arbitrarias).
- **H-16** `Settings\Taxes::toggleTax/setDefault` (`Settings/Taxes.php:30,73`) no validan que `$taxId` exista (`Tax::find()->name` null en `:96`). `Settings\Invoicing` permite resetear contadores de factura a 1 (`Invoicing.php:105-114`) — riesgo de numeración duplicada/Verifactu.
- **H-17** Modelo de acceso por `Viticulturist\AbstractEdit::authorizeOwnership` usa `!==` estricto (`Shared/AbstractEdit.php:75-80`): fail-closed si algún `viticulturist_id` no está casteado a int (no se vio problema, pero frágil).
- **H-18** `Clients\Insights::export` y `report/global` (`remote-sensing.php:56-65`) sin comprobación propia (scoped por usuario en servicio; verificar).
- **H-19** API `PlotController::update` solo propias (`PlotController.php:250`) mientras UI permite editar parcelas de viticultores creados (`PlotPolicy.php:134-148`): divergencia UI/API de permisos.
- **H-20** `Viticulturist\Support\Index::$selectedTicket` y similares: props públicas con modelos Eloquent sin `#[Locked]` (patrón general; 0 usos en Viticulturist).

Componentes revisados SIN problema (acciones con scoping correcto): todos los `Index` que heredan `findOwned` (AdvisoryMemberships, AgriInsurance, BiodiversityRecords, Certifications, CommercialAuthorizations, ContainerReturns, CueExports, FertilizationPlans, FieldApplicators/Equipment, HarvestByproducts/Declarations, MarketedHarvests, PlannedWorks, PlotCosts, Subcontracting…), `Campaign\*` (Policy), `Personal\{Show,Edit,UnifiedIndex}` + `WithCrewManagement/WithViticulturistOperations` (guard `editableBy`), `Containers\{Index,Edit,Show}` (`where user_id` en mount/acciones), `Warehouse\Index` (`:134-175`), `WineryAccess\Index`, `WineryRequests\Index`, `Pac\Declarations\Index`, `Billing\HarvestSale\Index` (`findInvoice` scoped), `Invoices\Index` (`findInvoice`), `CampaignDocuments\Index`, `EstimatedYields\*`, `Harvests\EditDelivery` (Policy), `Notifications\Index`, `Verifactu\Dashboard`, `Meteorology\Index`, controllers PDF/descarga (`CampaignDocumentController:13`, `OfficialReportController:14,25`, `PacDeclarationPdfController:14`, `InvoicePdfController:63-76`, `HarvestDeliveryAlbaranController:17`).

---------------------------------------------------------------------------------------------------

### 7. DUPLICACIONES

| Duplicación | Evidencia |
|---|---|
| Rutas de clientes dos veces | `viticulturist.php:326-331` vs `clients.php:13-25` (mismos componentes `Clients\*`) |
| Rutas `viticulturists/create` y `personal/viticulturist/create` | `viticulturist.php:289,299` |
| PDF de factura por dos patrones | `viticulturist.php:349,355` |
| Lógica de cierre de campaña UI vs API | `CampaignSign/Index.php:55-118` vs `Api/Viticulturist/CampaignController.php:103-119` (UI exige validación mid+final y marca user; API solo `locked_at`) |
| Creación de actividad UI vs API | UI `NotebookActivityService` (transacción) vs API `NotebookController.php:127-137,245+` (sin transacción) |
| Criterio de propiedad de parcelas UI vs API | `PlotPolicy::view` (incluye pares) vs `Api…\PlotController.php:23,168` |
| Validación de ownership: 3 implementaciones | trait `WithOwnershipRules` (Livewire), closures `where('viticulturist_id')` (API), `Rule::exists()->where()` (`Harvests/CreateDelivery.php:192`, `Containers/Create.php:188`) |
| Resolución de prefijo de rol: 4 sitios | `roleRoute` (`helpers.php:336`), `WithRoleAwareRedirect` (`:25-48`), `Viticulturist/AbstractEdit::resolveIndexRoute` (`:28-35`), `Shared/AbstractEdit::resolveIndexRoute` (`:90-103`) |
| Gate de plan Pro | `require.ability:financial_stats` repetido en 10 grupos de `routes/producer.php` (`:76,188,428,491,509,596,728…`) + 1 en viticulturist |
| `$policies` en AppServiceProvider vs auto-discovery | `AppServiceProvider.php:113-149` (muerto) |
| Componentes Index/Create/Edit casi idénticos | ~40 pares en `app/Livewire/Viticulturist/*` (patrón unificado ya aplicado en la mayoría; pendientes los de §4.4) |

---------------------------------------------------------------------------------------------------

### 8. PRIORIDADES SUGERIDAS (PROPUESTA)

1. Cerrar IDORs Livewire: H-1, H-2, H-3, H-6, H-7 (cada uno 1–5 líneas: scoping o `#[Locked]`). Añadir test guardarraíl "toda propiedad pública *Id de componentes Viticulturist es `#[Locked]` o se revalida" (grep-based).
2. API: helper de ownership de `campaign_id`/FK en `ViticulturistApiRequest` (H-4) y `require.ability:financial_stats` en el grupo viticultor equivalente al bloque web (H-5).
3. Aplicar `crewOwnershipRule`/`ownedProduct/warehouse/applicator` en `commonRules()` y formularios (H-9).
4. Programar `activities:lock-old` y hacer que cierre de campaña bloquee actividades (H-11); unificar cierre UI/API.
5. Higiene: eliminar `$policies` muerto o moverlo a `AuthServiceProvider`; borrar componentes huérfanos y middleware muerto; considerar Policies para PhytosanitaryProduct/Warehouse/ProductStock/SupportTicket/PacDeclaration/OfficialReport.

---

## Auditoría E (extractos) — Servicios, modelos, efectos secundarios y panel

### 3. app/Services

#### 3.1 Inventario de servicios usados por el viticultor (EXISTE)

Invocadores: LW = Livewire (rol), API = `app/Http/Controllers/Api/*`, Ctl = controller web, Job, Cmd = Console, Obs = Observers.
**Hecho clave**: los 56 controllers `Api/Viticulturist/*` solo importan **un** servicio (`WeatherService`, `Api/Viticulturist/WeatherController.php:7`). No usan `CampaignService`, `NotebookActivityService`, `HarvestNotebookService`, `PacDeclarationService`, `InvoiceService`, `OfficialReportService`, `UnifiedStockService`… (grep `Services\\` en `app/Http/Controllers/Api/Viticulturist` = solo ese). La API viticultor **no comparte lógica de escritura con la UI**.

| Servicio | L | Responsabilidad / métodos públicos | Invocadores | ¿Compartible UI↔API? |
|---|---|---|---|---|
| `CampaignService` | 96 | `create(User,array)`, `update(Campaign,User,array)`: unicidad por año, `winery_viticulturist_id`, activar | LW V: `Campaign\Create`, `Edit` | Sí, no usa `Auth` (recibe `User`). API no tiene alta de campañas (solo index/active/activities/compare/lock) |
| `NotebookActivityService` | 34 | `createActivity(array, callable)`, `updateActivity(...)`: transacción actividad+detalle | LW V: 14 formularios `DigitalNotebook\Create*/Edit*` (menos Harvest) | Sí. **API NO lo usa**: `Api/Viticulturist/NotebookController.php:122` hace `AgriculturalActivity::create()` y luego `createDetails()` (`:231`) **sin `DB::transaction`** → riesgo de actividad huérfana |
| `HarvestNotebookService` | 76 | `create(activityData, harvestData)`, `update(...)` | LW V: `CreateHarvest`, `EditHarvest` | Sí. API `harvests` va por `NotebookController::createDetails` |
| `PacDeclarationService` | 76 | `create`, `update` (declaración + ítems) | LW V: `Pac\Declarations\Create/Edit` | Sí. API solo `index` (`PacDeclarationController.php:12`) |
| `OfficialReportService` | 186 | `generatePhytosanitaryReport`, `generateFullNotebookReport`, `generatePDF`, `downloadReport(InFormat)`, `deletePDF` | LW V (2), Job `GenerateOfficialReportJob`, Ctl `Viticulturist\OfficialReportController` | Parcial: usa `auth()->id()` y `request()->ip()` (`:108-125`), no apto para Job sin sesión |
| `InvoiceService` | 305 | `generateSequentialNumber`, `calculateIrpfTotals/Line`, `calculateVatTotals/Line`, `validate*HarvestOwnership`, `generateDeliveryNoteCode`, `getInvoicingFormData` | LW V:4 (`Invoices\Create/Edit`, `HarvestSale\Create/Edit`), W:3, Concern 1, Models 1 | Sí (puro, recibe ids). API viticultor de facturas es solo `index` (`HarvestSaleInvoiceController.php:14`) |
| `ProducerInvoiceService` | 135 | `createInvoice`, `updateInvoice` (transacción + stock) | LW P: 2 | **No existe equivalente V**: `Viticulturist\Invoices\Create (279 L)/Edit (376 L)` hacen transacción+stock inline |
| `UnifiedStockService` | 112 | `reserveOrSell`, `cancelAllForEdit`, `confirmDelivery`, `cancelDelivery` | Svc: `ProducerInvoiceService`; Concern 1 (comentario `WithProducerInvoiceStatuses:114`) | Viticulturist **no lo usa** (CONVENTIONS: "Producer e Invoices") |
| `ContainerStockService` | 1043 | stock de cosecha/depósito: `initializeStock`, `adjustWeight`, `transferContainer`, `reserveStock`, `unreserveStock`, `confirmSale`, `directSale`, `releaseFromInvoice`, `adjustItemQuantity`… | Obs: `HarvestObserver`, `InvoiceItemObserver` (3 refs), LW V: `HarvestSale\Edit:54`, `WithCorrectiveInvoice:162`; W:1 | Acoplado a sesión: `Auth::id()` en **29 puntos** (`:45,119,161,203,241,276…`), cae a `$item->invoice->user_id` solo en algunos (`:431,458,498,792,989`) → inseguro en Jobs |
| `ProductStockService` | 151 | `static moveForInvoice`, `moveOnCreate` (lotes de producto `ProductLot`/`wine_lots`) | LW W:4, Obs 1 | Winery; **no cubre `ProductStock` del viticultor** (stock fitosanitario) pese al nombre |
| `ViticulturistOnboardingService` | 81 | `create(wineryId, actor, data)`, `inheritBeta` | **solo Winery** (`Winery\Viticulturists\Create:44`, `Invite`) | El panel viticultor no lo usa |
| `UserStatisticsService` | 207 | `getStatisticsForUser` | **solo Admin** (`Admin\Users\Show:66`) | n/a viticultor |
| `DashboardAlertsService` | 306 | `getAlerts(User)` (cache 300 s `dashboard_alerts_{id}`), `getAlertCount`; alertas winery + activity + RS | LW V:1, `Livewire\Notifications:53` (`new DashboardAlertsService`) | Sí; mezcla alertas winery y viticultor en un servicio (`:82-306`) |
| `SigpacGeometryService` | 188 | `fetchWkt`, `upsertGeometry`, `updateGeometry`, `buildWktFromCoordinates`, `generateForCodes` | LW `Plots\*`, `Sigpac\*` (compartidos), Svc 2 | Sí |
| `CatastroGeometryService` | 205 | `fetchWkt`, `upsertGeometry` | Concern `GeneratesCatastroGeometry` | Sí. Duplica estructura de `SigpacGeometryService` (fetch WKT + upsert geometría, `:28,72` vs `:23,71`) |
| `InventoryAnalyticsService` | 196 | consumo mensual, proyecciones, valor inventario | LW V `Inventory\Analytics` | Sí |
| `NotificationPreferencesService` | 173 | estáticos `getEffective`, `getCategoriesForRole` | `Livewire\NotificationPreferences` | Sí |
| `RemoteSensing/*` (22 ficheros, ≈7 300 L) | — | `NasaEarthdataService` (747), `CopernicusSentinel2Service` (535), `WeatherService` (510), `AdvancedAnalysisService`, `AlertService`, calculators, `RateLimitService`, etc. | LW V (≈20 refs; `NasaEarthdataService` ×8), API: `Api/RemoteSensingController`(NASA) y `Api/Viticulturist/WeatherController`; Cmd 5+; Jobs | Mixto. `Api/Viticulturist/RemoteSensingController` (43 L) **no usa servicios**. Livewire instancia con `new` (`Dashboard.php:215,244`, `AlertsWidget:21`) o `app()` — inconsistente |
| `Reports/*` (5) + `OfficialReportService` | 61-224 | `ReportPdfGenerator`, `ReportExporter`, `DigitalSignatureService`, generadores `FullNotebook…`/`Phytosanitary…` | solo desde `OfficialReportService` | Sí (internos). `request()->ip()/userAgent()` en `DigitalSignatureService:51,71`, generadores `:192/:193` |
| `Exporters/*` (3) | 296-385 | `SiexCsv/Xml`, `SilicieCsv` | W/API Winery; `Siex*` solo Svc/tests | n/a viticultor |
| `Validators/*` (4) | 57-536 | `PacComplianceValidator` (536), `PacEligibilityValidator`, `PlantingRightsValidator`, `WithdrawalPeriodValidator` | LW V instancia con **`new`**: `PacComplianceDashboard:70,185`, `PlantingsDashboard:96`, `PlotsDashboard:38`, `WithOfficialReportSummary:54`; Job `GenerateOfficialReportJob` | Sí (sin `Auth`) |
| `Tools/*` (8) | 40-189 | calculadoras públicas (`SprayMixCalculator`, `DiseaseRiskModel`…), `PhytoRegistryImporter` (Cmd) | LW `Tools\*`, Cmd | Públicas, no viticultor-específicas |

#### 3.2 Patrón de invocación (EXISTE)
- Livewire V: inyección en `boot()` (`HarvestSale\Create.php:47-49`) o `app(X::class)` (`CreatePruning.php:50`), y `new X` en validadores/RS/alertas (≥10 sitios). No hay un estándar.
- API viticultor: ningún servicio salvo Weather. Los controllers hacen Eloquent directo y `Cache::forget` a mano (`NotebookController::bustDashboardCache:224`).
- **PROPUESTA** (no existe): mover `createDetails/updateDetails` de `NotebookController` (`:231,308`) a `NotebookActivityService` + `HarvestNotebookService` y que ambas capas lo llamen; mismo trato para `PacDeclarationService`, `CampaignService`.

#### 3.3 Lógica de negocio equivalente duplicada (EXISTE)

| Lógica | Sitios (ruta:línea) | Comentario |
|---|---|---|
| Plazo de seguridad fitosanitario (`activity_date + withdrawal_period_days`) | `Console/Commands/SendWithdrawalPeriodAlertsCommand.php:47-63`; `Listeners/CheckWithdrawalPeriodAlerts.php:31-48` (**muerto**, ver 5); `Livewire/Concerns/WithHarvestControlPanel.php:80`; `Services/Validators/WithdrawalPeriodValidator.php:74,171`; `Services/Validators/PacComplianceValidator.php:357` | 5 implementaciones; el validador debería ser la única |
| Stock de cosecha vendida (reserva→venta) | `Livewire/Concerns/WithHarvestSaleStock.php:48,79,106` (escribe `HarvestStock` a mano, nivel cosecha `container_id=null`) vs `Services/ContainerStockService.php:413,477,551,774` (`reserveStock/unreserveStock/confirmSale/directSale`). `Viticulturist/Billing/HarvestSale/Index.php:76` marca entrega con `sellHarvestStock`, mientras `InvoiceItemObserver::created` reserva con `ContainerStockService::reserveStock` (`Observers/InvoiceItemObserver.php:19-35`) | dos libros de stock para el mismo `Harvest`; confirma el hallazgo "stock doble" de la auditoría backend |
| Consumo de stock fitosanitario | `Observers/PhytosanitaryTreatmentObserver.php:14,39` (FIFO por `ProductStock::availableForProduct`) y `Livewire/Viticulturist/Inventory/ConsumeStock.php:79` → ambos llaman `ProductStock::consume()` (`Models/ProductStock.php:104-121`) | no hay servicio; `consume()` hace lectura-modificación-escritura sin `lockForUpdate` ni transacción y trunca a 0 con `max(0,…)` pero registra el movimiento por la cantidad completa (`quantity_change = -$quantity`) → libro inconsistente |
| Numeración de facturas | `InvoiceService::generateSequentialNumber:23` (contador en `users`), `InvoicingSetting::generateAndIncrementInvoiceCode`, `WithCorrectiveInvoice::nextCorrectiveNumber:191` (conteo por año `R-AAAA-NNNN`) | tres esquemas de correlativo (deliberado según comentario, pero repartido) |
| Cálculo de KPIs de dashboard | `Livewire/Viticulturist/Dashboard.php:41-99` vs `Api/Viticulturist/DashboardController.php:25-51`; `Livewire/Viticulturist/FinancialStats.php` (219 L) vs `Api/Viticulturist/FinancialStatsController.php` (71 L) | cada capa consulta por su cuenta |
| Geometría WKT | `SigpacGeometryService` vs `CatastroGeometryService` | misma forma, dos clases |
| Facturas V vs P | ver 1.8 | ~550 L paralelas |
| Creación de actividad de cuaderno | `NotebookActivityService` (Livewire) vs `Api\NotebookController::store/createDetails` | sin transacción en API |

#### 3.4 Observación sobre "stock" y CONVENTIONS
`CONVENTIONS.md:55` afirma "3 servicios especializados… No toques stock directamente". Hay **al menos 4 mecanismos de stock** que afectan al viticultor y 2 no pasan por servicio: `ProductStock` (modelo+observer), `HarvestStock` vía trait `WithHarvestSaleStock`, `ContainerStockService`, y `Container*`/`ProductLot` en Winery.

---

### 4. app/Models — modelos del viticultor

Ninguno declara `$table` salvo excepciones (`Machinery`→`machinery`, `CrewMember`, `OnboardingProgress`→`onboarding_progress`, `SoilAnalysis`→`soil_analyses`, `ResidueManagement`, `NotebookAccessRequest`, `ProductLot`→`wine_lots`). El resto: plural snake por convención. **No existe `HasInfoviCalculations`** (grep en `app/` = 0; la deuda anotada en memoria ya no aplica). Traits de modelo existentes: `Auditable` (solo `Plot`), `HasFactory`, y en `User`: `HasBetaAccess, HasHierarchy, HasInvoicing, HasSubscriptions`.

#### 4.1 Propiedad por `viticulturist_id` (migraciones verificadas en `database/migrations`)

| Modelo | Tabla | Scope(s) | Relaciones clave (EXISTE) | Policy |
|---|---|---|---|---|
| AgriculturalActivity | agricultural_activities | OfType, ForViticulturist(int), ForUser(int), ForPlot, ForCampaign, ForPlanting (`:286,296`) | belongsTo Plot, PlotPlanting, User@viticulturist_id, Campaign, Crew, CrewMember, Machinery, WineryViticulturist; hasOne Phyto/Fertilization/Irrigation/CulturalWork/Observation/Harvest/PostHarvest | Sí |
| Campaign | campaigns | Active, ForYear, ForViticulturist(int) (`:107`) | belongsTo User, WineryViticulturist; hasMany AgriculturalActivity (sin hasMany EstimatedYield) | Sí |
| Plot | plots | `ForUser(User)` **muerto** (`Plot.php:426`) + builder `PlotQueryBuilder` | belongsTo User@viticulturist_id **y** User@owner_id (`:105,111`), soil/irrigation/…, hasMany AgriculturalActivity | Sí |
| PlotPlanting | plot_plantings | Active, Irrigated | belongsTo Plot (propiedad **solo vía Plot**; ni columna ni scope propio), hasMany Harvest, EstimatedYield, PhenologyObservation | Sí |
| Crew / CrewMember | crews / crew_members | ForViticulturist(+ForWinery), Individual | Crew: belongsTo User@viticulturist_id y @winery_id; CrewMember: User@viticulturist_id **y** @assigned_by | Crew sí / CrewMember **no** |
| Machinery | machinery | ForViticulturist, Active, OfType | belongsTo User, MachineryType; hasMany AgriculturalActivity | Sí |
| Supply / SupplyPurchase | supplies / supply_purchases | Active, ForViticulturist, LowStock | Supply: belongsTo User@viticulturist_id, Warehouse; hasMany SupplyPurchase | No |
| PacDeclaration (+Item) / PacPayment | pac_declarations / pac_declaration_items / pac_payments | ForViticulturist | PacDeclaration hasMany items; cast `eco_schemes` en **PacDeclarationItem** (`:22`), correcto | No |
| Exploitation, CueExport, CommercialAuthorization, Certification, EnergyUsage, AgriInsurance, AdvisoryMembership, BiodiversityRecord, FertilizationPlan, FieldApplicator, FieldEquipment, HarvestByproduct, HarvestDeclaration, MarketedHarvest, PhenologyObservation, PhytosanitaryAlert, PhytosanitaryContainerReturn, PlannedWork, PlotCost, PlotEnvironment, ResidueAnalysis, ResidueManagement, SoilAnalysis, Subcontracting, WaterConcession, ViticulturistSetting | (plural snake) | `ForViticulturist` en 23 modelos (idéntico `where('viticulturist_id',$id)`), `Active`, `ForCampaign` | belongsTo User@viticulturist_id (inverso `hasMany` en `User` **inexistente** salvo Plot/Activity/Campaign/Crew/CrewMember) | **No (32 modelos sin Policy)** |
| HarvestDelivery | harvest_deliveries | ForViticulturist, Pending/Matched/Disputed/Resolved | belongsTo User, PlotPlanting, Harvest | Sí |

#### 4.2 Propiedad por `user_id` (usados por viticultor)

| Modelo | Tabla | Scopes | Policy | Nota |
|---|---|---|---|---|
| Client | clients | Active, ForUser(int) | Sí | compartido V/W/P (`routes/clients.php:14`) |
| Invoice | invoices | ForUser(int) (`:263`), Paid/Unpaid/Overdue | Sí | **doble columna**: `user_id` y `viticulturist_id` (`Invoice.php:91,255`) |
| Warehouse, ProductStock(+Movement), PhytosanitaryProduct, Container, OfficialReport, InvoicingSetting, DigitalSignature, OnboardingProgress | warehouses, product_stocks, phytosanitary_products, containers, official_reports, invoicing_settings, digital_signatures, onboarding_progress | ForUser en PhytosanitaryProduct/OfficialReport/InvoicingSetting | Container sí; resto **no** | `Viticulturist\Containers\*` consulta `Container::where('user_id',…)` (`Containers/Index.php:43,61,72,92,119`) |
| HarvestStock | harvest_stocks | OfType, Sales… | No | |

#### 4.3 Hallazgos de modelos (EXISTE)

1. **Scope muerto/sombreado**: `Plot::scopeForUser(User)` (`Plot.php:426-429`) está tapado por `PlotQueryBuilder::forUser(User)` (`Models/Builders/PlotQueryBuilder.php:17-25`, inyectado en `Plot.php:94-97`); además hay 3 firmas distintas de `forUser`: `Plot(User)`, `AgriculturalActivity(int)` (`:296`), `Invoice/Client(int)`. Y `PlotQueryBuilder::forViticulturist(User)` (`:71`) vs `scopeForViticulturist($q,int)` en 23 modelos.
2. **23 copias de `scopeForViticulturist`** (`AdvisoryMembership.php:64`, `Campaign.php:107`, `Crew.php:60`, `AgriculturalActivity.php:286`…): mismo cuerpo. **PROPUESTA**: trait `OwnedByViticulturist`.
3. **Propiedad heterogénea dentro del mismo dominio**: `viticulturist_id` (activities, campaigns, plots, crews, machinery, supplies, PAC…), `user_id` (invoices, clients, warehouses, phytosanitary_products, product_stocks, containers, official_reports), ambos (`Invoice`), **derivada** (`PlotPlanting` vía Plot; `Harvest` con `winery_id` + `activity.viticulturist_id`: `Policies/HarvestPolicy.php:14-30`, `Models/Harvest.php:45,152`; `EstimatedYield` vía planting/campaign), y `Plot` con `owner_id` además de `viticulturist_id`. `Viticulturist\AbstractIndex::findOwned` y `AbstractEdit::ownerColumn` asumen una sola columna.
4. **`@property mixed $viticulturist_id` en `Harvest.php:19`** sin columna real en `harvests` (migraciones: solo `winery_id`) → doc engañosa.
5. **Relaciones sin inverso en `User`**: `User` declara `hasMany` de Plot (`User.php:265`), AgriculturalActivity (`:271`), Campaign (`:279`), Crew/CrewMember (`Traits/HasHierarchy.php:77,82`), Client/Invoice/InvoiceGroup (`HasInvoicing.php:17-33`). Faltan para los otros ≈35 modelos viticultor (Machinery, Supply, PacDeclaration, Exploitation…, Harvest@winery_id, HarvestDelivery). 159 `belongsTo(User::class…)` en 120 modelos frente a ≈20 inversos.
6. **JSON/casts**: todos los `->json()` de tablas de viticultor tienen cast `array` en el modelo (Observation.photos, Pest.*, ResidueAnalysis.results, CueExport.*, HarvestDeclaration.declaration_lines, FertilizationPlan.plan_lines, PacDeclarationItem.eco_schemes…). **Riesgo real**: `GrapeVariety.name`/`description` son traducibles (`GrapeVariety.php:28`, `HasTranslations`) → columna JSON `{"es":…}`; cualquier `select`/`join`/`pluck('name')` sin pasar por el accesor devuelve JSON crudo (bug de UI ya registrado en memoria `grape_varieties.name`); `$casts`: no hay.
7. **Sin cast de FKs de propiedad**: ningún modelo viticultor castea `viticulturist_id` a `integer`; `AbstractEdit::authorizeOwnership` usa `!==` (ver 1.3.9).
8. **Modelos usados por viticultor y bodega a la vez**: `Harvest` (dual), `GrapeReceptionBatch` (`viticulturist_id`+`winery_id`), `HarvestDelivery`, `Crew` (`winery_id`), `WineryViticulturist`, `WineryYieldForecast`, `Invoice`, `Client`, `Container`. Para ellos la Policy es dual (`HarvestPolicy::view/update` con `isOwnerWinery||isOwnerViticulturist`).
9. **32 modelos viticultor sin Policy** (lista en 4.1) frente a 10 con ella (Plot, PlotPlanting, Campaign, AgriculturalActivity, Crew, Machinery, Client, Harvest, HarvestDelivery, Invoice). Ownership recae en `findOwned` (404) y `authorizeOwnership` (403) → códigos HTTP distintos para la misma violación.

---

### 5. Observers, Events, Listeners, Jobs, Repositories, DTOs, ValueObjects, Enums

#### 5.1 Observers (registro: `app/Providers/AppServiceProvider.php:218-234`) — EXISTE

| Observer | Entidad | Efectos secundarios |
|---|---|---|
| `AgriculturalActivityObserver` (89 L) | AgriculturalActivity | `created`: log de auditoría + marca paso onboarding `STEP_REGISTER_ACTIVITY` (`:13-33`); `updating/deleting`: **lanza `\Exception` genérica** si `is_locked` (`:36-43,76-82`); `updated`: auditoría de cambios |
| `PhytosanitaryTreatmentObserver` (114 L) | PhytosanitaryTreatment | `created` → **consume `ProductStock` FIFO** (`:14-17,39-92`); `updated` solo ajusta si sube la dosis (`:22-36,94-114`); **sin `deleted`**: borrar un tratamiento no devuelve stock; falta de stock solo hace `Log::warning` (`:73-83`) y la creación sigue |
| `HarvestObserver` (287 L) | Harvest | `created`: `ContainerStockService::initializeStock` + `syncEstimatedYields` + enlace `HarvestDelivery`+notificación (`:23-50,164-260,268`); `updating`: ajusta peso/transfiere contenedor (`:56-80`); `updated`: libera stock en cambios de estado (`:87-110`); `deleting`: `releaseHarvestStock` (`:125-130`) |
| `InvoiceItemObserver` (165 L) | InvoiceItem | `created/updated/deleting/restored`: reserva/ajusta/libera `ContainerStockService` (`:19,51,97,140`); relanza excepción tras log |
| `InvoiceObserver` (345 L) | Invoice | numeración (`InvoicingSetting::getOrCreateForUser`, `:180`) y stock por estado |
| `PlotObserver` (89 L) | Plot | onboarding `STEP_CREATE_PLOT` + `Cache::forget("nav_onboarding_pending_{id}")` + `GeocodePlotJob::dispatch()->afterCommit()` (`:14-33,87`); `deleted/restored/forceDeleted` vacíos (`:48-62`) |
| `PlotPlantingObserver` (84 L) | PlotPlanting | auditoría created/updated/deleted |
| `CampaignObserver` (27 L) | Campaign | onboarding `STEP_REVIEW_CAMPAIGN` |
| `PhytosanitaryProductObserver` (25 L) | PhytosanitaryProduct | onboarding `STEP_ADD_PRODUCTS` |
| `UserObserver` (73 L) | User | crea campaña activa del año (`:20,58` `Campaign::getOrCreateActiveForYear`) |
| `PlotRemoteSensingObserver`, `MultipartPlotSigpacObserver`, `WineLossObserver`, `WineryViticulturistObserver` | RS / SIGPAC / vino / pivote | recalcula coords de municipio (SQL `ST_Y/ST_X`), alertas RS con cache 24 h, `Cache::forget("winery:{id}:has_viticulturists")` |

Duplicación: el bloque "`OnboardingProgress::getOrCreate` → `isCompleted` → `markAsCompleted`" está copiado en **4 observers** (`AgriculturalActivityObserver:21-29`, `PlotObserver:19-29`, `CampaignObserver:17-24`, `PhytosanitaryProductObserver:16-23`). **PROPUESTA**: `OnboardingProgress::complete($userId,$step)`.
Observación: el observer del tratamiento **bypassa** `ProductStockService`/servicios y se dispara también desde la API (la API crea `PhytosanitaryTreatment` vía `NotebookController::createDetails`), así que el efecto de stock es el mismo en UI y API, pero sin transacción en el camino API.

#### 5.2 Events / Listeners (`app/Providers/EventServiceProvider.php:29-66`, registrado en `bootstrap/providers.php:7`)

| Evento | Listener(s) | ¿Se dispara? |
|---|---|---|
| `ActivityCreated` | `CheckWithdrawalPeriodAlerts` | **NUNCA** (0 `event()/dispatch`) — la alerta real la hace `SendWithdrawalPeriodAlertsCommand` |
| `PlotLocked` | `LogPlotLocking` | **NUNCA** (su único productor sería `LockPlotAction`, muerta) |
| `PaymentCompleted` | `SendPaymentConfirmationEmail` | **NUNCA** |
| `SubscriptionCreated` | `LogSubscriptionCreation`, `ClearUserSubscriptionCache` | **NUNCA** |
| `OfficialReportGenerated` | `LogReportGeneration` | solo desde `Jobs/GenerateReportJob.php:72`, y ese job **nunca se despacha** → inerte |
| `Login` (framework) | `EnsureViticulturistSelfRecord` | **sí se ejecuta en cada login pero su `handle()` está vacío** (`Listeners/EnsureViticulturistSelfRecord.php:9-13`) |
| `Verified` | `GrantBetaAccessOnVerification` | sí (`Api/AuthController.php:107`, `routes/auth.php:27`) |

#### 5.3 Jobs (10)
Despachados y vivos: `GenerateOfficialReportJob` (`WithOfficialReportBatch.php:46`, `OfficialReports/Create.php:170`), `GeocodePlotJob` (`PlotObserver.php:87`), `UpdateAllPlotsNdviJob`/`UpdatePlotNdviJob` (`UpdateNdviCommand`, `RemoteSensing/Dashboard.php:304`), `UpdatePlotSentinel2Job` (`ExecutiveDashboard.php:180,183`, `UpdateAllPlotsRemoteSensingCommand`).
**Sin ningún dispatch (muertos)**: `ExportDataJob`, `GenerateRemoteSensingDataJob`, `GenerateReportJob` (+ `ReportGenerationData`, `OfficialReportGenerated`, `LogReportGeneration` arrastrados), `ProcessSatelliteImageJob`, `SendBulkNotificationsJob`.

#### 5.4 Repositories / DTOs / ValueObjects / Enums
| Elemento | Estado (EXISTE) |
|---|---|
| `AgriculturalActivityRepository` | 1 uso: `Livewire/Viticulturist/DigitalNotebook.php:64`; el resto de Livewire V consulta `AgriculturalActivity::` directo |
| `PlotRemoteSensingRepository` | vivo en 5 servicios RS + `HasHistoricalAnalysis.php:198` |
| `PlotRepository` | registrado singleton (`RepositoryServiceProvider.php:14-16`) y **sin ningún consumidor** (grep: solo el provider) — duplica `PlotQueryBuilder::forUser` |
| DTOs raíz | `ActivityFiltersData` 0 usos; `PendingSubscriptionData` solo por `CreateSubscriptionFromPaymentAction` (muerta); `ReportGenerationData` solo por `GenerateReportJob` (muerto). `DataTransferObjects/RemoteSensing/*` vivos |
| `ValueObjects/{Area,DateRange,Email,Money}` | **0 referencias** a `App\ValueObjects\…` en `app routes tests database` (las coincidencias de palabra "Email/Area" son texto de vistas) |
| `Enums/{CertificationType,PlantingRightType,TenureRegime}` | **0 referencias**; los modelos usan strings/constantes (`PacDeclaration::ECO_SCHEMES`) |

---


### 7. ¿Panel independiente o compartido?

#### 7.1 Respuesta
**Híbrido: el viticultor tiene panel propio por URL/nombre de ruta (`viticulturist.*`) pero su código Livewire es, en la práctica, el mismo que ejecuta el rol `producer` bajo `producer.*`.** Y un tercer estrato compartido (`plots.*`, `clients.*`, `sigpac.*`) sirve a 5 roles.

Evidencia:
1. **Panel propio**: `routes/viticulturist.php:46-50` → `Route::middleware(['role:viticulturist,producer'])->prefix('viticulturist')->name('viticulturist.')`; 177 clases `App\Livewire\Viticulturist\*` distintas registradas en ese fichero. Menú propio `app/Helpers/Navigation/ViticulturistMenu.php`.
2. **El middleware admite `producer` en el panel viticultor** (`role:viticulturist,producer`) → el producer puede abrir también `/viticulturist/*` (doble URL para la misma pantalla). Igual en la API: `routes/api.php:597` `api.role:viticulturist,producer`.
3. **El producer reutiliza 163 de las 177 clases Viticulturist** en `routes/producer.php` (163 referencias únicas a `Livewire\Viticulturist\…` + 132 a `Livewire\Winery\…` + solo 10 a `Livewire\Producer\…`; el fichero tiene 797 L frente a 468 de `viticulturist.php`). Solo **14 son viticultor-exclusivas** (no reusadas por producer): `Dashboard`, `Settings`, `Announcements\Index`, `Containers\{Create,Edit,Index,Show}`, `Denomination\Index`, `Invoices\GrapePurchase\Index`, `Viticulturists\{Create,Edit}`, `WineryAccess\Index`, `WineryMessages\Index`, `WineryRequests\Index`.
4. **Clases propias del Producer (12)** que sustituyen a las del viticultor: `Producer\Dashboard` (90 L vs `Viticulturist\Dashboard` 201), `Producer\Settings` (66 vs 51), `Producer\OnboardingChecklist` (163 vs 174; diff ≈181 L → casi duplicadas), `Producer\Invoices\{Create,Edit,Index}` (con `WithProducerInvoice*`, forks de los traits V), `Producer\Harvest\PromoteToReception`, `Producer\Meteorology`, `FullTraceability`, `IntegratedCampaign`, `IntegratedEstate`.
5. **Winery y Supervisor**: `routes/winery.php` referencia solo **1** clase Viticulturist (`:65`, `PlotEnvironments\Index`); `routes/supervisor.php` y `routes/admin.php`: 0. `routes/remote-sensing.php:5-7` registra 3 componentes Viticulturist (RS Dashboard/Executive/PlotAnalysis) como ruta compartida. En PHP, **ningún** componente Winery/Producer/Supervisor/Plots/Clients/Sigpac/Admin importa `App\Livewire\Viticulturist` y ningún Viticulturist importa Winery (grep = 0): el acoplamiento cruzado ocurre solo por rutas y por **vistas**: `resources/views/livewire/plots/show.blade.php:511,514` embebe `<livewire:viticulturist.remote-sensing.plot-ndvi-card>` y `plot-weather-card` dentro de la vista compartida de parcela (la dependencia compartido→viticultor).
6. **Estrato compartido real** (5 roles `admin,supervisor,winery,viticulturist,producer`): `routes/plots.php:14`, `routes/clients.php:14`, sigpac; clases `Plots\*` (8), `Clients\*` (5), `Sigpac\*` (5). La navegación del viticultor apunta a `plots.index` (`ViticulturistMenu.php:74`), la del producer a `producer.plots.index` (`ProducerMenu.php:92`).
7. **Cómo se resuelve el rol producer sobre las mismas pantallas**:
   - Vistas: helper `roleRoute($suffix, $params)` (`app/Helpers/helpers.php:336-367`): quita el prefijo (`winery|viticulturist|producer`), si `isProducer()` prueba `producer.<sufijo traducido por producerRouteSuffix>`, luego `winery.*` si `hasWineryAccess()`, luego `viticulturist.*`, y como último recurso la ruta compartida. Uso en vistas V: 169 blades / 436 llamadas; solo 11 `route('viticulturist.…')` literales, todos en `dashboard.blade.php:56-304` (pantalla exclusiva del viticultor, correcto). `roleRouteIs()` (`:382-400`) hace lo mismo para estado activo/breadcrumbs.
   - PHP de componentes: ver los 4 mecanismos en 1.8 (`rolePrefix()` con `match(Auth::user()?->role)`, `WithRoleAwareRedirect`, ternario inline, `Shared::resolveIndexRoute`), con el bug 1.4.
   - Propiedad: el producer "es ambos roles" y usa `viticulturist_id = Auth::id()` y `user_id = Auth::id()` (docblock `Concerns/WithOwnershipRules.php:11-20`); `PlotQueryBuilder::forUser` trata `producer` como `viticulturist` (`:23-24`).
   - Test guardarraíl: `tests/Feature/Producer/ProducerNavigationIntegrityTest.php` barre solo GET sin parámetros (≥150 rutas) → los redirects post-guardado de `Viticulturist\Abstract*` quedan fuera.

#### 7.2 Cifras de acoplamiento

| Métrica | Valor |
|---|---|
| Clases `Livewire\Viticulturist\*` (ficheros) | 220 (177 enrutadas en `viticulturist.php`) |
| …reutilizadas por Producer vía `producer.php` | 163 (92 %) |
| …exclusivas del viticultor | 14 |
| …reutilizadas por Winery (`winery.php`) | 1 |
| …reutilizadas por Supervisor/Admin | 0 |
| Clases Producer propias | 12 |
| Bases `Viticulturist\Abstract*` usadas fuera de Viticulturist | 0 (solo 80 componentes Viticulturist) |
| Vistas viticultor con `roleRoute()` | 169 de 220 |
| Rutas API viticultor | ≈110 (68 GET, 39 POST, 2 PUT, 1 DELETE; `routes/api.php:597-825`) — casi todo *store-only*: Livewire tiene CRUD completo y la API solo alta de la mayoría |

---

