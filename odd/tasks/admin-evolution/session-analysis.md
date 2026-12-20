# ADMIN-SESSION-01 — Sesiones web, tokens y revocación (investigación, sin cambios de código)

Estado: **investigado, pendiente de decisión y de datos de despliegue.** No se ha tocado infraestructura, no se han borrado sesiones y no se presupone el driver de producción.

## Responsabilidades (se mantienen separadas)
| Capa | Qué decide | Dónde vive |
|---|---|---|
| Autenticación | quién eres (cookie de sesión, cookie «recordarme», token Sanctum) | guard `web`, Sanctum, `AuthWithRefreshGrace` |
| Estado de cuenta | si puedes entrar (`can_login`) | `CheckCanLogin` (web, Livewire desde SEC-08, API) |
| Autorización | qué puedes hacer (rol, `is_readonly_admin`, planes) | middleware de rol, policies |
| Revocación de credenciales | invalidar sesiones/tokens ya emitidos | `CheckCanLogin` (al detectar cuenta inactiva), `revokeApiTokens`, flujos de la API |

## Evidencia del código
- `config/session.php`: `driver = env('SESSION_DRIVER','database')`, `lifetime = env('SESSION_LIFETIME',480)`, `expire_on_close=false`. `.env.example` indica `database` y 120 min, pero **el valor real de producción es información de despliegue no disponible aquí**; los tests usan `array`.
- Migración `sessions` con `user_id` indexado: solo útil si el driver es `database`.
- `Login` usa «recordarme» con valor por defecto `true` (`Login.php:18`) y Google login siempre recuerda (`GoogleAuthController.php:92`).
- Sanctum: expiración `SANCTUM_TOKEN_EXPIRATION` (por defecto 43 200 min = 30 días).
- No se usa `AuthenticateSession` ni `logoutOtherDevices`.

## Comportamiento por evento
| Evento | Sesión web | Cookie recordarme | Tokens API | Observación |
|---|---|---|---|---|
| Desactivar (web, bulk o API) | se cierra en la **siguiente** petición (`CheckCanLogin`, también Livewire desde `16c88e2e`) | queda inútil: el middleware corre tras autenticar | se borran en el momento (`revokeApiTokens` / `tokens()->delete()`) | si el usuario no hace ninguna petición, su fila de sesión sigue existiendo hasta caducar |
| Reactivar | nada que restaurar | — | los tokens ya borrados no vuelven; debe iniciar sesión de nuevo | correcto y deseable |
| Logout web | invalida y regenera | se olvida la cookie | no toca tokens API | coherente |
| `POST /logout-all` API | no toca sesiones web | — | borra todos los tokens | solo la API |
| Cambio de contraseña por la web (`Profile\Edit`) y restablecimiento (`ResetPassword`) | **no cierra otras sesiones** | no rota `remember_token` | **no revoca tokens** | los flujos de API sí revocan (`AuthController.php:426,699`) |
| Quitar rol / cambiar rol | no cierra sesión | — | tokens con habilidades antiguas siguen válidos hasta caducar | la autorización se evalúa en cada petición por rol real; riesgo bajo |

## Hallazgos
1. **Brecha de credenciales (media):** tras cambiar o restablecer la contraseña por la web, una sesión o token robado sigue vivo. Es coherente con la expectativa de que un cambio de contraseña corte accesos antiguos y la API ya lo hace.
2. Las sesiones de una cuenta desactivada que no vuelve a navegar permanecen almacenadas hasta caducar; no son explotables porque `CheckCanLogin` las rechaza.
3. Un botón «cerrar todas las sesiones de este usuario» en Admin **depende del driver**: con `database` es una consulta por `sessions.user_id`; con `redis`/`file`/`cookie` no hay índice por usuario.

## Alternativas (no implementadas)
- A. Añadir `AuthenticateSession` al grupo web: cierra el resto de sesiones al cambiar contraseña. Es un cambio global de autenticación (todos los roles): requiere autorización y tests de regresión de login.
- B. Revocar `tokens()` y rotar `remember_token` en `Profile\Edit` y `ResetPassword`. Cambio acotado pero en código compartido de todos los roles.
- C. Acción Admin «cerrar sesiones» solo si `config('session.driver') === 'database'`, borrando únicamente filas del usuario objetivo y ocultando la acción en otros drivers.
- D. Mantener el estado actual y documentar.

## Qué falta saber (datos de despliegue)
Driver y lifetime reales de producción, si hay Redis, y la política de caducidad de tokens móviles deseada.

## Decisión recomendada
Pendiente del propietario. Recomendación: B (cambio mínimo, alineado con la API), y C solo tras confirmar el driver. No se implementa nada de esto en esta iteración.
