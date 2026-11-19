# 04 — Arquitectura objetivo del rol Viticultor

> **Estado:** propuesta para revisión. Nada de lo descrito aquí está implementado salvo donde se indica **EXISTE**.
> **Fecha:** 2026-11-19 · **Commit base:** `a3aadd7c` · **Stack:** PHP ^8.2, Laravel ^12.0, Livewire ^3.7.
> Evidencia: documentos 01 (radiografía), 02 (dependencias) y 03 (reutilización). Las referencias `ruta:línea` están allí.

## 0. Principio rector

**Evolucionar, no reescribir.** El repositorio ya tiene una arquitectura propia y mayoritariamente respetada (`CONVENTIONS.md`): bases `Shared\Abstract*`, traits `With*`, componentes `x-agro.*`, Policies, servicios de dominio. Los problemas detectados se concentran en **cuatro huecos** de esa arquitectura, y se proponen cerrarlos sobre ella, no sustituyéndola:

1. Autorización de acciones y propiedades públicas de Livewire.
2. Un único contrato de rutas por rol en las bases.
3. Casos de uso con varias entradas (web, API, observer) que hoy divergen.
4. Duplicación Create/Edit y de Blade con volumen demostrado.

## 1. Arquitectura objetivo (PROPUESTA)

```mermaid
flowchart TD
    subgraph PRES["Presentación"]
        BL["Blade: componentes sin estado<br/>x-agro.* (+ detail-row, kpi-tile adoptado)"]
        LW["Livewire: solo interacción y estado<br/>Index · Create/Edit · Show · dashboards"]
    end
    subgraph APP["Casos de uso"]
        UC["Service o Action por caso de uso<br/>con ≥2 entradas (UI+API+observer)"]
    end
    subgraph DOM["Dominio"]
        SV["Services de dominio<br/>stock · factura · plazo de seguridad · PAC"]
        PO["Policies<br/>(autorización de recurso y de transición)"]
        EL["Eloquent: modelos, scopes, relaciones"]
    end
    API["API Sanctum<br/>FormRequest + ownership + require.ability"]
    DB[("MariaDB")]

    LW --> BL
    LW -->|"valida · autoriza · delega"| UC
    API -->|"valida · autoriza · delega"| UC
    UC --> SV --> EL --> DB
    UC -.-> PO
    LW -.-> PO
    API -.-> PO
```

Cambios respecto a hoy (**EXISTE** → **PROPUESTA**):

| Capa | Hoy | Objetivo |
|---|---|---|
| Livewire | `mount()` autoriza; acciones y propiedades públicas no | Toda acción pública re-autoriza; toda propiedad pública que identifica un recurso es `#[Locked]` o se revalida |
| Casos de uso | Lógica en componentes y observers; la API reimplementa | Una sola implementación por caso de uso con ≥2 entradas |
| API | Validación inline, sin servicios, 4/110 endpoints con gate de plan | FormRequest base con reglas de ownership, mismos servicios, gate de plan |
| Rol | 4 mecanismos de ruta por rol | 1 mecanismo (`roleRoute()` en la base) |
| Blade | 268 pares etiqueta/valor a mano, KPI y modales sin componente | Componentes para los patrones con volumen demostrado |

## 2. Reglas de autorización (la capa más urgente)

Livewire 3 expone al cliente toda **propiedad pública** y toda **acción pública**. El hallazgo común a S-2, S-3, S-5, S-6 del documento 01 es el mismo: se autoriza en `mount()` y se confía en el estado posterior.

| Regla | Contenido | Justificación |
|---|---|---|
| **A1** | Toda propiedad pública que contenga un id o un nombre de fichero usado para buscar o borrar (`selectedPlotId`, `stockId`, `purchaseSupplyId`, `current_image`, `existingPhotos`, `original_container_id`…) lleva `#[Locked]`, o se revalida contra un query acotado dentro de cada acción/hook que la usa | 0 usos de `#[Locked]` hoy en `app/Livewire/Viticulturist`; ≥6 hallazgos con esta causa |
| **A2** | Toda acción pública y todo hook `updated*` que lea o escriba un recurso lo obtiene con `findOwned()`/query acotado o lo autoriza con Policy; **no** se apoya en `mount()` | S-1, S-7, S-10, S-14 |
| **A3** | `authorizeOwnership`/`findOwned` se mantienen para tablas simples de bajo riesgo (no se crean 35 Policies por sistema). Se **añaden Policies** solo donde hay estado, transición o dato sensible: `SupportTicket`, `PacDeclaration`, `OfficialReport`, `HarvestDeclaration` (con transiciones), `WineryViticulturist`/acceso al cuaderno, y, tras decidirlo, `Warehouse`/`ProductStock`/`PhytosanitaryProduct` | Coste/beneficio: las que hoy reciben ataques o firman datos legales |
| **A4** | `findOwned` deja de estar cableado a `viticulturist_id`: `Shared\AbstractIndex` gana `ownerColumn()` (como ya tienen Create/Edit) | Permite que Inventory, Warehouse, Containers y PhytosanitaryProducts (`user_id`) adopten la base |
| **A5** | La API aplica las mismas reglas: FormRequest base con `campaignOwnershipRule` equivalente, `require.ability` en el grupo viticultor | S-11, S-12 |
| **A6** | Un test guardarraíl recorre `app/Livewire/Viticulturist` y falla si aparece una propiedad pública `*Id`/`*_image`/`existing*` sin `#[Locked]` y sin estar en una lista de excepciones justificadas | Evita reintroducir la clase de fallo |

Decisión pendiente (ver §9): `CONVENTIONS.md` desaconseja `abort_if`, pero hay 43 inline en Livewire viticultor que en su mayoría envuelven `can()`. Conviene decidir si la convención se relaja o se migran.

## 3. Casos de uso: Service o Action

Dato clave (**EXISTE**): `app/Actions/` tiene 5 clases con **cero invocaciones**; el patrón vivo es **Service** (`app()`/inyección en `boot()`).

Propuesta con criterio explícito:

- **Si ya existe el servicio del dominio, el caso de uso es un método suyo.** No se crea una clase paralela. Servicios candidatos: `NotebookActivityService`, `PacDeclarationService`, `OfficialReportService`, `InvoiceService`.
- **Action = clase invocable de un único caso de uso** (transacción + autorización + efectos), **solo** cuando el caso de uso (a) tiene ≥2 entradas y (b) no tiene hogar natural en un servicio. Va en `app/Actions/<Dominio>/` y puede llamar a servicios.
- **Service de dominio** solo para reglas reutilizadas por varios casos de uso (stock, plazo de seguridad, numeración).

Casos de uso con entradas múltiples ya demostradas:

| Caso de uso | Entradas hoy | Forma propuesta | Evidencia |
|---|---|---|---|
| Crear actividad del cuaderno | Livewire (`NotebookActivityService`), API (`NotebookController`), `QuickEntry` | Método en `NotebookActivityService` + FormRequest/reglas compartidas | doc 03 E-7 |
| Registrar entrega de cosecha y vincularla con recepción | `CreateDelivery`, `HarvestObserver`; API pendiente | `HarvestDeliveryLinker` (service) con constante para el umbral del 5 % | doc 03 E-8 |
| Crear ticket de soporte | `Support/CreateTicket`, `SupportTicketController::store` (sin notificación ni imágenes) | `CreateSupportTicketAction` | auditoría D §4 |
| Presentar declaración PAC | `Declarations/{Index,Show,Create,Edit}`; API solo index | `PacDeclarationService::submit()` con whitelist de estados | S-4 |
| Aprobar/rechazar/revocar acceso al cuaderno | `WineryAccess`, `Denomination`; API ausente | `NotebookAccessService` transaccional | doc 03 E-12 |
| Consumir/ajustar/comprar stock fitosanitario | `Inventory/*`, observer, `Warehouse/Index`; API rota | `PhytosanitaryStockService` | doc 03 E-6 |
| Solicitar informe oficial | `OfficialReports/Create` (dos caminos), job | Un único camino con validación y límites; eliminar `generateReport()` público | S-8 |

**No** se proponen Actions CRUD genéricas por entidad.

## 4. Contrato de rutas por rol

**Propuesta:** `indexRoute()` devuelve siempre el **sufijo sin rol** (`certifications.index`) y la base resuelve el nombre real con `roleRoute()`. Consecuencias:

- `Viticulturist\AbstractCreate/Edit::resolveIndexRoute()` (hoy duplicados en dos ficheros) se convierte en una sola implementación en `Shared\Abstract*`.
- Se retira `rolePrefix()` duplicado.
- Se unifica la navegación: hoy `Shared` usa `redirect()->route()` y `WithRoleAwareRedirect` usa `navigate: true`.
- Test que recorre los dominios sobre `Abstract*` y comprueba, para viticultor **y** producer, que el redirect tras guardar cae en el índice del rol correcto (hoy `ProducerNavigationIntegrityTest` solo cubre GET).

Rutas anidadas con parámetro (excluidas hoy: `Personal/Edit`, `Phenology`, `Supplies`…) requieren que la base admita parámetros de ruta; se propone como **extensión opcional** (`indexRouteParams()`), no como requisito.

## 5. Organización por rol o por dominio

Respuesta a la pregunta abierta de la propuesta original (**EXISTE**, doc 01 §6): el viticultor tiene panel propio por URL pero el código es **mayoritariamente compartido** con producer (163 de 177 clases). Por tanto:

- **Mantener la organización por dominio funcional** (`app/Livewire/Viticulturist/<Dominio>/`). **No** mover namespaces por rol: rompería rutas, vistas con `roleRoute()` y tests sin beneficio.
- **El rol se resuelve en una capa fina** (`roleRoute()`, `ownerColumn()`, bases de rol), no en copias de componentes.
- **No** crear más clases Producer duplicadas. Consolidar las existentes cuando se toque cada una (`Producer\OnboardingChecklist` ≈ `Viticulturist\OnboardingChecklist`; `Producer\Settings`).
- Para el estrato realmente multirrol (`Plots\*`, `Clients\*`, `Sigpac\*`), seguir `App\Livewire\Clients\*` como modelo (**EXISTE**, `CONVENTIONS.md:118-119`).
- Invertir la dependencia `plots/show.blade.php:511,514` → componentes del viticultor solo si se vuelve a tocar esa vista.

## 6. Livewire frente a Blade

Criterio (aplicable a nuevos componentes y a extracciones):

| Si el elemento… | Entonces |
|---|---|
| No tiene estado ni acciones propias | Componente **Blade** (anónimo o de clase) |
| Tiene estado y acciones (modal con formulario, tabla con filtros) | **Livewire** |
| Es un formulario Create/Edit simple | **Livewire con Form Object** + parcial `_form.blade.php` compartido |

Extracciones Blade con volumen demostrado (doc 03 E-9, E-3): fila etiqueta/valor (268 usos), KPI (**adoptar el `x-agro.kpi-tile` existente**), modal de confirmación (15 a mano), `x-notebook.common-fields` (×16). Arreglar de paso `x-agro.page-header`, que ignora `:back`/`:back-url` (`harvests/show.blade.php:6`).

## 7. Datos y consultas

| Problema (EXISTE) | Propuesta |
|---|---|
| `Campaign::getOrCreateActiveForYear()` escribe en GET (38 sitios) | `Campaign::activeFor()` de solo lectura; crear solo al guardar |
| `Harvests\Index::render` agrega 5 fuentes sin paginar y recalcula en cada interacción | Servicio de resumen + caché corta; paginar |
| 6 consultas `user_catalog_hidden` por render en Plots; 12 queries en `FinancialStats`; N+1 en `unified-index.blade.php:130` | Precalcular una vez / agrupar con `GROUP BY` / `with()` |
| `scopeForViticulturist` copiado en 23 modelos | Trait `ScopesToViticulturist` **(solo si se mantiene tras decidir A4)** |
| `Plot::scopeForUser` sombreado por `PlotQueryBuilder` | Eliminar el scope muerto |
| Propiedad heterogénea (`viticulturist_id`/`user_id`/ambos/derivada) | No unificar columnas (alto riesgo de migración); resolver con `ownerColumn()` por componente (A4) |

## 8. Tests objetivo

| Capa | Test | Hoy |
|---|---|---|
| Guardarraíl | Propiedades públicas sin `#[Locked]` (A6) | No existe |
| Guardarraíl | Redirect post-guardado por rol sobre todos los `Abstract*` | No existe (solo GET) |
| Guardarraíl | `winery`/`supervisor` reciben 403 en todas las rutas `viticulturist.*` | No existe |
| Middleware | `RequireAbility`, `RequireWinery`, `RequireSupervisor`, `CheckWineryAbility` | 0 tests |
| Permisos | IDOR por **cada** acción pública (`archive`, `unarchive`, `delete`…), no solo una | Parcial: la mayoría solo prueba una acción |
| Bases | Tests directos de `Shared\Abstract*` con subclase anónima | No existen |
| API | Misma regla de negocio probada por Livewire **y** API (modelo: `NotebookApiTest`, 36 tests) | Solo 5 de 54 controllers con test |
| CI | Incluir `tests/Feature/Api` | `phpunit.xml:19-23` lo excluye de Feature y `.github/workflows/tests.yml:83,93` no lo ejecuta |
| Servicios | `UnifiedStockService`, `CampaignService`, `NotebookActivityService`, `PacDeclarationService`, `DashboardAlertsService`, `ViticulturistOnboardingService` | Sin test propio |

Verificación al tocar un componente (receta de la auditoría F §7): `docker start agro365_mariadb_test` (puerto 3308), un solo proceso a la vez, sin `--parallel`, tests por directorio o fichero (**nunca** la suite completa), ampliando a un dominio gemelo y a `OwnershipValidationRulesTest`; cerrar con PHPStan y `pint --test`.

## 9. Decisiones que necesito del propietario antes de implementar

1. **Seguridad primero o a la vez.** Los S-1…S-15 son arreglos de pocas líneas. ¿Se tratan como una fase 0 independiente, antes del piloto? (Recomendado: sí.)
2. **Actions o Services.** ¿Se acepta el criterio de §3 (extender servicios existentes; Actions solo para casos de uso sin hogar)? Alternativa: retirar `app/Actions/` y no usarlo.
3. **Convención `abort_if`.** ¿Relajar `CONVENTIONS.md` para los `abort_unless(can())`, o migrar los 43?
4. **HarvestDeclarations:** ¿puede el viticultor fijar `accepted`/`rejected` o solo registrar lo que dicta la autoridad? Condiciona la Policy y las transiciones (S-15).
5. **Visibilidad entre viticultores de una misma bodega** (`PlotPolicy::view` por pares, S-13): ¿intencional?
6. **Facturación (E-10):** ¿se acepta consolidar vistas/traits V/P aunque las convenciones la excluyan del patrón `Abstract*`?

## 10. Lo que no cambia

Rutas y nombres de ruta, namespaces, columnas de propiedad, esquema de base de datos, `InvoiceService`, los tres servicios de stock activos, el patrón `performCreate/performUpdate`, los 997 tests existentes. Cualquier refactor debe dejarlos verdes antes y después.
