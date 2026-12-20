# Matriz de conflictos Admin ↔ staging

Comparación: base `be688f59`, Admin `79d6e33a`, staging `e1a901eb` (2026-12-19, tras 05-B; staging solo añade documentación desde `714e2135`). Repetir antes de integrar. Método: `git diff` por rama y `git merge-tree --write-tree` (no modifica ramas, índice ni árbol de trabajo; sí puede dejar objetos sueltos).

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

## Tras 05-B

Migraciones: Admin no añade ninguna; `staging` añade `create_document_series`. `config`, `bootstrap` y `routes` sin cambios en ninguna de las dos ramas. Modelos y servicios nuevos o modificados en `staging` (facturación, existencias) no se tocan en Admin. Los conflictos textuales siguen siendo solo los cinco JSON.

| Id | Semántico | Verificación al integrar |
|---|---|---|
| C12 | `document_series.user_id` es `cascadeOnDelete`; la política la lista como económica pero la tabla no existe en la rama Admin | Cuenta sin facturas con una fila en `document_series`: `blockReason` devuelve motivo económico, el borrado administrativo no la elimina y la fila sigue; repetirlo quitando la tabla de `ECONOMIC_TABLES` para ver que el test falla |
| C13 | Cualquier tabla nueva de BILLING que referencie `users` | Revisar su regla de borrado y si debe estar en `ECONOMIC_TABLES` |
| C14 | Snapshots futuros frente a borrado de cuenta | El snapshot no sustituye a la conservación (política §7) |

## Tras ADMIN-SECURITY-CLOSURE-01

HEAD observados: `staging` `2335678d`; Admin, código y pruebas en `3e842281`; base común `be688f59`. Los únicos archivos modificados por ambas ramas son los cinco de traducciones.

| Id | Dependencia | Qué comprobar al integrar |
|---|---|---|
| C15 | Columnas nuevas en `users` | Ninguna consulta o migración de BILLING escribe `can_login` sin pasar por el modelo |
| C16 | Cuentas sintéticas de BILLING con `can_login = false` | Ahora nacen pendientes de activación; `update(['can_login' => false])` las marca desactivadas |
| C17 | Migraciones | `2026_12_19_000001` es posterior a `document_series`; no comparten tabla |
| C12 | `document_series` | Sigue pendiente: la prueba solo es posible con las dos ramas juntas |
