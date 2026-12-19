# Contratos de los ajustes de Admin (ADMIN-SET-01)

Fuente: `Livewire\Admin\Settings\Index`, `Api\Admin\SettingsController`, `App\Models\AppSetting` (cache 300 s, `set` invalida la clave). Estado a 2026-12-18 tras los commits `d7a1ac22`, `072bc4e7`, `3fbaa571` y `0f71a1d0`.

| Clave | Propósito | Tipo | Defecto | Pantalla | Consumidores reales | Estado | Dependencias / riesgos | Tests | Comportamiento esperado |
|---|---|---|---|---|---|---|---|---|---|
| `registration_open` | cerrar altas públicas de cuentas nuevas | bool | `true` | Ajustes › Plataforma | `UserRegistrationService::isPublicRegistrationOpen()`: web `Auth\Register`, API `POST /register`, API Google/Apple, `GoogleAuthController::callback` | **Operativo** | no afecta a admin, invitaciones, fantasmas, DNI ni altas por bodega/supervisor; la API `/register` no activa fantasmas | `RegistrationOpenSettingTest` (8). Apple: implementado, sin test de ejecución (requiere JWT firmado) | cerrado: no se crean cuentas nuevas; los usuarios existentes entran |
| `maintenance_mode` | página de mantenimiento a no admins | bool | `false` | Ajustes › Plataforma | ninguno | **No operativo** (etiqueta en UI) | propuesta abajo | `SettingsManagementTest` (etiqueta y persistencia) | guardar no cambia el acceso |
| `support_email` | contacto de soporte | email | `info@agro365.es` | Ajustes › Plataforma | `Viticulturist\Support\CreateTicket:72` | **Parcialmente operativo** | otras vistas pueden tener el email fijo (no inventariado) | `SettingsManagementTest` | valida email y se audita |
| `beta_end_date` | fecha por defecto al conceder beta | fecha | `2026-06-30` (ya pasada) | Ajustes › Acceso Beta | `Admin\Users\Index` (alta de beta, individual y masiva) | **Operativo** | no cambia usuarios existentes; no se prorroga sola | `SettingsManagementTest` (+4), `UserManagementHardeningTest` (+2) | conservar fecha histórica permitido; cambiarla exige fecha futura; conceder beta con fecha pasada se rechaza; la UI muestra «Beta vencida/vigente» |
| `password_min_length` | longitud mínima | int | `8` | Ajustes › Política de contraseñas | `PasswordPolicy::minLength()` vía `Password::defaults()` (Register, Profile\Edit, ChangePasswordRequired, ForcePasswordReset, ResetPassword), ClaimAccount, Supervisor\Settings, Admin\Users\Index::createUser, API (`rule(10, true)`) | **Operativo** | suelo 8 (`PasswordPolicy::FLOOR`), techo 32; la API nunca baja de 10 y siempre exige mayúscula/minúscula/número | `PasswordPolicySettingTest` (12) | efectivo = `max(8, ajuste)`; nunca fuerza cambios ni toca contraseñas existentes |
| `require_strong_password` | robustez | bool | `false` | Ajustes › Política de contraseñas | igual que el anterior | **Operativo** | exige mayúscula, minúscula, número y símbolo | `PasswordPolicySettingTest` | idem |
| `module_silicie` | desactivar SILICIE | bool | `true` | Ajustes › Módulos | ninguno | **No operativo, pendiente de implementación** | propuesta abajo | `SettingsManagementTest` | guardar no desactiva nada |
| `module_pac` | desactivar PAC/Cuaderno | bool | `true` | Ajustes › Módulos | ninguno | **No operativo, pendiente de implementación** | propuesta abajo | idem | idem |

## Decisiones y límites
- Una sola regla de contraseñas: `App\Services\Security\PasswordPolicy`. Las reglas del formulario de Ajustes y de la API Admin comparten `minLengthSettingRule()`.
- Pendientes de la política de contraseñas (revisión independiente): contraseña de firma digital (`WithSettingsSignature`, `min:8` fijo), textos estáticos «Mínimo 8 caracteres» en vistas de registro, reset, cambio forzado y alta de usuario, y la asimetría web (≥8) frente a API (≥10 con mayúsculas y números). La caché de 300 s retrasa el cambio hasta 5 min en otros procesos.
- `beta_end_date` por API Admin (`SettingsController`) mantiene `after:today`: no se ha alineado con la web (pendiente).
- Las contraseñas generadas por el sistema no pasan por la política (no las elige una persona).

## Propuesta ADMIN-SET-MAINTENANCE-01 (no implementada)
1. Middleware global `CheckMaintenanceMode` que lee `AppSetting::getBool('maintenance_mode')`.
2. Excepciones obligatorias para no dejar la plataforma inaccesible: administradores autenticados, rutas `login`, `logout`, `password.*`, `/up`, webhooks de pago y la API Admin. Un admin siempre puede apagar el modo desde Ajustes.
3. Respuesta 503 con `Retry-After`; la API móvil recibe JSON 503, no HTML.
4. Recuperación sin interfaz: `php artisan settings:maintenance off` (comando nuevo) o borrar la fila `app_settings`. Hoy la caché de 300 s impediría apagarlo al instante, por lo que habría que invalidarla al guardar (ya lo hace `set`).
5. No activar nunca en producción sin ventana acordada. Decisión pendiente: ¿qué hace con sesiones de impersonación y con webhooks?
6. Alternativa: usar `php artisan down --secret` de Laravel (no requiere código ni BD).

## Propuesta ADMIN-SET-MODULES-01 (no implementada)
- `module_pac` y `module_silicie` deberían ser un gate único (`ModuleGate::enabled('pac')`) usado por rutas, menú y API del dominio PAC (cuaderno digital, BCAM, IPM, informes oficiales) y SILICIE (bodega).
- Preguntas abiertas: ¿qué ocurre con los datos ya registrados y los informes oficiales firmados? ¿Se oculta o se bloquea la escritura manteniendo la lectura? ¿Afecta a obligaciones legales de conservación?
- Dependencias: `routes/viticulturist.php`, `routes/winery.php`, menús, API móvil, alertas del dashboard (`DashboardAlertsService`), SIEX.
- Mientras tanto la UI los marca como pendientes de implementación.

## Estado actualizado el 19/12/2026
`registration_open` con Apple ya tiene tests de ejecución (`ed0450f0`). Con `require_strong_password` los mensajes están traducidos (`070bf65d`). Los textos de Productor y Viticultor sobre «Mínimo 8 caracteres» son de la firma digital y son correctos.
