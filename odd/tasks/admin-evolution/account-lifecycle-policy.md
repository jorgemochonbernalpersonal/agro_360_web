# Política del ciclo de vida de las cuentas (ADMIN-EVOLUTION-05-B)

Estado: **propuesta, no implementada**. Base de código: `79d6e33a`. Nada de este documento autoriza cambios ni certifica cumplimiento legal.

Niveles de evidencia: **[E]** ejecutado con datos sintéticos en la BD aislada (puerto 3318); **[C]** leído en el código, no ejecutado; **[P]** propuesta.

Documentos relacionados: `account-retention-matrix.md`, `account-deletion-mobile-compatibility.md`, `account-privacy-legal-questions.md`, `iteration-05b-report.md`.

## 1. Operaciones distintas

| Operación | Qué hace | Destruye datos | Reversible |
|---|---|---|---|
| Desactivar | `can_login = false` y revocar tokens | No | Sí (pero ver §6) |
| Retirar acceso | Quitar un permiso concreto (cuaderno, habilidad) | No | Sí |
| Desvincular / fin de relación | Borrar la fila que une dos cuentas | Solo el vínculo; no queda fecha de fin | Volviendo a vincular |
| Revocar invitación | Vaciar `invitation_token` y sus fechas | No | Reenviando |
| Eliminar | Borrar la fila de `users` y, por cascada, lo suyo | Sí | Solo desde copia de seguridad |
| Anonimizar | Sustituir datos que identifican y conservar el resto | Sí, los identificativos | No |

Dirección aprobada: desactivar no es eliminar; eliminar el acceso no debe destruir documentación histórica; sin anonimización hasta revisión jurídica; fusión suspendida; una sola política para todos los roles.

## 2. Servicio actual y su alcance

`AccountRetentionPolicy` (decide) y `AccountDeletionService` (bloquea la fila y borra).

Garantías [C], probadas en 05-A para las vías administrativas:
- Lee las claves foráneas hacia `users` del esquema real; una tabla nueva con clave foránea y `CASCADE`/`RESTRICT` cuenta como conservable sin tocar el código.
- Distingue motivo económico y de actividad; incluye los contadores de `users` y de `invoicing_settings`.
- Comprueba y borra dentro de una transacción con `lockForUpdate`.

Limitaciones:
- **Sin clave foránea no ve nada** [E, consulta al esquema]: `personal_access_tokens`, `sessions`, `security_events`, `notifications`, `container_maintenances.performed_by`, `fertilization_plans.prepared_by`.
- Una columna nueva con `SET NULL` se considera desechable salvo que se añada a `KEPT_REFERENCES_NULLED_ON_DELETE` [C].
- No mira archivos en disco, ni datos de la cuenta copiados como texto en documentos de terceros [C].
- No revoca tokens ni sesiones al borrar [C].
- Un fallo técnico y un bloqueo devuelven lo mismo (un texto); la API necesita distinguirlos [C].
- No protege frente a un borrado que no pase por el servicio. Es una regla de aplicación, no de base de datos.
- El bloqueo simultáneo con otra escritura no se ha probado con dos procesos.
- Un ticket de soporte basta para impedir el borrado (`support_tickets.user_id` cuenta como actividad) [C]. Revisable.

## 3. Quién debe usar el mismo servicio

| Vía | Hoy | Propuesta [P] |
|---|---|---|
| Admin (lista, ficha, aprobaciones) | Servicio | Sin cambios |
| Limpiezas automáticas (3 comandos) | Servicio | Sin cambios |
| `DELETE /api/v1/account` | `$user->delete()` directo | Servicio, con el contrato de §4 |
| `WithViticulturistOperations::deleteViticulturist` (Viticultor y Productor, pantalla Personal) | Comprobaciones propias y `delete()` | Mantener sus condiciones de permiso y relación; delegar el borrado y la conservación en el servicio |
| `Viticulturist\Viticulturists\Index::delete` | Comprobaciones propias y `delete()`; **no se ha encontrado ruta ni vista que use el componente** [C] | Confirmar y retirar, o igualar a la anterior |
| Autoborrado web | No se ha encontrado ninguno [C] | No crear en esta etapa |

La pantalla Personal bloquea hoy ante **cualquier** campaña y ante vínculos de denominación; el servicio los permitiría. Al delegar se conservan sus condiciones y el servicio se añade, no las sustituye.

Para el servicio, una denominación o una bodega con vínculos pero sin otra actividad es hoy una «cuenta vacía»: borrarla afecta a terceros. [P] Tratar esos vínculos como motivo de conservación en el autoborrado (`reason: "relations"`); decisión pendiente.

No se crea un servicio por rol: cada pantalla conserva quién puede pedirlo; el servicio decide si se puede borrar.

## 4. Contrato propuesto de eliminación de cuenta propia

### Comportamiento actual

Contraseña → registra `account_deleted` → revoca tokens → `$user->delete()` → 200 «Cuenta eliminada correctamente.».

[E] Una bodega sintética con una factura, a la que la política responde «conserva documentación económica», obtuvo **200** y después no existían **ni el usuario ni la factura**. Es un comportamiento reproducido en local, no una pérdida observada en datos reales. No se ha consultado ningún servicio desplegado.

### Propuesta

| Caso | Código | Cuerpo | Efecto |
|---|---|---|---|
| Contraseña errónea | 422 (igual) | igual | Ninguno |
| Cuenta vacía | 200 (igual) | `{message}` igual | Borra la cuenta y revoca sus tokens |
| Cuenta con datos a conservar | **409** | `{message, code: "account_retention", reason: "economic"\|"activity", support_email}` | **Ninguno**: sigue activa, tokens y sesiones intactos |
| Administrador | 403 | `{message, code: "account_admin"}` | Ninguno |
| Fallo técnico | 500 | `{message}` | Ninguno (transacción) |

Mensaje del 409, en los cinco idiomas (la API no aplica hoy `SetLocale`, así que respondería en el idioma por defecto hasta añadirlo):

> No hemos eliminado tu cuenta porque contiene documentación o actividad que debemos conservar. Sigue activa y no ha cambiado nada. Para solicitar la supresión de tus datos, escribe a info@agro365.es.

Condiciones técnicas: menos de 300 caracteres, sin comillas y JSON sin escapar acentos (`JSON_UNESCAPED_UNICODE`), porque la app recorta el texto a mano. El registro de seguridad distingue `account_deleted` (después de borrar) de `account_deletion_blocked`.

### Alternativas descartadas

- **202 «solicitud registrada»**: la app instalada trata cualquier 2xx como borrado, limpia la sesión y diría que la cuenta ya no existe.
- **Desactivar en silencio**: prohibido por el encargo; el usuario creería otra cosa.
- **422**: también se mostraría, pero significa «corrige los datos enviados», y no hay nada que corregir.
- **Anonimizar automáticamente**: pendiente de revisión jurídica.

### Vía para pedir la supresión

El correo `info@agro365.es` ya se publica en `/eliminacion-cuenta` con un plazo de 30 días. Es la única vía sin código nuevo y la única para cuentas desactivadas (no pueden llamar a la API) y para quien entró con Google o Apple y no conoce su contraseña [C]. Falta decidir quién la atiende, cómo se verifica la identidad y dónde queda registrada. Un formulario de solicitudes con estado sería una mejora posterior.

La página `/eliminacion-cuenta` es hoy contradictoria: dice que se borran las facturas y, más abajo, que los registros de facturación se conservan 4 años, anonimizados o seudonimizados, y que se eliminan solos al vencer. No he encontrado nada que anonimice ni que purgue por plazo. **Debe corregirse a la vez**, con el texto que fije la asesoría.

### Credenciales y sesiones

| Momento | Tokens API | Sesión web | «Recordarme» | Recuperar contraseña |
|---|---|---|---|---|
| 409 | sin cambios | sin cambios | sin cambios | disponible |
| 200 | revocados [P] | la fila deja de existir; no se autentica | igual | imposible |
| Desactivación posterior por Admin | revocados (ya ocurre) | `check.can_login` expulsa | no evita la expulsión | no reactiva |

No se presupone el driver de sesiones de producción. Ver `session-analysis.md`.

## 5. Usuarios vinculados

| Situación | Operación correcta | Hoy [C] |
|---|---|---|
| Bodega deja de trabajar con un viticultor | Finalizar la relación | `unlinkViticulturist` borra el vínculo y el acceso al cuaderno; la cuenta queda. Correcto, pero sin historial de la relación |
| Denominación saca a un viticultor | Desvincular | `removeGrower` borra vínculos; la cuenta queda |
| Quitar un trabajador de cuadrilla | Desvincular | `removeWorker` / `removeMember` borran la pertenencia |
| Viticultor borra un usuario que creó y que nunca se usó | Eliminar, solo si la política lo permite | Borrado con comprobaciones propias |
| Invitación enviada por error | Revocar | Vacía el token |
| Cuenta que no debe entrar | Desactivar (Admin) | `can_login = false` |

Reglas [P]: una relación comercial nunca borra una cuenta; solo se elimina una cuenta creada por quien pide, sin actividad y sin otros vínculos, y siempre a través del servicio. No se cambian permisos ni reglas de negocio sin decisión del propietario.

## 6. Defecto crítico: apropiación de cuentas desactivadas o sin activar

`can_login = false` significa dos cosas: «todavía no activada» y «desactivada por Admin». Varias vías activan la cuenta mirando solo ese campo. Todo es código anterior a 05-A y está también en `staging`. No se ha consultado ningún servicio desplegado.

| Vía | Qué hace falta saber o tener | Evidencia |
|---|---|---|
| Registro público con el correo (`Auth/Register`, `activateGhostByEmail`) | El correo de un viticultor | **[E]** contraseña nueva, activada, correo verificado y sesión iniciada |
| Registro público con el DNI (`mergeGhostByDni`) | Solo el DNI | **[E]** además cambia el correo por el de quien se registra y lo da por verificado |
| Bodega vinculada: cambiar correo, invitar y `claim-account` | Vínculo `OWN` | **[E]** |
| Invitación al correo que ya tiene la cuenta | Cualquier vínculo; la activa quien recibe el correo | [C] |
| Google web | El correo de Google, si `last_login_at` es nulo (no lo fijan el registro, Google/Apple ni `claim-account` por API) | [C] |
| Invitaciones web, de denominación y de productor o viticultor | Según pantalla | [C] sin ejecutar |

Las dos vías de registro no requieren sesión, vínculo ni invitación, y se ejecutan **antes** de comprobar si el registro está cerrado. No dependen de que un administrador haya desactivado la cuenta: valen igual para cualquier viticultor creado por una bodega y aún sin activar.

Corrección propuesta [P], no hecha, en una unidad propia y urgente:
1. Activar una cuenta solo con una prueba enviada a su correo registrado (enlace o token). El DNI no prueba identidad y no debe bastar.
2. Distinguir «desactivada» de «no activada» con una marca propia (`deactivated_at`, requiere migración). Deducirlo de `email_verified_at` no es fiable: el cambio de correo por la bodega no lo vacía.
3. Aplicar ambas reglas en registro, Google web, activación web y API, edición de correo e invitaciones, y vaciar la invitación al desactivar.

Además, `viticulturists:purge-abandoned-ghosts` trata como abandonado a un viticultor desactivado, sin invitación y sin datos, y lo borraría. No está programado [C]. La misma marca lo resuelve.

## 7. Identidad de acceso e identidad documental (para BILLING)

| Concepto | Hoy | Para los futuros snapshots [P] |
|---|---|---|
| Cuenta de acceso | `users` (correo, contraseña, rol) | Puede desactivarse o eliminarse |
| Persona / profesional / empresa | mezclados en `users`, `user_profiles`, `organizations` | El emisor se copia en el documento |
| Emisor documental | relación `invoices.user_id` | Copia inmutable: nombre o razón social, NIF, domicilio |
| Destinatario | `clients` y campos `billing_*` | Copia inmutable |
| Identidad fiscal histórica | no existe | La del snapshot; nunca el perfil actual |

El snapshot permite que el documento **diga** lo mismo tras cambiar el perfil; no impide que la fila se borre, porque `invoices.user_id` y `document_series.user_id` son `cascadeOnDelete`. Hacen falta las dos cosas. ADMIN no crea tablas ni snapshots.

Encargos a BILLING: no depender solo de la clave foránea; el snapshot no sustituye a la conservación; toda tabla económica nueva con referencia a la cuenta debe añadirse a `ECONOMIC_TABLES`; decidir con la asesoría si pasar esas claves a `RESTRICT` (requiere migración y autorización).

## 8. Fusión

Sigue deshabilitada. No se toca el código histórico. Requisitos para reconstruirla: transacción única; inventario de todas las referencias (las 175 claves y las columnas sin clave); reglas de identidad y conflictos (perfil, correo, rol, organización); campañas sin duplicar ni reabrir firmadas; documentos emitidos sin cambiar de emisor; series y contadores sin colisiones ni saltos; existencias con traspaso registrado; simulación previa, registro de cada fila movida y forma de deshacer. Una transacción evita dejarlo a medias; no hace correcto mover lo que no se ha modelado.
