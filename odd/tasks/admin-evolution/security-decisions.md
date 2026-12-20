# Decisiones de seguridad pendientes de autorización

Estado a 2026-12-18, iteración 3. Todo lo de esta página se comprobó con datos sintéticos en la BD aislada. "Observado" = ejecutado; "Leído" = solo código.

## ADMIN-SEC-06 — Cuentas desactivadas, sesiones y tokens

Diferencia clave: una credencial puede **existir** sin ser **aceptada**.

| Mecanismo | ¿Sigue existiendo? | ¿La app la acepta tras desactivar? | Evidencia |
|---|---|---|---|
| Token Sanctum, tras desactivar por API | No: se borra | No | `AccountDeactivationTest` |
| Token Sanctum, tras desactivar por web (antes) | Sí | No: `CheckCanLogin` responde 403 y lo borra, pero **solo cuando se presenta** | Observado |
| Token Sanctum, desactivar y reactivar por web antes de usarlo (antes) | Sí | **Sí, volvía a valer (200)** | Observado |
| Sesión web, petición de página | Sí (fila de sesión) | No: `CheckCanLogin` cierra sesión y redirige (302) | Observado |
| Sesión web, petición `/livewire/update` con la página ya abierta | Sí | **Sí: responde 200 y devuelve el estado del componente** | Observado |

### Corregido dentro de Admin (commit `b388bdc5`)
Desactivar por web (lista, detalle y masivo) revoca los tokens en la misma transacción, como ya hacía la API. La auditoría registra `tokens_revoked`. La API pasa a ser transaccional y a auditar lo mismo. Reactivar ya no resucita un token antiguo.

### Pendiente de autorización (infraestructura compartida)
1. **`/livewire/update` no pasa por `check.can_login`.** Una cuenta desactivada con una pestaña abierta sigue ejecutando acciones Livewire hasta que caduque la sesión. Lo limitan las comprobaciones propias de cada componente, pero no existe el control de cuenta. Arreglo propuesto: registrar `check.can_login` como middleware persistente de Livewire (`Livewire::addPersistentMiddleware`) en un proveedor de servicios. Afecta a **todos los roles**, por eso no se toca sin autorización. Riesgo: bajo; el middleware ya existe y se aplica a las páginas.
2. **Invalidar las sesiones web al desactivar.** `.env.example` usa `SESSION_DRIVER=database`, así que Admin podría borrar las filas de `sessions` del usuario. No se hizo: depende del driver real de producción, que no se debe presuponer, y con `array`/`file` no funciona. Con la propuesta 1 deja de ser necesaria para cerrar el hueco.

## ADMIN-SEC-07 — Política de desactivar a otro administrador

No se ha decidido ni implementado nada. Hechos:

| Interfaz | Desactivar a otro admin | Desactivarse a sí mismo | Editar a otro admin | Referencia |
|---|---|---|---|---|
| Web, individual | Bloqueado | Bloqueado | — | `WithUserAdminActions::canToggleActive` |
| Web, masivo | Los admins se excluyen de la consulta | Igual | — | `applyBulkUpdate` |
| API `POST admin/users/{id}/deactivate` | **Permitido** | Bloqueado (422) | Bloqueado (403) en `update` | `Api/Admin/UserController` |

Consecuencias:
- Un administrador autenticado por API puede dejar sin acceso a otro. No hay guardia de "último administrador activo".
- **Carrera:** dos administradores que se desactiven mutuamente a la vez pasan ambos la comprobación "no a sí mismo" y la plataforma queda sin administradores activos.
- Ningún documento del repositorio fija una política. La web es más restrictiva que la API sin que conste el motivo.
- Eliminar admins: la web lo bloquea (`canDeleteUser`); la API no se ha verificado.

Alternativas:
- **A. Igualar la API a la web.** Nadie desactiva a otro admin desde ninguna interfaz; el ciclo de vida de los admins va por una vía distinta (consola o procedimiento operativo). Es lo más seguro y lo más simple, pero obliga a esa vía.
- **B. Permitirlo en ambas con salvaguardas.** Exige motivo, auditoría reforzada, bloqueo de la fila y un invariante transaccional "debe quedar al menos un admin activo, no solo lectura".
- **C. Dejarlo como está.** No recomendado: la carrera es real y la incoherencia confunde.

**Recomendación: A, más el invariante de B ("nunca el último admin activo") como red de seguridad común, con `lockForUpdate`.** Motivo: elimina la carrera, es coherente con lo que ya hace la web y no añade privilegios nuevos. **Decisión funcional pendiente del propietario.**

## ADMIN-SET-01 — Ajustes que no se aplican (hallazgo nuevo, importante)

`registration_open`, `maintenance_mode`, `password_min_length`, `require_strong_password`, `module_silicie` y `module_pac` se guardan en `app_settings`, pero **ningún código los lee** (búsqueda en `app`, `routes`, `resources`, `bootstrap`, `config`). Solo `beta_end_date` se consume (en la lista de usuarios).

La pantalla promete lo contrario:
- "Modo mantenimiento: muestra una página de mantenimiento a todos los usuarios no admin".
- "Política de contraseñas: se aplica al registrarse, al crear usuarios desde admin y al cambiar contraseña".
- "Los cambios se aplican en el próximo login del usuario" (módulos).

Efecto: un administrador puede creer que cerró el registro o activó el mantenimiento sin que ocurra nada. La auditoría registra el cambio igualmente, lo que da una falsa sensación de control.

Opciones (requieren decisión, son reglas de negocio y middleware compartido):
- **Implementar** cada ajuste donde corresponda (registro, middleware de mantenimiento, validación de contraseñas, comprobación de módulos). Es trabajo transversal a todos los roles.
- **Retirar o marcar** en la interfaz los ajustes no operativos ("no activo todavía"), sin tocar otros roles. Es lo mínimo honesto y puede hacerse dentro de Admin si se autoriza.

No se han fijado en tests como contrato que "no hacen nada".

## Otros puntos abiertos

- **ADMIN-SEC-04 exportaciones de datos personales** sin auditoría ni límite: sin tocar.
- **Scheduler**: `runNow` ejecuta el comando dentro de la petición HTTP. Los de larga duración pueden agotar el tiempo. Ahora se audita y un código de salida distinto de 0 cuenta como fallo. La ejecución en cola es un cambio de infraestructura compartida.
- **Settings, fecha beta**: el valor por defecto guardado (2026-06-30) ya pasó y la validación `after:today` impide guardar el formulario sin cambiar la fecha. Es una trampa de usabilidad; cambiar la regla es decisión de negocio.
- **`x-agro.action-button` sin nombre accesible por defecto** (91 vistas de todos los roles). Ver `components.md`.

## Revisión de seguridad consolidada (cuarta iteración, segunda parte)
Revisión independiente de solo lectura: 0 bloqueantes. Demostrado por test: guardia de desactivación, protección de admins, borrado, SEC-08, `registration_open`, política de contraseñas, auditoría de exportaciones. Por lectura: `X-Livewire` falsificable (solo cambia 403 JSON por redirección); un admin suplantando una cuenta desactivada pasa `CheckCanLogin` (comportamiento previo).
Decisión aceptada: `bulkUpdate` y `Duplicates::merge` usan comprobación equivalente por conjuntos en vez de `UserDeactivationGuard` (cubierta por `AdminDeactivationPolicyTest::test_bulk_deactivation_skips_admins`).
Corregido: fecha beta de la API alineada con la web (`AppSetting::betaEndDateRules`); `addNote` de la API ahora exige no ser solo lectura.
Registro vía Apple: no se puede probar `registration_open` sin un JWT firmado por Apple; fabricarlo exigiría infraestructura compartida o debilitar la validación. Se documenta como limitación; la rama web/API email sí está cubierta.
No implementado por brief: invalidación global de sesiones, mantenimiento, desactivación efectiva de PAC/SILICIE, scheduler asíncrono.

## Estado actualizado el 19/12/2026
- La limitación de Apple queda cubierta con claves de prueba y JWKS simulado, sin cambiar la validación.
- Nuevo punto abierto de alta severidad: la fusión de cuentas es destructiva y el borrado no protege la facturación (`integration-conflicts.md`, C2). Requiere decisión.

## ADMIN-SECURITY-CLOSURE-01

- El correo y el DNI identifican, no autentican: el registro no activa cuentas. Ver `account-activation-contract.md`.
- `deactivated_at` y `activation_pending_at` separan desactivada de pendiente; las cuentas históricas quedan restringidas hasta revisión. Ver `account-state-migration-plan.md`.
- Solo una ficha pendiente puede ser editada, invitada o eliminada por una cuenta vinculada.
- La eliminación propia usa la política común. Ver `account-self-deletion-contract.md`.
- Las organizaciones con vínculos no se eliminan.
