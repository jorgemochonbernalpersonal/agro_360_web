# Unidades completadas

- ADMIN-BUG-01 `ff103814`: GlobalSearch consultaba `support_tickets.subject` y `plots.municipality/province` (no existen); la búsqueda fallaba con cualquier término. Test `GlobalSearchTest` (4). Rojo observado: 3/3 errores SQL.
- ADMIN-SEC-01 `c678fca9`: autodesactivación bloqueada (`canToggleActive` en `WithUserAdminActions`, usado por Users Index y Show); fecha beta validada (antes excepción Carbon); los 4 bulk de usuarios unificados en `applyBulkUpdate` con evento `users_bulk_*` en SecurityLogger. `UserManagementHardeningTest` (7). Rojo observado: 6 de 7. Revisor independiente: sin bloqueantes.
- ADMIN-BUG-02 `6403eb86`: Organizaciones registraba solo el slug en `organization_updated` si cambiaba el nombre; `parent_id` ahora debe ser una DO y no la propia; `province_id` validado. Catálogos: pestaña inválida cae a la primera y valores no string se ignoran. Tests: `OrganizationsManagementTest` (5), `CatalogsManagementTest` (2). Rojo observado: 4/5 y 1/2.

Comprobaciones: Pint y PHPStan (sin errores) sobre lo tocado; regresión `UserManagementTest` 11, `ReadOnlyAdminSharedWritesTest` 8. No se ejecutó la suite completa.
