# Backlog (candidatos del explorador y propios; "deducido" = no reproducido todavía)

P1
- [HECHO 42ce05b1] ADMIN-SEC-02 CSV con inyección de fórmulas en Users, Dashboard, Plots, Subscriptions, Support (Leads ya tiene `csvSafe`): extraer a un trait de Concerns y reutilizar. Observado en código.
- [HECHO parcial 9ffe8c5c; caché pendiente de decisión] ADMIN-PERF-01 Dashboard: solo `buildStats` está en caché; gráficos, embudo, heatmap, geo y sospechosos se recalculan en cada render. Medir consultas antes/después. Dashboard.php:47-63.
- [HECHO c1f5d0ea] ADMIN-BUG-03 Support: `changeStatus` y `assignTo` sin validar (500 por enum); `deleteTicket` compara id string con int (deducido); `exportCsv` ignora filtros.
- [HECHO a8699e46] ADMIN-BUG-04 FailedJobs `retryAll`: insert + `truncate()` sin atomicidad; `deleteJob` sin auditoría.

P2
- [HECHO ca401505 y 049251df] ADMIN-SEC-03 Plots `reassignViticulturist` acepta cualquier user id (incluido admin); Sigpac `deleteSigpac` sin comprobar parcelas asociadas. Ambos confirmados con rojo.
- ADMIN-SEC-04 Exportaciones de PII sin auditoría ni límite (Dashboard, Plots, Support, Subscriptions, Users).
- ADMIN-BUG-05 [ABIERTO, decisión] Settings: `saveBeta` exige fecha posterior a hoy y el valor por defecto guardado (2026-06-30) ya pasó. Confirmado en navegador; cambiar la regla es de negocio.
- ADMIN-PERF-02 Organizations carga todos los usuarios candidatos en cada render; Plots/Sigpac/Subscriptions con varios COUNT por render; Health `information_schema` sin throttle.
- [HECHO parcial 4f93cc0e] ADMIN-SEC-05 Scheduler `runNow`: ahora audita y no cachea `last_run` si falla (excepción o código ≠ 0). Pendiente: ejecución dentro de la petición HTTP (infraestructura compartida).
- [HECHO parcial] ADMIN-TEST-01 Cubiertos ya FailedJobs, Plots, Scheduler, Settings, Sigpac y Support. Pendientes: ver `test-coverage.md`.

P3/P4 (propuesta, requiere decisión)
- Leads: `abort_if` 403 en vez de toast (inconsistente con el resto).
- API Admin: `AnnouncementController::update` y `SettingsController::update` sin auditoría completa.
- Subscriptions `cancel` no cancela en PayPal (deducido; es regla de negocio).
- Producto: onboarding, auditoría centralizada con filtros, alertas de calidad de datos, panel de salud con histórico (ver product-ideas por hacer).

Nuevos candidatos (iteración 2)
- [HECHO b388bdc5] ADMIN-SEC-06 La desactivación web no revocaba tokens Sanctum (la API sí). Confirmado por ejecución, incluida la reactivación que resucitaba el token. Pendiente de autorización: `/livewire/update` no pasa por `check.can_login` (ver `security-decisions.md`).
- ADMIN-SEC-07 [ABIERTO, decisión] Política de desactivar a otro admin distinta en web (bloquea) y API (permite). Recomendación A + invariante "último admin activo" en `security-decisions.md`.
- [HECHO ab7b491e] ADMIN-BUG-06 Reintento de jobs ignoraba `failed_jobs.connection`: ahora solo reencola conexiones `database` compatibles (tabla y conexión de BD configuradas) y deja el resto intacto. Reencolar a redis u otros drivers desde Admin queda como propuesta: no puede ser atómico con la BD.
- [HECHO ab7b491e] ADMIN-BUG-07 Auditoría de jobs fallidos con ids acotados (100), recuento exacto, por cola y por clase, sin payload; `deleteJob` y `deleteAll` auditados; `deleteAll` ya no usa `truncate`.
- ADMIN-PERF-03 Dashboard: heatmap, geo, parcelas huérfanas y conteos siguen por render; evaluar caché por contexto con invalidación.
- ADMIN-UX-01 Soporte: lectura-solo falla en silencio en algunas acciones; añadir contadores por estado en filtros y asignación masiva.
- [HECHO parcial] ADMIN-TEST-02 Hechos Plots, Sigpac, Settings, Scheduler. Pendientes por prioridad: Notifications (alta), API Admin (alta), SecurityLog, Announcements, Health, CannedResponses.

Nuevos candidatos (iteración 3)
- ADMIN-SET-01 [ABIERTO, decisión, ALTA] Los ajustes `registration_open`, `maintenance_mode`, `password_min_length`, `require_strong_password`, `module_silicie` y `module_pac` no los lee ningún código; la pantalla promete efectos que no existen. Ver `security-decisions.md`.
- [HECHO aba600fb] ADMIN-UX-02 Dashboard no mostraba los productores en "Usuarios por Rol".
- [HECHO ff500425] ADMIN-UX-03 Acciones con solo icono sin nombre accesible en la lista de usuarios. Propuesta compartida pendiente en `components.md`.
- [HECHO 8c40b6a2] ADMIN-UX-04 Botón "Vaciar cola" con efecto distinto al que anuncia.
- ADMIN-UX-05 Usuarios: columna de acciones recortada a 1440 px y filtros que ocupan la primera pantalla en móvil.
- ADMIN-COMP-01 Migrar 6 tablas crudas a `x-agro.data-table` y filtros crudos a `x-agro.filter-select`; una unidad por vista con captura antes y después.
- ADMIN-COMP-02 [requiere autorización] Nombre accesible por defecto en `x-agro.action-button` (91 vistas, todos los roles).
- ADMIN-SEC-08 [requiere autorización] Registrar `check.can_login` como middleware persistente de Livewire.
- ADMIN-FACT-01 Dependencias de Admin respecto a la futura facturación: solo documentadas en `integration.md`; sin cambios.

## Pendiente tras la cuarta iteración
- No iniciadas en esta iteración: ADMIN-COMP-01 (seis tablas HTML crudas), ADMIN-COMP-02 (`x-agro.action-button`, ~91 consumidores, commit propio), ADMIN-UX-05 (columna de acciones a 1440 px, filtros y búsqueda global a 390 px), ADMIN-UX-AUDIT-02 (revisión visual con Playwright), ADMIN-TEST-03 (Notificaciones, API Admin, SecurityLog, Anuncios, Health, CannedResponses) y la revisión independiente de ADMIN-BUG-03 (Soporte).
- Scheduler: la ejecución asíncrona de comandos de admin sigue solo documentada (sin cambios).
- ADMIN-SESSION-01: decisión A/B/C/D en `session-analysis.md`; faltan datos de despliegue (driver y vida de sesión reales).
- Política de contraseñas: contraseña de firma digital (`WithSettingsSignature`), textos estáticos «Mínimo 8 caracteres», asimetría web/API, `beta_end_date` de la API Admin sin alinear.
- Mantenimiento y módulos: solo propuestas.
- Registro: la rama Apple no tiene test de ejecución (requiere JWT firmado); la API `/register` no activa fantasmas.
- Rutas con solo `auth` sin `check.can_login` (cambio de contraseña obligatorio, verificación de email, `stop-impersonate`) no están cubiertas por SEC-08.
- Read-only admins cuentan como admins activos; `Duplicates::merge` no usa transacción (preexistente).

## Pendiente tras la cuarta iteración, segunda parte
- Soporte: sin transacción/bloqueo entre admins; transiciones de estado sin restringir (decisión de producto); `addComment` sin auditoría; lógica de estado duplicada entre modelo y componente; `selectTicket`/`deleteTicket` con id inexistente lanzan 404; `exportCsv` sin chunking; API `SupportTicketController` sin revisar.
- Anuncios: la actualización (web y API) no deja registro de auditoría.
- Cuatro `empty-:message` con errata fuera de Admin; títulos «Ver» genéricos; derivar `aria-label` de `title`.
- Duplicates::merge sin transacción; admins de solo lectura cuentan como activos.
- Sin hacer por el brief: sesiones (A–D), mantenimiento, módulos PAC/SILICIE, scheduler asíncrono.

## Hallazgos de la revisión independiente final (sin bloqueantes)
- API beta nula → 422 es un cambio de contrato (la web nunca permitió vaciarla): sin consumidor móvil revisado ni decisión del propietario; avisar al equipo móvil.
- Traducciones: claves nuevas («Mínimo :min caracteres», «Mayúsculas y minúsculas», «Al menos un símbolo», «Más acciones de :name», mensaje `password.min` dinámico) y nombres por defecto de `action-button` sin entrada en los JSON de en/ca/eu/gl según la revisión; degradan a español. Verificar y añadir.
- Política: la API exige 10 caracteres con mayúsculas/minúsculas/números siempre; los textos web anuncian solo el mínimo. Textos fijos restantes: `WithSettingsSignature`, `producer/settings` y `viticulturist/settings` (afirma reglas falsas fuera de modo estricto), ClaimAccount, Supervisor\Settings. Sin test de vistas ChangePasswordRequired/ForcePasswordReset/ResetPassword para el texto.
- `tabs`: `overflow-y` pasa a auto; el anillo de foco puede recortarse. Placeholder de contraseña estricta truncado en el input.
- Usuarios: faltan tests de que `wire:confirm` siga en los `flux:menu.item`; los filtros ya no se ven de un vistazo.
- Log de seguridad API: `whereDate` no usa índice; preferir rango `>= d` / `< d+1`.
- Soporte: pulsar el mismo estado no da feedback.
Limitación de la revisión: no ejecutó tests ni abrió vistas; revisó por muestra los consumidores de `data-table` fuera de Admin.

## Backlog tras ADMIN-INTEGRATION-PREP-01
| Área | Pendiente |
|---|---|
| Seguridad / integridad | **P1** fusión destructiva y no atómica; borrado sin guardia de facturación (C2) |
| Seguridad | política de sesiones (A-D); solo lectura cuenta como admin activo |
| Experiencia de usuario | **P1** menú móvil roto en carga completa (todos los roles); transiciones de estado en Soporte |
| Accesibilidad | paginación sin nombre; contraste; `empty-:message` fuera de Admin |
| Configuración | `validation.*` sin traducir por `resources/lang` (**P1**); mantenimiento; PAC; SILICIE |
| Integraciones | móvil: mostrar el `message` del 422; `PasswordValidator` fijo; reencolado con otros drivers |
| Infraestructura | scheduler asíncrono |
| Rendimiento | ADMIN-PERF-02 y 03 (medir antes) |
| Funcionalidad / política | firma digital; asimetría de contraseñas web/API |
| Pruebas | causa de LoginTest; 4 fallos preexistentes de autenticación |
| Deuda | `Users/Index` 670 líneas, `Show` 514 |

### Propuesta de quinta iteración (tras integrar)
1. Desactivar la fusión y guardar el borrado (exige decisión antes de integrar).
2. Menú móvil.
3. `validation.*` en los cinco idiomas.
4. Sesiones B y después A o C, con datos de despliegue.
5. Móvil: errores de la API Admin.
6. Mantenimiento y módulos, solo con decisión de negocio.

## Estado tras ADMIN-EVOLUTION-05-A
Cerrado: fusión deshabilitada, borrado administrativo protegido, menú móvil y `validation.*`.

| Prioridad | Pendiente |
|---|---|
| P1 | borrado de cuenta por el propio usuario vía API (decisión) |
| P1 | llevar las pantallas de borrado de viticultores de Bodega y Viticultor a `AccountDeletionService` |
| P2 | rehacer la fusión (decisión funcional; propuesta en el informe 05-A) |
| P2 | sesiones; errores de la API Admin en el móvil |
| P3 | organización huérfana al borrar una cuenta vacía; autoría anulada en auditorías |

## Estado tras ADMIN-EVOLUTION-05-B (propuesta; sin cambios de código)

| Clase | Pendiente |
|---|---|
| Bloqueante de integración | Unir los cinco JSON; añadir y pasar la prueba de `document_series`; suite combinada |
| Bloqueante de despliegue | **Urgente:** apropiación de cuentas desde el registro público con correo o DNI (reproducido); `DELETE /api/v1/account` destruye documentación (reproducido); reactivación de cuentas desactivadas por una bodega vinculada (reproducido); página `/eliminacion-cuenta` que promete borrar facturas; atender las solicitudes de supresión |
| Decisión funcional | contrato 409; arreglo de la reactivación y si admite migración; borrado desde la pantalla Personal; retirar o no `Viticulturists\Index::delete`; si un ticket de soporte debe bloquear el borrado |
| Decisión jurídica | `account-privacy-legal-questions.md` |
| Mejora posterior | textos de la app; formulario de solicitudes; historial de relaciones; inventario de archivos; `RESTRICT` en claves económicas; fusión; sesiones; mantenimiento; PAC; SILICIE; scheduler; otros drivers de trabajos fallidos |

## Tras ADMIN-SECURITY-CLOSURE-01

Bloquea el despliegue: ejecutar y revisar `accounts:classify-pending-activation` junto con la migración; revisión jurídica de `/eliminacion-cuenta` y de la política de privacidad.

Decisiones pendientes: edición por la bodega del teléfono de una cuenta activa; vinculación de Google o Apple a cuentas con correo sin verificar; la cola de aprobaciones permite reactivar cuentas desactivadas verificadas sin avisar; responsable de las solicitudes de supresión.

Más tarde: idioma del usuario en la API; texto del diálogo de borrado en la app; mensaje de registro específico para quien fue dado de alta.
