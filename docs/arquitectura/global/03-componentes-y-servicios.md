# 03 · Componentes Livewire, traits, servicios y capas auxiliares (estado actual)

Estado: **solo análisis**. Medido sobre la rama `staging` (commit `5cb141fa`), sin ejecutar la aplicación.
Marcas: **V** = verificado leyendo el código o con una medición reproducible; **I** = inferido.
Las similitudes se calcularon con `difflib.SequenceMatcher` sobre líneas normalizadas (sin vacías, `use`, `namespace` ni comentarios): 1,00 = idéntico.
Amplía los docs 02 y 03 del rol viticultor (`docs/arquitectura/`) a todos los roles.

## 1. Cifras de partida (V)

| Capa | Cifra |
|---|---|
| Componentes Livewire | 530 ficheros, 71 371 líneas |
| Por namespace | Viticulturist 220 · Winery 156 · Supervisor 25 · Admin 21 · Producer 12 · Plots 8 · Tools 7 · Auth 7 · Clients 5 · Sigpac 5 · Shared 3 |
| Traits en `Livewire/Concerns` | 54 (17 con un solo uso, 26 con dos, 11 con tres o más) |
| Services | 76 ficheros (31 de primer nivel), ~16 200 líneas |
| Ficheros de `app/` > 250 líneas | 114 (57 en `Livewire`, 23 en `Services`, 17 en `Models`, 10 en `Http`) |
| Ficheros > 400 / > 600 líneas | 27 / 6 |

## 2. Hallazgo principal: el panel es híbrido y casi no hay copias entre roles

- **No existe ningún `use` entre namespaces de rol** (V). El acoplamiento entre roles ocurre solo por rutas y por Blade.
- **El productor es un re-montaje, no una copia** (V). `routes/producer.php` y `routes/viticulturist.php` referencian 163 clases de Viticulturist; `producer.php` y `winery.php` referencian 132 de Winery. Solo hay 9 componentes propios del productor (12 ficheros).
  - Dos mecanismos permiten reutilizar sin duplicar y existen solo para reescribir nombres de ruta: `Shared\AbstractCreate::resolveIndexRoute` (`app/Livewire/Shared/AbstractCreate.php:65-78`, remapea `winery.`→`producer.`) y `Viticulturist\AbstractCreate` (`rolePrefix()`, líneas 29-34). Son **dos contratos incompatibles** para lo mismo (confirma el bug `indexRoute()` del doc 03 §1.4).
- **Entre Viticulturist y Winery la duplicación en PHP es baja**: de las 220×156 parejas de ficheros con ≥ 10 líneas, solo 3 comparten más del 35 % de líneas distintas; la mejor pareja del mismo dominio entre 38 elegidas a mano llega a 0,56. Las parejas de Index con 0,55–0,65 se parecen por el esqueleto de `AbstractIndex`, no por lógica compartida.
- **La duplicación real es de tres tipos**:
  1. **Create frente a Edit dentro del mismo rol**: 84 parejas, similitud media 0,71; 57 parejas ≥ 0,70 suman 14 004 líneas (Viticulturist 47 parejas, Winery 32).
  2. **Forks de traits de facturación** (tres familias paralelas: Viticulturist, Winery `Traits/` y Producer).
  3. **Copias para el productor** de pantallas pequeñas.

## 3. Dominio por dominio

Leyenda: (a) un único componente role-aware · (b) subclase fina de una base compartida · (c) copia · (d) realmente distinto.

| Dominio | Quién lo implementa | Clase | Evidencia |
|---|---|---|---|
| Parcelas | `Plots/*` (8) sirve a los cinco roles (`routes/plots.php:14`); admin y supervisor tienen listados propios | (a) CRUD, (d) listados admin/supervisor | `WithRoleBasedFields`; `Plots/Create` y `Edit` no extienden base (0,62) |
| Clientes | `Clients/*` (5), cinco roles (`routes/clients.php:13`) | (a) | `WithClientFormRules`; Create/Edit 0,69 |
| SIGPAC | `Sigpac/*` (5) + visor en Tools + índice admin | (a)/(d) | Create/Edit 0,56 |
| Cuaderno y tratamientos | Viticulturist `DigitalNotebook/` (30 ficheros, 3 800 líneas); supervisor lectura | (b) interno, (d) entre roles | Cuarta base: `AbstractActivityForm` (299 líneas, 14 subclases) y `AbstractActivityIndex` (261, 7 subclases) |
| Maquinaria | Solo Viticulturist (+ productor por ruta) | (a) por ruta | `Machinery/Create` y `Edit` sin base |
| Cosecha | Viticulturist `Harvests/` (952 líneas) frente a Winery `Harvest/` (2 739) | (d) | Entrega y recepción son dos extremos de una misma operación (similitud 0,20–0,24). La vinculación entrega↔recepción existe dos veces: `CreateDelivery.php:225-276` y `HarvestObserver.php:215` |
| Depósitos y stock | Viticulturist `Containers` (628) frente a Winery `Cellar/Containers` (22 ficheros en `Cellar/`, 3 215) | (d) | Winery añade sala, tipo, material y mantenimiento; similitud 0,13–0,27 |
| Vino y bodega | Solo Winery (Wines, Coupage, Embotellado, Silicie, Verifactu, Etiquetado, Mermas, Traspasos) | (d) | Dominio exclusivo |
| Facturas | Viticulturist `Invoices/` (1 241), Winery `Billing/` (2 162), `Producer/Invoices` (3) | (c) vía forks de traits | Ver §6 |
| Ajustes | `Viticulturist/Settings` (52), `Producer/Settings` (67), `Winery/Settings` (325); 5 traits `WithSettings*` compartidos | (b)/(c) | La vista Blade del productor es 0,95 igual a la del viticultor |
| Onboarding | 4 `OnboardingChecklist` (150–175 líneas) | (c) | PHP 0,52–0,54; Blade 0,70–0,80 |
| Meteorología | `Winery/Meteorology/Index` y `Producer/Meteorology/Index` | (c) | PHP 0,96; Blade 0,91; diferencia real de 26 líneas |
| Denominación | Viticulturist (1), Winery (5), Supervisor (4) | (d) | 0,22–0,30 |
| PAC | Viticulturist `Pac/` (8, 947 líneas); supervisor `Oversight/Pac` | (d) | Actores distintos |
| Informes | `OfficialReports` (5), `Winery/Financial` (2), `Supervisor/Statistics` | (d) | 0,07 |
| Teledetección | Viticulturist `RemoteSensing/` (21 ficheros, 3 387 líneas) | (a) por ruta | `routes/remote-sensing.php:21` admite `viticulturist,producer,winery` |
| Soporte | `Viticulturist/Support` (2), re-montado por productor; `Admin/Support` | (d) | No he encontrado ruta de soporte para Winery (I) |
| Supervisor | 25 componentes, ninguno extiende base, 21 son Index, ninguno Create/Edit | (d) | Supervisión de solo lectura |
| Admin | 21 componentes; consolas con `WithReadOnlyGuard` (16 usos) | (d) | |
| Productor propio | `Dashboard`, `IntegratedCampaign`, `IntegratedEstate`, `FullTraceability` | (d) | Agregan datos de bodega y viñedo |

## 4. Clases base y traits

**Contrato compartido (V).** `Shared\AbstractCreate` (94 líneas) valida, abre `DB::transaction(performCreate())`, avisa con toast y redirige a `resolveIndexRoute()`. Obliga a `rules`, `performCreate`, `successMessage`, `indexRoute`; ofrece `viewData`, `ownerColumn`, `ownerId`; deduce la vista del namespace. `AbstractEdit` (105) añade `performUpdate` y `authorizeOwnership`. `AbstractIndex` (97) obliga a `baseQuery`, `defaultOrderBy`, `viewData`.

**Bases de rol.** Las de Viticulturist (32–38 líneas) añaden `viticulturistId`, `rolePrefix`, `ownerColumn='viticulturist_id'` y `findOwned`. Las de Winery (17 líneas) solo añaden `wineryId()` (= `Auth::id()`): son cascarones casi vacíos.

**Adopción (V).**

| Base | Viticulturist | Winery | Sin base (nombre Create/Edit/Index) |
|---|---|---|---|
| AbstractCreate | 25 de 38 | 27 de 34 | Vit 13, Win 7, Plots 2, Clients 1, Sigpac 1, Producer 1 |
| AbstractEdit | 24 de 37 | 26 de 32 | Vit 13, Win 6, más los mismos de fuera |
| AbstractIndex | 31 de 56 | 28 de 47 | Vit 25, Win 20, Admin 16, Supervisor 21, Producer 5 |

Las bases no cubren facturas, cosecha, depósitos, maquinaria, PAC ni fenología.

**Traits por finalidad.** Transversales: `WithToastNotifications` (163 usos), `WithRoleAwareRedirect` (48), `WithReadOnlyGuard` (16, solo admin), `WithListing` (13), `WithOwnershipRules` (23 directos más todos los Create/Edit vía base). Validación: ~11 traits `*FormRules` de 2–4 usos. Facturación: 8 traits, con tres familias paralelas. Ajustes: cinco `WithSettings*` usados por Productor y Viticulturist. Solo supervisor: cinco `With*Grower*/Viticulturist*`. Además hay 25 traits locales en carpetas `Traits/` de componentes.

## 5. Servicios

No he encontrado ningún Service que referencie Livewire, toasts o `redirect()` (V). El acoplamiento es con `Auth::id()` y `request()`.

**Doce servicios superan las 400 líneas:** `ContainerStockService` 1 043 (12 métodos públicos de 60–90 líneas, `Auth::id()` unas 30 veces, flujo reservar/confirmar/liberar repetido), `VerifactuService` 875 (XML, firma y email juntos), `NasaEarthdataService` 747, `WineryInfoviService` 580, `WineContainerStockService` 543 (solapa con `ContainerStockService` y `UnifiedStockService`), `PacComplianceValidator` 536, `CopernicusSentinel2Service` 535, `WeatherService` 510 (instanciado con `new` 11 veces en Livewire), `AnomalyDetector` 477, `MaturityCalculator` 461, `AdvancedAnalysisService` 449, `NasaLSTService` 407.

**Cómo se consumen (V, por coincidencia de nombre).** 70 de 530 ficheros Livewire referencian un Service (13 %). Modo de acceso: `app(X::class)` 120, estático 62, `new` 23, inyección por type-hint 17; solo 8 componentes inyectan en `boot()`. **La afirmación de que el patrón real es la inyección en `boot()` no se sostiene**: lo dominante es `app()`.

**Lógica de negocio dentro de componentes (líneas aproximadas):** `Winery/Financial/Stats::render` 264 y `Viticulturist/FinancialStats::render` 197 (consultas `selectRaw` en la vista), `Admin/Dashboard::buildStats` 153, `Viticulturist/Billing/HarvestSale/Edit::save` 123 (factura y stock), `WithCorrectiveInvoice::confirmCorrective` 129 (forkeado en Winery con 116), `Producer/IntegratedCampaign::buildDashboard` 118, `Producer/FullTraceability::buildTraceability` 118, `Plots/Create::save` 111, `Auth/Register::register` 151. Aproximadamente 464 de 3 448 métodos Livewire superan 30 líneas y 107 superan 60.

## 6. Forks de facturación (V)

| Pareja | Similitud |
|---|---|
| `WithProductSaleStatusModals` (Winery) ↔ `WithInvoiceStatusManagement` | 0,93 |
| `WithCorrectiveInvoice` ↔ `WithCorrectiveModal` (Winery) | 0,87 |
| `WithProducerInvoiceStatuses` ↔ `WithInvoiceStatusManagement` | 0,74 |
| `Producer/Invoices/Edit` ↔ `Viticulturist/Invoices/Edit` | 0,37 (PHP), 0,64 (Blade) |

Viticulturist vende uva (`HarvestSale`) y Winery la compra (`GrapePurchase`): la lógica de dominio difiere, pero el editor, los modales de estado y los traits de ajustes son candidatos legítimos a compartir.

## 7. Capas auxiliares: qué está vivo y qué no

Comprobado por grep en `app`, `routes`, `config`, `tests`, `resources` y `database` (no incluye referencias dinámicas por cadena ni etiquetas `<livewire:>`, así que «muerto» es de confianza alta, no absoluta).

| Capa | Estado |
|---|---|
| `app/Actions` (5) | 0 referencias. |
| Repositories (3) | `PlotRepository` solo lo referencia su propio provider (comprobado). `AgriculturalActivityRepository`: 1 consumidor. `PlotRemoteSensingRepository`: en uso. |
| DTOs (6) | Sin referencias: `ActivityFiltersData`, `IrrigationNeedDTO`, `RemoteSensingDataDTO`, `WeatherDataDTO`. `PendingSubscriptionData` y `ReportGenerationData` solo los usa código muerto. |
| ValueObjects (4) | `Area`, `Email` en uso; `DateRange` 0 referencias; `Money` solo en tests. |
| Enums sin uso | `CertificationType`, `PlantingRightType`, `TenureRegime`. |
| Eventos | `ActivityCreated`, `PlotLocked`, `PaymentCompleted`, `SubscriptionCreated` registrados y **nunca disparados** (comprobado: sin otros usos en `app/`); solo `OfficialReportGenerated`, desde un job sin referencias. 5 Listeners muertos por ello. |
| Jobs | 0 referencias: `ExportDataJob`, `GenerateRemoteSensingDataJob`, `GenerateReportJob`, `SendBulkNotificationsJob`. |
| Observers (14) | Todos registrados. `HarvestObserver` (287) e `InvoiceObserver` (345) contienen lógica de negocio. |
| Otros | `RouteHelpers` 0 referencias; `SigpacCodeFormat` solo en tests; `WeatherProviderInterface` sin consumidor fuera del provider. |

## 8. Diferencias legítimas que no deben unificarse (I, desde el código)

1. Entrega frente a recepción de cosecha.
2. Depósitos de bodega (sala, tipo, material, mantenimiento).
3. `Viticulturist/Viticulturists` frente a `Winery/Viticulturists`: relaciones distintas (cuadrilla frente a asociación bodega-viticultor y solicitudes).
4. Verticales exclusivos de bodega: Silicie, Verifactu, INFOVI, embotellado, etiquetado.
5. Consolas de supervisión y administración de solo lectura.
6. Agregadores del productor.
7. Menús por rol.
8. Los dos lados de la factura de uva.

## 9. Qué no he podido verificar

- Comportamiento en ejecución (no se arrancó la app ni se ejecutaron tests).
- Referencias dinámicas (cadenas, `<livewire:>`, jobs despachados por nombre) a clases marcadas como muertas.
- Los recuentos de consumo de Services son por texto y pueden incluir docblocks.
- La similitud es estructural por líneas: código reordenado puntúa menos, así que algunas parejas de 0,2–0,4 podrían ser forks parciales.
- Las longitudes de método se miden de firma a firma y sobrestiman ligeramente.
- No se trazó si Winery tiene interfaz de soporte ni `EnsureViticulturistSelfRecord`.
