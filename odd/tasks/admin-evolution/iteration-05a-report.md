# ADMIN-EVOLUTION-05-A

Fecha: 2026-12-19. Sin integrar, sin desplegar y sin push.

## 1. Resumen ejecutivo

- La fusión de cuentas está deshabilitada en el servidor y la pantalla lo explica. La detección de duplicados sigue funcionando.
- Ninguna operación administrativa ni limpieza automática borra ya una cuenta con documentación económica o actividad que conservar. Una cuenta vacía se sigue pudiendo borrar.
- El menú móvil se abre al cargar la página en Admin, Productor, Viticultor y Bodega.
- Los mensajes de validación se leen de `resources/lang` en es, en, ca, eu y gl.
- **Riesgo que sigue abierto:** el usuario todavía puede borrar su propia cuenta por la API aunque tenga facturas, y bodegas y viticultores tienen dos pantallas propias que borran viticultores con menos comprobaciones.

## 2. Estado de Git

| | Admin | staging |
|---|---|---|
| Inicio | `8c657f27`, árbol limpio | `714e2135` |
| Final del código | `801403b6`, seguido del commit de documentación | `714e2135` |

El repositorio principal no se ha modificado.

## 3. Estado de la fusión

- `Duplicates::merge()` solo muestra el motivo; no escribe nada, sea cual sea la llamada del navegador.
- El botón «Fusionar» y la marca «Conservar» ya no aparecen. Se puede abrir cada cuenta y desactivarla.
- El código histórico está en `app/Services/Accounts/LegacyAccountMerger.php`, sin ningún consumidor.

## 4. Protección de cuentas

Separación de responsabilidades:

| Pieza | Pregunta que responde |
|---|---|
| `UserDeactivationGuard` (sin cambios) | ¿quién puede actuar sobre quién? |
| `AccountRetentionPolicy` | ¿esta cuenta guarda algo que haya que conservar? |
| `AccountDeletionService` | ¿cómo se borra sin dejar nada a medias? |

Consumidores: lista y ficha de usuario, rechazo de cuentas pendientes, `users:delete-unverified`, `users:cleanup-unverified` y `viticulturists:purge-abandoned-ghosts`.

La política lee de la base de datos todas las claves foráneas que apuntan a `users`. Cualquier fila cuenta, salvo las de una lista explícita de vínculos y configuración. Una tabla nueva queda protegida sin tocar código.

| Tipo de cuenta | Resultado |
|---|---|
| Vacía (incluida la campaña automática sin usar) | se puede borrar |
| Pendiente de verificación, vacía y activa | la limpieza la borra |
| Pendiente de verificación con datos | se conserva |
| Administradora | nunca se borra |
| Con documentación económica (facturas, pagos, suscripciones, series, contadores) | se conserva |
| Con actividad o datos de negocio (parcelas, clientes, campañas usadas o firmadas, catálogos propios) | se conserva |
| Desactivada | las limpiezas de no verificados ya no la tocan; la purga de ghosts solo si está vacía |

Cambios de comportamiento deliberados:

- `users:delete-unverified` (programado a diario) ya no borra cuentas desactivadas ni viticultores creados por una bodega. Antes los borraba a las 24 horas; los ghosts vacíos quedan para su purga de 90 días.
- `users:cleanup-unverified` ya no borra parcelas, campañas ni cuadrillas para poder borrar la cuenta.
- El borrado bloquea la fila del usuario y comprueba dentro de la misma transacción.

No se han cambiado claves foráneas, cascadas, números, series ni contadores, y no hay borrado lógico.

## 5. Garantías y límites

Garantizado y probado con datos sintéticos (`AccountRetentionTest`): conservación de facturas, pagos, contadores, parcelas, clientes, catálogos, campañas y firmas; rechazo sin escrituras; deshacer todo si el borrado falla a medias.

No cubierto:

- `DELETE /api/v1/account` (borrado por el propio usuario) no cambia. No es una operación administrativa y decidirlo afecta a la app móvil, a las tiendas de aplicaciones y al derecho de supresión.
- `Viticulturist/Viticulturists/Index::delete` no comprueba facturas, actividades ni entregas. `WithViticulturistOperations::deleteViticulturist` no comprueba las facturas de otra cuenta que nombran al viticultor. Son de otros roles y no se han tocado.
- Borrar una cuenta vacía elimina sus vínculos y las solicitudes pendientes, y su organización queda sin propietario.
- La autoría en los registros de auditoría y `harvests.edited_by` se pone a nulo, como antes.
- La concurrencia se apoya en `lockForUpdate`; no se ha probado con dos procesos.

## 6. Navegación móvil

Causa confirmada: `resources/js/sidebar.js` volvía a definir `toggleSidebar` y pisaba la función que abre el panel. Ahora el botón emite el evento que escucha el propio panel y no hay funciones globales. Además: nombre accesible para cerrar, `aria-expanded`, foco retenido dentro del panel y cierre al pasar a escritorio.

`public/build` está versionado: se han sustituido el CSS y el JS de la aplicación y el manifiesto. Los paquetes de terceros conservan el mismo hash. El CSS cambia porque incorpora las clases añadidas desde la compilación anterior.

| Comprobación en Chromium, cuatro roles | Antes | Después |
|---|---|---|
| Clic al cargar a 390 px | cerrado | abierto |
| Clic a 820 px | cerrado | abierto |
| Teclado, Escape y foco | no abría | abre, retiene el foco y lo devuelve |
| Tras `wire:navigate` | irregular | abierto |
| Escritorio 1440 px | barra lateral | sin cambios |
| Errores de JavaScript | 0 | 0 |

Capturas: `screens/nav/`.

## 7. Traducciones

El commit `c8e251bf` movió las traducciones a `resources/lang`, pero `validation.php` se quedó en `lang/`. Laravel 12 usa solo `resources/lang` cuando existe. Se han movido los cinco archivos, se han añadido las 10 reglas que les faltaban y se han retirado las 4 claves `validation.password.*` duplicadas en los JSON.

Afecta a todos los formularios: donde salía la clave o el texto en inglés ahora sale el mensaje traducido. Los textos en eu, gl y ca no los ha revisado un hablante nativo.

## 8. Componentes reutilizados

- `x-agro.page-header`, `x-agro.card`, `x-agro.empty-state` y `flux:callout` en Duplicados.
- Un único parcial `livewire/admin/users/partials/delete-account-modal` sustituye dos modales iguales.
- `x-sidebar` y `x-top-bar`: la navegación existente; no hay otra.

## 9. Pruebas

Primero en rojo: 21 de 21 en la protección de borrado antes de implementarla, 13 de 15 en traducciones antes de mover los archivos y 4 en las correcciones de la revisión. El menú se reprodujo en el navegador.

Ejecución final sobre `801403b6`:

| Lote | Resultado |
|---|---|
| `Feature/Admin`, limpieza de no verificados y traducciones de validación | 342/342 |
| `Feature/Auth`, `Components`, `View`, `Navigation` y `Unit` | 1310/1311 |
| `Feature/Api` | 676/682 |
| Pint sobre los archivos cambiados, `php -l`, `git diff --check` | correctos |
| PHPStan global | 14 errores, ninguno en archivos que Admin haya modificado |

Fallos:

- Cuatro conocidos de la base: `ClaimAccountTest` (1) y `AuthApiTest` `verify_email` (3).
- Tres no registrados antes por Admin: `GrapePurchaseInvoiceApiTest` (2) y `ViticulturistApiTest::update_modifies_own_viticulturist` (1). Fallan igual sobre una copia de `8c657f27`, anterior a esta unidad. No se ha comprobado desde qué commit.

La discrepancia 154/155: tres de los cuatro fallos antiguos están en `Feature/Api`, fuera del lote de `Feature/Auth`.

No ejecutado: el resto de `tests/Feature` (Bodega, Viticultor, Productor y sueltos), concurrencia y la suite combinada con `staging`. El sistema detuvo una primera tanda por falta de memoria después del lote de Admin; lo pendiente se repitió por partes.

PHPStan de la línea base: se retiró una entrada que dejó de aplicar en `Users/Index`.

Capturas de las pantallas cambiadas: `screens/duplicates-merge-disabled.png`, `screens/delete-blocked.png` y `screens/delete-allowed.png`.

## 10. Revisiones independientes

Un agente aparte revisó el diff de forma **estática**, sin ejecutar nada. No encontró bloqueantes. Señaló una tabla renombrada en la lista de datos desechables (una solicitud de cuaderno impedía borrar cuentas vacías), contadores de numeración en `users` sin contemplar, firmantes de campaña, el manejo de errores del comando programado y traducciones que faltaban. Se corrigieron y revisó el diff de la corrección; su último apunte, una aserción débil, se corrigió en `801403b6`, que ya no revisó.

Las pruebas y el navegador los ejecutó el autor de los cambios.

## 11. Commits

| Hash | Contenido |
|---|---|
| `c6ae6ade` | suspensión de la fusión |
| `07352c73` | protección del borrado |
| `19018dc4` | menú móvil y recursos compilados |
| `81288466` | mensajes de validación |
| `74e87276` | correcciones de la revisión |
| `801403b6` | prueba de solicitudes de cuaderno |

## 12. Impacto en BILLING

- No se toca código, números, series ni contadores de facturación.
- `document_series` quedará protegida al integrar, por su clave foránea. No está probado aquí porque la tabla solo existe en `staging`.
- Además de `invoicing_settings`, cuentan `users.wine_sale_seq`, `grape_purchase_seq` y `harvest_sale_seq`.
- Una tabla nueva con clave foránea a `users` protege la cuenta por defecto. Un documento sin clave foránea no quedaría cubierto.

## 13. Estado de la integración

`git merge-tree` entre `staging` `714e2135` y Admin `801403b6`: conflicto textual solo en los cinco JSON. La comparación no es definitiva mientras BILLING siga avanzando. El conflicto semántico C2 queda resuelto para las operaciones administrativas.

## 14. Riesgos pendientes

1. Borrado por el propio usuario vía API.
2. Pantallas de borrado de viticultores de otros roles.
3. Sesiones: sin decisión. Revocar tokens y «recordarme» al cambiar la contraseña no cierra por sí solo las demás sesiones web.
4. La app móvil muestra un error genérico ante el 422 de desactivar a un administrador.
5. Cuatro fallos antiguos de autenticación y causa de `LoginTest` sin determinar.

## 15. Siguiente intervención propuesta

`ACCOUNT-DELETION-SELF-SERVICE-01`: decidir qué ocurre cuando alguien con facturas borra su cuenta (desactivar y anonimizar en lugar de borrar) y llevar las dos pantallas de viticultores al mismo servicio. Después, la rama temporal de integración.

## 16. Propuesta de nueva fusión (sin implementar)

Separar dos cosas distintas:

- **Fusión de identidad:** la misma persona tiene dos accesos. Se conserva una cuenta, con su correo, rol y permisos, y la otra se desactiva; nunca se borra.
- **Transferencia de datos:** mover datos de negocio, por tipos y con confirmación de cada uno.

| Grupo | Tratamiento |
|---|---|
| Facturas, rectificativas, albaranes, cobros, series y contadores | no se mueven; siguen en la cuenta que los emitió |
| Firmas, informes oficiales y auditorías | no se mueven |
| Parcelas, campañas, actividades y cosechas | se mueven juntas o ninguna; hay que resolver campañas del mismo año |
| Vinos, depósitos y existencias | solo con las bodegas a cero o con un traspaso de inventario registrado |
| Clientes, catálogos y configuración | se mueven detectando duplicados; la configuración de la cuenta conservada manda |
| Suscripciones | decisión comercial |

Requisitos: solo entre roles compatibles; simulación previa con recuento y conflictos; una transacción; registro de cada fila movida para poder deshacer; rechazo si queda algo sin clasificar. Necesita decisión funcional antes de diseñar tablas.

## 17. Qué debes aprender de este cambio

- **Fallar en cerrado:** la política protege todo lo que no está marcado como desechable. Con la regla contraria, una tabla nueva como `document_series` se habría borrado en silencio.
- **Una sola puerta:** seis operaciones borraban cuentas, cada una con sus comprobaciones. Ahora preguntan al mismo servicio.
- **Transacción y bloqueo:** comprobar y borrar en dos pasos deja un hueco; `lockForUpdate` dentro de la transacción lo cierra.
- **Dos definiciones globales:** en JavaScript gana la última que se ejecuta; comunicar por eventos evita que dos archivos compitan.
- **Que exista el archivo no basta:** las traducciones estaban completas en una carpeta que el framework ya no leía.
