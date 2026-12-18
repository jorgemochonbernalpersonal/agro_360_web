# Consulta para revisión fiscal independiente — compra de uva y liquidaciones (Agro360)

Documento para un asesor fiscal. No contiene una opinión fiscal ni certifica cumplimiento legal. Toda cifra y nombre son ficticios. Fecha: 2026-12-18.
Contexto técnico y trazabilidad: `agro-billing-fiscal-questions-01.md` (análisis del código) y `agro-billing-u2-design-01.md`.

## 1. Qué necesitamos de usted

Que indique, para cada pregunta de §6, cuál es el tratamiento correcto o aceptable y con qué fundamento. Con sus respuestas se parametriza el software; el software no decide ninguna regla fiscal por su cuenta. Hoy el código aplica un criterio que nadie ha validado fiscalmente y una prueba automática antigua que contradice a ese criterio (§4).

## 2. Qué es Agro360 y qué papel tiene

Plataforma de gestión vitícola con varios perfiles de usuario: viticultor, productor, bodega y administración. Para facturación hace dos cosas distintas:

| Función | Descripción | Alcance de esta consulta |
|---|---|---|
| Emisión de documentos | El usuario crea, numera, emite y rectifica documentos (facturas de venta, liquidaciones de compra de uva, ventas de cosecha, ventas de producto) | Sí, es lo que condiciona el software |
| Gestión auxiliar | Cobros, existencias, albaranes, listados, PDF | Solo en lo que dependa de la emisión |

Funcionamiento sin VeriFactu: el sistema NO envía registros de facturación a la AEAT ni se conecta a ella, y no lo hará de forma automática. Existen campos y mecanismos relacionados con VeriFactu en el código cuyo propósito no está establecido; no se van a eliminar. Que el sistema funcione sin esa conexión no significa que cumpla ni que incumpla ninguna obligación: es una pregunta para usted (§6, grupo F).

## 3. Quién es quién en la compra de uva (según el software)

| Rol | Quién | Cómo se representa |
|---|---|---|
| Emisor del documento en el sistema | Bodega (usuario que lo crea) | `user_id` del registro |
| Comprador | La misma bodega | igual que el emisor |
| Vendedor | Viticultor vinculado a la bodega | `viticulturist_id`; la bodega no puede emitir a un viticultor no vinculado |

El software no guarda actualmente el régimen fiscal del viticultor vendedor [no verificado en el esquema completo]. Si la respuesta depende de ese régimen (agrario, general, sociedad, otros), hará falta añadir ese dato.

## 4. La discrepancia observada (ejemplo ficticio)

Línea: 1 000,000 kg × 0,8500 €/kg = **850,00 €**. El campo único «porcentaje de impuesto» vale **21,00**.

| | Prueba automática antigua | Código actual |
|---|---|---|
| Subtotal | 850,00 | 850,00 |
| Importe del 21 % | 178,50 | 178,50 |
| Total | **1 028,50** (suma 178,50) | **671,50** (resta 178,50) |

La prueba habla de «IVA 21 %» y suma. El código trata ese mismo 21 % como una retención y resta, con un comentario que lo declara deliberado. En el software un único campo se usa unas veces como IVA y otras como retención según el tipo de documento. No sabemos cuál es correcto; tampoco si deberían existir los dos conceptos en la misma liquidación, ni con qué porcentajes.

Segunda discrepancia, no fiscal pero relacionada: una liquidación en borrador marcada como pagada puede borrarse (el código solo mira si es borrador); una prueba antigua espera que se rechace. Ver pregunta 12.

## 5. Hipótesis que el equipo ha identificado (ninguna elegida)

| Hipótesis | Significaría |
|---|---|
| H1 | El 21 % es una retención que se descuenta al vendedor; la prueba está obsoleta |
| H2 | Es IVA que se suma; el código está mal |
| H3 | Son dos conceptos distintos (IVA y retención o compensación) con porcentajes propios, hoy mezclados |
| H4 | El tratamiento cambia según el régimen del vendedor |

Pueden existir otras. Le pedimos que no se limite a escoger una.

## 6. Preguntas, agrupadas por la decisión de software que condicionan

A. Qué documento es (condiciona textos, numeración y quién lo emite)
1. ¿Cómo se califica el documento por el que la bodega compra uva a un viticultor: factura del vendedor, autofactura, liquidación u otro?
2. ¿Qué menciones y datos obligatorios debe llevar (expresión específica, identificación de las partes, fecha de operación frente a fecha de expedición)?
3. ¿Hace falta acuerdo previo o consentimiento del vendedor, y cómo se acredita?
4. ¿Serie propia y correlativa? ¿La numeración es por emisor o por vendedor? ¿Qué consecuencias tienen los huecos?

B. Qué conceptos hay y cómo se calculan (condiciona el modelo de datos del motor)
5. ¿Qué impuestos, retenciones o compensaciones aplican según el tipo de vendedor? ¿Pueden coexistir varios en un mismo documento?
6. ¿Sobre qué base se calcula cada uno (base tras descuento, otro importe, un concepto sobre otro)?
7. ¿Qué porcentajes son admisibles y desde qué fecha (para validar rangos y versionar tipos)?
8. ¿El importe a pagar al vendedor es base más impuesto menos retención? ¿En qué orden y con qué denominación se muestra?
9. ¿Cómo se documenta una operación exenta o no sujeta, y qué información exige el desglose?

C. Redondeo (condiciona el algoritmo)
10. ¿Se redondea por línea, por tipo impositivo sobre la suma de bases o por documento? ¿Hay un criterio obligatorio o solo uno aceptable?
11. ¿Cómo se trata un empate de medio céntimo? El software hoy redondea hacia fuera de cero (0,005 → 0,01; −0,005 → −0,01) por línea.

D. Rectificación y anulación (condiciona el modelo de documentos)
12. ¿Cómo se rectifica un documento emitido: por diferencias o por sustitución? ¿Qué datos mínimos lleva la rectificativa y qué serie? Hoy se genera un documento con importes negados exactamente y numeración `R-AAAA-n`.
13. ¿Se puede borrar un borrador que ya figura como pagado, o solo anularlo?

E. Histórico
14. Para documentos ya emitidos con el criterio actual: ¿se conservan tal cual, se rectifican o se reexpresan?

F. Conservación y registro (condiciona inalterabilidad y registros)
15. ¿Qué requisitos de conservación, inalterabilidad, trazabilidad y registro aplican a estos documentos?
16. Si el sistema no se conecta a la AEAT ni envía registros: ¿qué obligaciones quedan a cargo del usuario y cuáles son compatibles con un uso auxiliar? ¿Qué debe advertir la aplicación al usuario?
17. ¿Qué requisitos técnicos o documentales (por ejemplo, formato de conservación, firma, huella, código) condicionan el diseño aunque el envío no se haga?

## 7. Datos que podemos aportar a su revisión (ficticios hasta que usted los pida)

- Ejemplos numéricos con cada hipótesis (1 000 kg × 0,85 €/kg, descuento 0 y 5 %, porcentajes que usted indique).
- PDF o JSON de una liquidación generada con el criterio actual (con datos de prueba).
- Descripción de los estados del documento (borrador, emitido, cobrado, anulado, rectificado).

No se han consultado datos reales para preparar este documento. Si desea conocer qué porcentajes se guardan hoy en producción, hace falta una autorización específica del propietario.

## 8. Lo que el software hará con sus respuestas

| Respuesta sobre | Efecto |
|---|---|
| B (conceptos) | Se parametriza qué conceptos y con qué signo recibe cada operación. El motor aritmético ya está diseñado para operar sobre conceptos explícitos |
| C (redondeo) | Se ajusta una única función de redondeo |
| A, D, E, F | Texto, numeración, rectificación y conservación de la unidad de emisión |

Hasta recibir sus respuestas, la compra de uva y la venta de cosecha conservarán el comportamiento actual solo por compatibilidad, sin darlo por correcto.
