# Contrato REST propio — namespace `aralia/v1`

**Feature**: [../spec.md](../spec.md) · **Fecha**: 2026-11-03 · **Versión**: 3

Reglas comunes a todos los endpoints:
- Solo HTTPS. Respuestas JSON. Sin datos personales en la URL.
- Todo lo que modifica el carrito usa la **Store API de WooCommerce** (nonce por cabecera renovado en cada respuesta, compatible con páginas en caché, R-21). Los endpoints `aralia/v1` que modifican datos exigen nonce de WP (`X-WP-Nonce`) obtenido en tiempo de ejecución o la clave del pedido; sin ellos → `403` (CSRF).
- **Ningún** endpoint acepta precio, total, descuento ni costo desde el cliente; el servidor los calcula (FR-053).
- Errores: `{ "code": "<slug>", "message": "<texto de marca para la clienta>" }` sin detalles técnicos.
- Límites de frecuencia por IP + sesión (R-12): `429` con `Retry-After`.
- Endpoints públicos de lectura sin sesión (`fullface`, `sets`, `search/suggest`, `availability`): cacheables 60 s y purgados por etiqueta. Los de sesión o pedido nunca se cachean.

---

## 1. "Agregar todo" — `POST /wc/store/v1/cart/extensions` con `namespace: "aralia"`
Extensión oficial de la Store API (`ExtendSchema::register_update_callback`). Agrega un set, un Full face o un neceser como líneas separadas agrupadas. El cuerpo va en `data`:

**Request**
```json
{
  "source": "set" | "fullface" | "neceser",
  "source_id": 123,                       // set_id | brand term_id | neceser product_id
  "tone": "canela",                       // opcional; obligatorio si alguna pieza depende del tono
  "omit_steps": ["pestanas"],             // opcional (Cambiar piezas: quitar)
  "swaps": { "labios": 456 },             // opcional (Cambiar piezas: misma marca/paso o mismo paso)
  "neceser": { "vinyl_text": "Valen", "vinyl_color": "dorado", "size": "unico", "pieces": [11,12], "no_return_ack": true }
}
```
**Validaciones**: `source_id` existente y visible; para `fixed` se agrega 1 línea del producto del set; `swaps` solo con productos del mismo paso (y misma marca en Full face); stock disponible por pieza; si falta `tone` y alguna pieza lo requiere → `409 tone_required` con la lista de pasos; neceser: reglas de `data-model.md`; ≤ 6 piezas.
**Response 200**
```json
{ "group_id": "uuid", "lines_added": 5, "skipped": [{"step":"ojos","reason":"soldout","alternative_id":789}], "cart": { /* Store API cart */ } }
```
Si el tono elegido está agotado en un paso: el paso va en `skipped` con `reason: "tone_soldout"` y `alternatives: [{variation_id|product_id}]` (otro tono de la misma pieza u otra pieza de la misma marca y paso).
**Errores** (`RouteException`): `409 tone_required`, `409 soldout` (sin alternativa), `422 invalid_swap`, `422 invalid_vinyl_text`, `429`.
**Analítica**: emite `add_set` (servidor) con `event_id`.

## 2. `GET /aralia/v1/fullface`
Lista de looks elegibles. **Response**: `{ "visible": true, "looks": [{ "brand": {"slug":"atenea","name":"Atenea"}, "url": "/full-face/atenea", "image": "...", "steps": [{"step":"piel-corrector","product_id":1,"name":"...","price":45000,"requires_tone":true}], "total": 210000 }] }`. Nunca expone el número de marcas como texto; `visible=false` si < 2 elegibles.

## 3. `GET /aralia/v1/fullface/{brand_slug}`
Un look; `404` si la marca no es elegible u oculta.

## 4. `GET /aralia/v1/sets/{id}`
Set con piezas, alternativas por paso, `price_total`, `price_separate`, `show_value_angle` (bool), `status`.

## 5. `GET /aralia/v1/search/suggest?q=`
`q` 2–60 caracteres. **Response**: `{ "categories": [{"name","url"}], "products": [{"id","name","brand","price","image","url"}] }` (máx. 3 + 6). Tolerante a errores (R-09). Rate limit 30/min/IP.

## 6. `POST /aralia/v1/stock-alert` — "Avísame cuando vuelva"
**Request**: `{ "product_id", "variation_id"?, "channel": "email"|"sms", "contact", "consent": true, "turnstile_token" }`.
**Validaciones**: Turnstile válido; `consent` true; correo RFC / celular colombiano `^3\d{9}$`; producto agotado; deduplicación por (producto, variación, contacto).
**Response**: `202 { "status": "ok" }` (misma respuesta si ya existía, para no filtrar existencia). Correo: el enlace `GET /stock-alert/confirm?t=…` muestra el formulario. El `POST /stock-alert/confirm` con el campo de formulario `t` consume la credencial. SMS: el mismo POST recibe JSON con `product_id`, `variation_id` opcional, `contact` y `code`. El SMS incluye un enlace firmado con `u` que abre un formulario de baja. El POST de ese formulario revoca el consentimiento y elimina únicamente el aviso vinculado.

## 7. `POST /aralia/v1/early-access`
**Request**: `{ "email"?, "phone"?, "consent_marketing": true, "consent_sms"?: bool, "turnstile_token" }` (al menos uno de correo o celular). **Response** `202`. `GET /early-access/confirm?t=` abre un formulario y `POST /early-access/confirm` con el campo `t` confirma el correo. El enlace firmado caduca en 24 h. Las solicitudes solo por celular permanecen pendientes y se purgan después de siete días. La sincronización usa `ARALIA_BREVO_EARLY_ACCESS_LIST_ID` y envía únicamente el correo confirmado.

## 7b. `GET /aralia/v1/availability?ids=1,2,3`
Disponibilidad pública para páginas cacheadas: `{ "<id>": { "in_stock": true, "low": false } }` (`low` = stock ≤ umbral, FR-071). Acepta hasta 48 IDs en la URL y devuelve únicamente productos y variaciones públicos. Si la respuesta incluye todos los IDs solicitados, la caché compartida conserva el resultado 60 s y el navegador lo revalida. `CacheInvalidator` purga por etiqueta del producto. Las respuestas parciales y las limitadas por IP (120 peticiones por minuto al origen, `429` con `Retry-After`) se envían con `no-store`. La respuesta contiene solo dos indicadores booleanos por ID.

## 8. `POST /aralia/v1/order-status`
Cuerpo `{ "order", "key" }`. Para la página "Gracias" mientras se espera la confirmación del evento. Requiere `order_key` (no adivinable) **y** la cookie de sesión de WooCommerce con la que se creó el pedido; sin datos personales en la URL; **nunca** cambia el estado. **Response**: `{ "status": "pending"|"paid"|"declined_retry"|"expired"|"nostock"|"payment_review" }` (`declined_retry` = último intento rechazado, pedido aún `pending`; `payment_review` = pedido cancelado con un pago tardío retenido que Sara está revisando). Rate limit 20/min.

## 8b. `POST /aralia/v1/payment-attempt` — pista desde el callback del widget
**Request**: `{ "order_id", "order_key", "reference", "transaction_id" }`. Orden de comprobaciones: límite grueso por IP (60/min) → clave del pedido (`403` uniforme) → límite por pedido+IP (10/min, `429` con `Retry-After`) → `reference` debe ser un intento del pedido y el id debe tener formato válido (`400`). **La pista se verifica contra la API de Wompi**: `valid` (existe y es de este intento: misma referencia, monto y `COP`) → se guarda como pista en `hint_transaction_ids` (NO pasa a ser `transaction_id`: ese lo fija solo el evento firmado de Wompi o la conciliación, porque la consulta pública de Wompi es global); `unknown` (la API no responde o aún no la conoce) → igual, como pista. Hasta 3 pistas por PEDIDO (con 3 llenas se descarta la nueva, nunca se expulsa una anterior); `invalid` (existe pero es de otro pedido, monto o moneda) → `202` uniforme sin guardar (el endpoint no sirve para sondear ids). Si el pedido ya no está `pending` → `202` sin consultar a la API. Además del límite por pedido+IP hay un tope de 30/min por pedido (IPv6 por /64). Escribe bajo el candado del pedido y sobre el pedido recargado de la base de datos. Encola la conciliación inmediata y **nunca** cambia estados. `202`.

## 8d. `POST /aralia/v1/order-pay/open` — abre un intento de pago (order-pay propio)
**Request**: `{ "order_id", "order_key" }`. Lo hace `order-pay.js` al cargar la página de pago (la página `GET` no tiene efectos). Límites: 30/min por IP y 10/min por pedido+IP (este último solo con clave válida). Las consultas a la API de Wompi se hacen ANTES del candado (dentro solo los ids nuevos); bajo el candado del pedido y con el pedido recargado de la base de datos decide y, si procede, crea el intento `<pedido>-<n>` (n = mayor existente + 1; se reutiliza el último sin transacción de menos de 60 s) y extiende la reserva. **Response** `200`: `{ "state": "open", "reference", "cents", "currency": "COP", "public", "signature", "redirect", "expires_in" }` (la firma de integridad se calcula en el servidor; `expires_in` en segundos) o `{ "state": "expired"|"paid"|"blocked"|"processing"|"unavailable"|"other" }`. `blocked`: 30 aperturas en la última hora, 5 rechazos en la última hora o más de 10 rechazos por hora desde el origen. `processing`: un intento tiene un pago PENDIENTE o APROBADO de este mismo intento, o no se pudo verificar, o la API aún no refleja una transacción verificada de menos de 10 min (una pista que la API no conoce (o es de otro pedido) no bloquea; una que la API reconoce como de este intento y PENDING/APPROVED sí). `Cache-Control: no-store`; sin CORS.

## 8c. `POST /aralia/v1/order-again` — "Volver a mi carrito"
**Request**: `{ "order_id", "order_key" }`. Orden de comprobaciones: límite por IP (30/min) → clave del pedido (`403` uniforme) → misma sesión de WooCommerce que creó el pedido (`403` uniforme) → límite por pedido+IP (10/min, `429`) → clienta registrada sin nonce de REST (`401 aralia_nonce_required`, sin tocar nada) → carrito disponible (`503`) → candado del pedido (`503` si está ocupado).
- **`pending`**: solo si TODOS los intentos están cerrados (`DECLINED`/`ERROR`/`VOIDED`; un `OPENED` sin id ni pistas solo si lleva más de 2 h) y el último está rechazado. Ante cualquier duda (intento sin estado, id sin estado final, pistas, `PENDING`, `APPROVED`) → `409` y el pedido no se toca (puede haber un pago en curso). Si pasa, se cancela por la máquina de estados (actor sistema; el stock se restaura; `_ara_cancel_reason = order_again` y `_ara_order_again_at`).
- **`cancelled`**: se permite salvo con un pago que puede llegar (`PENDING`, `APPROVED`, id sin estado final o pistas → `409`). Se anota `_ara_order_again_at`; si el pago llega tarde, el guard NO revive el pedido: lo RETIENE (`LateHold`, `late_held`) y alerta `late_after_reorder` (puede haber dos pedidos pagados); Sara decide con `wp aralia late-hold`.
- Pagado u otro estado → `409`.
**Respuesta `200`**: `{ "cart": [{product_id, name, quantity}], "count", "skipped": [{product_id, reason}], "adjusted": [{product_id, requested, quantity}], "payment_may_arrive": bool, "cart_url" }`. El carrito se REEMPLAZA por el del pedido, con precios y stock actuales (cantidad ajustada al stock → `adjusted`; lo no disponible → `skipped`). `name` ya viene sin HTML; el front debe pintarlo con `textContent`. `payment_may_arrive`: el widget se abrió hace menos de 2 h: el front avisa de que, si el pago se completa, el pedido anterior también quedaría pagado.

## 9. Endpoints de administración (`manage_woocommerce`, nonce, auditados)
- `POST /aralia/v1/admin/orders/{id}/packed` — `{ "photo_id" }` → `ara-packed` + correo con foto.
- `POST /aralia/v1/admin/orders/{id}/shipped` — `{ "carrier", "tracking" }` → `ara-shipped` + correo/SMS.
- `POST /aralia/v1/admin/orders/{id}/refund-log` — `{ "type": "refund_total"|"refund_partial"|"reversal", "amount", "reason", "wompi_ref", "restock": bool }` → solo **registra** (no llama a Wompi, FR-058); `refund_total` → `refunded`; `reversal` → `ara-reversed`; `refund_partial` no cambia el estado.
- `POST /aralia/v1/admin/orders/{id}/resolve-nostock` — `{ "replacements": {item_id: product_id} }` o `{ "refund_total": true }` (R-24).
- `POST /aralia/v1/admin/orders/{id}/delivered` → `completed`.
- `POST /aralia/v1/admin/fullface/{brand}` — `{ "visible", "order", "featured", "pins": {step: product_id} }`.

Todas las transiciones pasan por la máquina de estados (data-model §3).

---

## 10. Endpoints que se **deshabilitan o restringen**
- `GET /wp/v2/users` y archivos de autor públicos → `404` (I-7).
- XML-RPC → deshabilitado.
- `wc/store/v1/products` y `wc/v3/*`: verificar que `_ara_cost` no aparece (prueba I-3).
- Acciones de reembolso/anulación del gateway Wompi en el panel → retiradas (H7).
