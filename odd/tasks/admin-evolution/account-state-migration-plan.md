# Plan de migración de estados de cuenta

## Migración

`2026_12_19_000001_add_account_access_marks_to_users_table`: añade `deactivated_at` y `activation_pending_at`, ambas anulables. No rellena ni modifica filas. `down()` quita las dos columnas. Probada con datos sintéticos (ida y vuelta).

## Efecto al desplegar

Toda cuenta histórica con `can_login = false` queda **sin clasificar**: sigue restringida y **deja de poder activarse**, también con una invitación ya enviada. Es intencionado: hoy no se distingue a quien nunca activó de quien fue desactivado.

## Procedimiento de revisión

1. `php artisan accounts:classify-pending-activation` lista las candidatas y no cambia nada.
2. Una persona revisa la lista contra lo que sepa de soporte y de bajas.
3. `--apply` (opcionalmente con `--id=`) las marca como pendientes. Después se puede reenviar la invitación.

Una candidata es un viticultor sin acceso, creado por un tercero, sin rastro de haber entrado (ni inicio de sesión, correo verificado, activación, Google, Apple ni contraseña temporal) y sin eventos administrativos de activación o desactivación.

**Riesgo residual:** la ausencia de rastro no demuestra que nunca tuvo acceso (acciones masivas antiguas con el registro de seguridad purgado). Por eso no lo aplica la migración.

Fuera de ese criterio (denominaciones, bodegas, fichas sin relación): el administrador decide caso a caso. Activar la cuenta y que el titular recupere la contraseña por correo es la vía legítima.

## Orden de despliegue

Copia de seguridad, código y migración juntos (el código consulta las columnas), comando en modo lista, revisión y aplicación. Nada de esto se ha ejecutado sobre datos reales.

## Vuelta atrás

Revertir el código y después la migración restaura el comportamiento anterior, incluido el defecto. Perder las marcas borra qué cuentas se desactivaron desde el despliegue.
