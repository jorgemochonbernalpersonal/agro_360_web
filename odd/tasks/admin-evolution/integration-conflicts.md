# Matriz de conflictos Admin ↔ staging

Comparación: base `be688f59`, Admin `801403b6`, staging `714e2135` (2026-12-19, tras 05-A). Repetir antes de integrar. Método: `git diff` por rama y `git merge-tree --write-tree` con los objetos en un directorio temporal (no escribe en el repositorio).

Resultado textual: **5 conflictos, todos en los catálogos JSON**; ningún otro fichero está modificado en ambas ramas. Staging no usa `AppSetting`, `SecurityLogger`, `PasswordPolicy` ni `CheckCanLogin` en sus líneas nuevas.

| Id | Responsabilidad | Admin | Staging | Tipo | Severidad | Resolución propuesta | Pruebas | ¿Decisión? |
|---|---|---|---|---|---|---|---|---|
| C1 | `resources/lang/{es,en,ca,eu,gl}.json` | claves nuevas y 4 `validation.*` retiradas | +3 claves | Textual | Media (seguro que ocurre) | Unir las dos tandas, sin `validation.*`, y ordenar por bytes | `AdminTranslationsTest`, `ValidationTranslationsTest`, `TranslationCoverageTest` | No |
| C2 | Fusionar y borrar usuarios ↔ integridad y numeración | fusión deshabilitada; borrado administrativo por `AccountDeletionService` | `document_series` con clave foránea a `users` | Semántico / Persistencia | Media (quedan las vías no administrativas) | La política protege `document_series` al integrar; probarlo | `AccountRetentionTest` más un caso con `document_series` | Sí: borrado por el propio usuario |
| C3 | `check.can_login` en Livewire | persistente para todos | componentes de factura modificados | Semántico (autorización) | Baja | Mantener. Comprobar por HTTP real: `Livewire::test` no ejecuta el middleware persistente | Emitir desde navegador con cuenta activa y desactivada | No |
| C4 | Dashboard Admin lee `invoices` | consultas agregadas | cambia estados y emisión, no columnas | Semántico | Baja | Nada | `DashboardMetricsTest` | No |
| C5 | Migración `document_series` | ninguna migración | una | Persistencia / Configuración | Baja para Admin | La BD de integración debe migrar | suite combinada | No aplicar sobre datos reales sin autorización |
| C6 | `config/billing.php` (`BILLING_ENGINE_FLOWS` vacío) | — | nuevo | Configuración | Ninguna | Mantener el motor apagado | — | No |
| C7 | API Admin frente al móvil | 422 al desactivar otro admin | — | Compatibilidad API | Media | Que el móvil muestre `message`; avisar antes de desplegar | prueba manual móvil | Sí (equipo móvil) |
| C8 | `x-agro.*` en pantallas de facturación | nombre accesible por defecto, `tabs`, `data-table`, `filter-*` | sin cambios en componentes | Interfaz | Baja | Nada | `tests/Feature/Components`, `View` | No |
| C9 | Autenticación y contraseñas | cambiadas | sin cambios | Sin conflicto | — | — | `tests/Feature/Auth`, `AuthApiTest` | No |
| C10 | Dependencias (`composer`, `package`) | sin cambios | sin cambios | Sin conflicto | — | — | — | No |

## C2 tras 05-A

La fusión no escribe nada. Las operaciones administrativas y las limpiezas pasan por la política de conservación (ver `iteration-05a-report.md`, apartados 4 y 5). Siguen fuera: `DELETE /api/v1/account` y las dos pantallas de borrado de viticultores de Bodega y Viticultor.

| C11 | Cambio |
|---|---|
| `public/build` | Admin sustituye CSS, JS de la aplicación y manifiesto. `staging` no los toca. Si cambia plantillas o JS, recompilar en la rama integrada |
| `resources/lang/*/validation.php` | movidos desde `lang/`; `staging` no los ha modificado |
