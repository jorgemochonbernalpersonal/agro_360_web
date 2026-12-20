# Integración futura con staging (no ejecutada)

Rama `improvement/admin-evolution`, base `be688f59`. No se ha hecho merge, rebase ni cherry-pick.

## Archivos tocados fuera de `app/Livewire/Admin`
- `app/Livewire/Concerns/WithSafeCsvExport.php` (nuevo, sin colisión posible salvo mismo nombre).
- `odd/tasks/admin-evolution/**` (documentación nueva).

## Archivos de Admin modificados (riesgo de conflicto si otra sesión los toca)
`Users/Index.php`, `Users/Show.php`, `Concerns/WithUserAdminActions.php` (**compartido Users Index/Show**), `Organizations/Index.php`, `Catalogs/Index.php`, `GlobalSearch.php`, `Support/Index.php`, `FailedJobs/Index.php`, `Dashboard.php`, `Plots/Index.php`, `Subscriptions/Index.php`, `Leads/Index.php`.

## Dependencias a vigilar en staging
- Facturación se migrará por otra sesión: `Dashboard::buildStats` consulta `invoices` (`total_amount`, `payment_status`, `status`, `invoice_date`); si se renombran columnas, el dashboard se rompe.
- Cualquier cambio en `plots.viticulturist_id`, `agricultural_activities` (FK a users) o `support_tickets` (enum de estados) afecta a las optimizaciones y validaciones.
- `GlobalSearch` depende de `support_tickets.title/description` y de las relaciones `municipality`/`province` de `Plot`.

## Regresiones a ejecutar tras integrar
Los 12 ficheros de `tests/Feature/Admin`, `CheckRoleMiddlewareTest`, `SupportTicketTest`, `NavigationMenuTest`, y Pint/PHPStan sobre `app/Livewire/Admin`.

## Cambios de comportamiento visibles
Usuarios: un admin no puede desactivar a otro admin ni a sí mismo en la web. Soporte: asignación solo a admins; estados validados. Exportaciones: valores que empiezan por `= + - @` salen con `'` delante. Trabajos fallidos: «reintentar todos» es todo-o-nada.

## Cuarta iteración: cambios transversales y de contrato

### Contrato de la API Admin (cambio de comportamiento)
| Endpoint | Antes | Ahora | Commit |
|---|---|---|---|
| `POST /api/v1/admin/users/{id}/deactivate` sobre **otro administrador** | 200 (lo desactivaba) | **422** con `No puedes desactivar a otro administrador.` | `03027b8b` |
| `POST .../deactivate` sobre uno mismo | 422 | 422 (sin cambio, ahora con la regla centralizada) | `03027b8b` |
| `PUT /api/v1/admin/users/{id}` con `role` distinto de `admin` sobre un administrador | 200 (degradaba) | **422** con `No puedes quitar el rol de administrador.` | `03027b8b` |
| `POST .../activate` y `.../approve` | sin guardia | sin cambio (son la vía de recuperación) | — |

Consumidores conocidos: el cliente móvil del Admin y cualquier script que llame a `/api/v1/admin/users/*`. No se ha comprobado el código del cliente móvil (no está en este repositorio ni se ha autorizado tocarlo). Riesgo de compatibilidad: un cliente que trate «2xx = hecho» y reciba 422 debe mostrar el mensaje `message` de la respuesta; un cliente que supusiera que podía degradar o desactivar admins dejará de poder hacerlo. Acción recomendada: avisar al equipo móvil antes de desplegar.

### Archivos compartidos tocados en esta iteración
- `app/Providers/AppServiceProvider.php` y `app/Http/Middleware/CheckCanLogin.php` (ADMIN-SEC-08, `16c88e2e`): `CheckCanLogin` pasa a ser middleware persistente de Livewire para **todos los roles**; cuesta una consulta de usuario por actualización Livewire. En `CheckCanLogin` las peticiones Livewire siguen la rama web (cierre de sesión y redirección) y `api/*` conserva su 403 JSON.
- `app/Livewire/Concerns/WithUserAdminActions.php`, `app/Services/Admin/UserDeactivationGuard.php`, `app/Http/Controllers/Api/Admin/UserController.php`: solo Admin.

### Regresiones a ejecutar tras integrar (añadidas)
`DeactivatedAccountLivewireTest`, `AdminDeactivationPolicyTest`, `AdminDeletionPolicyTest`, `CheckCanLoginWebTest`, `Auth/LoginTest`, `Auth/LogoutTest`, `Api/ApiRoleMiddlewareTest`, y un test Livewire de cada rol no admin para confirmar que el middleware persistente no los afecta.

### Archivos compartidos tocados en la segunda parte
- `x-agro.action-button` (277 usos), `x-agro.tabs` (38), `x-agro.data-table` (16; 11 fuera de Admin): ver `components.md`.
- `App\Models\AppSetting::betaEndDateRules` (aditivo) y `App\Services\Security\PasswordPolicy::requirements/hint` (aditivo); textos y mensajes `password.min` dinámicos en Register, ChangePasswordRequired, ForcePasswordReset, ResetPassword y Profile\Edit.
- `App\Models\CannedResponse` (tabla explícita `support_canned_responses`).
- Contrato API Admin: beta nula → 422; booleanos de ajustes guardados como `'1'/'0'`; `GET security-log?to=YYYY-MM-DD` incluye el día completo; `POST users/{id}/notes` → 403 para admin de solo lectura. Avisar al equipo móvil.

## Estado actualizado el 19/12/2026
La comparación real con `staging` está en `integration-conflicts.md`, la estrategia en `integration-strategy.md` y las pruebas en `integration-test-plan.md`; sustituyen a la lista de regresiones de este documento. El cliente móvil ya se revisó (`integration-prep-report.md`, §7).
