# AGRO-BILLING — Discrepancia en la compra de uva (D5/D6) y preguntas para revisión fiscal

Estado: análisis por lectura estática. No se ha cambiado código ni test. No se inventa ninguna regla fiscal. No certifica cumplimiento legal. Fecha: 2026-12-18.
Etiquetas: [LEC] leído, [EJEC] ejecutado, [DED] deducido, [NV] no verificable, [ABIERTO] decisión pendiente.

## 1. La discrepancia

Prueba: `tests/Feature/Api/Winery/GrapePurchaseInvoiceApiTest.php::test_store_computes_totals_from_items` (líneas 93-106) [LEC][EJEC].

| | Prueba espera | Código calcula (ejecutado) |
|---|---|---|
| Subtotal | 850,00 | 850,00 |
| «Impuesto» | 178,50 (comentario: «IVA 21 % = 178.5») | 178,50 |
| Total | 1028,50 (= subtotal **+** impuesto) | 671,50 (= subtotal **−** impuesto) |

El código y la prueba coinciden en el importe del impuesto (21 % de 850) y en el subtotal. Difieren en el signo con el que ese importe afecta al total. No difieren en la aritmética sino en el significado del 21 %.

Segunda prueba preexistente relacionada con el mismo flujo: `test_destroy_paid_invoice_returns_422` espera 422 al borrar una liquidación con `payment_status='paid'`; el controlador solo comprueba `status === 'draft'` (línea 159 del controlador), y la prueba deja la factura en borrador marcándola pagada, así que devuelve 200 [LEC][EJEC]. Es otra ambigüedad (¿un borrador «pagado» es borrable?), distinta del signo.

## 2. Qué dice el código [LEC]

- Documento: `invoice_type = 'grape_purchase'`, constante en `Api\Winery\GrapePurchaseInvoiceController`.
- Emisor (propietario del registro, `invoices.user_id`): el usuario Bodega autenticado (`'user_id' => $user->id`, línea 102).
- Comprador: la bodega (mismo `user_id`).
- Vendedor: el viticultor vinculado (`viticulturist_id`); la API rechaza con 422 a un viticultor no vinculado (prueba existente, en verde).
- Estado inicial: `draft`, `payment_status = 'unpaid'`. El número se autoasigna con `InvoicingSetting::generateAndIncrementInvoiceCode()` si no llega.
- Conceptos calculados por línea (`InvoiceItem::booted`, líneas 132-158): `subtotal = cantidad × precio` (con descuento), `tax_amount = tax_base × tax_rate / 100`. Para `grape_purchase` y `harvest_sale` se trata como retención: `total = subtotal − tax_amount`; para el resto, `total = subtotal + tax_amount`.
- Cabecera (`recalculateInvoiceTotals`, líneas 313-327): `total_amount = subtotal − tax_amount`. El comentario del código afirma «grape_purchase lleva retención IRPF, no IVA … misma convención que `InvoiceService::calculateIrpfTotals` — ver fix #6».
- Misma convención en `InvoiceService::calculateIrpfLine/Totals`, usados por `GrapePurchaseService`, `ProducerInvoiceService` y los formularios Livewire de venta de cosecha [LEC].
- Representación: el campo de impuesto (`tax_rate`, `tax_amount`) se reutiliza para la retención; no hay columna separada de «retención». El mismo campo significa IVA en otros tipos y retención en estos. [DED] Es la raíz de la ambigüedad.
- Un test de VeriFactu (`VerifactuServiceTest::test_grape_purchase_falls_back_to_viticulturist_nif`) también falla hoy con `Undefined array key "xml"` [EJEC]; no se ha analizado su causa. No proponer tocar VeriFactu sin saber su propósito.

## 3. Qué dice la prueba [LEC]

El comentario de la prueba usa literalmente «IVA 21 %» y suma. El `validPayload` de la prueba envía una línea de 1000 × 0,85 con `tax_rate` 21 [DED por el resultado 850/178,5; el payload completo no se ha reproducido aquí]. La prueba es anterior a la convención de retención (el código cita «fix #6» y «fix #11» de una auditoría) [DED, no verificado en historial].

## 4. Hipótesis (ninguna confirmada)

| Hipótesis | Qué implicaría | Evidencia a favor | Evidencia en contra |
|---|---|---|---|
| H1. Es retención deducida | El 21 % es un porcentaje que se descuenta al viticultor; el test está obsoleto | Código, comentarios y tres servicios coherentes | Un 21 % es una cifra típica de IVA, no de retención; no hay etiqueta clara en BD |
| H2. Es IVA (repercutido) sumado | El test es correcto y el código está mal | Test, comentario del test, valor 21 | El código lo trata como retención de forma deliberada y repetida |
| H3. Dos conceptos distintos | La liquidación necesita IVA y retención por separado con tasas propias, y hoy se confunden en un solo campo | Un único campo con doble significado | Requiere decisión fiscal y cambio de esquema (no autorizado) |
| H4. Depende del vendedor | El tratamiento cambia según el régimen del viticultor | Existen regímenes agrícolas distintos | Ningún campo del código lo modela [NV] |

No se elige ninguna: es una cuestión fiscal, no matemática.

## 5. Qué información falta

- Qué valores reales de `tax_rate` se guardan en liquidaciones de uva en producción (no se consultan datos reales).
- Qué esperan los usuarios y qué muestra el PDF/JSON al cliente móvil (PDF y cliente móvil no leídos en U1).
- Régimen fiscal de cada viticultor vendedor en el sistema (¿existe el dato?).
- Si el documento debe llamarse factura, autofactura, liquidación o similar, y quién debe emitirlo jurídicamente.

## 6. Preguntas para la revisión fiscal independiente

A. Naturaleza del documento
1. ¿Cómo debe calificarse jurídicamente el documento por el que una bodega compra uva a un viticultor: factura del vendedor, autofactura emitida por el comprador, liquidación, otro?
2. ¿Qué menciones obligatorias debe llevar (expresión de autofactura, identificación de las partes, fecha de operación vs. fecha de expedición)?
3. ¿Es necesario el consentimiento previo o un acuerdo entre las partes para que la bodega emita en nombre del viticultor, y cómo se acredita?

B. Impuestos y retenciones
4. ¿Qué impuestos y retenciones aplican a esta operación según el tipo de vendedor (persona física en régimen agrario, sociedad, otros regímenes)?
5. ¿El porcentaje que el sistema guarda hoy como `tax_rate` en estas liquidaciones debe ser IVA, retención a cuenta, compensación de régimen especial u otro? ¿Pueden coexistir varios en el mismo documento?
6. ¿Sobre qué base se calcula cada uno (base tras descuento, importe con impuestos, otra)?
7. ¿Qué tipos o porcentajes son admisibles y desde qué fecha (necesario para validar el rango y versionar tasas)?
8. ¿El total a pagar al vendedor es base más impuesto menos retención, y en qué orden se muestran?

C. Redondeo
9. ¿Qué regla de redondeo y a qué nivel (línea, tipo impositivo, documento) es la correcta o aceptable?
10. ¿Existe un criterio para empates de medio céntimo?

D. Rectificación y anulación
11. ¿Cómo debe rectificarse una liquidación ya emitida: por diferencias o por sustitución? ¿Qué datos mínimos debe llevar la rectificativa?
12. ¿Se puede borrar una liquidación en borrador que ya figura como pagada, o solo anularla?

E. Numeración y series
13. ¿Debe la liquidación de compra tener una serie propia y correlativa? ¿Qué consecuencias tienen los huecos?
14. ¿La numeración es por emisor (bodega) o por vendedor?

F. Conservación y registro
15. ¿Qué plazos y condiciones de conservación e inalterabilidad aplican a estos documentos?
16. ¿Qué relación tienen con la obligación de registros de facturación y con VeriFactu (que hoy está fuera de alcance)?

G. Datos históricos
17. Para liquidaciones ya emitidas con el criterio actual, ¿hay que reexpresarlas, rectificarlas o conservarlas tal cual?

## 7. Qué NO se hace

- No se cambia ni el test ni el código.
- No se decide cuál es correcto.
- Hasta tener respuesta, el motor común (U2) no debe heredar `tax_rate` con doble significado: debe modelar `impuesto` y `retención` como conceptos separados o dejar el tipo de documento bloqueado [REC].
- Cuándo se resuelva, corregir la prueba o el código será una unidad aparte con autorización expresa.

## 8. Versión para asesor (2026-12-18)

La versión utilizable por un asesor independiente, con ejemplos ficticios y preguntas agrupadas por decisión de software, está en `agro-billing-fiscal-brief-01.md`. Este documento sigue siendo el análisis técnico.
