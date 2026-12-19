# Revisión visual de Admin

Fecha: 2026-12-18. Entorno: servidor PHP local en `127.0.0.1:8091` (solo interfaz local), BD aislada `agro365_visual` en el contenedor 3318, usuarios y datos sintéticos (41 usuarios de cuatro roles, 24 parcelas, 12 códigos SIGPAC, 6 trabajos fallidos), assets ya compilados de `public/build` (no hubo que instalar dependencias frontend ni tocar bloqueos). Navegador: Playwright. El servidor se detuvo al terminar.

## Qué se verificó en navegador y qué solo por lectura

| Pantalla | Navegador | Notas |
|---|---|---|
| Dashboard | Sí, escritorio, página completa | Un defecto (productores) corregido |
| Usuarios | Sí, escritorio y móvil 390 px | Accesibilidad y responsive |
| Trabajos fallidos | Sí, escritorio | Rótulo del botón destructivo corregido |
| Configuración | Sí, escritorio, página completa | Hallazgo mayor (ajustes inertes) |
| SIGPAC, Scheduler, Parcelas | Solo carga y título; sin capturas | Cargan sin error |
| Organizaciones, Catálogos, Soporte, Suscripciones, Contactos, Auditoría, Búsqueda global | **No** abiertos en navegador | Evaluados solo por lectura estática |

No se miraron los estados de carga ni de error, ni la navegación con teclado, ni el contraste medido.

Las capturas quedaron en `.playwright-mcp/` dentro del repositorio principal (carpeta de salida obligatoria de la herramienta, fuera de este worktree y sin versionar). Contienen solo datos sintéticos.

## Hallazgos

Corregidos, cada uno con test y commit propio:
1. **Dashboard, "Usuarios por Rol" no sumaba**: mostraba 10+10+10+1 con 41 usuarios; faltaban los productores, que la consulta ya calculaba. Commit `aba600fb`.
2. **Usuarios, acciones con solo icono**: el enlace de detalle y el botón de activar/desactivar no tenían nombre accesible (verificado en el árbol de accesibilidad). Commit `ff500425`.
3. **Trabajos fallidos, botón "Vaciar cola"**: borra permanentemente los trabajos **fallidos**, no la cola. Ahora dice "Eliminar todos (N)". Commit `8c40b6a2`.

Documentados, no corregidos:
4. **Configuración promete efectos que no existen** (ver `security-decisions.md`, ADMIN-SET-01). Los textos "muestra una página de mantenimiento", "se aplica al registrarse" y "se aplican en el próximo login" no corresponden a código real. Es el hallazgo más importante de la revisión.
5. **Configuración, fecha beta caducada**: el formulario carga 30/06/2026 (ya pasada) y no se puede guardar sin cambiarla.
6. **Usuarios, escritorio 1440 px**: la columna de acciones queda recortada por el borde derecho; son seis controles en fila. Candidato a menú de acciones o a reducir columnas.
7. **Usuarios, móvil**: los cinco filtros se apilan y ocupan casi toda la primera pantalla antes de ver la tabla. Candidato a filtros plegables.
8. **Dashboard, "Facturas este año"** muestra 0 con datos sintéticos; la facturación está fuera de alcance, no se ha mirado.
9. **Cabecera, búsqueda global**: no aparece en la barra a 390 px. No se comprobó si hay otra vía en móvil.

Sin errores de consola en las pantallas revisadas (se comprobó Usuarios; el resto solo cargó).

## Qué funciona bien
- Jerarquía clara: título, subtítulo, tarjetas, contenido; coherente entre pantallas.
- La barra lateral con contadores de pendientes (parcelas huérfanas, aprobaciones, fallidos) es útil. Los estados vacíos no se llegaron a revisar visualmente.
- En móvil el menú pasa a hamburguesa y las tarjetas a rejilla 2×2 sin desbordes.
- Confirmaciones nativas (`wire:confirm`) presentes en todas las acciones destructivas vistas, con el recuento en el texto.

## Capturas "antes y después"
Solo hay capturas "antes" de los tres defectos corregidos; no se hizo una captura posterior de cada uno. Los tests demuestran el "después" (texto y atributo presentes), no su aspecto.

## UX-AUDIT-02 (cuarta iteración, segunda parte)
Revisión con Playwright sobre datos sintéticos de 18 páginas de Admin a 1440 y 390 px (todas HTTP 200, sin errores de consola).
Hallazgos corregidos: estado vacío de `x-agro.data-table` que nunca aparecía; errata `empty-:message` en 4 vistas Admin; 42 controles sin nombre en Organizaciones y 2 en Parcelas; filtros, fechas y ajustes sin etiqueta accesible; desbordamiento horizontal de Catálogos a 390 px (pestañas); acciones de Usuarios recortadas a 1440 px; búsqueda global invisible a 390 px.
Capturas antes/después de Usuarios en `screens/`. Limitación: solo se inspeccionaron visualmente Usuarios, Soporte y Organizaciones; el resto se midió por script.

## Estado actualizado el 19/12/2026
Barrido de 7 pantallas a 390, 820 y 1440 px y comprobaciones de teclado: detalle en `integration-prep-report.md`, §6. Capturas nuevas: `screens/tabs-focus-chromium.png`, `screens/mobile-menu-closed.png`.
