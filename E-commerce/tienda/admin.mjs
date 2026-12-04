import { randomBytes } from 'node:crypto';
import { writeFileSync } from 'node:fs';
import { join } from 'node:path';

const ALLOWED_IMAGE_TYPES = new Map([
  ['image/jpeg', 'jpg'],
  ['image/png', 'png'],
  ['image/webp', 'webp']
]);
const MAX_UPLOAD_BYTES = 5 * 1024 * 1024;

function isValidImageMagic(buf, ext) {
  if (buf.length < 12) return false;
  if (ext === 'jpg') return buf[0] === 0xff && buf[1] === 0xd8 && buf[2] === 0xff;
  if (ext === 'png') return buf[0] === 0x89 && buf[1] === 0x50 && buf[2] === 0x4e && buf[3] === 0x47;
  if (ext === 'webp') {
    return buf.subarray(0, 4).toString('ascii') === 'RIFF' && buf.subarray(8, 12).toString('ascii') === 'WEBP';
  }
  return false;
}

export function isAllowedPhotoUrl(url) {
  if (!url) return true;
  if (url.length > 2000) return false;
  if (/^\/(assets|uploads)\/[a-z0-9._-]+\.(png|jpg|webp|svg)$/i.test(url)) return true;
  return URL.parse(url)?.protocol === 'https:';
}

export async function handleImageUpload(req, uploadsDir, fail) {
  const mime = String(req.headers['content-type'] || '').split(';')[0].trim().toLowerCase();
  const ext = ALLOWED_IMAGE_TYPES.get(mime);
  if (!ext) fail(415, 'Formato no soportado. Sube una imagen JPG, PNG o WebP.');
  const chunks = [];
  let size = 0;
  for await (const chunk of req) {
    size += chunk.length;
    if (size > MAX_UPLOAD_BYTES) fail(413, 'La imagen supera el límite de 5 MB.');
    chunks.push(chunk);
  }
  const buf = Buffer.concat(chunks);
  if (!isValidImageMagic(buf, ext)) fail(422, 'El archivo no parece ser una imagen válida.');
  const filename = Date.now().toString(36) + '-' + randomBytes(6).toString('hex') + '.' + ext;
  writeFileSync(join(uploadsDir, filename), buf, { mode: 0o644 });
  return { ok: true, url: '/uploads/' + filename };
}

export function createAdmin({ db, esc, money, zones, rate, getSettings, allSections, allProducts, productVariants, fail, checked, field, swatchSvg }) {
  function unreadCount() {
    return Number(db.prepare('SELECT COUNT(*) AS n FROM notifications WHERE is_read=0').get()?.n || 0);
  }
  function csvCell(v) {
    const s = String(v ?? '').replace(/\r?\n/g, ' ');
    const safe = /^[=+\-@]/.test(s) ? "'" + s : s;
    return '"' + safe.replace(/"/g, '""') + '"';
  }
  function adminLayout(title, content, { loggedIn = true, eyebrow = 'Panel administrativo', active = 'resumen', notice = '' } = {}) {
    const unread = loggedIn ? unreadCount() : 0;
    const notifBadge = unread > 0 ? ` <span class="nav-badge">${unread}</span>` : '';
    const navItems = [
      ['resumen', '/admin', 'Resumen'],
      ['notificaciones', '/admin/notificaciones', 'Notificaciones' + notifBadge],
      ['pedidos', '/admin/pedidos', 'Pedidos'],
      ['clientas', '/admin/clientas', 'Clientas'],
      ['productos', '/admin/productos', 'Productos'],
      ['categorias', '/admin/categorias', 'Categorías'],
      ['banners', '/admin/banners', 'Banners'],
      ['promos', '/admin/promos', 'Promociones'],
      ['reportes', '/admin/reportes', 'Reportes'],
      ['ajustes', '/admin/ajustes', 'Envíos y ajustes']
    ];
    const sidebar = loggedIn
      ? `<header class="admin-mobile-bar">
          <a class="admin-brand" href="/admin"><img class="brand-logo-light" src="/assets/logo-aralia.png" alt="Aralía"><span class="admin-tag">Admin</span></a>
          <button type="button" class="admin-menu-btn" data-admin-menu-open aria-label="Abrir menú" aria-expanded="false">☰ Menú</button>
        </header>
        <div class="admin-drawer-backdrop" data-admin-backdrop hidden></div>
        <aside class="admin-sidebar" data-admin-sidebar aria-label="Menú de administración">
          <div class="admin-side-top">
            <a class="admin-brand" href="/admin"><img class="brand-logo-light" src="/assets/logo-aralia.png" alt="Aralía"><span class="admin-tag">Administración</span></a>
            <button type="button" class="admin-menu-close" data-admin-menu-close aria-label="Cerrar menú">✕</button>
          </div>
          <nav class="admin-side-nav">${navItems.map(([key, href, label]) => `<a href="${href}"${active === key ? ' aria-current="page"' : ''}>${label}</a>`).join('')}</nav>
          <div class="admin-side-foot">
            <a class="admin-side-link" href="/" target="_blank" rel="noopener">Ver tienda ↗</a>
            <form method="post" action="/salir"><button class="admin-logout">Cerrar sesión</button></form>
          </div>
        </aside>`
      : `<header class="admin-header"><div class="admin-header-inner">
          <a class="admin-brand" href="/admin"><img class="brand-logo-light" src="/assets/logo-aralia.png" alt="Aralía"><span class="admin-tag">Administración</span></a>
          <nav class="admin-nav"><a href="/" target="_blank" rel="noopener">Ver tienda ↗</a></nav>
        </div></header>`;
    const bottomNav = loggedIn
      ? `<nav class="admin-bottom-nav" aria-label="Acceso rápido móvil">
          <a href="/admin"${active === 'resumen' ? ' aria-current="page"' : ''}><span>Resumen</span></a>
          <a href="/admin/productos"${active === 'productos' ? ' aria-current="page"' : ''}><span>Productos</span></a>
          <a href="/admin/pedidos"${active === 'pedidos' ? ' aria-current="page"' : ''}><span>Pedidos</span></a>
          <a href="/admin/ajustes"${active === 'ajustes' ? ' aria-current="page"' : ''}><span>Envíos</span></a>
          <button type="button" data-admin-menu-open><span>Más</span></button>
        </nav>`
      : '';
    const noticeHtml = notice ? `<p class="admin-notice" role="status">${esc(notice)}</p>` : '';
    const main = `<main class="admin-main"><div class="page-head"><p class="page-eyebrow">${esc(eyebrow)}</p><h1 class="page-title">${esc(title)}</h1></div>${noticeHtml}${content}</main>`;
    const shell = loggedIn ? `<div class="admin-shell">${sidebar}${main}</div>${bottomNav}` : main;
    return `<!doctype html><html lang="es-CO"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>${esc(title)} · Admin Aralía</title><link rel="stylesheet" href="/estilo.css">${loggedIn ? '<script defer src="/admin.js"></script>' : ''}</head><body class="admin-body">${loggedIn ? '' : sidebar}${shell}</body></html>`;
  }

  function imagePickerField(label, name, value = '', hint = 'JPG, PNG o WebP (máx. 5 MB)') {
    const src = value || '';
    return `<div class="img-field" data-image-field>
      <span class="img-field-label">${label}</span>
      <div class="img-field-row">
        <div class="img-preview-box">${src ? `<img src="${esc(src)}" alt="Vista previa" data-image-preview>` : `<img src="" alt="Vista previa" data-image-preview hidden>`}<span class="img-preview-empty" data-image-empty${src ? ' hidden' : ''}>Sin imagen</span></div>
        <div class="img-field-controls">
          <div class="img-field-actions">
            <label class="button img-upload-btn">Subir imagen<input type="file" accept="image/jpeg,image/png,image/webp" data-image-file hidden></label>
            <button type="button" class="text" data-image-clear${src ? '' : ' hidden'}>Quitar</button>
          </div>
          <input type="text" name="${name}" value="${esc(src)}" maxlength="2000" placeholder="/uploads/... o https://..." data-image-url>
          <p class="field-hint" data-image-status>${esc(hint)}</p>
        </div>
      </div>
    </div>`;
  }

  function noticeText(code) {
    const map = {
      ajustes: 'Ajustes de la tienda guardados correctamente.',
      envios: 'Tarifas de envío actualizadas.',
      producto: 'Producto guardado correctamente.',
      categoria: 'Categoría guardada correctamente.',
      banner: 'Banner guardado correctamente.',
      banner_eliminado: 'Banner eliminado.',
      promo: 'Promoción guardada correctamente.',
      promo_eliminada: 'Promoción eliminada.',
      transportadora: 'Transportadora guardada correctamente.',
      transportadora_eliminada: 'Transportadora eliminada.',
      clienta: 'Clienta guardada correctamente.',
      notificaciones: 'Notificaciones marcadas como leídas.'
    };
    return map[code] || '';
  }

  function dashboard(saved = '') {
    const products = allProducts();
    const sections = allSections();
    const publishedCount = products.filter(p => p.published).length;
    const orderCount = Number(db.prepare('SELECT COUNT(*) AS n FROM orders').get().n);
    const paidTotal = Number(db.prepare(`SELECT COALESCE(SUM(i.qty * i.price), 0) AS s FROM orders o JOIN order_items i ON i.order_id=o.id WHERE o.status='Pagado'`).get().s);
    const activePromos = Number(db.prepare('SELECT COUNT(*) AS n FROM coupons WHERE active=1').get().n);
    const activeBanners = Number(db.prepare('SELECT COUNT(*) AS n FROM banners WHERE published=1').get().n);
    const recentOrders = db.prepare(`SELECT o.id, o.customer, o.status, COALESCE(d.is_gift,0) AS is_gift,
      (SELECT COALESCE(SUM(qty*price),0) FROM order_items WHERE order_id=o.id) AS subtotal,
      COALESCE(d.discount,0) AS discount, COALESCE(d.amount,0) AS shipping
      FROM orders o LEFT JOIN order_delivery d ON d.order_id=o.id ORDER BY o.id DESC LIMIT 8`).all();

    const stats = `<div class="stats-grid">
      <div class="stat-card"><p class="stat-label">Productos publicados</p><p class="stat-value">${publishedCount} <span class="stat-sub">/ ${products.length}</span></p></div>
      <div class="stat-card"><p class="stat-label">Pedidos totales</p><p class="stat-value">${orderCount}</p></div>
      <div class="stat-card"><p class="stat-label">Ventas pagadas</p><p class="stat-value stat-money">${money.format(paidTotal)}</p></div>
      <div class="stat-card"><p class="stat-label">Banners / Promos</p><p class="stat-value">${activeBanners} <span class="stat-sub">· ${activePromos} cupones</span></p></div>
    </div>`;

    const quick = `<section class="admin-card">
      <div class="bar"><h2>Acciones rápidas</h2></div>
      <div class="quick-actions">
        <a class="button" href="/admin/productos/nuevo">+ Nuevo producto</a>
        <a class="button secondary" href="/admin/categorias/nuevo">+ Nueva categoría</a>
        <a class="button secondary" href="/admin/banners/nuevo">+ Nuevo banner</a>
        <a class="button secondary" href="/admin/promos/nuevo">+ Nuevo cupón</a>
      </div>
    </section>`;

    const ordersHtml = recentOrders.length
      ? `<div class="scroll"><table><thead><tr><th>Pedido</th><th>Clienta</th><th>Total</th><th>Estado</th><th></th></tr></thead><tbody>${recentOrders.map(o => {
          const total = Math.max(0, o.subtotal - o.discount) + (o.shipping || 0);
          return `<tr><td><strong>#${o.id}</strong></td><td>${esc(o.customer)}${o.is_gift ? ' <span class="status-pill">Regalo</span>' : ''}</td><td>${money.format(total)}</td><td><span class="status-pill${o.status === 'Pagado' ? ' paid' : o.status.includes('revisar') || o.status === 'Vencido' ? ' warn' : ''}">${esc(o.status)}</span></td><td><a href="/pedidos/${o.id}">Ver detalle</a></td></tr>`;
        }).join('')}</tbody></table></div>`
      : '<p>Todavía no hay pedidos registrados.</p>';

    return adminLayout('Resumen de tu tienda', `${stats}${quick}<section class="admin-card"><div class="bar"><h2>Pedidos recientes</h2><a href="/admin/pedidos">Ver todos →</a></div>${ordersHtml}</section>`, { active: 'resumen', notice: noticeText(saved) });
  }

  function productsPage(saved = '') {
    const products = allProducts();
    const vCounts = new Map(db.prepare('SELECT product, COUNT(*) AS n FROM product_variants GROUP BY product').all().map(r => [r.product, r.n]));
    const rows = products.map(p => {
      const vc = vCounts.get(p.id) || 0;
      const thumb = p.photo ? `<img class="admin-thumb" src="${esc(p.photo)}" alt="">` : '<span class="admin-thumb-empty">—</span>';
      const priceCell = p.price === null ? 'Pendiente' : (p.compare_price && p.compare_price > p.price ? `<span class="price-old">${money.format(p.compare_price)}</span> <strong>${money.format(p.price)}</strong>` : money.format(p.price));
      return `<tr data-filter-row="${esc((p.name + ' ' + (p.brand || '') + ' ' + p.sku).toLowerCase())}">
        <td>${thumb}</td>
        <td><a href="/admin/productos/${p.id}"><strong>${esc(p.name)}</strong></a>${p.brand ? `<div class="cell-sub">${esc(p.brand)} · ${esc(p.sku)}</div>` : `<div class="cell-sub">${esc(p.sku)}</div>`}</td>
        <td>${vc ? `<span class="status-pill">${vc} tonos</span>` : '<span class="cell-sub">Único</span>'}</td>
        <td>${p.stock}</td>
        <td>${priceCell}</td>
        <td><span class="status-pill${p.published ? ' paid' : ''}">${p.published ? 'Publicado' : 'Borrador'}</span></td>
        <td><a class="button secondary btn-sm" href="/admin/productos/${p.id}">Editar</a></td>
      </tr>`;
    }).join('');
    const body = `<section class="admin-card">
      <div class="bar">
        <input type="search" class="admin-search" placeholder="Filtrar por nombre, marca o SKU…" data-admin-filter aria-label="Filtrar productos">
        <a class="button" href="/admin/productos/nuevo">+ Nuevo producto</a>
      </div>
      ${products.length ? `<div class="scroll"><table><thead><tr><th>Foto</th><th>Producto</th><th>Tonos</th><th>Stock</th><th>Precio</th><th>Estado</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>` : '<p>Aún no has cargado productos.</p>'}
    </section>`;
    return adminLayout('Productos', body, { active: 'productos', eyebrow: 'Catálogo e inventario', notice: noticeText(saved) });
  }

  function productEditor(row = {}) {
    const sectionIds = new Set(row.id ? db.prepare('SELECT section FROM placements WHERE product=?').all(row.id).map(r => r.section) : []);
    const variants = row.id ? productVariants(row.id).map(v => ({ id: v.id, name: v.name, hex: v.hex, stock: v.stock, photo: v.photo || '' })) : [];
    const sections = allSections();
    const parents = sections.filter(s => !s.parent_id);
    const byParent = new Map();
    for (const s of sections) {
      if (s.parent_id) {
        if (!byParent.has(s.parent_id)) byParent.set(s.parent_id, []);
        byParent.get(s.parent_id).push(s);
      }
    }
    const catTree = parents.map(p => {
      const kids = byParent.get(p.id) || [];
      return `<label class="check"><input type="checkbox" name="section" value="${p.id}"${checked(sectionIds.has(p.id))}><strong>${esc(p.name)}</strong></label>` +
        kids.map(k => `<label class="check check-sub"><input type="checkbox" name="section" value="${k.id}"${checked(sectionIds.has(k.id))}>↳ ${esc(k.name)}</label>`).join('');
    }).join('');

    const seedJson = JSON.stringify(variants).replace(/</g, '\\u003c');
    const html = `<form class="editor admin-form-wide" method="post" action="/admin/productos/${row.id || 'nuevo'}" data-product-form>
      <input type="hidden" name="version" value="${row.version || 0}">
      <input type="hidden" name="variants_json" value="" data-variants-input>
      <script type="application/json" data-variants-seed>${seedJson}</script>

      <div class="admin-card">
        <h2>Información básica</h2>
        ${field('Nombre del producto', 'name', row.name, 'required maxlength="120"')}
        <div class="pair">
          ${field('Marca', 'brand', row.brand, 'maxlength="80" placeholder="Aralía, Montoc, Trendy…"')}
          ${field('SKU (código único)', 'sku', row.sku, 'required maxlength="80"')}
        </div>
        <label>Descripción<textarea name="description" rows="4" maxlength="4000">${esc(row.description)}</textarea></label>
      </div>

      <div class="admin-card">
        <h2>Precio e inventario</h2>
        <div class="pair">
          ${field('Precio de venta (COP)', 'price', row.price, 'type="number" min="0" step="1"')}
          ${field('Precio anterior / tachado (opcional para promo)', 'compare_price', row.compare_price || '', 'type="number" min="0" step="1" placeholder="Ej. 55000"')}
        </div>
        ${field('Unidades disponibles (solo si NO tiene tonos abajo)', 'stock', row.stock ?? 0, 'type="number" min="0" step="1" required')}
      </div>

      <div class="admin-card">
        <h2>Imagen principal</h2>
        ${imagePickerField('Fotografía principal del producto', 'photo', row.photo || '')}
      </div>

      <div class="admin-card" data-variants-builder>
        <div class="bar">
          <div>
            <h2>Tonos / Variantes</h2>
            <p class="field-hint">Agrega cada tono con su color, stock propio y fotografía. Al guardar, el stock total se calcula automáticamente.</p>
          </div>
          <button type="button" class="button secondary" data-add-variant>+ Agregar tono</button>
        </div>
        <div class="variants-list" data-variants-list></div>
      </div>

      <div class="admin-card">
        <h2>Categorías y visibilidad</h2>
        ${sections.length ? `<fieldset class="cat-tree"><legend>Asigna categorías y subcategorías</legend>${catTree}</fieldset>` : '<p>Aún no hay categorías creadas.</p>'}
        <label class="check"><input type="checkbox" name="published"${checked(row.published)}>Publicar este producto en la tienda</label>
        <div class="bar"><button>Guardar producto</button><a href="/admin/productos">Volver a productos</a></div>
      </div>
    </form>`;
    return adminLayout(row.id ? 'Editar producto' : 'Nuevo producto', html, { active: 'productos', eyebrow: 'Catálogo' });
  }

  function categoriesPage(saved = '') {
    const sections = allSections();
    const parents = sections.filter(s => !s.parent_id);
    const byParent = new Map();
    for (const s of sections) {
      if (s.parent_id) {
        if (!byParent.has(s.parent_id)) byParent.set(s.parent_id, []);
        byParent.get(s.parent_id).push(s);
      }
    }
    const ordered = [];
    for (const p of parents) {
      ordered.push({ ...p, isSub: false });
      for (const k of byParent.get(p.id) || []) ordered.push({ ...k, isSub: true, parentName: p.name });
    }
    // Include any orphan subcategories if parent was removed
    const seen = new Set(ordered.map(x => x.id));
    for (const s of sections) if (!seen.has(s.id)) ordered.push({ ...s, isSub: Boolean(s.parent_id) });

    const rows = ordered.map(s => `<tr>
      <td>${s.isSub ? `<span class="sub-indent">↳</span> ` : ''}<strong><a href="/admin/categorias/${s.id}">${esc(s.name)}</a></strong>${s.parentName ? `<div class="cell-sub">Subcategoría de ${esc(s.parentName)}</div>` : ''}</td>
      <td>${s.position}</td>
      <td><span class="status-pill${s.published ? ' paid' : ''}">${s.published ? 'Publicada' : 'Borrador'}</span></td>
      <td><a class="button secondary btn-sm" href="/admin/categorias/${s.id}">Editar</a></td>
    </tr>`).join('');

    const body = `<section class="admin-card">
      <div class="bar"><h2>Estructura del catálogo</h2><a class="button" href="/admin/categorias/nuevo">+ Nueva categoría</a></div>
      ${ordered.length ? `<div class="scroll"><table><thead><tr><th>Categoría / Subcategoría</th><th>Orden</th><th>Estado</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>` : '<p>Aún no has creado categorías.</p>'}
    </section>`;
    return adminLayout('Categorías y subcategorías', body, { active: 'categorias', eyebrow: 'Organización', notice: noticeText(saved) });
  }

  function categoryEditor(row = {}) {
    const parents = allSections().filter(s => !s.parent_id && s.id !== row.id);
    const parentOpts = `<option value="">Ninguna (categoría principal)</option>` +
      parents.map(p => `<option value="${p.id}"${Number(row.parent_id) === p.id ? ' selected' : ''}>${esc(p.name)}</option>`).join('');
    const html = `<form class="editor admin-card" method="post" action="/admin/categorias/${row.id || 'nuevo'}">
      <input type="hidden" name="version" value="${row.version || 0}">
      ${field('Nombre', 'name', row.name, 'required maxlength="120"')}
      <label>Categoría padre (opcional para crear subcategoría)<select name="parent_id">${parentOpts}</select></label>
      <label>Descripción<textarea name="description" rows="3" maxlength="4000">${esc(row.description)}</textarea></label>
      ${field('Orden de aparición', 'position', row.position ?? 1, 'type="number" min="0" required')}
      <label class="check"><input type="checkbox" name="published"${checked(row.published)}>Publicar en la tienda</label>
      <div class="bar"><button>Guardar categoría</button><a href="/admin/categorias">Volver</a></div>
    </form>`;
    return adminLayout(row.id ? 'Editar categoría' : 'Nueva categoría', html, { active: 'categorias', eyebrow: 'Organización' });
  }

  function bannersPage(saved = '') {
    const rows = db.prepare('SELECT * FROM banners ORDER BY position, id').all();
    const list = rows.length
      ? `<div class="banner-admin-grid">${rows.map((b, idx) => `<article class="banner-admin-card">
          <div class="banner-admin-media">${b.photo ? `<img src="${esc(b.photo)}" alt="">` : '<span class="img-preview-empty">Sin imagen</span>'}</div>
          <div class="banner-admin-body">
            <div class="bar"><span class="status-pill${b.published ? ' paid' : ''}">${b.published ? (idx === 0 ? 'Hero principal' : 'Promo activa') : 'Borrador'}</span><span class="cell-sub">Orden ${b.position}</span></div>
            <h3>${esc(b.title)}</h3>
            ${b.subtitle ? `<p class="cell-sub">${esc(b.subtitle)}</p>` : ''}
            <div class="bar">
              <a class="button secondary btn-sm" href="/admin/banners/${b.id}">Editar</a>
              <form method="post" action="/admin/banners/${b.id}/eliminar"><button class="text">Eliminar</button></form>
            </div>
          </div>
        </article>`).join('')}</div>`
      : '<p>Aún no has creado banners. El primero publicado aparece como portada principal del Home; los siguientes se muestran como banners promocionales.</p>';

    return adminLayout('Banners', `<section class="admin-card"><div class="bar"><h2>Banners de la tienda</h2><a class="button" href="/admin/banners/nuevo">+ Nuevo banner</a></div>${list}</section>`, { active: 'banners', eyebrow: 'Diseño visual', notice: noticeText(saved) });
  }

  function bannerEditor(row = {}) {
    const html = `<form class="editor admin-card" method="post" action="/admin/banners/${row.id || 'nuevo'}">
      ${field('Texto superior (eyebrow)', 'eyebrow', row.eyebrow ?? 'Aralía Beauty Store', 'maxlength="80"')}
      ${field('Título principal', 'title', row.title ?? '', 'required maxlength="120" placeholder="Esta será tu tienda favorita."')}
      ${field('Subtítulo', 'subtitle', row.subtitle ?? '', 'maxlength="200" placeholder="Todo tu maquillaje, en un solo lugar"')}
      <div class="pair">
        ${field('Texto del botón', 'cta_label', row.cta_label ?? 'Ver todo el catálogo', 'maxlength="60"')}
        ${field('Enlace del botón', 'cta_url', row.cta_url ?? '/catalogo', 'required maxlength="200" placeholder="/catalogo o /secciones/1"')}
      </div>
      ${imagePickerField('Imagen del banner (horizontal recomendada 16:9)', 'photo', row.photo || '')}
      ${field('Orden (1 = Hero principal del Home)', 'position', row.position ?? 1, 'type="number" min="1" required')}
      <label class="check"><input type="checkbox" name="published"${checked(row.id ? row.published : 1)}>Publicar este banner</label>
      <div class="bar"><button>Guardar banner</button><a href="/admin/banners">Volver a banners</a></div>
    </form>`;
    return adminLayout(row.id ? 'Editar banner' : 'Nuevo banner', html, { active: 'banners', eyebrow: 'Diseño visual' });
  }

  function promosPage(saved = '') {
    const coupons = db.prepare('SELECT * FROM coupons ORDER BY id DESC').all();
    const saleProducts = db.prepare('SELECT id, name, price, compare_price FROM products WHERE compare_price IS NOT NULL AND price IS NOT NULL AND compare_price > price ORDER BY name').all();
    const couponTable = coupons.length
      ? `<div class="scroll"><table><thead><tr><th>Código</th><th>Descuento</th><th>Compra mínima</th><th>Vence</th><th>Estado</th><th></th></tr></thead><tbody>${coupons.map(c => `<tr>
          <td><strong>${esc(c.code)}</strong></td>
          <td>${c.kind === 'percent' ? c.value + '%' : money.format(c.value)}</td>
          <td>${c.min_subtotal ? money.format(c.min_subtotal) : 'Sin mínimo'}</td>
          <td>${c.expires_at ? esc(c.expires_at) : 'Sin vencimiento'}</td>
          <td><span class="status-pill${c.active ? ' paid' : ' warn'}">${c.active ? 'Activo' : 'Inactivo'}</span></td>
          <td class="cell-actions"><a class="button secondary btn-sm" href="/admin/promos/${c.id}">Editar</a><form method="post" action="/admin/promos/${c.id}/eliminar"><button class="text">Eliminar</button></form></td>
        </tr>`).join('')}</tbody></table></div>`
      : '<p>Todavía no has creado cupones de descuento.</p>';

    const saleList = saleProducts.length
      ? `<div class="scroll"><table><thead><tr><th>Producto</th><th>Antes</th><th>Ahora</th><th>Ahorro</th><th></th></tr></thead><tbody>${saleProducts.map(p => {
          const pct = Math.round(((p.compare_price - p.price) / p.compare_price) * 100);
          return `<tr><td><strong>${esc(p.name)}</strong></td><td><span class="price-old">${money.format(p.compare_price)}</span></td><td><strong>${money.format(p.price)}</strong></td><td><span class="status-pill paid">-${pct}%</span></td><td><a href="/admin/productos/${p.id}">Editar</a></td></tr>`;
        }).join('')}</tbody></table></div>`
      : '<p>Para poner un producto en oferta, edita el producto y agrega un <strong>Precio anterior / tachado</strong> mayor a su precio de venta.</p>';

    const body = `<section class="admin-card"><div class="bar"><h2>Cupones de descuento</h2><a class="button" href="/admin/promos/nuevo">+ Nuevo cupón</a></div>${couponTable}</section>
      <section class="admin-card"><div class="bar"><h2>Productos con precio promocional</h2><a href="/admin/productos">Ir a productos →</a></div>${saleList}</section>`;
    return adminLayout('Promociones y cupones', body, { active: 'promos', eyebrow: 'Marketing', notice: noticeText(saved) });
  }

  function promoEditor(row = {}) {
    const kind = row.kind || 'percent';
    const html = `<form class="editor admin-card" method="post" action="/admin/promos/${row.id || 'nuevo'}">
      ${field('Código del cupón (sin espacios)', 'code', row.code || '', 'required maxlength="30" placeholder="Ej. ARALIA15 o BIENVENIDA"')}
      <div class="pair">
        <label>Tipo de descuento<select name="kind"><option value="percent"${kind === 'percent' ? ' selected' : ''}>Porcentaje (%)</option><option value="fixed"${kind === 'fixed' ? ' selected' : ''}>Monto fijo (COP)</option></select></label>
        ${field('Valor (% o COP)', 'value', row.value ?? 10, 'type="number" min="1" max="9999999" required')}
      </div>
      <div class="pair">
        ${field('Compra mínima (COP, 0 sin mínimo)', 'min_subtotal', row.min_subtotal ?? 0, 'type="number" min="0" max="999999999" required')}
        ${field('Fecha límite (opcional)', 'expires_at', row.expires_at || '', 'type="date"')}
      </div>
      <label class="check"><input type="checkbox" name="active"${checked(row.id ? row.active : 1)}>Cupón activo</label>
      <div class="bar"><button>Guardar cupón</button><a href="/admin/promos">Volver a promociones</a></div>
    </form>`;
    return adminLayout(row.id ? 'Editar cupón' : 'Nuevo cupón', html, { active: 'promos', eyebrow: 'Marketing' });
  }

  function ordersPage(filter = '') {
    let where = '';
    const params = [];
    if (['Reservado', 'Pagado', 'Vencido'].includes(filter)) {
      where = 'WHERE o.status=?';
      params.push(filter);
    } else if (filter === 'regalo') {
      where = 'WHERE COALESCE(d.is_gift,0)=1';
    }
    const rows = db.prepare(`SELECT o.id, o.customer, o.status,
      COALESCE(d.is_gift,0) AS is_gift, COALESCE(d.coupon_code,'') AS coupon_code,
      COALESCE(d.discount,0) AS discount, d.amount AS shipping,
      (SELECT COALESCE(SUM(qty*price),0) FROM order_items WHERE order_id=o.id) AS subtotal,
      (SELECT COUNT(*) FROM approved_payments WHERE order_id=o.id AND primary_payment=0) AS extras
      FROM orders o LEFT JOIN order_delivery d ON d.order_id=o.id ${where} ORDER BY o.id DESC`).all(...params);
    const pills = [['', 'Todos'], ['Reservado', 'Reservados'], ['Pagado', 'Pagados'], ['Vencido', 'Vencidos'], ['regalo', 'Regalos']]
      .map(([val, label]) => `<a href="/admin/pedidos${val ? '?estado=' + val : ''}"${filter === val ? ' aria-current="page"' : ''}>${label}</a>`).join('');
    const table = rows.length
      ? `<div class="scroll"><table><thead><tr><th>Pedido</th><th>Clienta</th><th>Total</th><th>Extras</th><th>Estado</th><th></th></tr></thead><tbody>${rows.map(o => {
          const total = Math.max(0, o.subtotal - o.discount) + (o.shipping || 0);
          const tags = [
            o.is_gift ? '<span class="status-pill">Regalo</span>' : '',
            o.coupon_code ? `<span class="status-pill">${esc(o.coupon_code)}</span>` : '',
            o.extras ? `<span class="status-pill warn">Cobro doble (${o.extras})</span>` : ''
          ].filter(Boolean).join(' ');
          return `<tr><td><strong>#${o.id}</strong></td><td>${esc(o.customer)}</td><td>${money.format(total)}</td><td>${tags || '<span class="cell-sub">—</span>'}</td><td><span class="status-pill${o.status === 'Pagado' ? ' paid' : o.status.includes('revisar') || o.status === 'Vencido' ? ' warn' : ''}">${esc(o.status)}</span></td><td><a class="button secondary btn-sm" href="/pedidos/${o.id}">Detalle</a></td></tr>`;
        }).join('')}</tbody></table></div>`
      : '<p>No hay pedidos en esta vista.</p>';
    return adminLayout('Pedidos', `<section class="admin-card"><div class="bar"><div class="filter-pills">${pills}</div><a class="button secondary btn-sm" href="/admin/pedidos/exportar.csv">Exportar CSV</a></div>${table}</section>`, { active: 'pedidos', eyebrow: 'Operación' });
  }

  function settingsPage(saved = '') {
    const s = getSettings();
    const carriers = db.prepare('SELECT * FROM shipping_carriers ORDER BY active DESC, name').all();
    const scopeLabels = { metro: 'Medellín y área metro', nacional: 'Resto de Colombia', ambas: 'Toda Colombia' };
    const carriersHtml = carriers.length
      ? `<div class="carrier-grid">${carriers.map(c => `<article class="carrier-card">
          <div class="bar">
            <strong>${esc(c.name)}</strong>
            <span class="status-pill${c.active ? ' paid' : ''}">${c.active ? 'Activa' : 'Inactiva'}</span>
          </div>
          <p class="cell-sub">Cobertura: ${esc(scopeLabels[c.zone_scope] || c.zone_scope)} · ${c.api_endpoint ? (c.api_key ? 'API conectada' : 'API pendiente de clave') : 'Rastreo directo'}</p>
          <div class="bar">
            <a class="button secondary btn-sm" href="/admin/transportadoras/${c.id}">Configurar</a>
            <form method="post" action="/admin/transportadoras/${c.id}/eliminar"><button class="text">Eliminar</button></form>
          </div>
        </article>`).join('')}</div>`
      : '<p>Aún no hay transportadoras configuradas.</p>';

    const shipFields = Array.from(zones, ([key, label]) => field(label + ' (COP)', key, rate(key) ?? '', 'type="number" min="0" max="999999999" step="1"')).join('');
    const html = `<section class="admin-card">
      <div class="bar">
        <div><h2>Conexión de transportadoras</h2><p class="field-hint">Activa transportadoras de Colombia o conecta agregadores como MiPaquete / Envíoclick para generar enlaces de rastreo y guías.</p></div>
        <a class="button" href="/admin/transportadoras/nuevo">+ Transportadora</a>
      </div>
      ${carriersHtml}
    </section>
    <section class="admin-card">
      <h2>Tarifas de envío</h2>
      <form class="editor" method="post" action="/admin/envios">
        <div class="pair">${shipFields}</div>
        <p class="field-hint">Deja la tarifa vacía si está pendiente. Ingresa 0 para envío gratis en esa zona.</p>
        <button>Guardar tarifas</button>
      </form>
    </section>
    <section class="admin-card">
      <h2>Ajustes de la tienda</h2>
      <form class="editor" method="post" action="/admin/ajustes">
        ${field('Texto barra superior animada', 'topbar_text', s.topbarText, 'required maxlength="80"')}
        <div class="pair">
          ${field('WhatsApp (solo números con código país, ej. 573001234567)', 'whatsapp_number', s.whatsappNumber, 'required pattern="[0-9]{8,15}" maxlength="15"')}
          ${field('Envío gratis desde (COP, 0 para desactivar)', 'free_shipping_min', s.freeShippingMin, 'type="number" min="0" max="999999999" step="1" required')}
        </div>
        ${field('Mensaje inicial de WhatsApp', 'whatsapp_message', s.whatsappMessage, 'maxlength="200"')}
        <div class="pair">
          ${field('URL de Instagram (HTTPS)', 'instagram_url', s.instagramUrl, 'type="url" maxlength="250"')}
          ${field('URL de TikTok (HTTPS)', 'tiktok_url', s.tiktokUrl, 'type="url" maxlength="250"')}
        </div>
        <p class="field-hint">Los cambios se reflejan al instante en toda la tienda sin reiniciar el servidor.</p>
        <button>Guardar ajustes</button>
      </form>
    </section>`;
    return adminLayout('Envíos y ajustes', html, { active: 'ajustes', eyebrow: 'Logística y configuración', notice: noticeText(saved) });
  }

  function carrierEditor(row = {}) {
    const provider = row.provider || 'coordinadora';
    const scope = row.zone_scope || 'ambas';
    const providers = [
      ['coordinadora', 'Coordinadora'],
      ['servientrega', 'Servientrega'],
      ['interrapidisimo', 'Interrapidísimo'],
      ['envia', 'Envía'],
      ['tcc', 'TCC'],
      ['mipaquete', 'MiPaquete (API)'],
      ['envioclick', 'Envíoclick (API)'],
      ['domicilio', 'Domicilio local'],
      ['manual', 'Otra / personalizada']
    ];
    const html = `<form class="editor admin-card" method="post" action="/admin/transportadoras/${row.id || 'nuevo'}">
      <div class="pair">
        ${field('Nombre visible', 'name', row.name || '', 'required maxlength="80" placeholder="Ej. Coordinadora"')}
        <label>Proveedor<select name="provider">${providers.map(([val, lbl]) => `<option value="${val}"${provider === val ? ' selected' : ''}>${lbl}</option>`).join('')}</select></label>
      </div>
      <label>Cobertura<select name="zone_scope">
        <option value="ambas"${scope === 'ambas' ? ' selected' : ''}>Toda Colombia (Medellín + Nacional)</option>
        <option value="metro"${scope === 'metro' ? ' selected' : ''}>Solo Medellín y área metropolitana</option>
        <option value="nacional"${scope === 'nacional' ? ' selected' : ''}>Solo resto de Colombia</option>
      </select></label>
      ${field('URL de rastreo (usa {guia} donde va el número de guía)', 'tracking_url', row.tracking_url || '', 'type="url" maxlength="300" placeholder="https://.../rastreo?guia={guia}"')}
      <div class="pair">
        ${field('Endpoint API (opcional, HTTPS)', 'api_endpoint', row.api_endpoint || '', 'type="url" maxlength="300" placeholder="https://api-v2.mipaquete.com"')}
        <label>API Key / Token (opcional)<input type="password" name="api_key" value="" maxlength="250" autocomplete="new-password" placeholder="${row.api_key ? 'Guardada · escribe solo para cambiarla' : 'Pega aquí tu clave API'}"></label>
      </div>
      <label class="check"><input type="checkbox" name="active"${checked(row.id ? row.active : 1)}>Transportadora activa</label>
      <div class="bar"><button>Guardar transportadora</button><a href="/admin/ajustes">Volver a envíos</a></div>
    </form>`;
    return adminLayout(row.id ? 'Configurar transportadora' : 'Nueva transportadora', html, { active: 'ajustes', eyebrow: 'Logística' });
  }

  function saveCarrier(id, data) {
    const name = (data.get('name') || '').trim();
    const provider = (data.get('provider') || 'manual').trim();
    const scope = (data.get('zone_scope') || 'ambas').trim();
    const trackingUrl = (data.get('tracking_url') || '').trim();
    const apiEndpoint = (data.get('api_endpoint') || '').trim();
    const apiKeyInput = (data.get('api_key') || '').trim();
    const active = Number(data.get('active') === 'on');
    if (!name || name.length > 80) fail(422, 'Ingresa un nombre válido para la transportadora.');
    if (!['metro', 'nacional', 'ambas'].includes(scope)) fail(422, 'Cobertura inválida.');
    if (trackingUrl && (trackingUrl.length > 300 || URL.parse(trackingUrl.replace('{guia}', '123'))?.protocol !== 'https:')) {
      fail(422, 'La URL de rastreo debe iniciar con https://');
    }
    if (apiEndpoint && (apiEndpoint.length > 300 || URL.parse(apiEndpoint)?.protocol !== 'https:')) {
      fail(422, 'El endpoint API debe iniciar con https://');
    }
    if (id) {
      const existing = db.prepare('SELECT api_key FROM shipping_carriers WHERE id=?').get(id);
      const nextKey = apiKeyInput || existing?.api_key || '';
      db.prepare('UPDATE shipping_carriers SET name=?, provider=?, zone_scope=?, tracking_url=?, api_endpoint=?, api_key=?, active=? WHERE id=?')
        .run(name, provider, scope, trackingUrl, apiEndpoint, nextKey, active, id);
    } else {
      db.prepare('INSERT INTO shipping_carriers(name,provider,zone_scope,tracking_url,api_endpoint,api_key,active) VALUES(?,?,?,?,?,?,?)')
        .run(name, provider, scope, trackingUrl, apiEndpoint, apiKeyInput, active);
    }
  }

  function saveBanner(id, data) {
    const eyebrow = (data.get('eyebrow') || '').trim();
    const title = (data.get('title') || '').trim();
    const subtitle = (data.get('subtitle') || '').trim();
    const ctaLabel = (data.get('cta_label') || '').trim();
    const ctaUrl = (data.get('cta_url') || '/catalogo').trim();
    const photo = (data.get('photo') || '').trim();
    const posRaw = (data.get('position') || '1').trim();
    const published = Number(data.get('published') === 'on');
    if (!title || title.length > 120) fail(422, 'Ingresa un título válido para el banner.');
    if (eyebrow.length > 80 || subtitle.length > 200 || ctaLabel.length > 60) fail(422, 'Uno de los textos del banner es demasiado largo.');
    if (!/^\/[a-z0-9/_?=&%-]*$/i.test(ctaUrl) && URL.parse(ctaUrl)?.protocol !== 'https:') fail(422, 'El enlace del botón debe ser una ruta interna (/catalogo) o HTTPS.');
    if (!isAllowedPhotoUrl(photo)) fail(422, 'La imagen del banner no es válida.');
    if (!/^\d{1,4}$/.test(posRaw)) fail(422, 'Orden inválido.');
    const pos = Number(posRaw);
    if (id) {
      db.prepare('UPDATE banners SET eyebrow=?, title=?, subtitle=?, cta_label=?, cta_url=?, photo=?, position=?, published=? WHERE id=?').run(eyebrow, title, subtitle, ctaLabel, ctaUrl, photo, pos, published, id);
    } else {
      db.prepare('INSERT INTO banners(eyebrow,title,subtitle,cta_label,cta_url,photo,position,published) VALUES(?,?,?,?,?,?,?,?)').run(eyebrow, title, subtitle, ctaLabel, ctaUrl, photo, pos, published);
    }
  }

  function saveCoupon(id, data) {
    const code = (data.get('code') || '').trim().toUpperCase();
    const kind = data.get('kind');
    const valueRaw = (data.get('value') || '').trim();
    const minRaw = (data.get('min_subtotal') || '0').trim();
    const expires = (data.get('expires_at') || '').trim();
    const active = Number(data.get('active') === 'on');
    if (!/^[A-Z0-9_-]{3,30}$/.test(code)) fail(422, 'El código debe tener entre 3 y 30 letras o números (sin espacios).');
    if (!['percent', 'fixed'].includes(kind)) fail(422, 'Tipo de cupón inválido.');
    if (!/^\d{1,9}$/.test(valueRaw) || Number(valueRaw) < 1) fail(422, 'Ingresa un valor válido.');
    const value = Number(valueRaw);
    if (kind === 'percent' && value > 90) fail(422, 'El descuento porcentual máximo permitido es 90%.');
    if (!/^\d{1,9}$/.test(minRaw)) fail(422, 'Compra mínima inválida.');
    if (expires && !/^\d{4}-\d{2}-\d{2}$/.test(expires)) fail(422, 'Fecha límite inválida.');
    try {
      if (id) {
        db.prepare('UPDATE coupons SET code=?, kind=?, value=?, min_subtotal=?, expires_at=?, active=? WHERE id=?').run(code, kind, value, Number(minRaw), expires, active, id);
      } else {
        db.prepare('INSERT INTO coupons(code,kind,value,min_subtotal,expires_at,active) VALUES(?,?,?,?,?,?)').run(code, kind, value, Number(minRaw), expires, active);
      }
    } catch (err) {
      if (err.message.includes('UNIQUE')) fail(409, 'Ya existe un cupón con ese código.');
      throw err;
    }
  }

  function notificationsPage(saved = '') {
    const list = db.prepare('SELECT * FROM notifications ORDER BY is_read ASC, id DESC LIMIT 80').all();
    const alerts = db.prepare(`SELECT a.id, a.variant_name, a.contact, a.created_at, p.id AS pid, p.name AS pname
      FROM stock_alerts a JOIN products p ON p.id=a.product ORDER BY a.id DESC LIMIT 40`).all();
    const kindLabels = { pedido: 'Pedido', pago: 'Pago', stock: 'Inventario', alerta: 'Alerta', agotado: 'Lista espera' };
    const notifRows = list.length
      ? `<div class="notif-list">${list.map(n => {
          const dt = new Date(n.created_at).toLocaleString('es-CO', { timeZone: 'America/Bogota', dateStyle: 'short', timeStyle: 'short' });
          const pillCls = n.kind === 'pago' ? ' paid' : (n.kind === 'alerta' || n.kind === 'stock') ? ' warn' : '';
          return `<article class="notif-item${n.is_read ? ' is-read' : ' is-unread'}">
            <div class="notif-meta"><span class="status-pill${pillCls}">${esc(kindLabels[n.kind] || 'Aviso')}</span><span class="cell-sub">${esc(dt)}</span></div>
            <div class="notif-body"><strong>${esc(n.title)}</strong>${n.body ? `<p>${esc(n.body)}</p>` : ''}</div>
            <div class="notif-actions"><a class="button secondary btn-sm" href="${esc(n.link || '/admin')}">Abrir</a>${n.is_read ? '' : `<form method="post" action="/admin/notificaciones/${n.id}/leer"><button class="text">Marcar leída</button></form>`}</div>
          </article>`;
        }).join('')}</div>`
      : '<p>No tienes notificaciones pendientes. Aquí aparecerán nuevos pedidos, pagos aprobados, alertas de stock bajo y solicitudes de clientas.</p>';

    const alertRows = alerts.length
      ? `<div class="scroll"><table><thead><tr><th>Producto / Tono</th><th>Contacto</th><th>Fecha</th></tr></thead><tbody>${alerts.map(a => {
          const dt = new Date(a.created_at).toLocaleDateString('es-CO', { timeZone: 'America/Bogota' });
          return `<tr><td><a href="/admin/productos/${a.pid}"><strong>${esc(a.pname)}</strong></a>${a.variant_name ? ` <span class="cell-sub">(${esc(a.variant_name)})</span>` : ''}</td><td>${esc(a.contact)}</td><td>${esc(dt)}</td></tr>`;
        }).join('')}</tbody></table></div>`
      : '<p>Aún no hay solicitudes de aviso de reabastecimiento.</p>';

    const body = `<section class="admin-card">
      <div class="bar"><h2>Centro de notificaciones</h2><form method="post" action="/admin/notificaciones/leer-todas"><button class="secondary btn-sm">Marcar todas leídas</button></form></div>
      ${notifRows}
    </section>
    <section class="admin-card">
      <h2>Lista de espera (avisar cuando vuelva el stock)</h2>
      ${alertRows}
    </section>`;
    return adminLayout('Notificaciones', body, { active: 'notificaciones', eyebrow: 'Alertas en tiempo real', notice: noticeText(saved) });
  }

  function customersPage(saved = '') {
    const customers = db.prepare(`SELECT c.*,
      (SELECT COUNT(*) FROM order_delivery d WHERE (c.email<>'' AND LOWER(d.email)=LOWER(c.email)) OR (c.phone<>'' AND d.phone=c.phone)) AS order_count,
      (SELECT COALESCE(SUM(i.qty*i.price),0) FROM order_items i JOIN order_delivery d ON d.order_id=i.order_id JOIN orders o ON o.id=i.order_id
        WHERE o.status='Pagado' AND ((c.email<>'' AND LOWER(d.email)=LOWER(c.email)) OR (c.phone<>'' AND d.phone=c.phone))) AS total_spent
      FROM customers c ORDER BY c.updated_at DESC, c.id DESC`).all();

    const rows = customers.map(c => {
      const waDigits = (c.phone || '').replace(/\D/g, '');
      const waLink = waDigits.length >= 8 ? `<a class="button secondary btn-sm" href="https://wa.me/${waDigits.startsWith('57') ? waDigits : '57' + waDigits}" target="_blank" rel="noopener noreferrer">WhatsApp ↗</a>` : '';
      return `<tr data-filter-row="${esc((c.name + ' ' + c.email + ' ' + c.phone + ' ' + c.city).toLowerCase())}">
        <td><strong><a href="/admin/clientas/${c.id}">${esc(c.name)}</a></strong>${c.notes ? `<div class="cell-sub">${esc(c.notes)}</div>` : ''}</td>
        <td>${c.email ? `<div>${esc(c.email)}</div>` : ''}${c.phone ? `<div class="cell-sub">${esc(c.phone)}</div>` : ''}</td>
        <td>${esc(c.city || '—')}</td>
        <td>${c.order_count}</td>
        <td><strong>${money.format(c.total_spent || 0)}</strong></td>
        <td class="cell-actions">${waLink}<a class="button secondary btn-sm" href="/admin/clientas/${c.id}">Editar</a></td>
      </tr>`;
    }).join('');

    const body = `<section class="admin-card">
      <div class="bar">
        <input type="search" class="admin-search" placeholder="Buscar por nombre, correo, teléfono o ciudad…" data-admin-filter aria-label="Buscar clientas">
        <div class="cell-actions">
          <a class="button secondary btn-sm" href="/admin/clientas/exportar.csv">Exportar CSV</a>
          <a class="button" href="/admin/clientas/nuevo">+ Nueva clienta</a>
        </div>
      </div>
      ${customers.length ? `<div class="scroll"><table><thead><tr><th>Clienta</th><th>Contacto</th><th>Ciudad</th><th>Pedidos</th><th>Total pagado</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>` : '<p>Tu base de datos de clientas se llena automáticamente con cada pedido, o puedes registrar clientas manualmente.</p>'}
    </section>`;
    return adminLayout('Base de datos de clientas', body, { active: 'clientas', eyebrow: 'CRM y fidelización', notice: noticeText(saved) });
  }

  function customerEditor(row = {}) {
    const html = `<form class="editor admin-card" method="post" action="/admin/clientas/${row.id || 'nuevo'}">
      ${field('Nombre completo', 'name', row.name || '', 'required maxlength="120"')}
      <div class="pair">
        ${field('Correo electrónico', 'email', row.email || '', 'type="email" maxlength="160"')}
        ${field('Teléfono / WhatsApp', 'phone', row.phone || '', 'maxlength="40" placeholder="Ej. 3001234567"')}
      </div>
      ${field('Ciudad', 'city', row.city || '', 'maxlength="120"')}
      <label>Notas internas (tonos favoritos, preferencias, VIP)<textarea name="notes" rows="3" maxlength="1000">${esc(row.notes || '')}</textarea></label>
      <div class="bar"><button>Guardar clienta</button><a href="/admin/clientas">Volver a clientas</a></div>
    </form>`;
    return adminLayout(row.id ? 'Editar clienta' : 'Nueva clienta', html, { active: 'clientas', eyebrow: 'CRM' });
  }

  function saveCustomer(id, data) {
    const name = (data.get('name') || '').trim();
    const email = (data.get('email') || '').trim().toLowerCase();
    const phone = (data.get('phone') || '').trim();
    const city = (data.get('city') || '').trim();
    const notes = (data.get('notes') || '').trim();
    if (!name || name.length > 120) fail(422, 'Ingresa un nombre válido.');
    if (email.length > 160 || phone.length > 40 || city.length > 120 || notes.length > 1000) fail(422, 'Uno de los campos es demasiado largo.');
    const now = Date.now();
    if (id) {
      db.prepare('UPDATE customers SET name=?, email=?, phone=?, city=?, notes=?, updated_at=? WHERE id=?').run(name, email, phone, city, notes, now, id);
    } else {
      db.prepare('INSERT INTO customers(name,email,phone,city,notes,created_at,updated_at) VALUES(?,?,?,?,?,?,?)').run(name, email, phone, city, notes, now, now);
    }
  }

  function reportsPage() {
    const paidStats = db.prepare(`SELECT COUNT(DISTINCT o.id) AS orders_n,
      COALESCE(SUM(i.qty * i.price), 0) AS gross
      FROM orders o JOIN order_items i ON i.order_id=o.id WHERE o.status='Pagado'`).get();
    const discountTotal = Number(db.prepare(`SELECT COALESCE(SUM(d.discount),0) AS s FROM order_delivery d JOIN orders o ON o.id=d.order_id WHERE o.status='Pagado'`).get().s);
    const giftOrders = Number(db.prepare(`SELECT COUNT(*) AS n FROM order_delivery WHERE is_gift=1`).get().n);
    const netSales = Math.max(0, Number(paidStats.gross || 0) - discountTotal);
    const avgTicket = paidStats.orders_n ? Math.round(netSales / paidStats.orders_n) : 0;

    const topProducts = db.prepare(`SELECT i.product, i.name, SUM(i.qty) AS units, SUM(i.qty*i.price) AS revenue
      FROM order_items i JOIN orders o ON o.id=i.order_id WHERE o.status='Pagado'
      GROUP BY i.product, i.name ORDER BY units DESC, revenue DESC LIMIT 10`).all();

    const lowProducts = db.prepare(`SELECT id, name, sku, stock FROM products WHERE stock <= 2 ORDER BY stock ASC, name LIMIT 20`).all();
    const lowVariants = db.prepare(`SELECT v.product, p.name AS pname, v.name AS vname, v.stock
      FROM product_variants v JOIN products p ON p.id=v.product WHERE v.stock <= 2 ORDER BY v.stock ASC, p.name LIMIT 30`).all();

    const kpis = `<div class="stats-grid">
      <div class="stat-card"><p class="stat-label">Ventas netas pagadas</p><p class="stat-value stat-money">${money.format(netSales)}</p></div>
      <div class="stat-card"><p class="stat-label">Ticket promedio</p><p class="stat-value stat-money">${money.format(avgTicket)}</p></div>
      <div class="stat-card"><p class="stat-label">Descuentos en cupones</p><p class="stat-value stat-money">${money.format(discountTotal)}</p></div>
      <div class="stat-card"><p class="stat-label">Pedidos de regalo</p><p class="stat-value">${giftOrders}</p></div>
    </div>`;

    const topHtml = topProducts.length
      ? `<div class="scroll"><table><thead><tr><th>Producto</th><th>Unidades</th><th>Ingresos</th></tr></thead><tbody>${topProducts.map(p => `<tr><td><a href="/admin/productos/${p.product}"><strong>${esc(p.name)}</strong></a></td><td>${p.units}</td><td><strong>${money.format(p.revenue)}</strong></td></tr>`).join('')}</tbody></table></div>`
      : '<p>Aún no hay ventas pagadas registradas para calcular el ranking.</p>';

    const lowHtml = (lowVariants.length || lowProducts.length)
      ? `<div class="scroll"><table><thead><tr><th>Artículo / Tono</th><th>Stock actual</th><th></th></tr></thead><tbody>${
          lowVariants.map(v => `<tr><td><strong>${esc(v.pname)}</strong> · ${esc(v.vname)}</td><td><span class="status-pill warn">${v.stock === 0 ? 'Agotado' : v.stock + ' u.'}</span></td><td><a class="button secondary btn-sm" href="/admin/productos/${v.product}">Reabastecer</a></td></tr>`).join('') +
          lowProducts.map(p => `<tr><td><strong>${esc(p.name)}</strong> <span class="cell-sub">${esc(p.sku)}</span></td><td><span class="status-pill warn">${p.stock === 0 ? 'Agotado' : p.stock + ' u.'}</span></td><td><a class="button secondary btn-sm" href="/admin/productos/${p.id}">Reabastecer</a></td></tr>`).join('')
        }</tbody></table></div>`
      : '<p>Todo tu inventario tiene stock saludable (más de 2 unidades).</p>';

    const body = `${kpis}
    <section class="admin-card">
      <div class="bar"><h2>Exportación para contabilidad y marketing</h2><div class="cell-actions"><a class="button secondary btn-sm" href="/admin/pedidos/exportar.csv">Pedidos CSV</a><a class="button secondary btn-sm" href="/admin/clientas/exportar.csv">Clientas CSV</a></div></div>
    </section>
    <section class="admin-card"><h2>Productos más vendidos</h2>${topHtml}</section>
    <section class="admin-card"><h2>Alertas de stock bajo / agotado</h2>${lowHtml}</section>`;
    return adminLayout('Reportes y analítica', body, { active: 'reportes', eyebrow: 'Inteligencia de negocio' });
  }

  function exportCustomersCsv() {
    const rows = db.prepare('SELECT id, name, email, phone, city, notes FROM customers ORDER BY id DESC').all();
    const header = ['ID', 'Nombre', 'Correo', 'Telefono', 'Ciudad', 'Notas'].map(csvCell).join(',');
    const lines = rows.map(r => [r.id, r.name, r.email, r.phone, r.city, r.notes].map(csvCell).join(','));
    return '\uFEFF' + [header, ...lines].join('\r\n');
  }

  function exportOrdersCsv() {
    const rows = db.prepare(`SELECT o.id, o.customer, o.status,
      COALESCE(d.email,'') AS email, COALESCE(d.phone,'') AS phone,
      COALESCE(d.city,'') AS city, COALESCE(d.address,'') AS address,
      COALESCE(d.carrier_name,'') AS carrier, COALESCE(d.tracking_number,'') AS tracking,
      COALESCE(d.shipping_status,'Pendiente') AS ship_status,
      COALESCE(d.coupon_code,'') AS coupon, COALESCE(d.discount,0) AS discount,
      COALESCE(d.amount,0) AS shipping, COALESCE(d.is_gift,0) AS is_gift,
      (SELECT COALESCE(SUM(qty*price),0) FROM order_items WHERE order_id=o.id) AS subtotal
      FROM orders o LEFT JOIN order_delivery d ON d.order_id=o.id ORDER BY o.id DESC`).all();
    const header = ['Pedido', 'Clienta', 'Correo', 'Telefono', 'Ciudad', 'Direccion', 'Estado', 'Subtotal', 'Descuento', 'Cupon', 'Envio', 'Total', 'Regalo', 'Transportadora', 'Guia', 'EstadoEnvio'].map(csvCell).join(',');
    const lines = rows.map(r => {
      const total = Math.max(0, r.subtotal - r.discount) + (r.shipping || 0);
      return [r.id, r.customer, r.email, r.phone, r.city, r.address, r.status, r.subtotal, r.discount, r.coupon, r.shipping, total, r.is_gift ? 'Si' : 'No', r.carrier, r.tracking, r.ship_status].map(csvCell).join(',');
    });
    return '\uFEFF' + [header, ...lines].join('\r\n');
  }

  return {
    adminLayout,
    dashboard,
    productsPage,
    productEditor,
    categoriesPage,
    categoryEditor,
    bannersPage,
    bannerEditor,
    promosPage,
    promoEditor,
    ordersPage,
    settingsPage,
    carrierEditor,
    notificationsPage,
    customersPage,
    customerEditor,
    reportsPage,
    exportCustomersCsv,
    exportOrdersCsv,
    saveBanner,
    saveCoupon,
    saveCarrier,
    saveCustomer
  };
}
