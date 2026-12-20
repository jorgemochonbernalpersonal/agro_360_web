# Ideas de producto para Admin (propuestas, nada implementado)

| Idea | Problema | Valor / usuarios | Complejidad | Riesgos | Dependencias | Prioridad |
|---|---|---|---|---|---|---|
| Registro de auditoría centralizado con filtros y exportación | Hoy `security_events` se ve en una lista simple | Trazabilidad para soporte y cumplimiento (admins) | Media | Volumen de datos, PII | índices (migración) | Alta |
| Alertas de calidad de datos (parcelas huérfanas, usuarios duplicados, tickets sin responsable) | El dashboard cuenta huérfanas pero no guía la acción | Menos trabajo manual (admins) | Media | Falsos positivos | consultas nuevas | Alta |
| Bandeja de soporte con SLA y asignación por carga | Sin tiempos ni métricas de respuesta | Productividad de soporte | Media | Definir reglas de negocio | nuevo estado/campo = migración | Media |
| Reintento selectivo y por conexión de trabajos fallidos | `retryAll` todo-o-nada; se ignora la conexión | Operación segura de colas | Baja-Media | Colas compartidas | decisión sobre driver real | Media |
| Panel de salud con histórico | Salud solo muestra el instante actual | Detectar degradación | Media | Almacenamiento | tabla nueva | Media |
| Caché por contexto de los agregados del dashboard | Render con 7 consultas por visita | Menos carga | Baja | Datos obsoletos ≤5 min | política de invalidación | Baja |
| Exportaciones asíncronas con auditoría | Exportar carga todo en memoria y no se audita | Escalabilidad y control de PII | Media | Jobs y almacenamiento | cola real | Media |
| Accesibilidad y responsive de tablas Admin | Sin revisión visual ejecutada | Uso en tablet | Baja | Ninguno | navegador local | Media |
