# Política de caché (T034, research R-21)

## Nunca en caché
Checkout, order-pay, Gracias, carrito, mi cuenta, `/wp-json/aralia/v1/*` de sesión, `/wc/store/*` y `?wc-api=*`. `Aralia\Cache\PaymentPages` marca las páginas de pago con `nocache_headers()`, `DONOTCACHEPAGE` y `litespeed_control_set_nocache`, con independencia del modo de la CSP.

## En caché (LiteSpeed + CDN)
Home, listados, fichas y secciones, con TTL de 10 minutos. La disponibilidad (`GET /aralia/v1/availability?ids=`) es pública, cacheable 60 s y se purga por etiqueta. La Store API siempre vuelve a validar stock y precio al agregar.

Para tienda y categorías, se cachea la URL sin parámetros y se permite `tono` como único parámetro para las primeras seis familias por ID de término (R-08). LiteSpeed y la CDN deben conservar `tono` en la clave de caché. Las demás URLs de listado, incluidas `aralia_look`, `orderby`, filtros y paginación en el query string, se sirven sin caché compartida. La CDN debe respetar `Cache-Control: no-store`. Verificar en staging que dos tonos devuelvan listados independientes y que los filtros conserven su URL.

## Etiquetas y purga (`Aralia\Cache\CacheInvalidator`)
| Etiqueta | Qué cubre |
|---|---|
| `ara_home` | home |
| `ara_shop` | tienda y categorías, incluidas variantes de tono |
| `ara_p_<id>` | ficha del producto (una variación purga a su producto padre) |
| `ara_c_<id>` | categoría |
| `ara_s_<id>` | sección (`aralia_seccion`, T038) |

Las etiquetas se ADJUNTAN a las respuestas (`litespeed_tag_add` en la home, fichas y categorías); sin eso `litespeed_purge` no purgaría nada. Se purgan al guardar un producto, cambiar su stock, publicarlo o despublicarlo y cambiar sus términos. Las purgas de una petición se juntan y se hacen **una vez** al terminar; un cambio de stock NO purga `ara_home` (cada venta no puede vaciar la caché de la home). Se llama a `do_action( 'litespeed_purge', $etiqueta )` y a `do_action( 'aralia_cdn_purge', $etiquetas )` (la CDN engancha esa acción cuando se elija proveedor). Los transients de caché llevan versión (`aralia_cache_v<N>_<nombre>`, `CacheInvalidator::transient_key()`): cada purga sube la versión y las claves viejas dejan de leerse (funciona con caché de objetos persistente). Los transients de seguridad usan el prefijo `aralia_sec_` y la purga nunca los toca. Las etiquetas con otro formato se descartan.

## Configuración de LiteSpeed (manual, en Hostinger — T012)
Estas opciones no se pueden fijar desde el código; hay que hacerlas en el panel de LiteSpeed Cache y registrarlas en `ops/baseline-config.md`:
1. Excluir de la caché las rutas de la sección «Nunca en caché».
2. **Desactivar la optimización de JavaScript** (combinar, diferir, retrasar) en las páginas de pago y para `widget.js`.
2b. **Desactivar también la optimización de JavaScript inline** (minificar, combinar, diferir, retrasar) en las páginas públicas: LiteSpeed procesa el buffer después del nuestro y cambiaría los inline (p. ej. `type="litespeed/javascript"`), con lo que los hashes calculados dejarían de coincidir y en `enforce` se bloquearía JS público.
3. Activar la caché por etiquetas (cabecera `X-LiteSpeed-Tag`).
4. TTL de página: 10 minutos.

## Verificación
`T-CSP-CACHE` (Fase 2 del plan): una página pública cacheada debe seguir sirviendo una CSP cuyos hashes sean un SUBCONJUNTO de los scripts inline de su cuerpo, y cada inline ejecutable del cuerpo sin hash debe reportarse (los scripts que no pasan por la API de WordPress NO tienen hash a propósito).

## Sesiones de invitada de 30 días y la caché de página (T086, verificar en staging)

La cookie `wp_woocommerce_session_*` de una invitada ahora dura 30 días (antes 2), así que muchas más visitas la llevan. Hay que comprobar con LiteSpeed en staging (y repetirlo en la prueba de humo k6):

1. Que LiteSpeed NO pase a caché privada ni deje de cachear a quien trae esa cookie (si lo hace, la tasa de aciertos cae durante 30 días: D-3, N-07); la política de variación por cookie debe depender de `woocommerce_items_in_cart`/`woocommerce_cart_hash`, no de la sesión.
2. Que ninguna respuesta cacheada lleve un `Set-Cookie` de sesión.
3. Que el carrito lateral (T088) se hidrate siempre con `GET /wc/store/v1/cart` (nunca con fragmentos ni cookies): al reabrir el navegador, la página cacheada no refleja el carrito.
4. Que `/wc/store/*`, `?wc-ajax=*` y los POST del carrito nunca se cacheen (los límites de cupones y el tope de unidades dependen de ello).

