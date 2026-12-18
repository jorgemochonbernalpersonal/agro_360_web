# AGRO-BILLING-MOBILE-COMPATIBILITY-01 — Compatibilidad del cliente móvil con el contrato económico

Rama `staging`, HEAD `41dcce82`. Fecha 2026-12-18. **Investigación y diseño: no se modificó código, tests, configuración ni el cliente móvil.** Documentos hermanos: `agro-billing-historical-compatibility-01.md`, `agro-billing-numbering-design-01.md`, `agro-billing-u4-report-01.md` (§8), `agro-billing-economic-contract-01.md`.

Etiquetas: **[LEC]** leído · **[DED]** deducido · **[NV]** no verificable con lo disponible · **[REC]** recomendación · **[ABIERTO]** decisión del propietario.

## 1. Resumen

1. **El cliente móvil está disponible localmente** (`C:\Users\berna\Desktop\agro_365_mobile`, Kotlin Multiplatform, `versionName 1.3.1`, `versionCode 11`, último commit `4103974`) y se leyó sin tocarlo, sin compilar ni instalar dependencias [LEC].
2. **Veredicto: compatible con condiciones, sin cambios obligatorios en el cliente.** El cliente no hace aritmética económica: el usuario teclea base, tipo y total; el cliente convierte cada texto con `toDoubleOrNull()` y lo serializa tal cual. Por eso no aparece el ruido de coma flotante (`19.990000000000002`) que preocupaba al cerrar U4 [LEC/DED].
3. **El cliente solo usa facturas planas** (`/winery/invoices`, sin líneas). Las líneas de `product_sale` las crea únicamente la web [LEC].
4. **Hallazgo no previsto:** en `PUT` el servidor **ya ignora** `subtotal` y `total_amount` (no son reglas válidas del `FormRequest`); solo `tax_rate` cambia algo. La pantalla de edición móvil muestra y envía una base que el servidor descarta, con o sin motor [LEC].
5. **Tres comportamientos del cliente que el motor volvería visibles** (§5): envía siempre `subtotal: 0.0` y `total_amount: 0.0` aunque estén en blanco; un tipo vacío se omite y el motor exige `tax_rate` cuando hay `subtotal`; una coma decimal puede convertirse en `null` en silencio [NV en dispositivo].
6. **Recomendación:** un único contrato (número JSON decimal exacto, servidor autoritativo), sin versionar la API ni dividir la activación. Mejoras opcionales del cliente en su propio repositorio (§7).

## 2. Qué se leyó [LEC]

Rutas relativas a `composeApp/src/commonMain/kotlin/com/agro365/`.

| Tema | Evidencia |
|---|---|
| Tipos de los importes en la petición | `data/remote/dto/WineryRequestDto.kt:238-262`: `subtotal`, `taxRate`, `totalAmount` son `Double` (en `Create` con valor por defecto `0.0`; en `Update` anulables) |
| Tipos en la respuesta | `data/remote/dto/WineryDto.kt:152-168`: `subtotal`, `taxRate`, `taxAmount`, `totalAmount` son `Double?` |
| Endpoints | `data/remote/service/WineryService.kt:180-231`: listar, ver, crear, actualizar y borrar `/winery/invoices`; ningún endpoint de líneas |
| Entrada del usuario | `ui/screens/register/FormComponents.kt:337-359`: texto libre con teclado decimal; sin saneado de coma ni límite de decimales |
| Conversión | `ui/screens/register/CreateInvoiceSheet.kt:123-125` y `EditInvoiceSheet.kt:165-167`: `toDoubleOrNull()` de cada campo |
| Relleno al editar | `EditInvoiceSheet.kt:29-31`: `invoice.subtotal?.toString()` (cadena de `Double`) |
| Valores por defecto | `data/repository/WineryRepositoryImpl.kt:191-192`: `subtotal ?: 0.0`, `totalAmount ?: 0.0` en alta |
| Serialización | `data/remote/ApiClient.kt:38-43`: `encodeDefaults = true`, `explicitNulls = false`, `ignoreUnknownKeys = true` |
| Errores 422 | `data/remote/ApiResult.kt:148-175`: toma el primer mensaje de cada campo de `errors` y descarta los que parecen claves de traducción; las mutaciones no se reintentan |
| Sin cola sin conexión | no existe cola de mutaciones pendientes; `SessionStore` solo persiste sesión y permisos |
| Visualización | `ui/components/ScreenUtilities.kt:40` (`fmtDec`, `roundToLong`): solo presentación. `FormatUtils.toFormattedEuros` trunca y falla con `19.99`, pero **no tiene usos** |
| Versión | `ApiClient.kt:64` envía `X-App-Version`. El servidor **no lo lee** (búsqueda en `app/`, `routes/`, `config/`) |

## 3. Matriz del contrato económico móvil

| Concepto | Representación en el cliente | Aritmética | Serialización |
|---|---|---|---|
| Cantidades y precios unitarios | no existen (no hay líneas) | — | — |
| Descuentos | no existen | — | — |
| Base (`subtotal`) | texto → `Double?`; alta envía `0.0` si falta | ninguna | número JSON |
| Tipo (`tax_rate`) | texto → `Double?`; por defecto `"21"` en alta | ninguna | número JSON; `null` se omite |
| Total (`total_amount`) | texto tecleado → `Double?`; alta envía `0.0` si falta | **ninguna: no se calcula** | número JSON |
| Retenciones | no existen en esta pantalla | — | — |
| Negativos y cero | el campo admite el signo menos [DED]; `0` es válido | — | el servidor exige `min:0` |

El servidor lee la respuesta como `Double?`: `InvoiceResource` emite `float` (`app/Http/Resources/Api/InvoiceResource.php:25-28`) [LEC por informe de consumidores].

Representación de `Double` en JSON: `kotlinx.serialization` escribe la forma más corta que reproduce el valor. Un `19.99` tecleado se envía como `19.99`; un valor de 10.000.000 o más puede enviarse como `1.0E7`, JSON válido. El adaptador lo acepta: `JsonNumber::fromJsonNumber` recibe un `float` de PHP y comprueba que `sprintf('%.nF')` lo reproduce exactamente (`app/Services/Billing/Economics/JsonNumber.php:9-19`) [LEC]. La forma `1.0E7` no se probó ejecutando [NV].

## 4. Comportamiento ante el motor (por inspección, sin ejecutar el cliente)

| Acción del usuario | Con motor apagado | Con motor encendido |
|---|---|---|
| Alta con base `100,5` escrita con punto y tipo 21 | acepta | acepta (`100.5` es decimal exacto) |
| Alta con base de 3 decimales (`10.005`) | acepta y redondea a 3 | **422** en `subtotal` con mensaje legible |
| Alta con el tipo vacío | acepta (sin IVA) | **422** en `tax_rate`: «ausente» no es «cero» |
| Alta con base en blanco | crea con `0` | crea con `0` si hay tipo (`subtotal: 0.0` enviado por defecto) |
| `total_amount` tecleado | se descarta y se recalcula | se descarta |
| Edición de la base | **ignorada** (no es regla válida) | ignorada |
| Edición del tipo (2 decimales) | recalcula | recalcula con motor |
| Edición del tipo con 3 decimales | acepta | **422** (corrección de `20b2735f`) |
| Factura plana antigua con tercer decimal, cambiar solo el estado de pago | acepta | **422** si la petición recalcula (requisito de activación de U4; ver el documento histórico) |

La última fila es la única que bloquea un uso legítimo; se trata en `agro-billing-historical-compatibility-01.md`.

## 5. Riesgos concretos del cliente [DED salvo indicación]

1. **Coma decimal.** `"19,99".toDoubleOrNull()` devuelve `null` en Kotlin. Con el teclado decimal de un dispositivo en español, el usuario podría teclear coma; el alta enviaría entonces `subtotal: 0.0` sin aviso. Es anterior al motor y no depende de él [NV: no se probó en dispositivo].
2. **Base enviada y descartada en edición.** La pantalla ofrece editar un valor que el servidor ignora. No es un defecto del motor; es una discrepancia de contrato [LEC].
3. **`total_amount` es un campo huérfano.** El usuario lo teclea y el servidor siempre lo recalcula [LEC].
4. **Mensajes de error.** El cliente muestra el primer mensaje por campo; los de `EconomicInputMessages` están en español y no son claves de traducción, por lo que pasan el filtro [LEC/DED].
5. **Versiones en circulación.** No hay forma de saber qué versiones usan los usuarios [NV]. El servidor no registra `X-App-Version`.
6. **iOS.** El mismo código común se compila para iOS; el comportamiento de `Double.toString` y de `toDoubleOrNull` en Kotlin/Native no se comprobó [NV].

## 6. Consumidores de `product_sale`

| Consumidor | Contrato de entrada | Decimales | Validación | Motor | Persistencia | Compatibilidad | Pendiente para activar |
|---|---|---|---|---|---|---|---|
| Venta de producto web (Create/Edit, `ProductSaleService`) | Livewire, líneas con cantidad, precio, descuento, `tax_id` | cadena del formulario | `EconomicItemRules` con `PRODUCT_SALE` | adaptador (`totals`) | líneas y cabecera, `subtotal` = bruto | total | revisar PDF, rectificación y exportaciones |
| Albarán rápido (`WithQuickInvoiceModal`) | mismas líneas | cadena | mismas reglas | adaptador | igual | total | igual |
| API móvil venta de vino (`Api\Winery\InvoiceController`) | JSON plano: `subtotal`, `tax_rate`, `total_amount` | número JSON exacto | `WineSaleApiTotals`, 422 en el campo | adaptador (`flat`/`totals`) | cabecera; `subtotal` = bruto sin líneas | ver §4 | cliente [NV], datos antiguos |
| Duplicado de venta de producto (`WithProductSaleListActions:135-165`) | copia columna a columna | — | — | **ninguno** | copia | hereda el original | confirmar que no recalcula |
| Rectificativa de bodega (`WithCorrectiveModal:118-156`) | copia con signo negado | — | — | **ninguno** | copia | hereda el original | contrato específico de rectificativas |

El albarán valorado (`delivery-note-valorado.blade.php`) solo lee. **Los cinco consumidores pueden compartir el adaptador sin fórmulas nuevas**: el adaptador ya cubre líneas y documento plano. La copia y la rectificación no calculan; reproducen importes [LEC]. No se amplía el selector.

## 7. Alternativas de transición

| # | Alternativa | Compatibilidad | Exactitud | Complejidad | Mantenimiento | Clientes antiguos | Reversión | ¿Toca el cliente? |
|---|---|---|---|---|---|---|---|---|
| 1 | Conservar el contrato actual (número JSON decimal exacto) | total con el cliente 1.3.1 por lectura | exacta si el número es decimal exacto | mínima | un contrato | funcionan | apagar el selector | no |
| 2 | Representación decimal explícita (cadena `"100.50"`) | exige cliente nuevo | exacta por construcción | media | dos formas de entrada si se mantiene la antigua | hay que seguir aceptando números | desactivar la forma nueva | sí |
| 3 | Ampliar de forma retrocompatible: aceptar número **o** cadena | total | exacta | baja en el servidor | una regla de entrada con dos sintaxis | funcionan | quitar la cadena | opcional |
| 4 | Versionar la API (`/v2`) | clientes antiguos intactos | exacta | alta | dos contratos vivos | permanecen en `/v1` | retirar `/v2` | sí |
| 5 | Separar la activación web y móvil | depende | igual | **alta**: exige un identificador nuevo de flujo | segundo mecanismo de selección | intactos | volver a unir | no |

## 8. Recomendación

**[REC] Alternativa 1 como contrato único, con la 3 como ampliación aditiva futura si hiciera falta.**

- El contrato a largo plazo: base, tipo e importes como **decimales exactos con los decimales de la escala** (importes 2, tipos 2, precios 4, cantidades 3); el servidor es la única autoridad del total y descarta el del cliente. Eso es lo que ya hace el servidor encendido.
- No versionar: el cliente 1.3.1 no calcula, así que no hay motivo técnico demostrado para una `v2` (alternativa 4).
- No separar web y móvil (alternativa 5): obligaría a crear un identificador de flujo adicional y sería una segunda arquitectura de selección, que el encargo prohíbe.
- La alternativa 2 solo se justificaría si una verificación en dispositivo demostrara que algún cliente genera ruido de coma flotante [NV]. La 3 la dejaría preparada sin romper a nadie.
- **Mejoras opcionales en el repositorio móvil (no obligatorias para activar):** aceptar coma decimal y normalizar a punto antes de convertir; no enviar `subtotal: 0.0` ni `total_amount` por defecto; quitar o hacer efectivo el campo de base en edición; limitar a 2 decimales al teclear; resaltar el error del campo. Se proponen, no se hacen.
- **Dependencia:** `product_sale` seguirá conmutando web y móvil a la vez. Esto es aceptable porque el contrato es compatible; la activación sigue sin autorizarse.

## 9. Requisitos de aceptación antes de activar `product_sale`

1. Comprobar en dispositivo (Android e iOS) qué se envía al teclear `19,99`, `19.99`, `10000000` y un campo vacío. [NV, pendiente]
2. Prueba de contrato del servidor con las cargas reales de `CreateInvoiceRequest` y `UpdateInvoiceRequest`, incluidos `subtotal: 0.0`, `total_amount: 0.0`, `tax_rate` omitido y `1.0E7`. [REC]
3. Decidir cómo se tratan las ediciones sin cambio económico (ver documento histórico).
4. Registrar `X-App-Version` en el servidor (solo lectura de la cabecera, para diagnóstico) antes de activar, si se quiere saber qué versiones se ven afectadas. [ABIERTO]
5. Confirmar con el propietario la versión mínima soportada. [ABIERTO]

## 10. Decisiones pendientes

| Id | Pregunta | Quién |
|---|---|---|
| M1 | ¿Se acepta el contrato único de la alternativa 1 (decimal exacto, servidor autoritativo)? | propietario |
| M2 | ¿Se corrigen en el cliente la coma decimal y los valores por defecto, en su repositorio y calendario? | propietario |
| M3 | ¿Se registra la versión del cliente en el servidor antes de activar? | propietario |

## 11. Limitaciones

Lectura del código, sin ejecutar el cliente, sin dispositivos y sin acceso a servicios reales ni credenciales. El comportamiento en pantalla y en iOS es deducido. Cualquier otra pantalla del cliente que envíe importes (compra de uva, venta de cosecha) queda fuera de alcance.

## 12. Qué debes aprender

1. **Una cifra correcta en pantalla no garantiza un JSON exacto**, pero aquí la garantía viene de otra cosa: el cliente no calcula, solo transmite lo tecleado. Conviene comprobar de dónde sale un número antes de temer su representación.
2. **Un campo que el servidor ignora es una mentira del contrato.** La base editable en el móvil no hace nada; descubrirlo exige leer ambos lados.
3. **«Ausente» y «cero» deben distinguirse en el contrato.** Por eso el valor por defecto `0.0` del cliente y el `null` omitido del tipo necesitan una regla clara.
4. **Antes de versionar una API hay que demostrar la incompatibilidad.** Versionar sin prueba crea dos contratos que mantener.
5. **Una cabecera de versión que nadie lee no sirve para decidir.** `X-App-Version` se envía y se pierde.
