# ADMIN-EVOLUTION-05-B — Informe

Fecha: 2026-12-19. Rama `improvement/admin-evolution`, HEAD de partida `79d6e33a`; `staging` observado `e1a901eb`. Solo documentación: ningún cambio de código, esquema, traducciones ni `public/build`. Sin push, merge ni despliegue.

## Aviso urgente
Desde el registro público se puede tomar una cuenta de viticultor desactivada o sin activar sabiendo solo su correo o su DNI (reproducido en local; política §6). Está en el código de `staging`. Conviene corregirlo antes que cualquier otra cosa y antes de desplegar.

## Resultado
Propuesta de política común en `account-lifecycle-policy.md`; matriz, compatibilidad móvil, preguntas jurídicas e integración actualizadas. No se ha implementado nada.

## Comprobaciones
| Qué | Resultado |
|---|---|
| Sonda temporal, datos sintéticos, BD aislada (3318), después borrada | `DELETE /api/v1/account` con factura: 200; usuario y factura borrados, aunque la política la marcaba como económica |
| Misma sonda | Bodega vinculada cambia el correo de una cuenta desactivada (200), invita (200) y se activa (201) |
| Segunda sonda, después borrada | Registro público sobre cuenta desactivada: por correo y por DNI, activada, verificada y con sesión iniciada |
| Consulta al esquema | 175 claves foráneas hacia `users`; columnas sin clave listadas en la política §2 |
| `merge-tree` de `79d6e33a` y `staging` | Conflictos solo en los cinco JSON |

No ejecutado: suites (no hay cambios de código), app móvil, variantes web de invitación, borrado simultáneo con dos procesos, combinación real de ramas, servicios desplegados.

## Decisiones pendientes del propietario
1. Aprobar el contrato de eliminación (409 sin cambiar nada).
2. Autorizar la corrección urgente de la activación de cuentas, con la migración de `deactivated_at`, y decidir si el DNI deja de bastar.
6. Si las cuentas con vínculos de terceros deben bloquear el autoborrado.
3. Quién atiende las solicitudes de supresión y dónde quedan registradas.
4. Pantalla Personal: delegar en el servicio; retirar el borrado sin ruta.
5. Encargar la consulta jurídica y fiscal.

## Imprescindible antes de integrar
Unir los cinco JSON, probar `document_series` y pasar la suite combinada. Los defectos reproducidos ya están en `staging`; no bloquean integrar y **sí desplegar**.

## Para BILLING y coordinación
- No construir nada sobre eliminación de cuentas.
- `invoices.user_id` y `document_series.user_id` borran en cascada: la conservación depende hoy de pasar por el servicio de ADMIN.
- Snapshots con identidad documental propia; no sustituyen a la conservación.
- Toda tabla económica nueva que referencie `users` debe avisarse a ADMIN.
- No se ha recompilado `public/build` en esta unidad.

## Revisión independiente
Hecha por un agente distinto, solo lectura de código, sin ejecutar nada; no es validación jurídica. Encontró la omisión del registro público (comprobada después con la sonda), que la invitación admite cualquier vínculo, que la alternativa sin migración no era fiable, la purga de ghosts, la vía de Google web, las cuentas vacías con vínculos, las condiciones de la pantalla Personal, el idioma de la API y la contradicción de la página legal. Todo se ha incorporado. No verificó el recuento de claves foráneas ni las sondas. Un primer intento con otro tipo de revisor no pudo leer archivos y no cuenta.

Los cambios de integración están en `integration-conflicts.md`, `integration-strategy.md` e `integration-test-plan.md`.
