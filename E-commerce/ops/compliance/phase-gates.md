# Fase 2 · Tienda

T098 permanece abierta. Las comprobaciones locales usan el catálogo de ejemplo en `wp-env` y el checkout de bloques. La aprobación requiere repetir la prueba en staging con LiteSpeed y Wompi Sandbox, además de observar una compra por una persona en una pantalla de 360 px.

## Ejecución local

```sh
BASE_URL=http://localhost:8888 npx playwright test tests/e2e/phase-two-gates.spec.ts --workers=1
CHROME_PATH="$(node -p 'require("playwright").chromium.executablePath()')" npm run test:lighthouse
docker run --rm -i -e BASE_URL=http://host.docker.internal:8888 -e SHOP_HOST=localhost:8888 grafana/k6:1.0.0 run --quiet - < tests/load/smoke.js
```

La prueba de Lighthouse usa la mediana de tres corridas por URL en modo móvil. Los criterios son rendimiento ≥85 y LCP ≤2,5 s en portada, listado, listado con `?tono=claro` y ficha. Los informes se guardan en `.lighthouseci/report/`.

k6 ejecuta recorridos de lectura del catálogo a tres veces la tasa indicada en `BASELINE_JOURNEYS_PER_SECOND`. La base local es sintética, de un recorrido por segundo, y cada recorrido solicita cuatro páginas. Para staging se usa la tasa medida de ese entorno.

Para T-CSP-CACHE en staging, ejecutar Playwright con `BASE_URL` de staging y `ARALIA_REQUIRE_CACHE_HIT=1`. La prueba compara los hashes del encabezado con los scripts inline del cuerpo, incluidos los mapas de importación. Se requiere observar un `HIT` de LiteSpeed en cada URL. `ARALIA_TEST_PRODUCT_PATH` y `ARALIA_TEST_CART_PRODUCT_ID` permiten usar el catálogo de staging.

## Evidencia local del 2 de diciembre de 2026

- Integración de seguridad y pagos con dependencias simuladas. Pasaron 240 pruebas y 982 aserciones. La regresión dirigida de CSP, tema y checkout pasó 102 pruebas y 759 aserciones tras los ajustes.
- Playwright móvil y escritorio. Pasaron 24 pruebas de axe-core, correspondencia CSP/HTML, checkout sin caché ni etiquetas de publicidad, y regresión de catálogo y municipios.
- k6 de lectura. 364 solicitudes, 100 % de respuestas HTML 200, cero recorridos descartados y p95 de 421 ms.
- Primera medición de Lighthouse antes de retirar el carrito duplicado y diferir jQuery. Medianas de rendimiento y LCP: portada 90 y 3,23 s, listado 82 y 3,98 s, listado con tono 82 y 3,97 s, ficha 83 y 4,12 s.

### Última medición móvil de Lighthouse

| Página | Rendimiento | LCP |
| --- | ---: | ---: |
| Portada | 100 | 1,36 s |
| Listado | 92 | 3,34 s |
| Listado con tono | 91 | 3,50 s |
| Ficha | 85 | 3,83 s |

Las cuatro páginas alcanzaron el umbral de rendimiento. La portada alcanzó el objetivo de LCP. Los listados y la ficha todavía exceden 2,5 s.

## Cierre pendiente

- Medición con caché HIT de LiteSpeed y catálogo de staging.
- Matriz T069 con los medios de Wompi Sandbox y repetición completa de T072 sobre el checkout definitivo. El entorno local no tiene las cuatro credenciales de Sandbox configuradas.
- Compra observada a 360 px sin ayuda, según SC-009.
