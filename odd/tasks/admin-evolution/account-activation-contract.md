# Contrato de identidad y activación de cuentas

## Estados

| Estado | Condición | Puede entrar | Puede activarse por sí misma |
|---|---|---|---|
| Activa | `can_login = true` | Sí | — |
| Pendiente de activación | `can_login = false`, `activation_pending_at` con fecha, `deactivated_at` vacío | No | Sí, con prueba de su correo |
| Desactivada (acceso revocado) | `can_login = false`, `deactivated_at` con fecha | No | No; solo un administrador |
| Histórica sin clasificar | `can_login = false`, ambas vacías | No | No, hasta revisión |

La verificación del correo es independiente (`email_verified_at`). Una cuenta activa puede estar pendiente de verificación. «Desactivada» y «acceso revocado» son el mismo estado.

## Dónde vive la regla

`app/Models/Traits/HasAccountAccess.php`: `awaitsActivation()`, el ámbito `claimableWith($token)`, `deactivate()` y un guardado que mantiene las marcas. Crear sin acceso marca «pendiente»; pasar de activa a sin acceso marca «desactivada»; cambiar el correo de una cuenta sin acceso anula invitación y verificación. Las actualizaciones masivas que no pasan por el modelo usan `deactivationAttributes()` / `activationAttributes()`.

## Qué acredita la identidad

| Vía | Prueba | Cuenta pendiente | Desactivada o sin clasificar |
|---|---|---|---|
| Registro web y API | Ninguna sobre una cuenta existente | No activa | No activa |
| Enlace de invitación (web y `claim-account`) | Token enviado al correo | Activa | Rechazado |
| Google web | Correo verificado por Google | Activa | Rechazado |
| Google y Apple API | Token del proveedor | Rechazado (403, como antes) | Rechazado |
| Recuperar contraseña | Correo | Cambia la contraseña, no el acceso | Igual |
| Verificar correo | Enlace firmado | No concede acceso | No concede acceso |
| Administrador (activar o aprobar) | Autoridad administrativa | Activa | Activa y borra la marca |

El correo y el DNI identifican; no autentican. El registro público ya no activa ni fusiona cuentas.

## Usuarios vinculados

- Bodega, denominación y productor solo cambian nombre o correo, invitan o eliminan una cuenta **pendiente de activación**.
- Desvincular sigue siendo posible y no borra la cuenta.
- Eliminar un usuario vinculado pasa por el servicio de conservación.

## Límites conocidos

- Quien posee un token de invitación puede indicar otro correo al activar; queda sin verificar (comportamiento anterior).
- Una bodega puede corregir el correo de una ficha pendiente que ella creó y después invitarla: la ficha nunca tuvo titular con acceso.
- La bodega sigue pudiendo editar el teléfono y las notas de una cuenta activa vinculada como propia (`Winery/Viticulturists/Edit`): decisión pendiente.
- Una cuenta registrada con el correo de otra persona y sin verificar no se ha revisado en esta unidad.
