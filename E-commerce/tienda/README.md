# Aralía Beauty Store · E-commerce propio

Tienda propia de alto rendimiento para Colombia, construida con **Node 24 + SQLite nativo + Wompi**, sin WordPress, sin WooCommerce y con **cero dependencias externas**.

## Características principales
- **Tienda editorial de belleza:** catálogo con búsqueda, categorías y subcategorías, marcas, tonos/variantes con foto propia por tono, carrito lateral deslizable con barra de envío gratis, cupones de descuento, opción «Es un regalo» y botón de WhatsApp.
- **Panel administrativo privado (`/admin`):** optimizado para computador y móvil (menú táctil y barra inferior), subida de imágenes con previsualización, editor visual de tonos, banners del Home, promociones y cupones, conexión de transportadoras y guías, centro de notificaciones, base de datos de clientas (CRM), reportes y exportación CSV.
- **Seguridad y pagos:** CSP estricta (`default-src 'self'`), rate-limiting, sesiones seguras, reservas atómicas de inventario por 30 min, verificación criptográfica de eventos Wompi y detección de cobros dobles.

## Ejecutar en local
```bash
cd E-commerce/tienda
node server.mjs
```
- Tienda: `http://localhost:4177`
- Panel administrativo: `http://localhost:4177/admin`
- La clave inicial del panel se genera automáticamente en `datos/clave-panel.txt`.

## Ejecutar pruebas
```bash
npm run check
npm test
```

## Despliegue replicable con Docker (1 comando)
```bash
PUBLIC_ORIGIN=https://araliatienda.com docker compose up -d --build
```
Todos los datos persistentes (`tienda.sqlite`, `clave-panel.txt`, `wompi.env` y `uploads/`) se guardan en `./datos` (montado en `/data`), por lo que hacer copias de seguridad o replicar la tienda para otra marca solo requiere copiar la carpeta del proyecto sin `datos/`.

## Despliegue en Railway (Plan Hobby · $5 USD/mes)
1. **Crear proyecto:** en Railway → *New Project* → *Deploy from GitHub repo* → `saraandradec/araliatienda.com` (rama `integracion`) y en *Settings → Root Directory* indicar `E-commerce/tienda`.
2. **Montar volumen persistente:** en el servicio → *Volumes → Add Volume* con ruta de montaje `/data` (aquí viven `tienda.sqlite`, `uploads/` y `clave-panel.txt`).
3. **Variables de entorno (*Variables*):**
   - `PUBLIC_ORIGIN=https://araliatienda.com`
   - `ARALIA_DATA_DIR=/data`
   - `WOMPI_PUBLIC_KEY` (`pub_test_...` para Sandbox o `pub_prod_...` para Producción)
   - `WOMPI_INTEGRITY_SECRET` (`test_integrity_...` o `prod_integrity_...`)
   - `WOMPI_EVENTS_SECRET` (`test_events_...` o `prod_events_...`)
4. **Dominio y Wompi:** en *Settings → Networking → Custom Domain* agregar `araliatienda.com`, configurar el registro DNS que indique Railway (HTTPS automático), y en el panel de Wompi registrar la URL de eventos `https://araliatienda.com/wompi/eventos`.

