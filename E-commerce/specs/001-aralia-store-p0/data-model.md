# Data Model — Aralía Beauty Store P0

**Feature**: [spec.md](./spec.md) · **Research**: [research.md](./research.md) · **Fecha**: 2026-11-03 · **Versión**: 3

Convenciones: `WC` = estructura nativa de WooCommerce; `CPT` = custom post type; `TAX` = taxonomía; `TBL` = tabla propia con prefijo `{$wpdb->prefix}aralia_`. Clasificación de datos (R/C/I/P) según `data-classification.md`.

---

## 1. Catálogo

### Producto — `WC product` (simple o variable)

| Campo | Almacenamiento | Validación | Clase | Origen |
|-------|----------------|------------|-------|--------|
| Nombre, descripción corta, cómo se usa, ingredientes | WC nativo / meta `_ara_how_to`, `_ara_ingredients` | obligatorio nombre | P | 8.1 |
| Categoría principal | TAX `product_cat` (Labios, Cejas, Pestañas, Ojos, Piel, Brochas, Accesorios) | exactamente 1 de las 7 de primer nivel | P | FR-002 |
| Subcategoría | TAX `product_cat` hija | obligatorio | P | 8.1 |
| Marca | TAX `product_brand` (nativo WC) | obligatorio, 1 | P | 8.1 |
| Depende del tono | meta `_ara_tone_dependent` (bool) | obligatorio; si true → producto **variable** por `pa_tono` | P | FR-019 |
| Familia de tono / subtono | atributo global `pa_tono` en variaciones; subtono en term meta | obligatorio si depende del tono | P | FR-068 |
| Color | atributo global `pa_color` | ≥ 1 | P | 8.1 |
| Look | atributo global `pa_look` (natural, clásico, noche, atrevido) | ≥ 1 | P | 8.1 |
| Secciones | TAX `aralia_seccion` | opcional | P | 4.3 |
| Paso de Full face | TAX `aralia_paso` (7 términos fijos) | obligatorio si puede entrar en Full face | P | FR-032 |
| Combina con | WC `cross_sell_ids` | exactamente 2 | P | FR-016 |
| Costo | meta privada `_ara_cost` (no registrada en REST, excluida de feeds) | número ≥ 0 | **I** | FR-067 |
| Precio, stock | WC nativo (`_price`, `_stock`, gestión de stock **activada siempre**) | precio > 0; stock entero ≥ 0 | P | 8.1 |
| Foto, foto en uso, swatch real | imagen destacada, galería, meta `_ara_swatch_id` (o swatch por variación) | foto obligatoria; swatch obligatorio si tiene color o tono | P | FR-066 |
| Registro sanitario | meta `_ara_invima` | texto ≤ 40; se muestra si existe | P | FR-014 |
| Precio anterior válido | meta `_ara_price_history` (lista de {price: COP entero, since: `Y-m-d H:i:s` UTC}, ≤ 20; la última entrada es el precio vigente; la escribe `PriceHistory::on_save` al guardar y `ProductMeta::record_price` al importar, ambas con `PriceHistory::record` partiendo de lo guardado en la base de datos; el precio de oferta nativo no existe: se elimina al guardar y el tachado solo sale de `PriceHistory::strike_for`) | tachado solo si el precio anterior duró ≥ 14 días | P | FR-061 |
| Fecha de publicación | WC nativo | etiqueta "Nuevo" si < 21 días | P | FR-003 |

**Regla de publicación (FR-066, R-09)**: solo en la **transición a `publish`** se exige foto, swatch donde aplica (cada variación con swatch), stock gestionado y stock > 0 en el producto o en al menos una variación. Un producto ya publicado que se agota **no** se despublica. El panel lista las incompletas (pantalla "Catálogo incompleto").

**Estados del producto**: `draft` (incompleto) → `publish` → (stock 0) `outofstock` visible con "Avísame".

### Familia de tono — término de `pa_tono`
Campos: nombre, slug, `swatch_id` (term meta), `subtono` (frío/neutro/cálido), `order`. Definidas una vez (FR-068).

### Paso de Full face — término de `aralia_paso`
Valores fijos: `piel-corrector`, `piel-rubor`, `piel-polvo`, `cejas`, `ojos`, `pestanas`, `labios`; `requires_tone` (term meta) true en corrector, rubor, cejas.

### Marca — término de `product_brand`
Term meta: `_ara_ff_visible` (bool), `_ara_ff_order` (int), `_ara_ff_featured` (bool, máx. 3), `_ara_ff_pins` (mapa paso → product_id fijado), `_ara_ff_image_id`.

---

## 2. Secciones y sets

### Sección — TAX `aralia_seccion`
Términos: `full-face`, `principiantes`, `makeup-no-makeup`, `cejas-perfectas`, `labios`, `retoque`, `surprised-bag`, `neceser`. Term meta: imagen de encabezado, línea de propuesta, `visible` (bool, calculado para Full face).

### Set — CPT `aralia_set`
| Campo | Detalle |
|-------|---------|
| `title`, `for_whom` | nombre y "para quién es" |
| `section` | término de `aralia_seccion` |
| `kind` | `loose` (piezas sueltas) · `fixed` (Cejas/Labios: apunta a un producto simple con stock y precio propios) |
| `fixed_product_id` | solo si `kind = fixed`; los componentes informativos viven en el meta `_ara_components` (lista de product_id) del producto fijo |
| `steps` | lista ordenada de {`step_key`, `default_product_id`, `alternatives[]`} (solo `loose`) |
| `price_adjustment` | entero COP (puede ser 0 o negativo) |
| `image_id` | foto del set |
| `status` (calculado) | `available` · `available_with_change` (alguna pieza por defecto agotada con alternativa) · `soldout` |

**Precio del set (FR-030, ADR-001)**: Σ precio actual de piezas por defecto + `price_adjustment`, calculado en servidor y REPARTIDO en el precio de cada línea del grupo (proporcional al precio de catálogo, redondeo hacia cero, el sobrante a la línea más cara; sin cargos aparte: así el IVA, los reembolsos por pieza y los informes cuadran). Cada línea del grupo guarda `_ara_group_pieces` (composición agregada) y `_ara_group_adjustment` (ajuste vigente al agregar); quitar una pieza prorratea el ajuste (`min(1, Σ que queda ÷ Σ original)`) y «Cambiar piezas» reescribe la composición. Esos `_ara_*` pasan a la línea del pedido con `woocommerce_checkout_create_order_line_item`. "Piezas por separado $X · Tu set $Y" solo si Y < X (FR-029). Al cambiar el precio de un producto, se listan en el panel los sets que lo usan (consulta inversa por `steps`).

**Reglas**: en `fixed` de Cejas/Labios no se repite marca entre los `_ara_components` (RN-02), validado al guardar. El precio del set fijo es el del producto; si cambia el precio de un componente, el panel avisa para revisar el ángulo de valor (FR-029).

### Full face (calculado, no persistido salvo caché)
`FullFaceLook { brand_id, steps: [{step_key, product_id|null, variation_required}], total, eligible }` — `eligible` si pasos con stock ≥ `min_steps` (opción `aralia_ff_min_steps`, defecto 4). La sección es visible si `count(eligible) ≥ 2`. Caché: transient `ara_ff_v{n}` invalidado por stock, precio, publicación, pins.

### Surprised bag — WC producto variable
Atributo `pa_tipo_bolsa`; stock por variación; contenido nunca expuesto (descripción pública sin lista).

### Neceser personalizado — WC producto **simple** marcado con meta `_ara_kind = neceser` (sin tipo de producto propio)
| Dato de línea del carrito | Validación |
|---------------------------|-----------|
| `_ara_vinyl_text` | 1–14 caracteres de `[A-Za-zÁÉÍÓÚÜÑáéíóúüñ0-9 .&'-]`; recortado; sin espacios dobles |
| `_ara_vinyl_color` | uno de la lista configurada |
| `_ara_neceser_size` | uno de la lista configurada (P0: 1) |
| `_ara_group_id` | agrupa el neceser y sus piezas (≤ 6 líneas de piezas) |
| `_ara_group_label` | nombre legible del grupo en la hoja de empaque (set o neceser); lo escribe quien crea el grupo (US4/US5) y lo lee `PackingSlip` |
| `_ara_no_return_ack` | true obligatorio antes de pagar (FR-042) |

---

## 3. Carrito y pedido

### Línea de carrito / ítem de pedido — WC
Meta propia: `_ara_group_id` (uuid), `_ara_set_id`, `_ara_set_kind`, `_ara_tone_term` (copia legible del tono), datos de neceser; en el pedido, `_ara_missing` (bool) para líneas sin stock en `ara-nostock`. **Precio siempre del catálogo** (`woocommerce_before_calculate_totals` ignora cualquier precio entrante). Persistencia: sesión de WooCommerce extendida a **30 días** para invitadas (`wc_session_expiration` / `wc_session_expiring`) + carrito persistente de usuario (FR-045); la limpieza nativa de sesiones vencidas sigue activa y se monitorea el tamaño de `wc_sessions`. Tope de 3 unidades iguales por PIEZA (producto + variación, sumando todas sus líneas; R-12).

### Pedido — WC order (HPOS)
| Campo | Almacenamiento | Clase |
|-------|----------------|-------|
| Contacto y envío (nombre, celular, correo, ciudad, dirección, indicaciones) | WC billing/shipping + campos adicionales del checkout | C |
| Regalo: `is_gift`, destinataria, celular, mensaje (≤ 90, texto plano), fecha deseada, `gift_auth_declared` | campos adicionales (`_wc_other/aralia/...`) | C |
| `age_declared`, `terms_version`, `newsletter_optin` | campos adicionales | C |
| Envío (`aralia_city_rate`) | WC shipping line | P |
| Total | calculado en servidor | — |
| Intentos de pago | meta `_ara_attempts` (lista de {n, `prior_transaction_ids` (M2: transacciones anteriores de la misma referencia cuando llega otra y el intento NO es el que pagó el pedido, ≤ 10; solo trazabilidad: la conciliación y el vencimiento aún no las consultan), `extra_transaction_ids` (M2: cualquier otra transacción —aprobada, rechazada o anulada— de la referencia que YA pagó el pedido, ≤ 10; el `transaction_id` del intento que pagó no se pisa), banderas `decline_recorded` / `decline_counted` (rechazo ya contado en el límite por origen / ya alertado y con correo encolado), reference `<order_id>-<n>`, transaction_id? (verificado), hint_transaction_ids? (hasta 3 pistas por pedido del widget sin verificar; nunca se expulsan), hint_at? (llegada de la primera pista), status, at (creación; no se reescribe), declined_at?}); huella de la sesión que creó el pedido en `_ara_session_hash` (HMAC, no el id); metas de la conciliación: `_ara_recon_at` (última revisión), `_ara_recon_last` (último resultado anotado: `tx|estado|resultado`), `_ara_old_payment_alerted` y `_ara_deferred_alerted` (alerta ya emitida) | C |
| Vencimiento propio | meta `_ara_expires_at` (UTC; creación + 30 min, extensible hasta + 2 h); `_ara_widget_extended` (la extensión única de +5 min con el widget abierto ya se usó) | — |
| Analítica | meta `_ara_ga_client_id`, `_ara_fbp`, `_ara_fbc`, `_ara_purchase_sent` | C |
| Reembolso/reversión manual | meta `_ara_refund_log` (lista de {tipo: refund_total, refund_partial, reversal; monto, fecha, motivo, ref_wompi, usuario}) | C |
| Cobros de más (T064) | meta `_ara_double_charges` (lista de {tx_id (saneado `[A-Za-z0-9_.-]`, ≤ 64), at, alerted_at?, resolved_at?, resolution?}; una entrada por transacción, tope 50 que descarta primero las resueltas) | — |
| Vuelta al carrito (T065) | metas `_ara_cancel_reason` (`order_again` cuando la clienta canceló con «Volver a mi carrito»; evita el correo «Reserva vencida»), `_ara_order_again_at` (último instante de vuelta al carrito) y `_ara_late_after_reorder` (última transacción tardía alertada, saneada) | — |
| Pago tardío retenido (M4) | meta `_ara_late_hold` (lista de {tx_id saneado, at}, sin tope: cada una exige un pago real verificado; existe solo mientras Sara no decida; `release`/`dismiss`/VOIDED la vacían y resuelven sus entradas de `_ara_double_charges`) y `_ara_late_dismissed` (transacciones descartadas, anuladas o ya no aprobadas, ≤ 10 con aviso en el log al superarlo: no se vuelven a retener ni alertan). `dismiss` anota en `_ara_refund_log` una fila por transacción con `pendiente: true`; el VOIDED de Wompi la pasa a confirmada (`confirmado`, resultado `late_refund_confirmed`) | — |
| Correos del pago (T070) | sin meta en el pedido: reserva atómica por pedido y tipo en una opción `aralia_mail_<pedido>_<hash>` (`p:<ts>` en curso / `sent:<ts>` enviado); `declined` lleva la referencia del intento | — |

**Máquina de estados (R-05)** — transiciones permitidas (cualquier otra se bloquea, se registra y alerta):

| Desde | Hacia | Disparador | Efecto |
|-------|-------|-----------|--------|
| `checkout-draft` | `pending` | Pedido creado | Descuenta stock; programa `aralia_order_expiry` (+30 min); correo "Pedido recibido" |
| `pending` | `pending` | Evento DECLINED / ERROR / VOIDED válido | Registra intento; correo "Pago rechazado" con reintento; ≤ 5 intentos |
| `pending` | `pending` | Vencimiento con Wompi PENDING | `_ara_expires_at` += 15 min (tope + 2 h) |
| `pending` | `processing` | APPROVED verificado (checksum + API + monto + moneda + referencia) | `payment_complete()` (no vuelve a descontar) |
| `pending` | `cancelled` | Vencimiento sin APPROVED ni PENDING (o tope de 2 h) | Restaura stock; correo "Reserva vencida" con "Volver a mi carrito" |
| `pending` | `cancelled` | Clienta: "Volver a mi carrito" tras un rechazo (sin intento PENDING) | Restaura stock; reconstruye el carrito |
| `cancelled` | `processing` | APPROVED verificado tardío, con stock para todas las líneas | Vuelve a descontar (`wc_reduce_stock_levels`); si el pedido tenía más de 24 h, alerta adicional |
| `cancelled` | (sin cambio) | APPROVED tardío con `_ara_order_again_at` presente (la clienta ya volvió al carrito) | **Se RETIENE (M4, `late_held`)**: el pedido sigue `cancelled`, sin stock ni correo; meta `_ara_late_hold` (una segunda aprobada también queda retenida y como cobro de más) y alerta `late_after_reorder`; estado público `payment_review`. Sara decide con `wp aralia late-hold release` (vuelve a verificar en Wompi → `processing` / `ara-nostock`) o `dismiss` (reembolso en Wompi + constancia en `_ara_refund_log`). Un VOIDED de la retenida la saca sola (`late_hold_voided`) |
| `cancelled` | `ara-nostock` | APPROVED verificado tardío, sin stock para alguna línea | `Orders/PartialStock`: descuenta lo disponible; `_ara_missing`; alerta + correo |
| `ara-nostock` | `processing` | Sara: "Resolver pedido → reemplazar" (igual o menor precio) | Descuenta el reemplazo; registra reembolso parcial de la diferencia |
| `ara-nostock` | `refunded` | Sara: reembolso total registrado | Restaura stock de lo descontado |
| `processing` | `ara-packed` | Sara: empacado + foto | Correo con foto |
| `ara-packed` | `ara-shipped` | Sara: transportadora + guía | Correo + SMS |
| `ara-shipped` | `completed` | Sara marca entregado, o automático a +10 días | — |
| `processing`, `ara-packed`, `ara-shipped`, `completed` | `refunded` | Reembolso total registrado (retracto, defecto, error) | Restaura stock solo si Sara indica que la pieza volvió en buen estado |
| cualquier pagado | (sin cambio) | Reembolso **parcial** registrado | Entrada en `_ara_refund_log` |
| `processing`, `ara-nostock`, `ara-packed`, `ara-shipped`, `completed` | `ara-reversed` | Reversión del pago registrada (Ley 1480 art. 51) | Alerta; conciliación |
| cualquier pagado | (sin cambio) | APPROVED verificado de **otro intento** (o de otra transacción de la misma referencia) del mismo pedido | `DoubleCharge::record` (resultado `double_charge`): entrada en `_ara_double_charges`, nota y alerta crítica `duplicate_charge` UNA vez por transacción; runbook `duplicate-charge` |
| `processing`, `ara-packed` | `refunded` | Evento VOIDED válido de la transacción que pagó, sin otro cobro aprobado (anulación hecha por Sara en Wompi) | Alerta; registro automático en `_ara_refund_log` (`voided_refunded`) |
| cualquier pagado | (sin cambio) | Evento VOIDED válido de una transacción que NO pagó el pedido | Nota (`voided_other_attempt`); si estaba en `_ara_double_charges` se marca resuelta (`voided_extra`) |
| cualquier pagado | (sin cambio; cambia `transaction_id`) | Evento VOIDED de la transacción que pagó mientras otro cobro de más SIGUE aprobado en la API (verificado: estado, monto, moneda y prefijo de referencia `<pedido>-`, no el intento exacto) | La otra pasa a ser el pago del pedido (`voided_original_swapped`); alerta `payment_voided`. Las consultas a la API se hacen ANTES del candado (`wompi-integration.md` §3 paso 6; se repiten con el candado si tienen más de 10 s, faltan o el VOIDED llega por `apply_verified`); si no se puede verificar, `apply_failed` y Wompi reintenta |
| `processing` o posterior | `cancelled` / `pending` | Evento DECLINED / ERROR posterior | **Bloqueada** + alerta (no hay retroceso) |

Estados "pagados" para WooCommerce: `processing`, `ara-nostock`, `ara-packed`, `ara-shipped`, `completed` (R-05).

### Ganchos de dominio del pedido y candado
| Gancho | Argumentos | Lo emite | Lo consume |
|--------|-----------|----------|-----------|
| `aralia_alert` | (evento de la matriz, referencia ≤ 80) | todo el código de pedidos y pagos | `Plugin` → `Alerts::raise`; si falla, `aralia_alert_failed` (mismos argumentos) |
| `aralia_payment_declined` | (order_id, reference) | guard (`EventHandler`), con el candado del pedido tomado | `PaymentMail` (correo «Pago rechazado») |
| `aralia_order_expired` | (order_id) | `Expiry`, tras cancelar | `PaymentMail` (correo «Reserva vencida», salvo `_ara_cancel_reason = order_again`) |
| `aralia_order_nostock` | (order_id, faltantes) | `PartialStock` | T132 («Pagado sin stock») |
| `aralia_blocked_transition` | (order_id, desde, hacia) | `StateMachine`, guard, `PartialStock` | `AuditLog::on_blocked_transition` (la alerta `blocked_transition` la levanta quien dispara el gancho) |
| `aralia_send_order_mail` | (order_id, tipo, referencia, intento) | `PaymentMail` (Action Scheduler, grupo `aralia`) | `PaymentMail::deliver` |

**Regla del candado (M3)**: el candado por pedido (`OrderLock`/`Expiry::lock`, opción `aralia_exp_lock_<id>`) NO es reentrante. Pedirlo dos veces en el mismo proceso lanza `LogicException` (antes esperaba 1 s y devolvía «ocupado»). Los ganchos que corren con el candado tomado (`aralia_alert`, `aralia_payment_declined`, `aralia_order_expired`, `aralia_blocked_transition`, `aralia_order_nostock` y las transiciones de estado) solo pueden encolar (Action Scheduler): ni `OrderLock` ni HTTP síncrono.

### Reserva de stock
Descuento al crear el pedido y devolución al cancelarlo, con vencimiento propio por pedido (R-06). La reserva nativa de `wc_reserved_stock` solo protege la carrera durante el checkout.

---

## 4. Tablas propias (`aralia_`)

### `aralia_payment_events` — registro de eventos de pago (FR-054)
| Columna | Tipo | Nota |
|---------|------|------|
| `id` | bigint PK | |
| `received_at` | datetime UTC | |
| `source` | enum(`webhook`,`reconcile`,`widget_callback`,`return`,`expiry`) | |
| `transaction_id` | varchar(64) | índice normal con `status_received`; nulo si el evento no trae id válido |
| `idem_key` | varchar(100), nulo | **único**: `"<transaction_id>\|<estado verificado por la API>"`. Solo se llena cuando el checksum es válido y la API verificó el estado; un evento falso o diferido no la ocupa (así no bloquea al legítimo). Idempotencia según R-02 §2b |
| `reference` | varchar(64) | |
| `order_id` | bigint | índice |
| `status_received` | enum(APPROVED, DECLINED, VOIDED, ERROR, PENDING) | |
| `amount_in_cents`, `currency` | bigint, char(3) | |
| `payment_method_type` | varchar(32) | |
| `checksum_valid` | bool | |
| `api_verified` | enum(`yes`,`no`,`deferred`,`n/a`) | verificación doble contra la API |
| `amount_match`, `currency_match`, `reference_match` | bool | |
| `raw_sanitized` | longtext (JSON) | cuerpo sin datos de tarjeta (solo marca y últimos 4). `longtext` y no `json` por compatibilidad MySQL/MariaDB con dbDelta |
| `action_taken` | varchar(64) | p. ej. `to_processing`, `blocked_regression`, `duplicate_ignored` |
| Retención | 5 años | sin datos de tarjeta (solo marca y últimos 4 si llegan) |

### `aralia_consents` — prueba de autorización (FR-075)
`id`, `subject_hash` (HMAC-SHA256 de correo/celular normalizado, R-23), `contact_enc` (cifrado con `ARALIA_PII_KEY`), `purpose` (enum: `order`, `stock_alert`, `early_access`, `newsletter`, `sms`), `text_version`, `channel`, `ip_hash`, `created_at`, `revoked_at`, `claim_in_progress` (bool, FR-083). Retención: tratamiento + 5 años.

### `aralia_stock_alerts` — "Avísame cuando vuelva" (FR-008)
`id`, `product_id`, `variation_id`, `subject_hash` (HMAC), `channel` (email/sms), `contact_enc`, `consent_id`, `created_at`, `notified_at`. Único (`product_id`, `variation_id`, `subject_hash`). Un set agotado registra un aviso por cada pieza agotada del set. La migración 0003 añade `confirmed_at`, `confirm_hash` (HMAC), `confirm_expires_at` y `confirm_attempts`. Purga: `notified_at` + 90 días o 7 días desde la creación si el aviso sigue sin confirmar.

### `aralia_early_access` — lista anticipada (FR-013)
`id`, `subject_hash` (HMAC del correo; y `phone_hash`), `email_enc`, `phone_enc`, `consent_id`, `email_confirmed_at`, `phone_confirmed_at`, `created_at`, `brevo_synced_at`. Doble confirmación por correo; celular confirmado por código antes de cualquier SMS (R-12).

### `aralia_audit_log` — registro de actividad (R-3 del TM)
`id`, `at`, `user_id`, `ip_hash`, `action` (login, login_failed, price_change, order_status_change, refund_logged, reversal_logged, role_change, user_created, plugin_change, settings_change, blocked_transition, alert_raised, user_deleted, user_changed), `object_type`, `object_id`, `before_value`, `after_value` (longtext; `before`/`after` se renombraron por ser palabras delicadas en SQL; sin datos personales en `user_created`/`role_change`: redactar). `action` es `varchar(40)` validado en PHP. Retención: la fila ≥ 1 año; la huella de IP se borra a los 90 días (R-23); exportación semanal cifrada fuera del sitio (8.15).

### `aralia_rate_limits` — límites con incremento atómico (R-12)
`key_hash` + `bucket` (PK compuesta), `count`, `window_start`; índice `bucket_window (bucket, window_start)` (migración 0002) y `window_start`. Escritura con `INSERT … ON DUPLICATE KEY UPDATE`. Purga horaria: las cubetas de cupones (`coupon`, `coupon_ip`, `coupon_anon`, ventana de 1 h) a las 2 h, y el resto a los 7 días (ventana máxima de `hit()`); `ORDER BY window_start` en el `DELETE … LIMIT`. Sin cookie válida, un atacante escribe como máximo 2 filas por IP (/64 en IPv6) y hora; con cookie válida, 3.

**Notas de esquema (T021)**: `received_at` y todas las fechas en UTC; `contact_enc`/`email_enc` admiten NULL para anonimizar conservando la prueba de consentimiento; `early_access.subject_hash` es único (una fila por persona); índices de purga por fecha; con el modo SQL de WordPress los enums no rechazan valores inválidos (se guardan como ''), por eso la validación con lista blanca vive en PHP; `ip_hash` y `subject_hash` deben ser HMAC con clave (R-23), nunca SHA-256 sin clave.

**Total: 6 tablas propias** (`payment_events`, `consents`, `stock_alerts`, `early_access`, `audit_log`, `rate_limits`). Cifrado con `ARALIA_PII_KEY` y `subject_hash` con HMAC (R-23).

---

## 5. Configuración (opciones `aralia_*`)

| Opción | Defecto | Fuente |
|--------|---------|--------|
| `aralia_ff_min_steps` | 4 | 14-1 |
| `aralia_ff_min_brands` | 2 | RF-F5 |
| `aralia_new_days` | 21 | 14-14 |
| `aralia_free_shipping_threshold` | vacío (sin envío gratis) | 14-5 |
| `aralia_hold_minutes` | 30 | 14-9 |
| `aralia_hold_pending_step` / `aralia_hold_max` | 15 / 120 min | FR-056 |
| `aralia_max_pay_attempts` | 5 | R-12 |
| `aralia_auto_complete_days` | 10 | R-13 |
| `aralia_low_stock_label` | 3 | FR-071 |
| `aralia_neceser_max_pieces` | 6 | 14-7 |
| `aralia_rates` | {metro: [DEFINIR], nacional: [DEFINIR]} | 14-6 |
| `aralia_topbar` | {activo, texto, enlace} | FR-011 |
| `aralia_hero` | {sección o set, imagen, texto, botón} | FR-010 |

Las llaves y secretos **no** son opciones: viven en `aralia-secrets.php` (R-16).
