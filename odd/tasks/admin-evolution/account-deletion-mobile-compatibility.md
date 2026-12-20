# Compatibilidad del cliente móvil con la política de conservación

Fuente: `agro_365_mobile` en `4103974`, **solo lectura**; no se compiló ni se ejecutó. Todo es [C].

## Recorrido actual

1. `SettingsScreen.kt` (`DeleteAccountCard`): «Eliminar cuenta» → diálogo «Esta acción es permanente e irreversible», texto fijo «Se eliminarán todos tus datos: parcelas, cuaderno de campo, registros de bodega y documentos.» y contraseña.
2. `DeleteAccountViewModel` → `AuthRepositoryImpl.deleteAccount` → `DELETE /account` con `{password}` (`AuthService.kt`).
3. Éxito: `sessionStore.clearAll()`, `cacheStorage.clear()`, `isDeleted = true` → `onLogout`. No hay mensaje de éxito.
4. Error: `ApiClient` tiene `expectSuccess = true`, así que un 4xx es error. `safeApiCall` toma `message` del cuerpo y el diálogo lo muestra; 401 lleva al inicio de sesión; los 5xx se reintentan dos veces (un reintento tras un borrado ya hecho devolvería 401).

## Con el contrato propuesto y la app ya instalada

| Respuesta | Qué ve el usuario | ¿Correcto? |
|---|---|---|
| 409 con `message` | El texto dentro del diálogo; sigue con sesión | Sí, sin publicar versión nueva |
| 200 | Sale de la sesión | Sí |
| 202 (descartado) | Saldría como si se hubiera borrado | No |

`extractServerMessage` no interpreta JSON: busca `"message":"` y corta en la primera comilla, descarta textos de 300 caracteres o más y no decodifica `\u00f3`. De ahí las condiciones del mensaje. Antes de desplegar, comprobar el texto en un dispositivo.

## Cambios mínimos para una versión posterior (no hechos)

1. Sustituir el texto fijo del diálogo y la descripción «Elimina todos tus datos permanentemente» por uno que avise de la conservación.
2. Con `code = account_retention`, mostrar un botón para escribir a `support_email`, con texto traducible en `strings.xml`.
3. Ofrecer la misma vía a cuentas de Google o Apple sin contraseña.
4. Usar una llamada sin reintentos (`safeMutationCall`) para el borrado.

Los requisitos de las tiendas sobre borrado de cuentas deben revisarse antes de publicar; no se han comprobado aquí.

## Estado tras ADMIN-SECURITY-CLOSURE-01

El backend ya responde según `account-self-deletion-contract.md` y está probado con pruebas de API. La aplicación no se ha ejecutado: su compatibilidad sigue siendo deducida de la lectura del código. `claim-account` mantiene petición y respuestas; ahora rechaza con 422 las cuentas desactivadas o sin clasificar.
