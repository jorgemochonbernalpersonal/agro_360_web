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
