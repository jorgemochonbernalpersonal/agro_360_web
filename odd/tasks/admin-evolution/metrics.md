# Métricas

## ADMIN-PERF-01 Dashboard
Sonda reproducible: `dashboard-perf-probe.php.txt` (copiar a `tests/Feature/Admin/DashboardPerfProbeTest.php`, ejecutar con `PROBE_USERS=8000 php vendor/bin/phpunit ...`, borrar después). BD MariaDB 10.11 aislada (puerto 3318) en Docker sobre Windows, datos sintéticos; sin índices nuevos.

Datos: 8.000 usuarios, 19.200 parcelas, 96.000 actividades.

| Escenario | Antes | Después |
|---|---|---|
| Consultas, caché fría | 20 | 16 |
| Consultas, caché caliente (cada render) | 11 | 7 |
| Consultas duplicadas (grupos) | 1-2 | 0-1 |
| DB ms, caliente (3 ejecuciones) | 381 / 413 / 425 | 365 / 392 / 406 |
| Total ms, caliente | 487 / 526 / 535 | 467 / 511 / 507 |
| Pico de memoria | 134 MB | 134 MB |
| HTML renderizado | ~178 KB | ~178 KB |
| Snapshot Livewire | 308 B | 308 B |

Primera ejecución «antes» (con otra carga en la máquina): 1.392 ms de BD en caliente; la variación entre ejecuciones es grande, por lo que **solo la reducción de consultas está demostrada**. La reducción de tiempo (~4-5 %) está dentro del ruido y no se declara como mejora.

Cambios: embudo de activación 5 consultas → 1 (subconsultas `EXISTS`), mapa de actividad sin `JOIN users` (la FK `viticulturist_id → users.id` garantiza la fila) ni `DATE()` sobre columna `date`. Resultados verificados con tests de caracterización (`DashboardMetricsTest`).

Caché: no añadida. El resto del coste (heatmap, geo, parcelas huérfanas, conteos) sigue siendo por render. Una caché de 5 min de estos agregados exigiría clave por contexto, invalidación (`refreshStats`) y aceptar datos de hasta 5 min; queda como propuesta.

## Pruebas
Ver `completed.md` (línea base de la suite de Admin).
