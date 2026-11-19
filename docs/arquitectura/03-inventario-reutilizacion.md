# 03 — Inventario de reutilización del rol Viticultor

> **Estado:** propuesta para revisión. **Fecha:** 2026-11-19 · **Commit base:** `a3aadd7c`.
> **Leyenda:** **EXISTE** = comprobado en código · **PROPUESTA** = no existe todavía.
> Clasificación (la misma del documento 05): **CONSERVAR** · **EXTRAER** · **CONSOLIDAR** · **DIVIDIR** · **REVISAR**.

## 0. Criterio para proponer una abstracción

Regla de este inventario (para cumplir "no proponer abstracciones sin justificar su reutilización"):

> Una abstracción nueva solo se propone si tiene **≥ 3 usos reales hoy**, o **≥ 2 usos cuando la divergencia entre ellos ya ha producido un defecto verificado**. Si ya existe algo equivalente, la propuesta es **adoptarlo o consolidarlo**, no crear otro.

Todas las cifras de repetición proceden de las auditorías (Parte II) y llevan su `ruta:línea` allí.

## 1. Lo que ya existe y debe conservarse (EXISTE)

| Elemento | Dónde | Uso real | Decisión |
|---|---|---|---|
| `Shared\Abstract{Create,Edit,Index}` y bases de rol | `app/Livewire/Shared/`, `app/Livewire/Viticulturist/Abstract*.php`, `app/Livewire/Winery/Abstract*.php` | Winery 27/26/28 y Viticulturist 25/24/31 componentes | **CONSERVAR**; corregir el contrato `indexRoute()` (ver §2, E-1) |
| `WithOwnershipRules` | `app/Livewire/Concerns/WithOwnershipRules.php` | Reglas de propiedad de campaña, parcela, maquinaria, crew; con `OwnershipValidationRulesTest` | **CONSERVAR y ampliar** (E-5) |
| Traits `With*FormRules` (Plot, Client, Sigpac, HarvestSale, GrapePurchase, ProductSale) | `app/Livewire/Concerns/` | Documentados en `CONVENTIONS.md:28-32` | **CONSERVAR** |
| `x-agro.card`, `form-card`, `form-section`, `form-actions`, `page-header`, `empty-state`, `stat-card` | `resources/views/components/agro/` | Núcleo muy adoptado (auditoría E §6) | **CONSERVAR** |
| Servicios de dominio: `NotebookActivityService`, `CampaignService`, `PacDeclarationService`, `OfficialReportService`, `InvoiceService`, `UnifiedStockService`, `ContainerStockService`, `WineContainerStockService`, `ProductStockService` | `app/Services/` | Patrón de invocación real (`app()`/inyección en `boot()`) | **CONSERVAR**; extender en lugar de crear clases paralelas |
| Policies del dominio (Plot, PlotPlanting, Campaign, AgriculturalActivity, Crew, Machinery, Client, Invoice, Harvest, HarvestDelivery) | `app/Policies/` | Auto-discovery por nombre | **CONSERVAR** |
| `WithdrawalPeriodValidator` | `app/Services/Validators/` (`:74,171`) | Ya existe un validador del plazo de seguridad | **CONSOLIDAR** hacia él (E-11) |
| `x-agro.kpi-tile` | `resources/views/components/agro/kpi-tile.blade.php` | Existe y lo citan las convenciones, pero solo lo usa Supervisor | **CONSOLIDAR**: adoptar antes de crear otro (E-9) |

## 2. Candidatos a extraer o consolidar (PROPUESTA, con justificación)

| ID | Qué | Repetición verificada | Por qué cumple el criterio | Clasif. |
|---|---|---|---|---|
| E-1 | **Contrato único de `indexRoute()`** (sufijo sin rol) y resolución con `roleRoute()` en una sola clase base | 49 `indexRoute()` en Viticulturist: 34 nombre completo, 8 con `rolePrefix()`, 7 sufijo; 4 mecanismos de ruta por rol | Defecto verificado ✔ (producer redirigido a `/viticulturist/...`); un cambio en 2 bases corrige ~17 dominios | **CONSOLIDAR** |
| E-2 | **Form Object de Livewire 3 + parcial `_form.blade.php`** para Create/Edit simples | ≥10 dominios con vistas Create/Edit que difieren en ~6 líneas: water-concessions, energy-usages, plot-environments, soil-analyses, residue-analyses, residue-managements, biodiversity-records, phytosanitary-products (auditoría C §T1). Hoy no se usa ningún Form Object | Muy por encima de 3 usos; Livewire 3.7 los soporta | **EXTRAER** |
| E-3 | **`x-notebook.common-fields`** (bloque parcela/personal/maquinaria) y fusión Create/Edit por tipo | Repetido ×16 en las vistas del cuaderno; 8 pares PHP con reglas idénticas y diff de 14–26 líneas (≈5.1k líneas) (auditoría B §2.1) | 16 usos; cada cambio PAC se hace dos veces | **EXTRAER / CONSOLIDAR** |
| E-4 | **`Campaign::activeFor()` de solo lectura** + crear solo al guardar (`WithActiveCampaign`) | `getOrCreateActiveForYear()` en 38 sitios, 14 en `mount()` de listados/altas; transacción + `lockForUpdate` + INSERT en GET (`Models/Campaign.php:132-157`) | 38 usos; efecto lateral en lecturas | **CONSOLIDAR** |
| E-5 | **Reglas de propiedad ampliadas**: `ownedWarehouseRule`, `ownedPhytoProductRule`, `ownedApplicatorRule`, `ownedMachineryRule`, uso sistemático de `crewOwnershipRule()` (ya existe y solo se usa en `EditHarvest`) | ≥15 formularios con `exists:` global (auditoría A §H-9, C §T6) | Seguridad; el patrón ya existe en el trait | **EXTRAER** |
| E-6 | **`PhytosanitaryStockService`** | 4 escritores de stock sin lock ni transacción: `Models/ProductStock.php:104-146`, `PhytosanitaryTreatmentObserver`, `Inventory/{CreateStock,EditStock,ConsumeStock}`, `Warehouse/Index:165` (auditoría C §3.1) | Bug verificado por auditoría (F-4); API rota (`WarehouseController`) | **EXTRAER** |
| E-7 | **Caso de uso "crear actividad de cuaderno"** compartido por web, API y QuickEntry | 3 puntos de entrada con reglas divergentes: `NotebookActivityService` (web, transaccional), `NotebookController.php:116-139` (API, sin transacción), `QuickEntry.php:47-65` | 3 usos con divergencia ya dañina (PAC incompleto vía móvil) | **CONSOLIDAR** (extender `NotebookActivityService`) |
| E-8 | **Vinculación entrega↔recepción** (`HarvestDeliveryLinker`) | 2 copias: `CreateDelivery.php:225-276` ≡ `HarvestObserver.php:215-251`, con umbral 5 % literal | 2 usos + divergencia silenciosa + API móvil pendiente | **EXTRAER** |
| E-9 | **Componentes Blade sin equivalente**: fila etiqueta/valor, KPI, modal de confirmación | 268 pares etiqueta/valor en 92 vistas; 47 vistas con KPI a mano; 15 modales a mano frente a 5 con componente (auditoría E §6.2) | Cientos de usos; para KPI, adoptar el existente | **EXTRAER / CONSOLIDAR** |
| E-10 | **Editor de líneas de factura** | `invoices/create` vs `invoices/edit` (diff ≈599 de 1127 líneas); fork producer ≈550 líneas de traits `WithProducerInvoice*` vs `WithInvoice*` (auditorías D §3 y E §7) | 4 vistas y 2 familias de traits. **Excluido por diseño** en `CONVENTIONS.md:108-109`: ver nota abajo | **REVISAR** |
| E-11 | **Plazo de seguridad en un único sitio** | 5 implementaciones (`SendWithdrawalPeriodAlertsCommand.php:63`, `CheckWithdrawalPeriodAlerts.php:36`, `WithHarvestControlPanel.php:80`, `WithdrawalPeriodValidator.php:74,171`, `PacComplianceValidator.php:357`) | 5 usos; normativa | **CONSOLIDAR** hacia `WithdrawalPeriodValidator` |
| E-12 | **`NotebookAccessService`** (aprobar/rechazar/revocar acceso al cuaderno) | `WineryAccess/Index.php:20-72,96-140` y `Denomination/Index.php:19-47`, divergentes (una no notifica); sin API | 2 usos + divergencia verificada | **EXTRAER** |
| E-13 | **Archive/unarchive/delete en Index** (`WithArchivableIndex`) y hook `updating*`→`resetPage()` en `Shared\AbstractIndex` | 50 métodos `updating*` de una línea y boilerplate de listados (auditoría C §T2) | >3 usos | **EXTRAER** (baja prioridad) |
| E-14 | **Settings y OnboardingChecklist por tab compartidos entre viticultor y producer** | Vistas `settings` 676 vs `producer/settings` 717 líneas; 4 clones de `OnboardingChecklist` (auditoría D §2.5, §3) | 2 vistas grandes + 4 clones | **CONSOLIDAR** |
| E-15 | **`CalendarEventsService`** | 9 consultas con `catch` vacío y 9 `count()` por render (`WithCalendarEvents.php:40…184`, `Calendar.php:157-167`) | Un componente; se propone **DIVIDIR**, no abstraer | **DIVIDIR** |

> **Nota E-10:** las convenciones excluyen deliberadamente los flujos de facturación del patrón `Abstract*`, y `InvoiceService` ya centraliza IVA/IRPF/numeración. Aquí solo se señala el duplicado de vistas/traits; **no se propone** una base de factura. Decidir con el propietario si merece la pena.

## 3. Lo que NO se propone, y por qué

| Idea habitual | Por qué no |
|---|---|
| Capa Repository | `PlotRepository` ya existe y **no tiene ningún llamador**; no hay problema de persistencia que lo justifique |
| DTOs / ValueObjects generales | 4 ValueObjects y varios DTOs ya existentes están sin uso; Eloquent + arrays validados cubre la necesidad |
| Una Action por entidad CRUD | Las 5 Actions de `app/Actions/` tienen **cero invocaciones** y el patrón real es Service; ver documento 04 §3 |
| Reorganizar carpetas por rol | `Viticulturist/<Dominio>/` ya es por dominio y el producer reutiliza 163 de 177 clases; mover namespaces rompería rutas, tests y vistas sin ganancia |
| Convertir en Livewire los elementos visuales simples | Corresponden a componentes Blade (sin estado) |
| Clase base para `Show` | 8 `Show` hoy; **REVISAR** solo si se unifica la cabecera de detalle (E-9) |

## 4. Capa muerta candidata a eliminación (EXISTE, sin uso verificado por grep)

Eliminar reduce superficie de ataque y confusión. **Tras borrar ficheros PHP hay que regenerar la baseline de PHPStan** (`CONVENTIONS.md:142`).

| Elemento | Evidencia |
|---|---|
| `Personal\Index`, `Personal\Workers\Index` + vistas | ≈800 líneas sin ruta; `orWhere` sin agrupar (`Personal/Index.php:61-65`); IDOR latente (`Workers/Index.php:175-258`) |
| `Settings\Invoicing`, `Settings\Taxes` + vistas | Sin ruta (`routes/viticulturist.php:52-57` redirigen a tabs de `Settings`) |
| `Viticulturists\Index` + traits + vista | Sin ruta; IDOR latente en `assignToCrew` |
| `UnderConstruction` | Sin uso |
| `ActivityAuditHistory` (+ gemelo `PlotAuditHistory`) | Sin ruta ni referencias |
| 5 Actions en `app/Actions/` | 0 invocaciones |
| 5 jobs, 4 eventos, 5 listeners, 4 ValueObjects, 3 Enums, `PlotRepository`, `ActivityFiltersData` | Sin `dispatch`/disparo/uso (auditoría E §5) |
| `$policies` en `AppServiceProvider.php:113` | Inerte (la clase extiende `ServiceProvider`) |
| Middleware `require.complete`, `CustomCors`, `LogCriticalActions`, `ApiRateLimiter` | Sin uso (auditoría A) |
| `InvoiceService::getInvoicingFormData` (`:287`) | Sin invocaciones (auditoría D) |
| `EnsureViticulturistSelfRecord` | `handle()` vacío, se ejecuta en cada login |

---

# PARTE II — Detalle de las auditorías (texto original)

> Encabezados bajados un nivel. Orígenes: auditoría E §1–§2 y §6 (bases, traits, Actions, componentes Blade), auditoría C §T1–T3 (duplicación en recursos) y auditoría D §3 (bloques de vista).

## Auditoría E §1 — Clases base y traits

### 1. Clases base y traits

#### 1.1 Jerarquía real (EXISTE)

```
Livewire\Component
 ├─ Shared\AbstractCreate  (94 L)  ← Winery\AbstractCreate (17 L)       ← 27 componentes
 │                                 ← Viticulturist\AbstractCreate (38 L) ← 25 componentes
 ├─ Shared\AbstractEdit    (105 L) ← Winery\AbstractEdit (17 L)         ← 26
 │                                 ← Viticulturist\AbstractEdit (38 L)   ← 24
 ├─ Shared\AbstractIndex   (97 L)  ← Winery\AbstractIndex (17 L)        ← 28
 │                                 ← Viticulturist\AbstractIndex (32 L)  ← 31
 ├─ Viticulturist\DigitalNotebook\AbstractActivityForm  (299 L) ← 14 forms Create*/Edit*   (JERARQUÍA PARALELA, no extiende Shared)
 └─ Viticulturist\DigitalNotebook\AbstractActivityIndex (261 L)  ← 7 índices                 (JERARQUÍA PARALELA)
```
Producer (12 clases) y Supervisor (25) y Admin/Plots/Clients/Sigpac **no extienden ninguna base** (`grep "extends .*Abstract"` en esos dirs = 0). El Producer reutiliza las bases vía las clases Viticulturist/Winery (sección 7).

#### 1.2 Contrato real de las bases

| Base | Qué resuelve (EXISTE) | Hooks abstractos | Hooks opcionales | Ref |
|---|---|---|---|---|
| `Shared\AbstractCreate` | `save()` = `validate()` → `DB::transaction(performCreate)` → `toastSuccess` → `redirect()->route(resolveIndexRoute())`; `render()` con `layout('layouts.app')`; `resolveViewName()` por kebab del namespace | `rules()`, `performCreate()`, `successMessage()`, `indexRoute()` | `viewData()`, `ownerColumn()` (def. `user_id`), `ownerId()`, `resolveIndexRoute()` (winery.→producer.) | `app/Livewire/Shared/AbstractCreate.php:17-28,30-34,36-44,53,61,71,85` |
| `Shared\AbstractEdit` | idem con `performUpdate()`; añade `authorizeOwnership(Model)` (compara `getAttribute(ownerColumn()) !== Auth::id()` → `abort(403)`) | `rules()`, `performUpdate()`, `successMessage()`, `indexRoute()` | `viewData()`, `ownerColumn()`, `ownerId()`, `authorizeOwnership()`, `resolveIndexRoute()` | `app/Livewire/Shared/AbstractEdit.php:18-28,31-34,37-43,54,62,72-76,82,96` |
| `Shared\AbstractIndex` | `render()` = `baseQuery()` → `applyFilters()` → `applyOrderBy()` → `paginate(perPage())` (o `get()` si 0); `clearFilters()` | `baseQuery()`, `defaultOrderBy()`, `viewData($entries)` | `perPage()` (20), `filterDefaults()`, `applyFilters()`, `applyOrderBy()` | `app/Livewire/Shared/AbstractIndex.php:16-34,41,46,51,56,64,72,77,88` |
| `Viticulturist\AbstractCreate/Edit` | `viticulturistId()`, `rolePrefix()` (`producer`/`viticulturist` según `->role`), `ownerColumn()='viticulturist_id'`, `resolveIndexRoute()` que antepone el prefijo de rol | — | — | `app/Livewire/Viticulturist/AbstractCreate.php:12,17,25,30` (idéntico en `AbstractEdit.php:12,17,25,30`) |
| `Viticulturist\AbstractIndex` | `viticulturistId()` y `findOwned($class,$id)` (= `where('viticulturist_id',…)->findOrFail`) | — | — | `app/Livewire/Viticulturist/AbstractIndex.php:14,28` |

#### 1.3 Qué NO soportan (EXISTE, deducido del código)

1. **Redirect sin `navigate: true`** — `Shared\AbstractCreate.php:27`/`AbstractEdit.php:28` usan `redirect()->route()` (recarga completa) mientras `WithRoleAwareRedirect` usa `navigate: true` (`Concerns/WithRoleAwareRedirect.php:32-35,48-51`). Dos comportamientos de navegación en el mismo panel.
2. **Redirect sin parámetros de ruta** (documentado en CONVENTIONS §Excepción puntual). Impide las formas con índice anidado.
3. **Sin hook post-guardado ni `mount` de autorización en Create**: cada Create autoriza en su `mount()` a mano. No hay `afterSave()` ni forma de devolver el modelo creado para redirigir a `show`.
4. **Sin `try/catch`**: abortar solo vía `ValidationException` (CONVENTIONS lo documenta). La transacción envuelve todo `performCreate`, incluidos observers que escriben stock (`AbstractCreate.php:20-24`).
5. **Layout fijo** `layouts.app` (`:33`), no configurable.
6. **`AbstractIndex` no tiene búsqueda, pestañas ni queryString**: eso vive en el trait aparte `WithListing` (87 L, 13 usuarios, `Concerns/WithListing.php:49,57,63,75`) y en `AbstractActivityIndex` (`:25-32`, queryString propio). Tres mecanismos de listado.
7. **`AbstractIndex` no tiene `ownerColumn()`**; la propiedad en Viticulturist está *hardcodeada* en `findOwned` (`Viticulturist\AbstractIndex.php:30`: `viticulturist_id`) y no sirve para modelos viticultor con `user_id` (Container, Warehouse, PhytosanitaryProduct, Client, Invoice, ProductStock, OfficialReport…).
8. **Sin base para `Show`**: 8 `class Show extends Component` en Viticulturist (+ `ShowHarvest`).
9. **`authorizeOwnership` usa `!==` estricto contra `Auth::id()` (int)** (`Shared\AbstractEdit.php:74`): depende de que la columna llegue como int; los modelos viticultor no declaran cast de `viticulturist_id` (riesgo latente, bajo; hoy funciona porque PDO/MariaDB devuelve int).
10. **Código duplicado entre las 3 bases Shared**: `resolveViewName()` idéntico en las 3 (`AbstractCreate:85-93`, `AbstractEdit:96-104`, `AbstractIndex:88-96`); `resolveIndexRoute()`+`ownerColumn()`+`ownerId()` duplicados entre Create y Edit; y `resolveIndexRoute()`/`rolePrefix()`/`viticulturistId()` duplicados literalmente entre `Viticulturist\AbstractCreate` y `AbstractEdit`.

#### 1.4 BUG de contrato detectado (EXISTE): `indexRoute()` con dos semánticas incompatibles

- `Viticulturist\AbstractCreate::resolveIndexRoute()` (`:30-37`) hace `"{$prefix}.{$suffix}"` esperando que `indexRoute()` devuelva un sufijo desnudo (`certifications.index`).
- Pero de los 49 `indexRoute()` de Viticulturist: **34 devuelven el nombre completo** `'viticulturist.<x>.index'` (p. ej. `Viticulturist/Certifications/Create.php:68`), **8** devuelven `$this->rolePrefix().'.x.index'` (ya con prefijo) y solo **7** devuelven sufijo desnudo (`subcontracting`, `plot-costs`, `agri-insurance`, `personal`).
- Resultado: para un producer, el candidato `producer.viticulturist.certifications.index` no existe → cae a `viticulturist.certifications.index` y el **producer es redirigido a `/viticulturist/...` tras guardar** (existe `producer.certifications.*` en `routes/producer.php:572`). Es exactamente la fuga que `ProducerNavigationIntegrityTest` detecta en GET (`tests/Feature/Producer/ProducerNavigationIntegrityTest.php:26-60`) pero ese test **no cubre redirects post-guardado de Livewire**. Afecta 17 dominios × (Create+Edit). **PROPUESTA**: un único contrato (sufijo sin rol) + `roleRoute()` en la base.

#### 1.5 Deuda documentada y real

| Deuda | Documentada en | Estado real (EXISTE) |
|---|---|---|
| Migración a bases pendiente en Viticulturist | `CONVENTIONS.md:102-103` ("~36 Winery + Viticulturist pendientes") | **53 ficheros** `Index/Create/Edit` de Viticulturist extienden `Component` directo (80 sí usan base). Lista completa en 1.6 |
| `WithViticulturistValidation` deprecado | `@deprecated` en `Concerns/WithViticulturistValidation.php:9,24,36,53` | **Sigue siendo la base de facto de 14 usuarios**; `authorizeCreateActivityForPlot()` (deprecado) se invoca en **17 formularios del cuaderno** (`CreateCulturalWork.php:43`, `CreateFertilization.php:58`, `CreateHarvest.php:74`, `CreateIrrigation.php:51`, `CreateObservation.php:62`, `CreatePhytosanitaryTreatment.php:125`, `CreatePostHarvest.php:54`, `CreatePruning.php:39`, `Edit*:68-164`) y `validatePacDeclaredAreas()` en `Pac/Declarations/Create.php:63` y `Edit.php:57` |
| CONVENTIONS dice DigitalNotebook usa `WithOwnershipRules`+`AbstractActivityForm` | `CONVENTIONS.md:47-48` | `AbstractActivityForm` usa el shim deprecado `WithViticulturistValidation` (`AbstractActivityForm.php:33`) que a su vez compone `WithOwnershipRules` (`Concerns/WithViticulturistValidation.php:18`) |
| Convención `$this->ownerId()` | `CONVENTIONS.md:71` | En Viticulturist: `ownerId()` 5 usos, `viticulturistId()` 144, `Auth::id()` directo **200** (170 fuera de DigitalNotebook) |
| `CONVENTIONS` "Excluidos: Billing/Invoices y wizards" | `CONVENTIONS.md:108-109` | Correcto: `Billing/HarvestSale/*`, `Invoices/*` siguen `Component`; pero también quedan fuera Campaign, Containers, Machinery, Phenology, PhytosanitaryProducts, Supplies, Warehouses, Viticulturists, Pac/Declarations, EstimatedYields (formularios CRUD simples) |
| `$policies` en `AppServiceProvider` | — | `app/Providers/AppServiceProvider.php:113` declara `protected $policies` pero la clase extiende `ServiceProvider` (`:106`) y no hay `Gate::policy`/`registerPolicies` en `app/`: el array es **inerte**; las 35 Policies funcionan por autodescubrimiento por nombre |

#### 1.6 Viticulturist fuera de las bases (EXISTE; candidatos de migración, 53 ficheros / 201..376 L)

Billing/HarvestSale/{Create 269, Edit 335}, Campaign/{Create 97, Edit 102, Index 148}, CampaignComparison/Index, CampaignDocuments/Index, CampaignSign/Index, Containers/{Create 213, Edit 180, Index 128}, Denomination/Index, DigitalNotebook/EstimatedYields/{Create,Edit,Index}, Harvests/Index 262, Invoices/{Create 279, Edit 376, Index 239, Harvest/Index}, Machinery/{Create 151, Edit 176, Index 123}, Notifications/Index, OfficialReports/{Create 304, Index}, Pac/{Declarations/{Create,Edit,Index}, EcoSchemes/Index, Payments/Index}, Personal/{Edit, Workers/Index}, Phenology/{Create 134, Edit 119, Index 83}, PhytosanitaryProducts/{Create 101, Edit 120, Index 108}, Supplies/{Create 94, Edit 105}, Support/Index, Viticulturists/{Create 133, Edit 76, Index 204}, Warehouse/Index 259, Warehouses/{Create 59, Edit 69}, WineryAccess/Index, WineryMessages/Index, WineryRequests/Index.
Los más baratos de migrar (CRUD simple ≤150 L, sin servicio): Warehouses, Supplies, Phenology, PhytosanitaryProducts, Machinery, Campaign (ya usa `CampaignService`), Pac/Declarations (ya usa `PacDeclarationService`).

#### 1.7 Los traits de `app/Livewire/Concerns/` (54) — tabla completa

Columnas de roles = nº de ficheros usuarios por rol (V=Viticulturist, W=Winery, P=Producer, S=Supervisor, O=otros/compartidos). Ningún trait está sin usuarios; **el único código muerto en traits son métodos concretos** (ver 1.8).

| Trait | L | Qué hace | Usuarios (V/W/P/S/O) | Notas |
|---|---|---|---|---|
| GeneratesCatastroGeometry | 92 | generar mapa desde Catastro | O: `Plots\Index`, `Plots\Show` | compartido todos los roles; llama `CatastroGeometryService` |
| WithCalendarActivities / WithCalendarEvents / WithCalendarHelpers | 103/198/73 | consultas y colores del calendario | V: `Viticulturist\Calendar` (1 c/u) | trait partido por tamaño, un único consumidor; reutilizado por Producer vía ruta |
| WithClientFormRules | 41 | reglas de cliente | O: `Clients\Create/Edit` | compartido (todos los roles) |
| WithContainerAdditiveFormRules / WithContainerMaintenanceFormRules | 18/27 | reglas bodega | W:2 c/u | solo Winery |
| WithCorrectiveInvoice | 204 | modal+creación de factura rectificativa | V: `Invoices\Index:19` | **llama `ContainerStockService` directo** (`:7,162`) y numera `R-AAAA-NNNN` propio (`:191-203`), fuera de `InvoiceService` |
| WithCrewManagement | 139 | asignar/crear/borrar cuadrillas | V: `Personal\UnifiedIndex` | |
| WithEstimatedYieldForm | 193 | form de rendimientos estimados | V:2 (`EstimatedYields\Create/Edit`) | |
| WithGeoFiltering | 70 | CCAA/provincia/municipio con cache | O: `Plots\Index`, `Sigpac\CodesIndex` | |
| WithGrapePurchaseFormRules | 20 | reglas compra uva | W:2 | |
| WithGrowerCreate / WithGrowerInvitation / WithGrowerLink | 88/115/92 | alta/invitación/vinculación de viticultores | S: `Supervisor\Growers\Index` | **solo Supervisor** pese al nombre |
| WithHarvestControlPanel | 207 | panel de control cosecha (plazo seguridad, rendimiento) | V:2 (`CreateHarvest/EditHarvest`) | contiene lógica de plazo de seguridad (`:58-96`) duplicada con 4 sitios más (ver 3.3) |
| WithHarvestFormFields | 289 | campos+reglas+datos de cosecha en cuaderno | V:2 | |
| WithHarvestReceptionFormRules | 53 | reglas recepción | W:2 | |
| WithHarvestSaleFormRules | 27 | reglas venta de vendimia | V:2 (`Billing\HarvestSale\Create/Edit`) | |
| WithHarvestSaleStock | 132 | **reserva/libera/vende `HarvestStock` a mano** | V:3 (`HarvestSale\Create:79`, `Edit:128`, `Index:76`) | paralelo a `ContainerStockService` (ver 3.4) |
| WithInvoiceActions | 107 | `markPaid`, `sendEmail` | V:2, W:2 | compartido V/W |
| WithInvoiceClientAddress | 40 | dirección al elegir cliente | V:2 (`Invoices\Create/Edit`) | |
| WithInvoiceEditRules / WithInvoiceFormRules | 72/41 | reglas factura | V:1+P:1 / V:2+P:2 | compartido V/P |
| WithInvoiceHarvestItems | 121 | cargar cosechas en factura | V:2 | `loadHarvests()` duplicado con `WithProducerInvoiceItems::loadHarvests` (`:55`) |
| WithInvoiceStatusManagement | 132 | estados de pago/entrega | V: `Invoices\Edit` | duplicado con `WithProducerInvoiceStatuses` (233 L) |
| WithListing | 87 | búsqueda + pestañas + queryString | V:6, W:1, S:3, O:3 (`Clients\Index`, `Plots\Index`, `Plots\Plantings\Index`) | |
| WithOfficialReportBatch / WithOfficialReportSummary | 163/156 | generación por lotes / resumen de informe oficial | V: `OfficialReports\Create` (1 c/u) | `Summary:54` hace `new PacComplianceValidator` |
| WithOwnershipRules | 347 | **reglas de ownership cross-rol**: campaña/parcela/plantación/cuadrilla/maquinaria (V), vino/depósito/enólogo/insumo/cosecha (W), `linked*Rule` (W→V) | 23 (vía bases: V 0 directos, W 17, S 3, + bases) | mezcla 3 contextos en un trait de 347 L (`:37-243`); lo heredan todas las bases Shared (`AbstractCreate.php:15`) |
| WithPlotFormRules / WithRoleBasedFields / WithUserPreferences | 60/88/27 | reglas parcela / visibilidad campos por rol / preferencias | O: `Plots\Create/Edit/Index` | compartidos |
| WithProducerInvoiceItems / WithProducerInvoiceStatuses | 293/233 | líneas y estados de factura producer | P:2 / P:1 | forks funcionales de los equivalentes V |
| WithProductSaleFormRules | 50 | reglas venta producto | W:2 | |
| WithReadOnlyGuard | 23 | guard admin solo-lectura | O: 16 componentes Admin | |
| WithRoleAwareRedirect | 53 | `roleRedirect()` (winery/producer) y `viticulturistRoleRedirect()` | 48 (V:34, W:13, P:1) | **mecanismo #2 de redirect por rol** |
| WithSettingsFieldbook/Fiscal/Invoicing/Signature/Taxes | 67/67/112/166/34 | pestañas de Settings | V:1 + P:1 c/u (`Viticulturist\Settings`, `Producer\Settings`) | los dos componentes Settings usan el mismo set → duplicación de ensamblaje |
| WithSigpacFormRules | 32 | reglas SIGPAC | O: `Sigpac\Create/Edit` | |
| WithSupplyPurchase | 103 | compra de insumo | V: `Warehouse\Index` | |
| WithToastNotifications | 42 | `toastSuccess/Error/Info/Warning` | 164 ficheros (V:71, W:33, P:6, S:10, O) | base de todo |
| WithUserAdminActions | 102 | borrar/impersonar | O: `Admin\Users\Index/Show` | |
| WithUserFilters | 156 | listas de bodegas/viticultores visibles según rol | V:5, O: `Plots\Create/Edit` | |
| WithVerifactuCertificate | 81 | certificado Verifactu | V:1, W:1, P:1 (Settings x3) | |
| WithViticulturistAssignment | 68 | asignar viticultor | S: `Supervisor\Growers` | |
| WithViticulturistOperations | 133 | `sendInvitation`/`deleteViticulturist` | V: `Personal\UnifiedIndex` | tercera implementación de invitación (ver 1.8) |
| WithViticulturistValidation | 109 | shim deprecado de `WithOwnershipRules` + `authorizeCreateActivity*` + `validatePacDeclaredAreas` | V:13 directos + test | ver 1.5 |
| WithWineProcessFormRules | 23 | reglas proceso vino | W:2 | |
| WithWineryNotes | 115 | notas de bodega | S:1 | |

#### 1.8 Solapamientos y código muerto en traits (EXISTE)

- **Redirect por rol ×4 mecanismos**: (a) `Shared\Abstract*::resolveIndexRoute` winery→producer (`AbstractCreate.php:71-83`), (b) `Viticulturist\Abstract*::resolveIndexRoute` prefijo (`:30-37`, con el bug de 1.4), (c) `WithRoleAwareRedirect` (`:28,44`), (d) condicional inline `$user->isProducer() ? route('producer…') : route('viticulturist…')` (`Viticulturist/Campaign/Create.php:57,63`, `Edit.php:62,68`, `EstimatedYields/Create.php:112`, `Edit.php:132`), más (e) helper `roleRoute()` en vistas (`app/Helpers/helpers.php:336`).
- **Ownership ×3**: `WithOwnershipRules` (reglas de validación), `Viticulturist\AbstractIndex::findOwned` (404), `Shared\AbstractEdit::authorizeOwnership` (403) y `Policy` (CONVENTIONS lo prefiere). Los 32 modelos viticultor sin Policy usan `findOwned`/`authorizeOwnership`.
- **Invitación de viticultores ×3**: `Concerns\WithViticulturistOperations::sendInvitation` (V `Personal\UnifiedIndex`), `Viticulturist\Viticulturists\Traits\WithViticulturistInvitation::sendInvitation` (V `Viticulturists\Index`) y `Concerns\WithGrowerInvitation::sendInvitation` (S `Growers\Index`). Cada una reimplementa validación+envío; `ViticulturistOnboardingService` (81 L) solo lo usa Winery (`Livewire/Winery/Viticulturists/Create.php:44`, `Invite.php`).
- **Facturas V vs P**: `WithInvoiceHarvestItems`/`WithInvoiceStatusManagement` (V) ↔ `WithProducerInvoiceItems`/`WithProducerInvoiceStatuses` (P): ~550 L de lógica paralela (mismos nombres `saveStatuses`, `confirmPaymentDate`, `confirmDeliveryStatus`, `loadHarvests`, `addHarvestToInvoice`).
- **Stock inline en traits**: `WithHarvestSaleStock` (ver 3.4).
- **Trait `WithUserFilters` (156 L)** mezcla 3 consultas de roles distintos (`getAllVisibleViticulturists`, `getEditableViticulturistsForWinery`, `…ForViticulturist` `:57,129,146`).
- **Métodos deprecados vivos**: `validatePlotOwnership()` (`WithViticulturistValidation.php:26`) sin llamadores (solo definido) → código muerto; `authorizeCreateActivityForPlot` y `validatePacDeclaredAreas` sí vivos.

---


---

## Auditoría E §2 — app/Actions

### 2. app/Actions

**EXISTE** — 5 clases, 225 L, patrón `execute()` con `Auth::user()->can()` + `Log::info`:

| Action | Método | Responsabilidad | Invocada por |
|---|---|---|---|
| `Activity\DeleteActivityAction` | `execute(AgriculturalActivity)` | autoriza (`can('delete')`), rechaza si `isLocked()`, borra, loguea | **nadie** |
| `Plot\LockPlotAction` | `execute(Plot, $reason)` | marca `is_locked/locked_at/locked_by/lock_reason` | **nadie** |
| `Plot\UnlockPlotAction` | `execute(Plot)` | desbloquea | **nadie** |
| `Subscription\CreateSubscriptionFromPaymentAction` | `execute(…, PendingSubscriptionData)` | crea suscripción tras pago | **nadie** (usa el DTO `PendingSubscriptionData`, también huérfano) |
| `User\ClearUserCacheAction` | `execute(User)` | limpia caché de usuario | **nadie** |

Verificación: `grep -rn "DeleteActivityAction|LockPlotAction|UnlockPlotAction|CreateSubscriptionFromPaymentAction|ClearUserCacheAction"` en `app routes tests config database resources` → 0 referencias fuera de `app/Actions`. **No hay un patrón Action vivo de facto**: ni Livewire ni API ni Jobs invocan Actions. El patrón vivo es "Service + `app(Service::class)` / inyección en `boot()`" (3.x). Además la Action de borrar actividad **ya está duplicada** por `AgriculturalActivityObserver::deleting` (`app/Observers/AgriculturalActivityObserver.php:76-86`, valida lock) y por `AgriculturalActivityPolicy`. Los Livewire borran con `Model::delete()` directo.
**PROPUESTA**: eliminar `app/Actions` (y regenerar baseline PHPStan) o adoptar Actions solo como envoltorio de casos de uso compartidos UI↔API (ver sección 3.2).

---


---

## Auditoría E §6 — Componentes Blade compartidos

### 6. Componentes Blade compartidos (`resources/views/components`, 52 ficheros)

Uso en `resources/views/livewire/viticulturist` (220 blades). Columnas: V = nº de blades viticultor que lo usan (conteo por fichero), Total = blades de toda la app. (Las ocurrencias multilínea `<x-agro.foo\n` no entran en "occ"; V por fichero sí.)

#### 6.1 Tabla de componentes

| Componente | Props / slots | V | Total |
|---|---|---|---|
| agro.card | `padding, color, title` | 93 | 242 |
| agro.page-header | `title, description`; slot `actions` (**no admite back/back-url**) | 90 | 230 |
| agro.form-section | `title, description` | 96 | 173 |
| agro.form-actions | `cancelUrl, submitLabel` | 94 | 165 |
| agro.form-card | `title, description, backUrl` | 93 | 160 |
| agro.empty-state | `title, message, description, icon` | 68 | 172 |
| agro.pagination | `paginator` | 49 | 128 |
| agro.stat-card | `label,value,description,icon,trend,color,link` | 48 | 119 |
| agro.action-button | `variant, icon` | 45 | 91 |
| agro.card-item-header | `icon,title,subtitle,iconBg,iconColor,size` | 27 | 67 |
| agro.filter-modal | `name,title,icon,maxWidth,hasActiveFilters,clearAction` | 23 | 37 |
| agro.filter-chip | `icon,label,wireRemove` | 22 | 37 |
| agro.search-input | `placeholder` | 22 | 57 |
| agro.tabs | `tabs, active, wireMethod` | 21 | 38 |
| agro.filter-button | `modal, count` | 20 | 31 |
| agro.stats-section | `key,label,columns` | 20 | 41 |
| agro.filter-select | `label, placeholder` | 17 | 43 |
| agro.divider-vertical | — | 16 | 31 |
| agro.loading-grid | `cols,count,target` | 16 | 58 |
| agro.status-badge | `status,active,label,type` | 15 | 46 |
| agro.field-label | `for` | 11 | 24 |
| agro.filter-bar | — | 11 | 45 |
| agro.metric-cell | `label,value,color,description,center` | 4 | 4 |
| agro.filter-input | `placeholder` | 4 | 28 |
| agro.alert-banner | `tone,icon,title,message,actionLabel…` | 3 | 3 |
| agro.data-table | `headers,emptyMessage,emptyDescription,emptyIcon…` | 3 | 15 |
| agro.list-row | — | 3 | 9 |
| agro.progress-bar | `percentage,label,currentValue,maxValue,unit,showValues` | 3 | 12 |
| agro.table-cell / table-row | `align` / `highlighted` | 3 / 3 | 16 / 16 |
| agro.modal | `name,maxWidth,closeable` | 2 | 7 |
| agro.skeleton-card, activity-locked-badge | — / `activity` | 2 / 2 | 4 / 2 |
| agro.quick-link | `href,icon,color,label,description,locked` | 1 | 4 |
| page-header (raíz, **distinto** de agro.page-header) | `icon,title,description,badgeIcon,badgeColor` | 1 | 8 |
| **agro.kpi-tile** | `label,value,icon,href,color,active` | **0** | **1** (solo `livewire/supervisor/dashboard.blade.php:35-44`) |
| agro.table / agro.th | — | 0 / 0 | 1 / 1 |
| agro.alert-chip, agro.help-tip, agro.toast | — | 0 | 2 |
| agro.admin-quick-link, agro.harvest-nav | — | 0 | 1 / 4 |
| feature-card, info-card, app-layout, tools.number-field | — | 0 | 4 / 4 / 8 / 2 |
| **agro.upgrade-prompt** | `feature,description,price,icon,compact` | 0 | **0** (muerto) |
| layouts.app, related-links, sidebar, top-bar | — | 0 | 0-1 (layout vía `->layout('layouts.app')`; `related-links` 0 usos) |

Conclusiones: el núcleo (card, page-header, form-*, empty-state, pagination, stat-card, action-button) está muy adoptado. Poco usados/muertos: `agro.kpi-tile` (CONVENTIONS lo cita como componente a reutilizar pero el viticultor no lo usa y solo hay 1 consumidor), `agro.table/th` (1/0) frente a `data-table` (3 en V), `agro.list-row` (3), `agro.upgrade-prompt` y `related-links` (0), `agro.metric-cell` (4/4).

**Bug de API de componente (EXISTE)**: `x-agro.page-header` solo declara `title, description` y slot `actions` (`components/agro/page-header.blade.php:1-16`, no interpola `$attributes`), pero se le pasan props inexistentes que se ignoran en silencio: `:back="roleRoute('viticulturist.harvests.index')"` (`livewire/viticulturist/harvests/show.blade.php:6`) y `:back-url="roleRoute('viticulturist.pac.declarations.index')"` (`livewire/viticulturist/pac/declarations/show.blade.php:6`) → esas dos páginas **no muestran botón de volver**. Además coexisten dos `page-header` (`components/page-header.blade.php` y `components/agro/page-header.blade.php`).

#### 6.2 Patrones HTML repetidos en vistas del viticultor SIN componente

| Patrón | Repeticiones (EXISTE) | Ejemplos ruta:línea | Componente propuesto (PROPUESTA) |
|---|---|---|---|
| Par etiqueta/valor de detalle (`<p class="text-xs …text-zinc-400/500">Etiqueta</p>` + valor) | **268 ocurrencias en 92 blades** | `digital-notebook/show-harvest.blade.php:56,61,69` (30 en el fichero), `digital-notebook/activity-index.blade.php` (15), `digital-notebook.blade.php` (9) | `<x-agro.detail-item label>` / `<x-agro.detail-grid>` |
| Cabecera de página show con botón volver ad hoc | 9 `show*.blade.php`; 20 ficheros con `icon="arrow-left"` hecho a mano | `campaign/create.blade.php:21`, `campaign/edit.blade.php:21`, `campaign/show.blade.php:21`, `digital-notebook/show-harvest.blade.php:37`, `pest-management/show.blade.php:6` (ni siquiera usa `page-header`) | `page-header` con prop `backUrl` (hoy ignorada, ver 6.1) |
| Tarjeta KPI "número grande" a mano (`text-2xl/3xl font-bold` en `<div>`) | **47 blades**; el mayor, `pac-compliance-dashboard.blade.php` (14) | `pac-compliance-dashboard.blade.php:28,41,45,49,66`; `remote-sensing/tabs/history.blade.php` (8); `remote-sensing/advanced-analysis-card.blade.php` (8) | reutilizar `agro.stat-card` (ya 48 usos) y `agro.metric-cell` |
| Modales hechos a mano (`fixed inset-0`) | **15 blades / 19 apariciones**, frente a 2 `x-agro.modal` y 3 `flux:modal` → tres mecanismos | `calendar.blade.php:283`, `containers/create.blade.php:161`, `fertilization-plans/index.blade.php:266`, `invoices/edit.blade.php:547` | unificar en `agro.modal`/`flux:modal` |
| Tablas `<table>` crudas | 7 blades (43 `<th>`) vs 3 con `agro.data-table` | `cue-exports/index.blade.php:53`, `exploitations/index.blade.php:59`, `grape-traceability/index.blade.php:68`, `invoices/show.blade.php:59`, `campaign-comparison/index.blade.php:84` | `agro.data-table`/`table-*` ya existen |
| Pastillas de estado crudas (`inline-flex … rounded-full`) | 16 blades / 37 apariciones (+48 blades con `flux:badge`, 198 ocurrencias) vs 15 con `agro.status-badge` | `biodiversity-records/index.blade.php:105,115,125,190`, `campaign-sign/index.blade.php:44` | `agro.status-badge` / `agro.filter-chip` (chips activos son filter-chip crudos en `biodiversity-records:105-125`) |
| Estados vacíos a mano (borde punteado / `text-center py-N`) | 60 líneas "No hay/Sin…" fuera de `empty-state`; 11 blades con patrón | `invoices/create.blade.php:403` y `invoices/edit.blade.php:443` (bloque idéntico duplicado), `calendar.blade.php:216,251`, `invoices/harvest/index.blade.php:162` | `agro.empty-state` (68 blades V ya lo usan) con variante compacta |
| Confirmación de borrado | `wire:confirm` nativo: 51 blades / 80 ocurrencias vía `x-agro.action-button` (patrón uniforme, p.ej. `certifications/index.blade.php:224,232,239`) | — | Ya unificado; no hay modal de confirmación propio: el patrón es *confirm()* del navegador (no estilizable) |
| Barra de herramientas de índice (search + filter + crear) | 22 blades con `x-agro.search-input`, 11 con `filter-bar`; `wire:model.live.debounce` en 31 | `certifications/index.blade.php:61` | Cabecera de índice única |
| Lista con `divide-y` sin `list-row` | 8 blades vs 3 con `agro.list-row` | — | adoptar `list-row` |

---


---

## Auditoría C — Duplicación transversal en recursos (T1–T3)

### 2. Hallazgos transversales (aplican a todo el ámbito)

#### T1. Duplicación Create/Edit masiva [EXISTE]
Vistas `create.blade.php` vs `edit.blade.php` con diferencias de **6 líneas** (título, descripción, label del botón) en: water-concessions (104), energy-usages (114), plot-environments (109), soil-analyses (164), residue-analyses (88), residue-managements (116), biodiversity-records (89), phytosanitary-products (181). Con 7-12 líneas: planned-works, subcontracting, phytosanitary-alerts, field-equipment. (diff medido con `diff … | grep -c '^[<>]'`.) Las PHP Create/Edit difieren en 26-45 líneas — todo lo común (propiedades, `rules()`, array de `create()/update()`, `viewData()`) está copiado: p. ej. `WaterConcessions/Create.php:11-31,39-54,56-73,85-91` ≡ `Edit.php` (solo cambia `mount`, `performUpdate`, mensaje). Solo `field-applicators`/`field-equipment` usan `_form.blade.php` parcial (field-applicators/_form.blade.php, 53 líneas) y solo en vistas.
- [PROPUESTA] Livewire 3 **Form Objects** (`app/Livewire/Forms/*Form.php` con `rules()`, `fillFrom(Model)`, `toArray()`); hoy **no se usa ninguno** (`grep "Livewire\\Form" app` = 0). Más un parcial `_form.blade.php` por dominio (`@include` desde create/edit). Reduce ~35-45% del PHP y ~45% de Blade en 10+ dominios. Es la extensión natural de `With*FormRules` que ya cita CONVENTIONS.md:30-32.

#### T2. Boilerplate de listados (Index) [EXISTE]
- 50 métodos `updating*()` de una línea (`$this->resetPage()`) en los Index del ámbito (conteo con grep sobre los 20 Index). Ej.: PlannedWorks/Index.php:32-55 (5 métodos), Warehouse/Index.php:66-109 (9 métodos), SoilAnalyses/Index.php:34-52.
- 9 componentes redeclaran `public string $currentTab`, 21 `updatingSearch`, 6 `switchTab` (ContainerReturns/Index.php:50, PhytosanitaryAlerts/Index.php:41, PlannedWorks/Index.php:57, EnergyUsages, WaterConcessions, Containers/Index.php:27) — todo lo cubre `WithListing` (app/Livewire/Concerns/WithListing.php:30-82), que solo adoptan Containers/Machinery/PhytosanitaryProducts, mientras que los Abstract* no lo incluyen.
- [PROPUESTA] (a) en `Shared\AbstractIndex` un hook genérico `updating($name)` que haga `resetPage()` si `$name` está en `array_keys($this->filterDefaults())` → elimina los 50 métodos; (b) permitir `use WithListing` en los Index Abs (ya compatible: ambos usan `WithPagination`); (c) `findOwned()` parametrizable con `ownerColumn()`.
- Tres estilos de `indexRoute()` conviven: nombre completo `'viticulturist.x.index'` (ResidueAnalyses/Create.php:80, WaterConcessions/Create.php:82…), sufijo `'subcontracting.index'` (Subcontracting/Create.php:77, Personal/Create.php:76) y `$this->rolePrefix().'.soil-analyses.index'` (SoilAnalyses/Create.php:101, PlannedWorks/Create.php:74, BiodiversityRecords/Create.php:69, PhytosanitaryAlerts/Create.php:72). `Viticulturist\AbstractCreate::resolveIndexRoute()` (AbstractCreate.php:34-41) construye `"{$prefix}.{$suffix}"`: el estilo "completo" produce `viticulturist.viticulturist.x` (inexistente) y cae al fallback; **solo el estilo sufijo hace el swap viticulturist→producer**. [HIPÓTESIS] un producer que guarda desde el estilo completo/rolePrefix termina en rutas `viticulturist.*` (accesibles porque el grupo admite ambos roles, pero desincroniza el sidebar que `WithRoleAwareRedirect` quería evitar, Concerns/WithRoleAwareRedirect.php:7-12).

#### T3. Consultas de opciones de selects repetidas ~45 veces [EXISTE]
`Plot::where('viticulturist_id', …)->orderBy('name')->get()` (**todas las columnas** de Plot) y `Campaign::forViticulturist(...)->orderByDesc('year')->get()` se copian en viewData() de: SoilAnalyses/{Create:110-111,Edit:128-129,Index:128-129}, Subcontracting/{Create:85-86,Edit:95-96,Index:114-115}, PlannedWorks/{Create:82-84,Edit:92-94,Index:170-171}, BiodiversityRecords/{Create:78-79,Edit:88-89,Index:115-116}, ResidueManagements/{Create:96-98,Edit:106-108}, ResidueAnalyses/{Create:88-89,Edit:98-99}, PlotEnvironments/{Create:104-106,Edit:115-117}, EnergyUsages/{Create:124-125,Edit:135-136}… con selección de columnas inconsistente (`get()` completo vs `get(['id','name'])`). `viewData()` se ejecuta en **cada** re-render (cada `updatedX`), no se cachea con `#[Computed]`.
- [PROPUESTA] Trait `WithViticulturistOptions` (`campaignOptions()`, `plotOptions()`, `plantingOptions()`, `machineryOptions()`) con `#[Computed]` + `select(['id','name',…])`, o un `ViticulturistLookups` service con memo por request.


---

## Auditoría D — Bloques de vista candidatos a componentes

### 3. Duplicación de bloques de vista (candidatos a componentes Blade)

| Bloque repetido | Dónde | Propuesta |
|---|---|---|
| Editor de líneas de factura (cliente/dirección + tabla ítems + totales) | `invoices/create.blade.php` (442) vs `invoices/edit.blade.php` (685), diff ≈599 líneas de 1127 | `<x-agro.invoice-line-editor>` / partial común |
| Selector de cosechas + líneas de venta de vendimia | `billing/harvest-sale/create.blade.php` (217) vs `edit.blade.php` (242) | partial común |
| Tarjetas de progreso (barras %) `@php $percentage = …` | `financial-stats.blade.php:90,126,151,154,216`, `pac-compliance-dashboard.blade.php` | `<x-agro.progress-bar>` + datos calculados en el servicio |
| Mapas label/color de estado inline | `invoices/index.blade.php:71,76,95-101` (match de delivery_status en la vista) | getters en `Invoice` (`deliveryStatusLabel/Color`) o `x-agro.status-badge` con enum |
| Settings por tab | `settings.blade.php` 676 vs `producer/settings.blade.php` 717 | `livewire/shared/settings/*` por tab |
| Tabs/filtros activos de listados | Certifications usa `tabs+stats-section+filter-modal+filter-chip` (conforme a `docs/patron-vista-listado.md`); AdvisoryMemberships/CueExports/Announcements/WineryMessages/Notifications no tienen stats-section ni filter-chip; Support/Notifications usan `filter-bar` | alinear a patrón (solo vistas nuevas/incompletas, según nota del doc) |

Consultas en Blade: los grep de `::where|::query|DB::` en las vistas del ámbito no encontraron consultas directas (solo `->count()` sobre colecciones ya cargadas). La lógica de vista problemática es aritmética en `@php` y `match` de estados.

---

