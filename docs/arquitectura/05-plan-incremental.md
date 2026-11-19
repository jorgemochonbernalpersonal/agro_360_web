# 05 — Plan incremental y matriz de priorización

> **Estado:** propuesta para revisión. No se ha implementado nada.
> **Fecha:** 2026-11-19 · **Commit base:** `a3aadd7c`.
> Evidencia en los documentos 01–04. Los IDs `S-n`/`F-n` (hallazgos) están en el 01; `E-n` (abstracciones) en el 03; `A1…A6` y decisiones en el 04.

## 1. Cómo leer la matriz

| Campo | Significado |
|---|---|
| **Componente / Ruta actual** | Dominio y ruta del código en `app/Livewire/Viticulturist/` (salvo indicación) |
| **Reutilización** | Cuántos sitios se benefician si se resuelve bien |
| **Esfuerzo** | Estimación orientativa: **S** ≤ 1 día · **M** 2–5 días · **L** > 1 semana. *Es una estimación del redactor, no una medición* |
| **Riesgo** | Probabilidad e impacto de romper comportamiento existente |
| **Prioridad** | **P0** inmediata e independiente del refactor · **P1** primeras olas · **P2** cuando el patrón esté probado · **P3** oportunista |
| **Clasificación** | **CONSERVAR** (no tocar) · **EXTRAER** (sacar lógica/bloque a una pieza reutilizable) · **CONSOLIDAR** (unificar duplicados existentes) · **DIVIDIR** (partir un componente con demasiadas responsabilidades) · **REVISAR** (corregir o decidir antes de estructurar) |

## 2. Matriz de priorización

### 2.1 Seguridad y bugs puntuales (Fase 0)

| Componente | Ruta actual | Problema | Reutilización | Esfuerzo | Riesgo | Prioridad | Clasif. |
|---|---|---|---|---|---|---|---|
| Support Index/CreateTicket | `Support/Index.php:32-61` | S-1 IDOR lectura y escritura; sin Policy ni test; la API diverge | Policy + Action compartida con API | S | Bajo | **P0** | REVISAR → EXTRAER |
| RemoteSensing ExecutiveDashboard | `RemoteSensing/ExecutiveDashboard.php:21,107,169` | S-2 IDOR + encolado de jobs externos | Patrón `#[Locked]` (A1) en todo el módulo | S | Bajo | **P0** | REVISAR |
| Machinery Edit / Containers Edit | `Machinery/Edit.php:48,94-100`; `Containers/Edit.php:63,99` | S-3 borrado de ficheros por propiedad pública | 2 componentes | S | Bajo | **P0** | REVISAR |
| Inventory Movements / WithSupplyPurchase | `Inventory/Movements.php:15,50`; `Concerns/WithSupplyPurchase.php:11,57-73` | S-5, S-6 propiedades públicas sin revalidar | 2 + `EditStock` | S | Bajo | **P0** | REVISAR |
| Pac Declarations + Payments | `Pac/Declarations/{Create,Edit}.php`; `Pac/Payments/Index.php:156`; `Concerns/WithViticulturistValidation.php:81` | S-4 autoaprobación; S-7 parcela/declaración ajena | Servicio `submit()` + regla de parcela propia | M | Medio | **P0** | REVISAR → EXTRAER |
| Viticulturists Edit | `Viticulturists/Edit.php:24-49` | S-9 cambio de email de sub-viticultor activo (toma de cuenta) | 1 | S | Bajo | **P0** | REVISAR |
| PlotEnvironments Create | `PlotEnvironments/Create.php:48` | F-3 500 por duplicado (falta `unique`) | 1 | S | Bajo | **P0** | REVISAR |
| Invoices Index | `Invoices/Index.php:222,224` | F-1 estadísticas siempre 0 (`issued` no existe) | 1 | S | Bajo | **P0** | REVISAR |
| CI y middleware de plan | `.github/workflows/tests.yml:83,93`; `phpunit.xml:19-23` | La suite Api no corre en CI; 0 tests de middleware de plan | Toda la API | S | Bajo | **P0** | REVISAR |

### 2.2 Contratos y guardarraíles (Fase 1)

| Componente | Ruta actual | Problema | Reutilización | Esfuerzo | Riesgo | Prioridad | Clasif. |
|---|---|---|---|---|---|---|---|
| Bases `Abstract*` (contrato `indexRoute`) | `Viticulturist/AbstractCreate.php:30-37`, `AbstractEdit.php:30-37`, `Shared/Abstract*` | F-2: producer redirigido a `/viticulturist/...`; 4 mecanismos de ruta por rol | ~17 dominios (49 `indexRoute()`) | M | **Medio** (toca 80 componentes) | **P1** | CONSOLIDAR |
| `Shared\AbstractIndex` (`ownerColumn`) | `Viticulturist/AbstractIndex.php:25-28` | `findOwned` cableado a `viticulturist_id`; impide migrar dominios `user_id` | Inventory, Warehouse, Containers, PhytosanitaryProducts | S | Bajo | **P1** | CONSOLIDAR |
| `WithOwnershipRules` | `Concerns/WithOwnershipRules.php` | Faltan reglas para almacén, producto, aplicador, maquinaria; `crewOwnershipRule` casi sin uso (S-10) | ≥15 formularios | M | Bajo | **P1** | EXTRAER |
| Guardarraíl `#[Locked]` | (nuevo test) | A6: evitar reintroducir S-2/S-3/S-5/S-6 | Todo `Viticulturist/` | S | Bajo | **P1** | EXTRAER |
| Barridos de rol | (nuevos tests) | `winery`/`supervisor` → 403 en `viticulturist.*`; redirect post-guardado por rol | Todas las rutas | M | Bajo | **P1** | EXTRAER |
| API: FormRequest base + gate | `Http/Controllers/Api/Viticulturist/*`; `routes/api.php:597-823` | S-11 `campaign_id` ajeno; S-12 sin `require.ability` | ~54 controllers, ≈110 endpoints | M–L | Medio | **P1** | EXTRAER |

### 2.3 Piloto y primeras olas (Fases 2–3)

| Componente | Ruta actual | Problema | Reutilización | Esfuerzo | Riesgo | Prioridad | Clasif. |
|---|---|---|---|---|---|---|---|
| **HarvestDeclarations (PILOTO)** | `HarvestDeclarations/{Create,Edit,Index}.php` (135/141/132 L) | Líneas duplicadas Create≡Edit; `status` editable (S-15); sin Policy; `getOrCreateActiveForYear` en `mount`; `indexRoute` para producer; stats sin agrupar | Mismo patrón en HarvestByproducts, MarketedHarvests, PlotCosts, PlotEnvironments | M | Bajo | **P1** | CONSOLIDAR |
| Dominios hermanos del piloto | `HarvestByproducts/`, `MarketedHarvests/`, `PlotCosts/`, `PlotEnvironments/` | Mismos 4 patrones | 4 dominios | M | Bajo | P1 (ola 1) | CONSOLIDAR |
| Dominios simples Create/Edit | `WaterConcessions/`, `EnergyUsages/`, `SoilAnalyses/`, `ResidueAnalyses/`, `ResidueManagements/`, `BiodiversityRecords/`, `PhytosanitaryProducts/` | Vistas con ~6 líneas de diferencia; sin Form Object | ≥10 dominios | M (plantilla) + S por dominio | Bajo | P2 (ola 2) | EXTRAER |
| Phenology | `Phenology/{Create,Edit,Index}.php` (134/119/83 L) | `Component` directo; `abort(403)` inline; IDOR de lectura (`Index.php:73`) | 1 + patrón "Component → Abstract" | S | Bajo | P2 | CONSOLIDAR |

### 2.4 Lógica de negocio con riesgo de integridad (Fase 3, olas 3–5)

| Componente | Ruta actual | Problema | Reutilización | Esfuerzo | Riesgo | Prioridad | Clasif. |
|---|---|---|---|---|---|---|---|
| Stock fitosanitario | `Inventory/*`, `Warehouse/Index.php`, `Models/ProductStock.php:104-146`, `Observers/PhytosanitaryTreatmentObserver.php` | F-4: 4 escritores sin lock; observer re-descuenta; API rota | Inventory + tratamientos + API | L | **Alto** | P1 (ola 3) | EXTRAER (+ DIVIDIR `Warehouse\Index` en pestañas) |
| HarvestSale y stock de vendimia | `Billing/HarvestSale/Index.php:74-85`; `Concerns/WithHarvestSaleStock.php` | F-5: doble mecanismo | Billing + Invoices | M | **Alto** | P1 (ola 3) | CONSOLIDAR |
| Cuaderno digital (formularios) | `DigitalNotebook/AbstractActivityForm.php`, 8 pares Create/Edit, 16 vistas | S-10; ≈5.1k líneas duplicadas; shim `@deprecated` usado por 14 componentes | 16 vistas, 8 pares | L | Medio | P1 (ola 4) | CONSOLIDAR |
| QuickEntry + API del cuaderno | `QuickEntry.php:44-69`; `Api/…/NotebookController.php:116-139` | S-14; web y API divergen en PAC | 3 entradas | M | Medio | P1 (ola 4) | CONSOLIDAR |
| Entregas de cosecha | `Harvests/CreateDelivery.php:225-276`; `Observers/HarvestObserver.php:215-251` | Lógica duplicada, umbral 5 % literal | 2 + API | M | Medio | P2 | EXTRAER |
| WineryAccess + Denomination | `WineryAccess/Index.php`, `Denomination/Index.php` | Revocación duplicada y divergente; sin transacción; sin API | 2 + API | M | Medio | P2 | EXTRAER |
| OfficialReports | `OfficialReports/Create.php` (304 L) + `Traits/*` | S-8; dos caminos de generación; firma `TEMP_` con `is_valid=true` | 1 | M–L | Medio | P2 | DIVIDIR |
| Campaña (cierre y firma) | `CampaignSign/Index.php:56-124`, `CampaignDocuments/Index.php:79-88`, `Models/Campaign.php:132-157` | Firma legal sin Policy ni transacción; escritura en GET (38 sitios) | 38 sitios | M | Medio | P2 | REVISAR / CONSOLIDAR |

### 2.5 Componentes grandes, duplicación de vistas y limpieza (Fase 3, olas 5–6)

| Componente | Ruta actual | Problema | Reutilización | Esfuerzo | Riesgo | Prioridad | Clasif. |
|---|---|---|---|---|---|---|---|
| Calendar | `Calendar.php`, `Concerns/WithCalendarEvents.php:40…184` | 9 consultas con `catch` vacío, N+1, bug poda→`cultural.edit` (F-6) | 1 | M | Bajo | P2 | DIVIDIR |
| Harvests Index | `Harvests/Index.php:57-261` | Agregación de 5 fuentes sin paginar; cupo duplicado con `Show.php:117` | 1 | M | Medio | P2 | DIVIDIR |
| Plots Create/Edit/Show | `Plots/*` (compartido, 5 roles) | Bloque de asignación duplicado (35 L); `generateMap` ×3; `saveEnvironment` sin `can('update')` (S-13) | 5 roles | M | Medio | P2 | CONSOLIDAR |
| Facturas del viticultor | `Invoices/{Create,Edit,Index}.php`, vistas 442/685 L | F-1; persistencia duplicada; 4 esquemas de numeración; fork producer | V + P | L | **Alto** | P2 (tras decisión 6) | REVISAR |
| FinancialStats web/API | `FinancialStats.php`; `Api/…/FinancialStatsController.php` | F-7 cifras distintas; 12 queries | 2 entradas | M | Medio | P3 | CONSOLIDAR |
| Settings y Onboarding V/P | `Settings.php` (vista 676 L) vs `Producer/Settings` (717 L); 4 `OnboardingChecklist` | Duplicación grande | 2 + 4 | L | Medio | P3 | CONSOLIDAR |
| PacComplianceDashboard | `PacComplianceDashboard.php` | Colecciones Eloquent públicas; carga ilimitada | 1 | S–M | Bajo | P3 | DIVIDIR |
| Componentes Blade | `resources/views/components/agro/*` | 268 pares etiqueta/valor, 47 KPI, 15 modales a mano; `page-header` ignora `:back` | 92+ vistas | M | Bajo | P2–P3 | EXTRAER / CONSOLIDAR |
| Código muerto | `Personal/Index.php`, `Personal/Workers/Index.php`, `Settings/{Invoicing,Taxes}.php`, `Viticulturists/Index.php`, `UnderConstruction.php`, `ActivityAuditHistory.php`, `app/Actions/*` | ≈800+ líneas sin uso; IDOR latente | — | S | Bajo (regenerar baseline PHPStan) | P2 | REVISAR (eliminar) |
| Núcleo bien resuelto | `Shared/Abstract*`, `WithOwnershipRules`, `x-agro.card/form-*`, `InvoiceService`, 3 servicios de stock, Policies existentes | — | — | — | — | — | **CONSERVAR** |

## 3. Plan incremental por fases

Cada fase se entrega en PRs pequeños y revisables; ninguna cambia rutas, nombres de ruta ni esquema.

### Fase 0 — Cerrar agujeros y bugs puntuales (independiente del refactor)

- **Qué:** filas de §2.1. Agrupables en cuatro PRs: (a) Livewire `#[Locked]`/scoping (S-1, S-2, S-3, S-5, S-6, S-9), (b) PAC (S-4, S-7), (c) bugs funcionales (F-1, F-3), (d) CI + tests de middleware.
- **Cómo se demuestra:** cada arreglo lleva un test que **falla antes y pasa después**, en el patrón existente (`test_policy_denies_…`, `CONVENTIONS.md:129`).
- **Requiere decisión previa:** 1 (si se hace antes del piloto) y, para S-4, la regla de negocio de estados PAC.
- **Salida:** S-1…S-9 y F-1/F-3 cerrados.

### Fase 1 — Contratos y guardarraíles

- Contrato único de `indexRoute()` + `roleRoute()` en las bases (E-1) con el barrido de redirects por rol.
- `Shared\AbstractIndex::ownerColumn()` (A4).
- Ampliar `WithOwnershipRules` (E-5) y usarlo en los formularios de S-10.
- Test guardarraíl `#[Locked]` (A6); barrido de 403 por rol; tests de middleware de plan.
- FormRequest base de API con ownership y gate de plan (S-11, S-12).
- **Salida:** la clase de fallo deja de poder reaparecer sin que un test falle.

### Fase 2 — Piloto

Ver §4.

### Fase 3 — Olas (cada una **solo si** la anterior demuestra mejora; ver §5)

1. **Ola 1:** dominios hermanos del piloto (HarvestByproducts, MarketedHarvests, PlotCosts, PlotEnvironments).
2. **Ola 2:** Form Object + `_form.blade.php` en los dominios simples (plantilla: WaterConcessions); Phenology.
3. **Ola 3:** `PhytosanitaryStockService` y consolidación del stock de vendimia. **Riesgo alto:** requiere tests de servicio previos (`UnifiedStockService` no tiene test propio).
4. **Ola 4:** cuaderno digital (caso de uso compartido web/API/QuickEntry, `x-notebook.common-fields`).
5. **Ola 5:** entregas, acceso a cuaderno, informes oficiales, cierre de campaña; dashboards grandes (Calendar, Harvests\Index).
6. **Ola 6:** Blade (detail-row, kpi, modal), Settings/Onboarding V/P, limpieza de código muerto.

## 4. Componente candidato para la refactorización piloto

### Recomendación: `HarvestDeclarations` (Create / Edit / Index)

**Por qué este y no otro:**

| Criterio | HarvestDeclarations |
|---|---|
| Tamaño acotado | PHP 135 + 141 + 132; vistas 120 + 146 + 237 (**comprobado** con `wc -l`) |
| Ya sobre la arquitectura actual | Extiende `Viticulturist\Abstract*` (`Edit.php:9`) |
| Cobertura previa | 3 ficheros de test (`CreateTest`, `EditTest`, `IndexTest`; 14 tests según la auditoría B) |
| Ejercita las técnicas que luego se repiten | (1) trait de líneas duplicadas (`Create.php:55-96` ≡ `Edit.php:54-100`), (2) Policy con transiciones de estado, (3) contrato de ruta por rol y test de producer, (4) campaña activa en solo lectura |
| Replicable | HarvestByproducts, MarketedHarvests, PlotCosts, PlotEnvironments siguen el mismo patrón (auditoría B §2.10) |
| Riesgo | Bajo: sin stock ni servicios externos |

Dependencias: el punto (3) requiere la **Fase 1** (contrato de `indexRoute()`); el punto (2) requiere la **decisión 4** (reglas de transición de estado).

### Alternativas consideradas (cada auditoría propuso una distinta)

| Candidato | A favor | En contra | Veredicto |
|---|---|---|---|
| `Support\{Index,CreateTicket}` | Corrige el IDOR más claro; introduce Policy + Action compartida con API; sin riesgo fiscal | Es una corrección de seguridad, no un ejercicio de consolidación | **Hacerlo en Fase 0**, no como piloto |
| `Pac\Declarations\*` + servicio | Mayor impacto de negocio | Estados fiscales/legales y servicio existente: demasiado riesgo para un primer piloto | Fase 0 (arreglo) y ola posterior |
| `WaterConcessions\{Create,Edit}` | Plantilla pura de Form Object; ≥10 dominios réplica | No ejercita Policy, rutas por rol ni campaña activa | **Ola 2** |
| `Phenology` | Demuestra "Component → Abstract" | Dominio pequeño con redirect con parámetros (excluido hoy del patrón) | Ola 2 |
| `Warehouse` + `Inventory` | Mayor retorno | Riesgo alto; faltan tests de servicio | **Ola 3**, nunca primero |
| `RemoteSensing\ExecutiveDashboard` | Arreglo mínimo y claro | Es seguridad (Fase 0); la extracción de trait es secundaria | Fase 0 + ola posterior |

### Pasos del piloto (estrategia de la propuesta original)

1. **Documentar el comportamiento actual:** flujos de Create, Edit e Index; estados; filtros; tests existentes. Añadir tests de **caracterización** donde no existan (redirect de producer, transiciones de estado hoy permitidas).
2. **Identificar filtros, paginación, consultas y permisos:** `authorizeOwnership` en `Edit.php:39`; sin Policy; estadísticas del Index; `getOrCreateActiveForYear` en `Index.php:27`.
3. **Separar lo reutilizable sin cambiar la pantalla:** trait de líneas; `HarvestDeclarationPolicy` + método `transitionTo()` (según decisión 4); `Campaign::activeFor()`; estadísticas con una consulta agrupada.
4. **Reforzar tests:** redirect por rol tras guardar; IDOR por cada acción del Index; reglas de transición; test unitario de la Policy.
5. **Verificar:** receta de la auditoría F §7 — `docker start agro365_mariadb_test` (3308), un solo proceso, sin `--parallel`, por directorio (`tests/Feature/Viticulturist/HarvestDeclarations`), ampliando a un dominio gemelo y a `OwnershipValidationRulesTest`; PHPStan y `pint --test`.
6. **Decidir si se repite:** ver §5.

### Criterios de aceptación del piloto

- Los tests existentes siguen verdes **sin editarlos**, salvo los que prueben el comportamiento que decisión 4 cambie (explicitados en el PR).
- Rutas, nombres de ruta y vistas visibles idénticos.
- La baseline de PHPStan no crece.
- Los tests nuevos fallan contra el código previo y pasan contra el nuevo.

## 5. Cuándo repetir el patrón y cuándo parar

Antes de la ola siguiente, comparar con el piloto (medido, no estimado):

| Indicador | Cómo se mide |
|---|---|
| Líneas netas eliminadas | `git diff --stat` del PR |
| Defectos cerrados | Tests nuevos que fallaban antes |
| Estabilidad | Tests existentes sin tocar, PHPStan sin nuevas entradas |
| Coste de revisión | Tamaño y tiempo de revisión del PR |

**Parar y reconsiderar** si el piloto no elimina duplicación neta, si exige modificar tests existentes sin motivo de negocio, o si la abstracción obliga a ramas por rol dentro del componente.

## 6. Riesgos del plan

| Riesgo | Mitigación |
|---|---|
| Tocar las bases `Abstract*` afecta a 80 componentes y al producer | Fase 1 con barrido de tests por rol **antes** de migrar dominios; PR único y aislado |
| Referencias `ruta:línea` obsoletas tras nuevos commits | Reconfirmar antes de cada PR; los informes fijan el commit `a3aadd7c` |
| Hallazgos de seguridad aún no reproducidos en ejecución | Cada arreglo empieza con un test que reproduzca el fallo; si no falla, descartar el hallazgo |
| Suite completa inviable en local (colapsa MariaDB) | Verificación siempre por directorio/fichero (`CONVENTIONS.md:132`) |
| Observers dentro de la transacción de `AbstractCreate::save()` | Probar los efectos laterales (stock, estado) en cada dominio que los tenga antes de migrarlo |
| Memoria del proyecto previa ("repaso completado sin bugs") | Esta auditoría complementa, no sustituye; actualizar la memoria tras la Fase 0 |

## 7. Qué necesito de ti para empezar

1. Confirmar el **piloto** (HarvestDeclarations) o elegir otro.
2. Responder las decisiones **1–6** del documento 04 §9, sobre todo la 1 (fase 0 antes o a la vez), la 2 (Actions o Services) y la 4 (estados de HarvestDeclarations).
3. Autorizar la **Fase 0** como trabajo separado del refactor, o posponerla.
