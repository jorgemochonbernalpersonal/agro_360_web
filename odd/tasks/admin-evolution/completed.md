# Unidades completadas

- ADMIN-BUG-01 `ff103814`: GlobalSearch consultaba `support_tickets.subject` y `plots.municipality/province` (no existen); la búsqueda fallaba con cualquier término. Test `GlobalSearchTest` (4). Rojo observado: 3/3 errores SQL.
- ADMIN-SEC-01 `c678fca9`: autodesactivación bloqueada (`canToggleActive` en `WithUserAdminActions`, usado por Users Index y Show); fecha beta validada (antes excepción Carbon); los 4 bulk de usuarios unificados en `applyBulkUpdate` con evento `users_bulk_*` en SecurityLogger. `UserManagementHardeningTest` (7). Rojo observado: 6 de 7. Revisor independiente: sin bloqueantes.
- ADMIN-BUG-02 `6403eb86`: Organizaciones registraba solo el slug en `organization_updated` si cambiaba el nombre; `parent_id` ahora debe ser una DO y no la propia; `province_id` validado. Catálogos: pestaña inválida cae a la primera y valores no string se ignoran. Tests: `OrganizationsManagementTest` (5), `CatalogsManagementTest` (2). Rojo observado: 4/5 y 1/2.

- ADMIN-SEC-02 `42ce05b1`: exportaciones CSV de Users, Dashboard, Plots, Subscriptions, Support y Leads usan `WithSafeCsvExport` (antepone `'` si el primer carácter no-espacio es `= + - @`, o empieza por TAB/CR; números intactos). `CsvExportSafetyTest` (9). Rojo observado: 6 de 7 iniciales. Revisión independiente: sin bloqueantes; aplicadas: espacios/invisibles iniciales, helper muerto, test de tabla. Cambio de comportamiento en Leads: valores numéricos como `-5` ya no llevan `'`.
- ADMIN-BUG-03 `c1f5d0ea`: Soporte valida estados (antes 500 por enum), solo admins como responsables (antes cualquier id), limpia `resolved_at/closed_at` al reabrir, y exporta respetando filtros. `SupportManagementTest` (8). Rojo observado: 4 de 8. Sin revisión independiente (no toca permisos globales ni datos históricos); declarado.
- ADMIN-BUG-04 `a8699e46`: reintentar uno/todos en una transacción con `lockForUpdate`, borrando solo los ids reencolados (antes `truncate` eliminaba jobs fallidos llegados durante la operación y un fallo de inserción dejaba estado parcial). `FailedJobsManagementTest` (8). Rojo observado: 2 (todo-o-nada y pérdida por truncate). Revisión independiente: sin bloqueantes; aplicadas columnas mínimas, borrado por lotes y tests de más de 500 filas. Pendiente documentado: se ignora `failed_jobs.connection`.
- ADMIN-PERF-01 `9ffe8c5c`: embudo de activación en 1 consulta y mapa de actividad sin JOIN; consultas por render 11→7 (caliente), 20→16 (frío); tiempo no demostrado (ver `metrics.md`). `DashboardMetricsTest` (3) caracteriza antes y después. Sin caché añadida.

## Iteración 3 (2026-12-18)

- ADMIN-SEC-06 `b388bdc5`: desactivar por web (lista, detalle y masivo) revoca los tokens Sanctum en la misma transacción y audita `tokens_revoked`; la API pasa a transaccional con la misma auditoría. `AccountDeactivationTest` (9). Rojo observado: 4 fallos y 1 error. Revisión independiente: sin bloqueantes.
- ADMIN-BUG-06/07 `ab7b491e`: trabajos fallidos respetan la conexión y la tabla de cola configuradas, auditan ids acotados, colas y clases sin contenido, `deleteJob` y `deleteAll` auditados, `deleteAll` por ids exactos. `FailedJobsTraceabilityTest` (12; el rótulo del botón se añadió en `8c40b6a2`). Rojo: 6 de 8 iniciales. Revisión independiente: sin bloqueantes; aplicadas la acotación de grupos y los tests de ramas.
- ADMIN-SEC-03 Sigpac `049251df`: no borra códigos con parcelas (pivote nuevo y antiguo). `SigpacManagementTest` (8). Rojo observado: se borraba un código en uso.
- ADMIN-SEC-03 Plots `ca401505`: reasignación solo a viticultor, bodega, productor o supervisor. `PlotsManagementTest` (6). Rojo observado: se aceptaba un administrador.
- ADMIN-SEC-05 Scheduler `4f93cc0e`: auditoría de éxito y fallo; código de salida ≠ 0 es fallo. `SchedulerTest` (6). Rojo: 2 errores por falta de evento. Sigpac, Plots y Scheduler pasaron una revisión independiente conjunta sin bloqueantes; aplicadas sus tres notas.
- ADMIN-TEST-02 Settings `1cc8175e`: `SettingsManagementTest` (8), solo tests; no hay defecto de código. Los 4 fallos iniciales eran del propio test (ajustes sembrados en la BD de tests).
- Revisión visual: `aba600fb` (productores en el dashboard, rojo observado), `ff500425` (`UsersListAccessibilityTest`, 1), `8c40b6a2` (rótulo del botón destructivo). Ver `ui-audit.md`.

## Línea base de la suite de Admin (archivo a archivo, BD aislada, 0 fallos)
CatalogsManagement 2/6 · CsvExportSafety 9/30 · DashboardMetrics 3/8 · FailedJobsManagement 8/18 · GlobalSearch 4/7 · OrganizationsManagement 5/21 · ReadOnlyAdminSharedWrites 8/25 · Subscriptions 10/11 · SupportManagement 8/22 · ToolLeads 7/17 · UserManagementHardening 7/15 · UserManagement 11/22 (tests/aserciones). Total tests/Feature/Admin: 82 tests, 202 aserciones. Relacionados: CheckRoleMiddleware 11/15, SupportTicket (unit) 24/48, NavigationMenu 24/113. Fallos 0, errores 0, omitidos 0, preexistentes 0. Un fichero de Support/ToolLeads tardó varios minutos por carga de la máquina. No se ejecutó la suite completa del proyecto ni PHPStan global.

Comprobaciones: Pint y PHPStan (sin errores) sobre lo tocado; regresión `UserManagementTest` 11, `ReadOnlyAdminSharedWritesTest` 8. No se ejecutó la suite completa.

## Cuarta iteración (commits locales, sin push)
| Unidad | Commit | Resultado |
|---|---|---|
| ADMIN-SEC-08 | `16c88e2e` | `check.can_login` también en acciones Livewire (middleware persistente) |
| ADMIN-SEC-07 | `03027b8b` | política única `UserDeactivationGuard` (web y API); API 200→422 al desactivar a otro admin o quitar el rol de admin |
| ADMIN-SEC-07b | `78cf70e7` | `Approvals::reject/approve` solo sobre pendientes no admin; `Duplicates::merge` rechaza fusionar una cuenta consigo misma; los comandos `users:delete-unverified` (programado a diario) y `users:cleanup-unverified` ya no borran administradores sin verificar |
| ADMIN-SESSION-01 | `69eb8f7f` | investigación en `session-analysis.md`; sin cambios de código |
| ADMIN-SET-BETA-01 | `d7a1ac22` | fecha histórica conservable; cambiarla o conceder beta exige fecha futura; estado «Beta vencida/vigente» |
| ADMIN-SET-REGISTRATION-01 | `072bc4e7` | `registration_open` operativo para altas públicas nuevas (web, API, Google/Apple) |
| ADMIN-SET-PASSWORD-01 | `3fbaa571` | `PasswordPolicy` central; suelo 8; la API nunca baja de 10 |
| ADMIN-SET-01 (UI) | `0f71a1d0` | etiqueta «No operativo todavía» en mantenimiento, SILICIE y PAC |
| ADMIN-SET-01 (docs) | `a0268b2d` | `settings-contracts.md` con matriz y propuestas de mantenimiento y módulos |
| ADMIN-SEC-04 | `5e61f10b` | `admin_csv_exported` (actor, tipo, nº de registros, nombres de filtros; sin contenido) en las 6 exportaciones |

Validación: `tests/Feature/Admin` 184 tests verdes (línea base de la iteración: 133); regresiones de login, logout, roles, cambio de contraseña obligatorio, `CheckCanLoginWebTest`, navegación y API de roles verdes.
Fallos preexistentes comprobados contra la base (no causados por estos cambios): `ClaimAccountTest::test_activate_sets_email_verified_at` y 3 tests `verify_email` de `AuthApiTest`.

## ADMIN-INTEGRATION-PREP-01
| Unidad | Commit | Resultado |
|---|---|---|
| ADMIN-I18N-01 | `070bf65d` | 50 claves en cinco idiomas, incluidos los mensajes de contraseña robusta que salían en crudo |
| ADMIN-ACCESSIBILITY-CLOSE-01 | `f721d758` | nombres accesibles en Usuarios y `filter-modal`; `filter-button` traducido |
| ADMIN-REGISTRATION-APPLE-01 | `ed0450f0` | `registration_open` con Apple probado con claves de prueba |

`tests/Feature/Admin`: 295/295. Hash de `NotificationsBroadcastTest`: `9347c13b`.

## ADMIN-EVOLUTION-05-A
| Unidad | Commit |
|---|---|
| ADMIN-ACCOUNT-MERGE-SAFETY-01 | `c6ae6ade` |
| ADMIN-ACCOUNT-DELETION-SAFETY-01 | `07352c73`, `74e87276`, `801403b6` |
| ADMIN-MOBILE-NAVIGATION-01 | `19018dc4` |
| ADMIN-VALIDATION-I18N-01 | `81288466` |
