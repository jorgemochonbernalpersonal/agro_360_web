# ADMIN-EVOLUTION — estado

- Rama `improvement/admin-evolution`, worktree `C:\Users\berna\Desktop\agro360-admin-worktree`, base `staging` `be688f59`. Sin push, sin integrar.
- Entorno aislado: contenedor `agro360_admin_mariadb_test` (127.0.0.1:3318, BD `agro365_test`, datos sintéticos), `.env.testing` propio (no versionado), `vendor` propio. Para parar: `docker stop agro360_admin_mariadb_test`.
- Reglas: un fichero de tests cada vez, sin `--parallel`, sin segundo plano persistente, LF en los ficheros (Pint `line_ending`; cuidado con escrituras desde Python en Windows).
- Fuera de alcance: facturación, cosecha, inventario, datos reales, migraciones, permisos, push.
- Línea base: `tests/Feature/Admin/UserManagementTest` 11/11 verde en el entorno aislado.
- Verificación independiente hecha para la unidad de usuarios (sin bloqueantes).
- Iteración 2: SEC-02, BUG-03, BUG-04 y PERF-01 commiteadas (ver completed.md). Contenedor de pruebas sigue en marcha.
