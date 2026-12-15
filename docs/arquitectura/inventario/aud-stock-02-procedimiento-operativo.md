# AUD-STOCK-02 · Procedimiento operativo de la auditoría histórica (perfil aislado)

Estado: preparado en AUD-STOCK-02A. **La ejecución sobre datos reales (02B) no se ha hecho** y necesita autorización expresa y separada del propietario. Este documento no autoriza nada por sí mismo.

Todos los valores de ejemplo son ficticios. No se guardan credenciales en el repositorio.

## 0. Qué garantiza la herramienta y qué no

La herramienta **falla cerrada**: si cualquier comprobación no se cumple, termina con código 3 antes de leer una sola tabla de negocio.

| La aplicación comprueba | La aplicación NO puede comprobar (garantía operativa) |
|---|---|
| Entorno distinto de `production` y `INVENTORY_AUDIT_ENABLED=true` | Que la copia no contenga datos reales sin autorización |
| Conexión `inventory_audit` completa, sin heredar `DB_*` | Que la copia esté congelada |
| Host de bucle local (127.0.0.1, localhost, ::1) | Que el servidor sea desechable y esté aislado |
| `host:puerto/base/usuario` dentro de `INVENTORY_AUDIT_ALLOWED_TARGETS` | Que nadie más use esa cuenta |
| Distinta de la conexión principal (mismo servidor+base o mismo usuario → rechazo) | Que el disco o el volcado estén cifrados |
| `SELECT DATABASE(), CURRENT_USER()` coincide con lo configurado | |
| Tabla `audit_copy_marker` con `kind='audit_copy'`, `copy_id` y `cutoff_at` | |
| `SHOW GRANTS`: solo SELECT/USAGE sobre esa base exacta (guion bajo escapado); sin roles, proxy ni GRANT OPTION | Que no existan permisos que `SHOW GRANTS` no muestra (ver sección I) |

El perfil de pruebas (`--profile=testing`, por defecto) conserva su guardia anterior: `APP_ENV=testing` y base `agro365_test`.

## A. Preparación de la copia (responsabilidad del operador)

1. Obtener la copia **solo con autorización** del propietario, de una fuente que él indique. Esta unidad no la obtiene.
2. Restaurarla en un servidor MariaDB/MySQL **local y aislado**, sin acceso a producción, en una base cuyo nombre indique su naturaleza (por ejemplo `audit_copy_2026_12`).
3. Crear la tabla marcador (los valores son ejemplos):
   ```sql
   CREATE TABLE audit_copy_marker (kind VARCHAR(32), copy_id VARCHAR(64), cutoff_at DATETIME);
   INSERT INTO audit_copy_marker VALUES ('audit_copy', 'copia-ejemplo-01', '2026-12-01 00:00:00');
   ```
4. Crear una cuenta propia, solo lectura, distinta de la cuenta de la aplicación:
   ```sql
   CREATE USER 'auditor_ro'@'127.0.0.1' IDENTIFIED BY '<contraseña-generada-localmente>';
   GRANT SELECT ON `audit\_copy\_2026\_12`.* TO 'auditor_ro'@'127.0.0.1';
   ```
   El `_` **debe ir escapado** (`\_`): sin escapar es un comodín y la guardia rechaza el permiso.
5. Congelar la copia (sin replicación ni procesos que escriban). La auditoría abre una transacción larga (`WITH CONSISTENT SNAPSHOT, READ ONLY`); una copia en movimiento alarga el historial de deshacer del motor.
6. Variables de entorno (ejemplo ficticio, fuera de git, solo en el entorno del operador):
   ```
   INVENTORY_AUDIT_ENABLED=true
   INVENTORY_AUDIT_DB_HOST=127.0.0.1
   INVENTORY_AUDIT_DB_PORT=3306
   INVENTORY_AUDIT_DB_DATABASE=audit_copy_2026_12
   INVENTORY_AUDIT_DB_USERNAME=auditor_ro
   INVENTORY_AUDIT_DB_PASSWORD=<se-introduce-en-el-momento>
   INVENTORY_AUDIT_ALLOWED_TARGETS=127.0.0.1:3306/audit_copy_2026_12/auditor_ro
   ```
   Cache, sesión y cola **no** deben apuntar a esa base.

## B. Comprobaciones previas

- `git status` limpio en el código desplegado en el equipo de auditoría; `APP_ENV` distinto de `production`.
- Ejecutar primero un alcance mínimo (una cosecha) para provocar las guardias: cualquier código 3 se resuelve en la preparación, nunca con una excepción en la herramienta. No existe `--force`.
- Confirmar que el marcador (`copy_id`, `cutoff_at`) es el esperado y anotarlo en el informe.

## C. Primera ejecución pequeña

```
php artisan inventory:audit-historical-stock --profile=isolated --winery=<id> --harvest=<id> --format=json --output=<ruta-fuera-de-public>.json
```

Requiere al menos un filtro de identidad (`--seller`, `--winery`, `--harvest`, `--invoice`). La salida debe estar fuera de `public/`; no sobrescribe archivos existentes (publicación atómica con `link()`) y no deja `.partial`. Revisar a mano el resultado de esta primera ejecución antes de escalar.

## D. Escalado

1. Probar con `--max-harvests=500` y `--max-seconds=60`; después duplicar.
2. Tamaño de lote recomendado: 250–500 (menos consultas; memoria estable). `--max-seconds` es un límite **cooperativo**: se comprueba entre lotes, no interrumpe una consulta SQL en curso; con lotes grandes puede sobrepasarse por lo que tarde un lote.
3. Una ejecución con límite alcanzado termina con **código 11** y el informe declara `completeness.complete=false` (JSON, fila `REPORT_INCOMPLETE` en el CSV y aviso en consola). Un informe incompleto **no** es evidencia de ausencia de hallazgos.
4. Referencias medidas en el laboratorio sintético (una bodega; consulta del descubrimiento sin cambios):

| Cosechas | Lote 50 | Lote 100 | Lote 250 | Lote 500 | Memoria PHP (solo la auditoría) | JSON |
|---|---|---|---|---|---|---|
| 1 000 | 0,68 s | 0,34 s | 0,31 s | 0,19 s | 3,5–7,8 MB | 1,7 MB |
| 10 000 | 10,4 s | 6,3 s | 3,5 s | 2,6 s | 40,6 MB | 17,6 MB |
| 50 000 | 142 s | 77 s | 38 s | 27 s | 208 MB | 87,5 MB |

   **Esa columna de memoria no incluye la serialización del informe.** El pico del proceso completo es bastante mayor (ver sección I). El informe se acumula en memoria (~4 KB por hallazgo): trocear por bodega o por rango antes de acercarse a los límites de la sección I. El coste por lote crece con el volumen restante porque la consulta de descubrimiento recorre `invoice_items` (ver sección H).

## E. Interpretación de los códigos

| Categoría / código | Significado | Acción |
|---|---|---|
| `DUPLICATE_CONFIRMED` / `LEDGER_SALE_PHYSICAL_NOT_REMOVED` | El libro descontó la venta y el físico no se retiró | Revisión manual; no se repara aquí |
| `DOUBLE_LEDGER_SALE` | Venta registrada dos veces en el libro | Revisión manual |
| `RESERVATION_DEFICIT` | Reserva del libro inferior a las líneas pendientes; **no nombra una factura** | Revisión manual; la atribución es una hipótesis |
| `NO_LEDGER`, `NO_RESERVATION_RECORD` | Falta el apunte del libro o de la reserva | Revisión manual |
| `DUPLICATE_PROBABLE`, `STOCK_INCONSISTENCY`, `INCOMPLETE_HISTORY`, `MANUAL_REVIEW` | Indicios, no pruebas | Revisión manual |

Cantidades iguales no prueban duplicado; las cantidades que se solapan no se suman.

## F. Condiciones de parada

Detenerse y no continuar si ocurre cualquiera de ellas:

- código 3 (no autorizado) o cualquier aviso de la guardia sin explicación;
- se detecta que la base contiene datos no autorizados o que no es la copia prevista;
- el informe resulta incompleto sin que el operador lo haya buscado;
- error técnico (código 1) repetido, o memoria/tiempo fuera de lo esperado;
- cualquier escritura o intento de escritura en la copia;
- el propietario retira la autorización.

## G. Tratamiento de resultados

- Los informes contienen identificadores y cantidades de clientes y vendedores: son datos personales de negocio. Guardarlos fuera del repositorio y de `public/`, con permisos restrictivos (en Linux 0600; **en Windows los permisos no son equivalentes**: proteger la carpeta).
- No versionar informes, copias, credenciales ni registros.
- Compartir solo lo necesario y minimizado (por ejemplo, códigos y agregados).
- **Este documento no fija política de conservación ni de borrado**: la decide el propietario antes de 02B.
- La herramienta no repara existencias ni modifica movimientos históricos. Cualquier reparación sería una unidad aparte.

## H. Mejoras propuestas (sin migración creada)

- La consulta de descubrimiento (`invoice_items` + `invoices` + `harvests`, `harvest_id > ?`, `DISTINCT … ORDER BY … LIMIT`) usa recorrido completo con tabla temporal y ordenación: el coste por lote crece con el volumen. Reescribirla partiendo de `harvests` no mejoró la medición (el optimizador materializa igualmente la subconsulta), por lo que se mantuvo la original.
- Índice compuesto candidato: `invoice_items (harvest_id, invoice_id)` para cubrir el descubrimiento y la carga por lotes. Debe medirse en 02B antes de proponer una migración.
- `container_current_states (container_id)` ya existe; con listas largas el optimizador puede elegir recorrido completo en tablas pequeñas.

## I. Garantías verificadas, límites y precondiciones (cierre de 02A)

**Permisos (probado en un MariaDB 10.11 desechable).** La guardia rechaza con código 3: escritura directa (INSERT, UPDATE, DELETE, ALL), SELECT global (`*.*`), escritura en otra base, escritura a nivel de tabla, `WITH GRANT OPTION` (en cualquier posición de la línea), roles asignados o activos por defecto, proxy, EXECUTE, CREATE TEMPORARY, nombres sin entrecomillar o con comodín, y cualquier línea de `SHOW GRANTS` que no reconozca. Si `SHOW GRANTS` falla, también rechaza. Limitaciones que **no** se pueden inspeccionar desde la cuenta y son precondición operativa:

- Los permisos concedidos al rol `PUBLIC` de MariaDB 10.11 no aparecen en `SHOW GRANTS`: el operador debe comprobar que `PUBLIC` no tiene permisos de escritura.
- Un permiso de solo lectura a nivel de tabla se rechaza en la práctica (el motor escribe el nombre sin escapar `_`): conceder `SELECT` sobre toda la base.
- La guardia no es un analizador SQL universal: solo reconoce las variantes de MariaDB/MySQL probadas y falla cerrada ante el resto.

**Conexión.** Todas las lecturas pasan por `AuditConnection`; no hay argumento para elegir una conexión ni `--force`. Sin configuración, con credenciales o destino erróneos o con la base principal como destino, el comando termina con código 3 sin leer tablas de negocio y sin recurrir a la conexión principal.

**Arranque completo del proceso.** Se ejecutó el proceso `php artisan` real contra una base principal señuelo (con cuenta de escritura y caché, sesión y cola en base de datos): el registro de consultas del servidor no mostró **ninguna** consulta de la cuenta señuelo (ni conexión) y las sumas de comprobación de sus tablas no cambiaron. La guardia solo protege lo que ocurre dentro del comando: lo que se ejecute antes (proveedores, caché, sesión, cola, registro) depende de la configuración del proceso, que el operador debe fijar **antes** de arrancar: `CACHE_STORE`, `SESSION_DRIVER` y `QUEUE_CONNECTION` no apuntan a la copia, y `LOG_CHANNEL` escribe fuera del repositorio.

**Instantánea y transacciones.** `SET TRANSACTION ISOLATION LEVEL REPEATABLE READ` + `START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY` en una sola conexión; `ROLLBACK` en `finally`. Comprobado que no queda transacción abierta tras una excepción, un límite de cosechas ni un límite de tiempo.

**Código 11 e informe incompleto.** Se devuelve cuando se alcanza `--max-harvests`, `--max-seconds` o la guarda de memoria (`stopped_by` = `max_harvests`, `max_seconds`, `memory`); el JSON, el CSV (`REPORT_INCOMPLETE`) y la consola lo declaran. **Un informe incompleto no es un informe sin hallazgos.**

**Memoria (proceso completo, 10 000 cosechas sintéticas).** Pico de PHP del proceso: JSON por pantalla 162 MB, JSON a fichero 110 MB, CSV 98 MB, consola 98 MB (la auditoría sola, 41 MB). Con 5 163 cosechas con ventas: 122 MB (JSON). La guarda de memoria detiene la auditoría, entre lotes, cuando ha añadido el 5 % de `memory_limit` (la serialización necesita varias veces más): con `memory_limit=128M` se procesaron 2 800 de 5 163 cosechas (código 11), con 256M 5 050 y con 512M todas. Orientación prudente: unos 100 MB de `memory_limit` por cada 1 000 cosechas; si el informe sale incompleto, subir el límite o trocear (por bodega, titular o rango). Un agotamiento de memoria sin la guarda no deja fichero (el informe se escribe solo cuando está completo) y termina con error (código 1 o 255), pero en un caso extremo observado el código de salida fue 0 tras un error fatal dentro del renderizador de errores: **nunca dar por bueno un resultado solo por el código 0**; comprobar que el fichero existe, es JSON válido y `completeness.complete` es `true`. 50 000 cosechas no son un límite universal seguro: los hallazgos, movimientos y relaciones varían.

**Índice propuesto `invoice_items (harvest_id, invoice_id)` (probado solo en el laboratorio, sin migración).** Con 10 000 cosechas, tras `ANALYZE TABLE`, el plan ya usaba `invoice_items_harvest_id_index` (ref); con el índice compuesto pasó a índice de cobertura (`Using index`), pero la tabla temporal y la ordenación sobre `harvests` siguen. Tiempo total: 12,1 y 10,2 s sin el índice, 10,0 y 10,6 s con él (dos ejecuciones, máquina compartida); tiempo acumulado de la consulta de descubrimiento 4,2 s frente a 3,7 s. Resultado idéntico. **Mejora no significativa: descartado.** No se propone migración.

**Exportaciones.** No sobrescriben (publicación con `link()`), rechazan `public/` (también a través de un enlace simbólico o una unión de directorio), rechazan un enlace simbólico final, no dejan `.partial`, neutralizan fórmulas CSV (`=`, `+`, `-`, `@`) y marcan los informes incompletos. No se afirma resistencia total frente a cambios concurrentes del sistema de archivos: usar un **directorio dedicado, fuera del repositorio, creado por el operador y no modificable por otros usuarios** (en Windows, proteger la carpeta por ACL).

**Pruebas de laboratorio.** Necesitan un MariaDB desechable local y la variable `AUDIT_LAB_ADMIN_PASSWORD` (y `AUDIT_LAB_PORT` si no es 3309); sin ella se omiten. Un resultado con pruebas omitidas no demuestra las garantías de esas pruebas.

## J. Lo que 02B deberá pedir al propietario antes de ejecutarse

Origen de la copia; fecha de corte; ubicación de la copia; alcance de la auditoría; personas autorizadas a consultar los resultados; conservación y eliminación de los informes. Nada de esto está decidido en este documento.
