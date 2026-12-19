# Cobertura funcional de Admin

Estado a 2026-12-18. Se mide por comportamiento protegido, no por porcentaje. Todos los tests usan datos sintéticos, la BD aislada (3318) y colas simuladas. Ninguno lanza trabajos, correos, cobros ni integraciones reales (el Scheduler se prueba con `Artisan::shouldReceive`).

## Módulos cubiertos en esta iteración

| Módulo | Fichero | Tests | Qué protege |
|---|---|---|---|
| Parcelas | `PlotsManagementTest` | 6 | Reasignar solo a roles propietarios (viticultor, bodega, productor, supervisor); rechaza admins, ids inexistentes y vacío; persistencia y auditoría con origen y destino; solo lectura; búsqueda; acceso solo admin |
| SIGPAC | `SigpacManagementTest` | 8 | No borra códigos con parcelas (pivote nuevo ni antiguo); borra huérfanos con recuento exacto y auditoría; solo lectura; filtros; acceso |
| Configuración | `SettingsManagementTest` | 8 | Persistencia; auditoría solo de lo que cambia; validación de email, fecha beta y longitud de contraseña sin guardar nada; solo lectura; formulario refleja lo guardado; acceso |
| Scheduler | `SchedulerTest` | 6 | Lista blanca (sin `queue:work` ni comandos ajenos); éxito registra `last_run` y audita; excepción y código de salida ≠ 0 no registran `last_run`; solo lectura; acceso |
| Cuentas desactivadas | `AccountDeactivationTest` | 9 | Revocación de tokens en lista, detalle, masivo y API; reactivar no resucita tokens; auditoría con recuento; solo lectura; 403 y borrado de un token presentado con la cuenta desactivada |
| Trabajos fallidos | `FailedJobsTraceabilityTest` | 12 | Solo reencola conexiones `database` compatibles; auditoría con ids acotados, por cola y por clase, sin payload ni excepción; `deleteJob` y `deleteAll` auditados; `deleteAll` borra por ids exactos; tabla personalizada; rótulo del botón |
| Dashboard | `DashboardMetricsTest` (+1) | 4 | La tarjeta por rol suma el total (incluye productores) |
| Lista de usuarios | `UsersListAccessibilityTest` | 1 | Nombre accesible en acciones con solo icono |

Defectos que cada batería sacó a la luz, todos con rojo observado antes de corregir: Sigpac borraba códigos en uso, Plots reasignaba a administradores, Scheduler no auditaba, trabajos fallidos con auditoría pobre y `deleteAll` con `truncate`, productores ausentes del dashboard.

## Módulos con cobertura insuficiente (inventario actualizado)

| Módulo | Estado | Prioridad | Riesgo principal |
|---|---|---|---|
| Announcements (web y API) | Sin tests | Media | Texto mostrado a todos los usuarios; revisar sanitización y alcance |
| CannedResponses | Sin tests | Baja | CRUD simple |
| Notifications (envío masivo) | Sin tests | **Alta** | Envío de correo a un colectivo por filtro; hay que probar con `Mail::fake` y comprobar el alcance de destinatarios |
| Health | Sin tests | Baja | Consulta `information_schema` sin throttle |
| SecurityLog | Sin tests | Media | Filtros y exportación de eventos de seguridad |
| API Admin (4 controladores) | Solo `deactivate` vía `AccountDeactivationTest` | **Alta** | Mismas operaciones que la web con reglas distintas (ver `security-decisions.md`) |
| Subscriptions | 10 tests | Media | `cancel` no cancela en PayPal (regla de negocio, no tocar) |
| Support | 8 tests | Media | Pendiente de revisión independiente |

Cobertura indirecta ya existente: `ReadOnlyAdminSharedWritesTest` toca solo lectura en varios módulos compartidos, `CheckRoleMiddlewareTest` cubre el acceso por rol.

## Criterios aplicados
- Cada test protege una operación legítima, una validación, la persistencia, un error, la ausencia de efectos colaterales o una autorización.
- No se fija como contrato nada incorrecto: los ajustes de Settings que hoy no se aplican **no** tienen test que diga que "no hacen nada".
- Trampa de BD aislada detectada: la BD de tests trae 4 ajustes sembrados en `app_settings`; los tests comparan con el estado inicial en vez de asumir tabla vacía. Un `create table` en un test deja la tabla fuera del rollback; se usa tabla temporal.

## Cobertura añadida (cuarta iteración, segunda parte)
Notificaciones (`NotificationsBroadcastTest`, 11), API Admin ajustes (`AdminApiSettingsTest`, 9), Anuncios web+API (`AnnouncementsManagementTest`, 13), Log de seguridad web+API (`SecurityLogTest`, 10), Salud (`HealthChecksTest`, 7), Respuestas rápidas (`CannedResponsesManagementTest`, 10), API Admin usuarios y dashboard (`AdminApiUsersTest`, 13), Soporte (`SupportHardeningTest`, 11), componentes compartidos (`ActionButtonAccessibilityTest` 18, `TabsComponentTest`, `DataTableComponentTest`, `AdminEmptyStatesTest`, `AdminFilterControlsAccessibilityTest`).
Defectos reales hallados al escribirlos: anuncios caducados no editables; fecha beta de la API sin alinear y booleanos guardados como `''`; filtro `to` de la API del log excluía el día completo; `CannedResponse` apuntaba a la tabla inexistente `canned_responses` (el módulo no funcionaba y el selector de plantillas de Soporte quedaba vacío); un admin de solo lectura podía añadir notas por la API; cambio de estado fantasma y borrado con id textual en Soporte.
Sin cobertura aún: `DashboardController` API más allá del contrato básico, exportación del log de seguridad, caché de Health.

## Estado actualizado el 19/12/2026
`tests/Feature/Admin`: 295/295 (1210 aserciones). Nuevos: `AdminTranslationsTest`, `PasswordRuleMessagesTest`, `FilterModalAccessibilityTest` y casos de Apple. Sin cubrir: `merge` con facturas.
