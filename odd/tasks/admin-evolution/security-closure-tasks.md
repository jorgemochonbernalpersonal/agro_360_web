# ADMIN-SECURITY-CLOSURE-01

Rama `improvement/admin-evolution`, base `8925b834`. Commits locales, sin push ni integración. Pruebas: `php artisan test` con la BD propia (puerto 3318).

## Specs
- S1. «Conocer un identificador personal no acredita la titularidad de una cuenta.» Ni correo ni DNI activan una cuenta.
- S2. «Una cuenta desactivada administrativamente no puede recuperar acceso mediante un registro ordinario.» Ni por Google, invitación o enlace.
- S3. Migración aditiva; «No clasificar automáticamente todas las cuentas con can_login=false como pendientes de activación.»
- S4. Una relación comercial no concede autoridad sobre identidad ni credenciales de otra persona.
- S5. Eliminación propia: 200 y revocación; 409 sin cambios; 422 contraseña; 403 administrador; fallo técnico atómico.
- S6. Las organizaciones con vínculos no se eliminan físicamente.
- S7. `/eliminacion-cuenta` describe solo lo que existe.
- S8. Regresiones, revisión independiente, Pint, PHPStan, `php -l`, `git diff --check`.

## Tasks
| ID | Specs | Ruta | Estado | Commit |
|---|---|---|---|---|
| T1 estados y migración | S2, S3 | inline | hecho | `03f6811f` |
| T2 activación | S1, S2 | inline | hecho | `7b4988cd` |
| T3 usuarios vinculados | S4 | inline | hecho | `0d4a5f0c` |
| T4 eliminación propia | S5, S6 | inline | hecho | `7b4988cd` |
| T5 página pública | S7 | inline | hecho | `5873b21a` |
| T6 revisión, pruebas y documentos | S8 | verificador independiente | hecho | `3e842281` y el commit de documentación |

## Log
- L1 (2026-12-19). Encargo «ADMIN-SECURITY-CLOSURE-01» del propietario: activación segura, separación de estados, usuarios vinculados, eliminación propia, información pública, regresiones y revisión independiente.
- L2. Coordinación avisada del defecto antes de tocar código.
- L3 (2026-12-20). T2 y T4 comparten commit porque ambos modifican `Api/AuthController`. Resultados en `security-closure-report.md`.
