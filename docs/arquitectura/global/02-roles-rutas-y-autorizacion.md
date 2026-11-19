# 02 · Roles, rutas y autorización (estado actual)

Estado: **solo análisis**. **V** = verificado en código o con `route:list`/`tinker`; **I** = inferido. Los hallazgos G-1, G-2 y G-4 los releí personalmente; el resto del informe es del agente de roles, no re-leído salvo donde se indica.

## 1. Modelo de roles

- `users.role` es una cadena con índice y valor por defecto `viticulturist` (`database/migrations/2025_12_15_000000_create_users_table.php:21,25`). Constantes en `app/Models/User.php:55-63`. Indicadores adicionales: `is_readonly_admin`, `can_login`, `abilities_configured`, `compra_uva_externa`, `organization_id`, `is_beta_user`.
- Helpers: `isAdmin`, `isReadOnlyAdmin`, `isSupervisor`, `isWinery`, `isViticulturist`, `isProducer` (`User.php:126-166`); `hasViticulturistAccess()` = viticultor o productor; `hasWineryAccess()` = bodega o productor.
- **Planes y habilidades**: `config/plans.php` (`free`, `vit_pro`, `producer`, `winery`, `do`); `HasBetaAccess::effectivePlan()` y `planAbilities()`. Para bodega y productor, las habilidades efectivas son la intersección del plan con lo concedido por la D.O. (`user_abilities`), solo cuando `abilities_configured` es verdadero (`User.php:211-223`).
- **Middlewares (`bootstrap/app.php:60-75`)**: `role:` (`CheckRole`), `api.role` (rol + `tokenCan`), `require.ability`, `winery.ability`, `require.winery`, `require.supervisor`, `check.can_login`, `password.changed`, `require.password.change`. **Sin referencias en rutas**: `check.beta` (solo en `routes/config.php`, comentado en `web.php:218`), `api.check.beta`, `require.complete`.
- **Admin de solo lectura**: se aplica mediante `WithReadOnlyGuard` (16 componentes de `Admin/*`), 8 puntos de la API y `Admin/Leads/Index.php:51`. La suplantación se bloquea para admin de solo lectura y para objetivos admin (`WithUserAdminActions.php:51-77`).

## 2. Mapa de rutas web

| Fichero | Prefijo | Middleware | Rutas | Componentes |
|---|---|---|---|---|
| `admin.php` | `admin/*` | `role:admin` | 21 | `Admin\*` |
| `supervisor.php` | `supervisor/*` | `role:supervisor` | 24 | `Supervisor\*` |
| `winery.php` | `winery/*` | `role:winery,producer` + 11 grupos `winery.ability:*` | 165 | `Winery\*` |
| `viticulturist.php` | `viticulturist/*` | `role:viticulturist,producer` + `require.ability`, `require.winery`, `require.supervisor` | 200 | `Viticulturist\*` |
| `producer.php` | `producer/*` | `role:producer` + `require.ability:financial_stats`, `EnsureProducerBuysExternalGrape` | 349 | casi todo reutilizado |
| `plots.php` | `plots/*` | los 5 roles + 4 middlewares `can:` | 9 | `Plots\*` |
| `clients.php` | `clients/*` | los 5 roles + 3 `can:` | 5 | `Clients\*` |
| `sigpac.php` | `sigpac/*` | lectura: `auth+verified`; escritura: `role:admin` | 6 | `Sigpac\*` |
| `remote-sensing.php` | `remote-sensing/*` | `require.ability:remote_sensing`, `role:viticulturist,producer,winery` | 10 | `Viticulturist\RemoteSensing\*` |
| `map.php`, `profile.php`, `subscription.php`, `payment.php` | | `auth+verified`, sin rol | 2/2/1/2 | |

Todos se cargan bajo `auth, check.can_login, password.changed, require.password.change, verified` (`routes/web.php:196-228`). `producer.dashboard` está declarada dos veces (`web.php:228` y `producer.php:46`).

**Persistencia de middleware en Livewire (V según el agente, leyendo `vendor`).** La lista persistente de Livewire incluye `Authenticate` y `Authorize` (`can:`) pero **no** `CheckRole`, `RequireAbility`, `CheckWineryAbility` ni `RequireWinery`, y la app no llama a `addPersistentMiddleware`. Las puertas de rol y plan se evalúan solo en el GET inicial; las peticiones `/livewire/update` dependen de lo que compruebe cada componente. El riesgo práctico es acotado (un cliente no puede montar un componente sin snapshot firmado, I), pero afecta a cambios de rol o plan a mitad de sesión.

## 3. Autorización

- **No hay `AuthServiceProvider`, ni `Gate::before` ni `Gate::define`.** `AppServiceProvider` declara `protected $policies` pero extiende `ServiceProvider` y nunca lo registra: **array muerto** (V; comprobado que no hay `registerPolicies` ni `Gate::policy`). Las Policies funcionan solo por **auto-descubrimiento por nombre** (`Gate::getPolicyFor(Plot)` resuelve). El bypass de admin está **por política**, no global.
- 35 Policies. Patrones: por relación de rol (`PlotPolicy`, `HarvestPolicy`, `AgriculturalActivityPolicy`, `CampaignPolicy`, `CrewPolicy`, `MachineryPolicy`); solo propietario + admin (`Client`, `Wine`, `WineAnalysis`, y unas 25 más que solo exponen `update`/`delete`, I).
- **Uso**: 112 ficheros de `Livewire` y `Controllers` llaman a `authorize/can/Gate`; 81 usan `abort_if/abort_unless/abort`. Livewire con `authorize/can`: Viticulturist 22/220, Winery 38/156, Plots 6/8, Sigpac 4/5, Supervisor 3/25, Clients 1/5, Admin 0/21 (rol global), Producer 0/12. Lo habitual en Winery, Producer y Supervisor es `where('user_id'|'winery_id'|'supervisor_id', Auth::id())` inline.
- **Reglas de validación de propiedad**: `WithOwnershipRules` (20+ closures), usado en 26 ficheros.
- **Barrido de cargas sin ámbito fuera de Viticulturist** (V, según el agente): de los `mount()` con modelo (Winery 46, Producer 2, Supervisor 2, Clients 1, Plots 4, Sigpac 1, Admin 0) solo 3 carecían de guarda en el cuerpo y las 3 son seguras en lectura. De 19 acciones con id en Winery, ninguna es un IDOR real. **No se ha encontrado un equivalente masivo a los fallos del viticultor.** Los fallos reales son de otro tipo (§4).

## 4. Hallazgos de seguridad nuevos (detalle y severidad en el doc 05)

Verificados por mí en código: **G-1** (vinculaciones sin consentimiento: supervisor→bodega, supervisor→viticultor, bodega→viticultor), **G-2** (destinatarios de anuncios), **G-4** (entorno de parcela). Reportados por el agente, no re-leídos: G-3 (admin de solo lectura), G-7 a G-9.

## 5. API

- Sanctum con `auth:sanctum` + `check.can_login`; los tokens llevan `abilities=[role]` y caducan a 43 200 min (`config/sanctum.php:33`).
- `ApiRole` exige rol **y** `tokenCan(role)`.
- **Sin Policies**: solo 2 llamadas a `authorize` (`RemoteSensingController.php:25`, `GrapePurchaseInvoiceController.php:285` con comentario). El resto acota a mano (`where user_id|viticulturist_id|winery_id` o relaciones del usuario). El agente revisó los controladores sin palabra de ámbito y los encontró seguros.
- **Inconsistencia web/API (V)**: `Api/Viticulturist/PlotController.php:23,168-250` acota solo por `viticulturist_id`; la web usa `PlotQueryBuilder::forViticulturist` + `PlotPolicy`, que incluye parcelas gestionadas y de compañeros de bodega. El supervisor ve conjuntos distintos en web y API.
- La API no aplica `verified`, `password.changed` ni `check.beta`; no he comprobado si la app móvil depende de ello.

## 6. Mecanismos de aislamiento de datos: hay siete

1. Policies (35) y middleware `can:`.
2. `PlotQueryBuilder` (rol-aware, solo para parcelas): `Models/Builders/PlotQueryBuilder.php`.
3. ~61 scopes `forUser/forViticulturist/forWinery` en modelos; **ningún global scope** (`addGlobalScope`/`ScopedBy` sin resultados).
4. Filtros `where(...)` inline en componentes.
5. Closures de `WithOwnershipRules`.
6. Tablas pivote como grafo de acceso: `winery_viticulturist` (con `source`, `parent_viticulturist_id`, `supervisor_id`), `supervisor_winery`, `supervisor_viticulturist`, `user_abilities`. `users.organization_id` y `Organization` existen, pero no se usan para acotar (no verificado a fondo). **Consentimiento solo en el cuaderno** (`NotebookAccessRequest`, `notebook_access`).
7. Plantilla `AbstractEdit::authorizeOwnership` (`Shared/AbstractEdit.php:72`), usada por unos 161 componentes.

## 7. Tests de autorización

- Métodos de test por carpeta: Viticulturist 1 033, Winery 699, Supervisor 578, Api 323, Auth 120, Producer 118, Plots 39, Admin 28, Middleware 19.
- Ficheros con aserción 403/404: Viticulturist 35/153, Winery 39/85, Supervisor 18/51, Producer 11/17, Api 22/22, Admin 2/3, Plots 3/5.
- Tests de Policy: 9 (cubren ~8 de 35); ninguno para supervisor-parcela, Client, Wine ni Harvest.
- Hay tests de `Winery/Viticulturists/Invite`, `LinkWinery` y `ToggleAbility`, pero ninguno de consentimiento, de `saveEnvironment`, de destinatarios de anuncios ni de admin de solo lectura en Sigpac/Plots/Clients.
- No existe una matriz rol × ruta.
