# Plan de pruebas de la rama integrada (no ejecutado)

## Recursos

Worktree y contenedor MariaDB propios (puerto distinto de 3308, 3318 y 3391), `vendor` propio, `.env.testing` propio, datos sintéticos. Nunca dos ejecuciones sobre la misma BD, sin `--parallel`, en primer plano y conservando el código de salida. Cada proceso PHPUnit gasta aquí 50–90 s en arrancar: agrupar por carpetas y dar tiempos límite de al menos 10 minutos.

## Obligatorias, en este orden

1. `git status`, `git diff --check`, JSON de los cinco catálogos válido y con todas las claves de ambas ramas.
2. Migraciones desde cero en la BD de integración; `migrate:status` sin pendientes.
3. `tests/Feature/Admin` y `ValidationTranslationsTest`; añadir el caso C12 de `integration-conflicts.md` sobre `document_series`.
4. `tests/Feature/Auth`, `Api/AuthApiTest`, `CheckRoleMiddlewareTest`, `NavigationMenuTest`, `Api/ApiRoleMiddlewareTest`.
5. `tests/Feature/Components`, `tests/Feature/View`, `Unit/i18n`, `SupportTicketTest`.
6. Facturación: motor económico, adaptador, numeración, emisión, rectificativas y los tests de facturas por rol, con las órdenes que BILLING documente en sus informes `odd/tasks/agro-billing-*`.
7. Concurrencia (`tests/Concurrency/phpunit.xml`), en un segundo contenedor propio cuya BD termine en `_concurrency` (si no, los tests se saltan) y sin nada más corriendo sobre él. Exigir **0 saltados** y anotar nombre y puerto.
8. Inventario y cosechas.
9. Suite completa por bloques de carpetas, por ser un cambio de contratos compartidos.
10. PHPStan global con la configuración del proyecto; Pint `--test` sobre los ficheros cambiados.
11. Navegador: entrar con cada rol; emitir una factura como Viticultor, Productor y Bodega; repetir una acción con la cuenta desactivada (C3).

Criterio: cero fallos nuevos respecto a una ejecución de referencia de `staging` sin Admin. Fallos conocidos de la base: `ClaimAccountTest::test_activate_sets_email_verified_at` y 3 `verify_email` de `AuthApiTest`.

## Complementarias

- Compatibilidad histórica: facturas anteriores a `document_series` conservan número e importes.
- C2: `AccountRetentionTest` sobre la base integrada.
- Menú móvil a 390 y 820 px con los cuatro roles, al cargar y tras navegar.
- Prueba manual del móvil: desactivar un admin, ajustes, registro cerrado.
- Visual a 390, 820 y 1440 px; teclado en Firefox y Safari.

## Añadidas por ADMIN-SECURITY-CLOSURE-01

- `tests/Feature/Accounts` y `tests/Feature/Auth` sobre la rama combinada.
- C12: cuenta sin facturas con una fila en `document_series`; `DELETE /api/v1/account` responde 409 y la fila sigue.
- Emisión con un emisor desactivado: conserva documentos y numeración.
- Ensayo de la migración sobre una copia anonimizada, con autorización aparte.
