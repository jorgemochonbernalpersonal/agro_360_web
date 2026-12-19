# ADMIN-INTEGRATION-PREP-01 — Informe

Fecha: 2026-12-19. Rama `improvement/admin-evolution`, base `be688f59`. Comparado con `staging` `714e2135` (BILLING sigue avanzando: la matriz **no es definitiva**). Sin push, merge, rebase, cherry-pick ni despliegue.

## 1. Inventario consolidado (`be688f59..52a11f0f`, 49 commits, más 3 nuevos de código)

| Grupo | Commits | Responsabilidad y archivos | Consumidores / dependencias | Garantía y pruebas | Riesgo al integrar |
|---|---|---|---|---|---|
| Correcciones de Admin | `ff103814` `6403eb86` `c1f5d0ea` `a8699e46` `049251df` `ca401505` `4f93cc0e` `ab7b491e` `aba600fb` `9c4a7f10` `e0500e41` `dbeebbf8` `c8671f08` `0ccf8ab5` `3cbbd417` `d7a1ac22` | `Livewire/Admin/*`, `Api/Admin/*`, `CannedResponse`, `AppSetting` | solo Admin | tests en `tests/Feature/Admin` | bajo |
| Seguridad de Admin | `c678fca9` `b388bdc5` `03027b8b` `78cf70e7` `42ce05b1` `5e61f10b` `fb3b855c` | guardia de desactivación, borrado de admins, CSV, auditoría, solo lectura | `WithUserAdminActions`, comandos `users:*`, `WithSafeCsvExport` (`5e61f10b` depende de `42ce05b1`) | `AdminDeactivationPolicyTest`, `AdminDeletionPolicyTest`, `AccountDeactivationTest`, `CsvExportSafetyTest`, `AdminExportAuditTest` | contrato API (422/403) |
| Seguridad transversal | `16c88e2e` | `CheckCanLogin`, `AppServiceProvider` | **todos los roles**, cada petición Livewire | `DeactivatedAccountLivewireTest` | medio: una consulta más por actualización |
| Autenticación y configuración compartida | `072bc4e7` `3fbaa571` `e30c0ac1` `0f71a1d0` | `PasswordPolicy`, `UserRegistrationService`, `Auth/*`, `Profile/Edit` | web, API, Google, Apple, móvil | `RegistrationOpenSettingTest`, `PasswordPolicySettingTest` | medio |
| Componentes Blade | `be679b7a` `42d4949c` `51d367a2` | `x-agro.action-button`, `tabs`, `data-table` | todos los roles | `tests/Feature/Components` | bajo |
| Interfaz y accesibilidad | `ff500425` `8c40b6a2` `7ac13d4e` `9b4a05d9` `4916c0c1` `b2dc9e32` | vistas de Admin | solo Admin | `*Accessibility*`, `ToolLeadsTest` | bajo |
| Rendimiento | `9ffe8c5c` | `Dashboard` | lee `invoices`, `agricultural_activities` | `DashboardMetricsTest` | bajo |
| Pruebas | `1cc8175e` `9347c13b` (NotificationsBroadcastTest, hash que faltaba) `5523004e` | solo tests | — | — | ninguno |
| Documentación | `2a0763e0` `8c07a7ec` `6e62b8f3` `69eb8f7f` `a0268b2d` `c74d231b` `d352f7f8` `52a11f0f` | `odd/tasks/admin-evolution` | — | — | ninguno |
| Esta unidad | `070bf65d` `f721d758` `ed0450f0` | traducciones, nombres accesibles, prueba de Apple | `filter-modal` y `filter-button` (compartidos) | ver §5 | conflicto en catálogos |

## 2. Regresiones pendientes

Cada fichero por separado, en primer plano, BD aislada 3318, código de salida real.

| Fichero | Salida | Resultado |
|---|---|---|
| `Auth/RegistrationOpenSettingTest` | 0 | 8/8 (10/10 tras añadir Apple) |
| `NavigationMenuTest` | 0 | 24/24 |
| `Api/AuthApiTest` | 1 | 38/41; fallan 3 `verify_email` (422 en vez de 200) |
| `Auth/ClaimAccountTest` | 1 | 27/28; falla `test_activate_sets_email_verified_at` |

Los cuatro fallos se **reprodujeron sobre una copia de `be688f59`** con su propio `vendor` (mismos nombres y aserciones): son preexistentes, demostrado por ejecución. No se corrigen (ajenos a Admin).

## 3. LoginTest

5 ejecuciones aisladas: 9/9 y salida 0 en las cinco. Además pasó dentro del lote `tests/Feature/Auth` (148 tests y, al final, 155). **No reproducido; causa no determinada.** No se ha demostrado que esté resuelto. Dato observado: cada proceso PHPUnit tarda entre 50 y 90 s de reloj aunque los tests duren segundos, así que un lote de varios ficheros supera con facilidad un tiempo límite de 120 s. Es una hipótesis para los «tests sin ejecutar», no una prueba. No se tocó la autenticación.

## 4. Calidad estática

- `php -l`: 100 ficheros PHP afectados, 0 errores.
- Pint `--test`: 78 ficheros (sin Blade), correcto; los tests nuevos, correcto.
- PHPStan (nivel 5, `phpstan.neon` con su baseline) sobre los ficheros `app/` de Admin: sin errores. No es un análisis global.
- `git diff --check`: limpio.
- Límite de 250 líneas: 10 ficheros tocados lo superan. Nueve ya lo superaban en la base; **`FailedJobs/Index.php` lo cruza por Admin (159 → 257)**. No se refactoriza por la métrica.
- Clases CSS en atributos `class` estáticos nuevos: las 43 existen en `public/build`; integrar Admin no exige recompilar. No cubre clases construidas con `@class` o variables.

## 5. Internacionalización

- Admin había introducido 43 claves sin entrada (42 en es/en/ca/eu; 43 en gl). Añadidas a los cinco catálogos, junto con 3 nombres accesibles nuevos y 4 mensajes `validation.password.*` (`070bf65d`).
- **Defecto corregido:** con «contraseña robusta» activada (operativa desde `3fbaa571`) los usuarios veían `validation.password.symbols` en crudo. Rojo y verde en `PasswordRuleMessagesTest` (5 idiomas).
- **Preexistente, sin corregir (alta prioridad):** existe `resources/lang`, así que Laravel ignora `lang/*/validation.php`. En español `__('validation.required')` devuelve la clave (comprobado ejecutando). Por el mismo mecanismo (deducido) una contraseña corta en la API muestra `validation.min.string`. Afecta a toda la aplicación.
- Las traducciones eu, gl y ca son mías y no las ha revisado un hablante nativo.

## 6. Accesibilidad y revisión visual

Playwright (Chromium sin ventana), datos sintéticos, 7 pantallas × 390/820/1440 px: sin desbordamiento horizontal, errores de consola ni claves crudas en español.

- **Anillo de foco de tabs:** no se recorta en Chromium (`screens/tabs-focus-chromium.png`). Otros navegadores no comprobados.
- **Corregido (`f721d758`):** checkboxes de selección y fecha beta de Usuarios sin nombre; botón de cerrar de `filter-modal` sin nombre; «Filtros» sin traducir en `filter-button`.
- `action-button` no sobrescribe `aria-label`, `aria-labelledby` ni `title` (lectura del componente y `ActionButtonAccessibilityTest`).
- Menú «Más acciones»: se abre con teclado; «Dar beta» pide confirmación; «Eliminar usuario» abre su propio modal.
- Modal de filtros: se cierra con Escape.
- Tres páginas de Bodega sin controles sin nombre. No se han verificado los 277 usos de `action-button`.
- **Pendiente, compartido:** botones anterior/siguiente de la paginación sin nombre (vistos en Usuarios y Organizaciones).
- **Defecto preexistente grave, sin corregir: el menú móvil no se abre en una carga completa de página** (Admin y Bodega, `screens/mobile-menu-closed.png`, tomada tras pulsar el botón). `resources/js/sidebar.js` redefine `window.toggleSidebar` y pisa la función de `components/sidebar.blade.php:1066`, que es la que abre el panel móvil. Tras una navegación `wire:navigate` sí funciona, porque el script en línea se vuelve a ejecutar. Arreglo propuesto: eliminar la redefinición de `sidebar.js` y recompilar `public/build`.
- No se midió contraste ni estados de carga.

## 7. Compatibilidad de la API Admin con el móvil (`agro_365_mobile` `4103974`, solo lectura)

| Cambio | ¿Lo usa el móvil? | Efecto |
|---|---|---|
| Desactivar otro admin → 422 | Sí (`AdminService.deactivateUser`; el botón aparece para cualquier usuario activo) | **Incompatibilidad de interfaz:** `AdminUserListViewModel.deactivate` descarta el mensaje y muestra `UiError.Network()`. No hay reintentos ni daño |
| Quitar rol admin → 422 | No edita usuarios | ninguno |
| Fecha beta nula → 422 | La petición de ajustes no tiene `beta_end_date` y usa `explicitNulls = false` | ninguno |
| Nota en solo lectura → 403 | No llama a notas | ninguno |
| Booleanos `'1'/'0'` | Lee `"1"` o `"true"` | compatible |
| `security-log?to=` | No lo envía | ninguno |
| Registro cerrado → 403 | `RegisterViewModel` lo pasa a `toUiError()` | no verificado qué texto pinta |
| Política de contraseñas | `PasswordValidator` fija 10 + mayúscula, minúscula y número | si el admin exige más, el cliente acepta y el servidor responde 422 |

## 8. Política de contraseñas

Web: `max(8, ajuste)`; mayúsculas, números y símbolos solo en modo robusto. API: `max(10, ajuste)`, mayúsculas y números siempre, símbolos en modo robusto. No se cambia la asimetría. Los textos «Mínimo 8 caracteres, 1 mayúscula…» de los ajustes de Productor y Viticultor son de la **firma digital** y describen su regla real (`WithSettingsSignature`); la nota anterior que los daba por falsos era errónea.

## 9. Sesiones (diseño, sin implementar)

Las alternativas A–D están en `session-analysis.md`. Propuesta:

| Evento | Sesiones web | «Recordarme» | Tokens API |
|---|---|---|---|
| Desactivar | como hoy: se cierran en la siguiente petición | rotar | revocar (hoy ya) |
| Reactivar | nada | nada | no se restauran (hoy ya) |
| Cambiar contraseña con sesión abierta | conservar la actual; cerrar las demás | rotar | revocar |
| Recuperar contraseña | cerrar todas | rotar | revocar (la API ya) |
| Cerrar sesión | la actual | olvidar | sin cambio; «todas» sigue siendo explícito |
| Suplantación | permitida solo sobre cuentas activas y no admin; no rota ni revoca nada | — | — |

**Recomendación:** B (rotar `remember_token` y revocar tokens en `Profile\Edit` y `ResetPassword`). Ventaja: cambio acotado que iguala web y API. Inconveniente: por sí sola **no cierra otras sesiones web**; para cumplir la tabla hace falta además A (`AuthenticateSession`, global, con sus regresiones) o C (borrar filas de `sessions`, solo con driver `database`). Para decidir faltan: driver y duración reales en producción y si el móvil debe cerrar sesión al cambiar la contraseña desde la web.

## 10. Apple

Antes solo leído; ahora **probado por ejecución** (`ed0450f0`): clave RSA generada en el test, JWKS simulado con `Http::fake`, `preventStrayRequests`. Cerrado → 403 sin crear cuenta; existente → entra; abierto → crea. Sin cambios en la validación JWT. No prueba la integración real con Apple.

## 11. Garantías de seguridad

- **Demostrado por ejecución** (suite Admin 295/295): guardia de desactivación, protección de administradores (incluidos comandos de limpieza), revocación de tokens, `check.can_login` en Livewire, solo lectura, auditoría y neutralización de CSV, trabajos fallidos, Support, `PasswordPolicy`, `registration_open`.
- **Solo lectura de código:** `X-Livewire` falsificable solo cambia un 403 por una redirección; suplantar una cuenta desactivada pasa `CheckCanLogin`; `bulkUpdate` y `merge` usan comprobaciones equivalentes a la guardia.
- **Sin protección:** `Duplicates::merge` es destructiva y no atómica (ver `integration-conflicts.md`, C2).

## 12. Verificación final ejecutada (sobre `ed0450f0`)

| Conjunto | Resultado |
|---|---|
| `tests/Feature/Admin` | 295/295, 1210 aserciones |
| `tests/Feature/Auth` | 154/155 (solo el fallo preexistente) |
| `tests/Feature/Components` | 23/23 |
| `tests/Feature/View` | 123/123 |
| `Unit/i18n/TranslationCoverageTest` | 4/4 |
| `AddOperationActionTest`, `TimelineDaysTest` | 18/18, 64/64 |

No ejecutado: suite completa del proyecto, PHPStan global, ninguna prueba sobre Admin y staging combinados. `NavigationMenuTest` (24/24) se ejecutó antes de los tres commits nuevos.

## 13. Revisión independiente

Agente aparte, solo lectura, sin ejecutar nada. Sin bloqueantes en el diff de código. Encontró tres errores o carencias en el plan sobre C2 (alcance de la fusión, contador usado por las facturas ordinarias y vías de borrado), ya corregidos tras comprobar en el código las dos primeras; también se incorporaron los tests de concurrencia saltados y la vuelta atrás. No verificó resultados de tests, navegador ni móvil. Notas menores no corregidas: `AdminTranslationsTest` usa una lista fija de claves y el test de Apple deja un temporal si falla antes del `unlink`.

## 14. Entorno

Contenedor propio `agro360_admin_mariadb_test`. En la BD sintética `agro365_visual` se cambiaron las contraseñas de dos cuentas de prueba para poder entrar. Servidor visual detenido. No se tocó el repositorio principal ni la BD o contenedores de BILLING.

## Actualización tras 05-A
Los dos defectos abiertos de este informe (menú móvil y `validation.*`) y la fusión de cuentas quedaron resueltos; ver `iteration-05a-report.md`. La diferencia 154/155 de autenticación: de los cuatro fallos antiguos, tres están en `tests/Feature/Api/AuthApiTest.php`, fuera de la carpeta `Auth`, y uno en `ClaimAccountTest`, que es el único que cuenta ese lote.
