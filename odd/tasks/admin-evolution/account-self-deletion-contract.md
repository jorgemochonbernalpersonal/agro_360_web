# Contrato de eliminación de cuenta propia (`DELETE /api/v1/account`)

Aprobado por el propietario e implementado. Usa `AccountDeletionService` y `AccountRetentionPolicy`, los mismos que Admin y las limpiezas.

| Caso | Código | Cuerpo | Efecto |
|---|---|---|---|
| Contraseña incorrecta | 422 | errores de validación | Ninguno |
| Cuenta eliminable | 200 | `message` | Borra la cuenta y sus tokens en una transacción |
| Datos o vínculos que conservar | 409 | `message`, `code: account_retention`, `reason`, `support_email` | Ninguno |
| Administrador | 403 | `message`, `code: account_admin` | Ninguno |
| Fallo de base de datos | 500 | `message` | Ninguno |

`reason`: `economic`, `activity` o `relations`. El contacto es `config('app.legal_contact_email')`, por defecto `info@agro365.es`.

## Vínculos de organizaciones

Una cuenta que figura como bodega o denominación en `winery_viticulturist`, `supervisor_winery` o `supervisor_viticulturist` con otra cuenta no se elimina (también desde Admin). El viticultor vinculado sí puede eliminar su cuenta vacía: se quita su vínculo, no la organización.

## Compatibilidad móvil (deducida, no ejecutada)

Por lectura del cliente: trata 2xx como borrado y muestra `message` en los errores; el mensaje tiene menos de 300 caracteres, sin comillas y sin escapar acentos. La aplicación no se ha compilado ni ejecutado. Pendiente en el cliente: el diálogo que anuncia que se borrarán todos los datos.

La API no aplica hoy el idioma del usuario: el mensaje sale en el idioma por defecto.

## Solicitudes de supresión (propuesta, sin módulo)

| Paso | Propuesta |
|---|---|
| Recepción | Correo oficial de contacto |
| Responsable | El propietario, hasta que designe a otra persona |
| Registro | Hoja interna fuera del repositorio: fecha, cuenta, estado |
| Identidad | Respuesta desde el correo de la cuenta; si no es posible, decidir con el asesor |
| Evaluación | `blockReason` indica qué se conserva; el asesor fija qué se suprime |
| Resolución y aviso | Respuesta por el mismo canal, con lo suprimido, lo conservado y el motivo |
| Trazabilidad | Conservar la solicitud y la respuesta |

Sin anonimización automática ni cambios en datos históricos. Los plazos aplicables los fija el asesor.
