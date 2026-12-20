# Auditoría funcional del rol Admin

Niveles: **R** reproducido con test, **O** observado leyendo código, **C** candidato sin verificar.

## Inventario (37 rutas: 21 web `admin/*`, 16 API `api/v1/admin/*`)

| Módulo | Componente | Estado de la auditoría | Cobertura de tests |
|---|---|---|---|
| Dashboard | `Livewire\Admin\Dashboard` | R: embudo/heatmap caracterizados; optimizado (PERF-01) | `DashboardMetricsTest` (3) |
| Usuarios | `Users\Index`, `Show`, `Approvals`, `Duplicates` | R: autodesactivación, fecha beta, masivas sin auditoría (SEC-01) | `UserManagementTest`, `UserManagementHardeningTest` |
| Búsqueda global | `GlobalSearch` | R: error SQL por columnas inexistentes (BUG-01) | `GlobalSearchTest` |
| Organizaciones | `Organizations\Index` | R: auditoría de cambios, jerarquía (BUG-02) | `OrganizationsManagementTest` |
| Catálogos | `Catalogs\Index` | R: pestaña inválida = 500 (BUG-02) | `CatalogsManagementTest` |
| Soporte | `Support\Index` | R: estado inválido = 500, responsable no admin, fechas obsoletas al reabrir, export ignoraba filtros (BUG-03) | `SupportManagementTest` |
| Trabajos fallidos | `FailedJobs\Index` | R: pérdida de jobs por `truncate`, sin rollback (BUG-04) | `FailedJobsManagementTest` |
| Exportaciones CSV | 6 componentes | R: fórmulas sin neutralizar (SEC-02) | `CsvExportSafetyTest` |
| Suscripciones | `Subscriptions\Index` | O: `cancel` no cancela en PayPal | `SubscriptionsTest` (solo parcial) |
| Leads | `Leads\Index` | cubierto | `ToolLeadsTest` |
| Parcelas | `Plots\Index` | C: `reassignViticulturist` acepta cualquier id | sin tests propios |
| Sigpac | `Sigpac\Index` | C: borrado sin comprobar parcelas | sin tests |
| Ajustes | `Settings\Index` | C: `saveBeta` exige fecha futura y el valor por defecto ya pasó | sin tests |
| Scheduler | `Scheduler\Index` | C: `runNow` síncrono, sin auditoría | sin tests |
| Anuncios, Respuestas predefinidas, Notificaciones, Salud, Registro de seguridad | respectivos `Index` | C: sin revisar a fondo | sin tests |
| API Admin | 4 controladores | O: `UserController::deactivate` ya impide autodesactivación y revoca tokens | sin tests |

## Problemas confirmados (R) y su commit
Ver `completed.md`.

## Candidatos (C) nuevos de esta iteración
- ADMIN-SEC-06: desactivar un usuario desde la web (Livewire) no revoca sus tokens Sanctum, mientras que la API Admin sí (`UserController::deactivate`, `tokens()->delete()`). Deducido, no reproducido.
- ADMIN-SEC-07: la web bloquea desactivar a otro admin y la API no: política inconsistente, requiere decisión de negocio.
- ADMIN-BUG-06: `failed_jobs.connection` se ignora al reencolar; todo va a la tabla `jobs`. Solo es correcto si la cola real es `database`.
- ADMIN-BUG-07: `deleteJob`/`deleteAll` y retry no registran ids ni desglose por cola en auditoría.
- La lectura de `selectedTicket` como propiedad pública Livewire con modelo completo es segura por checksum de Livewire; no se considera defecto.

## Límites
No hay revisión visual ejecutada ni suite completa del proyecto. Los hallazgos C proceden de lectura de código.
