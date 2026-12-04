import { paymentEvent } from './eventos.mjs';
import { sandboxCheckout } from './wompi.mjs';
import { orders } from './pedidos.mjs';
import { createAdmin, handleImageUpload, isAllowedPhotoUrl } from './admin.mjs';
import http from 'node:http';
import { DatabaseSync } from 'node:sqlite';
import { randomBytes, timingSafeEqual, createHash } from 'node:crypto';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { join } from 'node:path';

const port = Number(process.env.PORT || 4177);
const host = process.env.HOST || '127.0.0.1';
const origin = (process.env.PUBLIC_ORIGIN || ('http://localhost:' + port)).replace(/\/$/, '');
const publicHost = new URL(origin).host;
const isHttps = origin.startsWith('https://');
const secureCookie = isHttps ? '; Secure' : '';
const allowedHosts = new Set(['localhost:' + port, '127.0.0.1:' + port, publicHost]);
const dir = process.env.ARALIA_DATA_DIR || fileURLToPath(new URL('./datos/', import.meta.url));
const uploadsDir = join(dir, 'uploads');
mkdirSync(uploadsDir, { recursive: true, mode: 0o700 });
try {
  process.loadEnvFile(join(dir, 'wompi.env'));
} catch (err) {
  if (err.code !== 'ENOENT') throw err;
}
const passfile = join(dir, 'clave-panel.txt');
try {
  writeFileSync(passfile, randomBytes(24).toString('base64url') + '\n', { flag: 'wx', mode: 0o600 });
} catch (err) { if (err.code !== 'EEXIST') throw err; }
const digest = value => createHash('sha256').update(value).digest();
const password = digest(readFileSync(passfile, 'utf8').trim());
const rateBuckets = new Map();
function checkRate(bucket, max, windowMs) {
  const now = Date.now();
  const hits = (rateBuckets.get(bucket) || []).filter(ts => now - ts < windowMs);
  if (hits.length >= max) fail(429, 'Demasiados intentos. Intenta de nuevo en unos minutos.');
  hits.push(now);
  rateBuckets.set(bucket, hits);
}
const db = new DatabaseSync(join(dir, 'tienda.sqlite'));
db.exec(`PRAGMA foreign_keys=ON;
PRAGMA journal_mode=WAL;
CREATE TABLE IF NOT EXISTS sections (
 id INTEGER PRIMARY KEY, name TEXT NOT NULL, description TEXT NOT NULL, position INTEGER NOT NULL,
 published INTEGER NOT NULL DEFAULT 0, version INTEGER NOT NULL DEFAULT 1);
CREATE TABLE IF NOT EXISTS products (
 id INTEGER PRIMARY KEY, sku TEXT NOT NULL COLLATE NOCASE UNIQUE, name TEXT NOT NULL, description TEXT NOT NULL,
 price INTEGER CHECK(price>=0), stock INTEGER NOT NULL DEFAULT 0 CHECK(stock>=0), photo TEXT NOT NULL,
 published INTEGER NOT NULL DEFAULT 0, version INTEGER NOT NULL DEFAULT 1, brand TEXT NOT NULL DEFAULT '');
CREATE TABLE IF NOT EXISTS placements (
 product INTEGER REFERENCES products(id), section INTEGER REFERENCES sections(id),
 PRIMARY KEY(product,section));
CREATE TABLE IF NOT EXISTS store_settings (
 key TEXT PRIMARY KEY, value TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS admin_sessions (
 token TEXT PRIMARY KEY, expires INTEGER NOT NULL);
`);
if (!db.prepare("PRAGMA table_info(products)").all().some(c => c.name === 'brand')) {
  db.exec("ALTER TABLE products ADD COLUMN brand TEXT NOT NULL DEFAULT ''");
}
if (!db.prepare("PRAGMA table_info(products)").all().some(c => c.name === 'compare_price')) {
  db.exec("ALTER TABLE products ADD COLUMN compare_price INTEGER CHECK(compare_price>=0)");
}
if (!db.prepare("PRAGMA table_info(sections)").all().some(c => c.name === 'parent_id')) {
  db.exec("ALTER TABLE sections ADD COLUMN parent_id INTEGER REFERENCES sections(id) ON DELETE SET NULL");
}
const shop = orders(db);
if (!db.prepare('SELECT 1 FROM banners LIMIT 1').get()) {
  db.prepare(`INSERT INTO banners(eyebrow,title,subtitle,cta_label,cta_url,photo,position,published)
    VALUES('Aralía Beauty Store','Esta será tu tienda favorita.','Todo tu maquillaje, en un solo lugar','Ver todo el catálogo','/catalogo','/assets/hero-aralia.jpg',1,1)`).run();
}
if (!db.prepare('SELECT 1 FROM shipping_carriers LIMIT 1').get()) {
  const insCarrier = db.prepare('INSERT INTO shipping_carriers(name,provider,zone_scope,tracking_url,api_endpoint,api_key,active) VALUES(?,?,?,?,?,?,?)');
  insCarrier.run('Domicilio Medellín', 'domicilio', 'metro', '', '', '', 1);
  insCarrier.run('Coordinadora', 'coordinadora', 'ambas', 'https://www.coordinadora.com/portafolio-de-servicios/servicios-en-linea/rastrear-guias/?guia={guia}', '', '', 1);
  insCarrier.run('Servientrega', 'servientrega', 'nacional', 'https://www.servientrega.com/wps/portal/rastreo-envio?guia={guia}', '', '', 0);
  insCarrier.run('Interrapidísimo', 'interrapidisimo', 'nacional', 'https://www.interrapidisimo.com/sigue-tu-envio/?guia={guia}', '', '', 0);
  insCarrier.run('MiPaquete (API)', 'mipaquete', 'ambas', 'https://mipaquete.com/rastreo/?guia={guia}', 'https://api-v2.mipaquete.com', '', 0);
}
const zones = new Map([['metro','Medellín y área metropolitana'], ['nacional','Resto de Colombia']]);
function rate(zone) {
  return db.prepare('SELECT amount FROM shipping_rates WHERE zone=?').get(zone)?.amount;
}
function shippingAdmin() {
  const fields = Array.from(zones, ([key,label]) => field(label+' (COP)',key,rate(key) ?? '', 'type="number" min="0" max="999999999" step="1"')).join('');
  return '<section><h2>Tarifas de envío</h2><form method="post" action="/admin/envios">'+fields+'<p>Deja la tarifa vacía si está pendiente. Ingresa cero para ofrecer envío gratis.</p><button>Guardar tarifas</button></form></section>';
}
function settingsAdmin() {
  const s = getSettings();
  return `<section><h2>Ajustes de la tienda</h2><form class="editor" method="post" action="/admin/ajustes">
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
    <p>Los cambios se reflejan al instante en toda la tienda sin reiniciar el servidor.</p>
    <button>Guardar ajustes</button>
  </form></section>`;
}
function estimate(items, zone, amount, freeApplied = false) {
  const options = Array.from(zones, ([key,label]) => '<option value="'+key+'" '+(key===zone?'selected':'')+'>'+label+'</option>').join('');
  const subtotal = items.reduce((sum,p)=>sum+p.price*p.qty,0);
  const result = !zones.has(zone) ? '' : amount==null ? '<p>Tarifa pendiente para esta zona.</p>' : '<p>Envío: '+(freeApplied ? '<strong>¡Gratis!</strong>' : money.format(amount))+' · Total estimado: <strong>'+money.format(subtotal+amount)+'</strong></p>';
  return '<section><h2>Estimar envío</h2><form action="/carrito"><label>Zona de entrega<select required name="zona"><option value="">Elige tu zona</option>'+options+'</select></label><button>Consultar</button></form>'+result+'</section>';
}
const widgetScript = readFileSync(new URL('./widget.js', import.meta.url));
const paymentScript = readFileSync(new URL('./pago.js', import.meta.url));
const storeScript = readFileSync(new URL('./tienda.js', import.meta.url));
const adminScript = readFileSync(new URL('./admin.js', import.meta.url));
const css = readFileSync(new URL('./estilo.css', import.meta.url));
const fontFiles = new Map([
  'cormorant-garamond-latin-300-normal.woff2',
  'cormorant-garamond-latin-300-italic.woff2',
  'cormorant-garamond-latin-400-italic.woff2',
  'cormorant-garamond-latin-500-normal.woff2',
  'cormorant-garamond-latin-500-italic.woff2',
  'jost-latin-300-normal.woff2',
  'jost-latin-400-normal.woff2',
  'jost-latin-500-normal.woff2'
].map(name => ['/fonts/' + name, readFileSync(new URL('./fonts/' + name, import.meta.url))]));
const assetTypes = new Map([['png','image/png'],['jpg','image/jpeg'],['webp','image/webp'],['svg','image/svg+xml']]);
const iconUser = '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 20c1.6-4 5-6 8-6s6.4 2 8 6"/></svg>';
const iconBag = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 8h12l-1 12H7L6 8z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/></svg>';
const iconHome = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10.5L12 3l9 7.5"/><path d="M5 9.5V20h14V9.5"/><path d="M9.5 20v-6h5v6"/></svg>';
const iconSearch = '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-4.2-4.2"/></svg>';
const iconSparkle = '<span class="topbar-sep" aria-hidden="true"><svg viewBox="0 0 16 16"><path d="M8 0l1.9 6.1L16 8l-6.1 1.9L8 16l-1.9-6.1L0 8l6.1-1.9z"/></svg></span>';
const iconWhatsApp = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20.5 3.5A11.8 11.8 0 0 0 12 0C5.4 0 0 5.4 0 12c0 2.1.6 4.2 1.6 6L0 24l6.2-1.6A11.9 11.9 0 0 0 12 24c6.6 0 12-5.4 12-12 0-3.2-1.2-6.2-3.5-8.5zM12 22a9.9 9.9 0 0 1-5-1.4l-.4-.2-3.7 1 1-3.6-.2-.4A10 10 0 1 1 22 12c0 5.5-4.5 10-10 10zm5.5-7.5c-.3-.2-1.8-.9-2-.9s-.5-.2-.7.2-.8.9-1 1.1-.4.2-.7.1a8.2 8.2 0 0 1-4.1-3.6c-.3-.5.3-.5.9-1.6.1-.2 0-.4 0-.6s-.7-1.7-.9-2.3c-.3-.6-.5-.5-.7-.5h-.6c-.2 0-.6.1-.9.4s-1.2 1.1-1.2 2.7 1.2 3.2 1.4 3.4c.2.2 2.4 3.7 5.8 5.1 2.2.9 3 .9 4.1.8.7-.1 1.8-.7 2-1.4.3-.7.3-1.3.2-1.4-.1-.1-.3-.2-.6-.4z"/></svg>';
const iconInstagram = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7.8 2h8.4C19.4 2 22 4.6 22 7.8v8.4a5.8 5.8 0 0 1-5.8 5.8H7.8C4.6 22 2 19.4 2 16.2V7.8A5.8 5.8 0 0 1 7.8 2zm-.2 2A3.6 3.6 0 0 0 4 7.6v8.8C4 18.39 5.61 20 7.6 20h8.8a3.6 3.6 0 0 0 3.6-3.6V7.6C20 5.61 18.39 4 16.4 4H7.6zm9.65 1.5a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5zM12 7a5 5 0 1 1 0 10 5 5 0 0 1 0-10zm0 2a3 3 0 1 0 0 6 3 3 0 0 0 0-6z"/></svg>';
const iconTikTok = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16.6 5.8A4.8 4.8 0 0 1 15.4 2h-3.1v13.2a2.7 2.7 0 1 1-1.9-2.6V9.4a5.8 5.8 0 1 0 5 5.8V8.8a7.8 7.8 0 0 0 4.6 1.5V7.2a4.8 4.8 0 0 1-3.4-1.4z"/></svg>';
const defaultSettings = {
  topbar_text: 'Envíos a toda Colombia',
  whatsapp_number: (process.env.ARALIA_WHATSAPP_NUMBER || '573000000000').replace(/\D/g, '') || '573000000000',
  whatsapp_message: 'Hola Aralía, quiero asesoría para elegir mi maquillaje.',
  instagram_url: process.env.ARALIA_INSTAGRAM || 'https://instagram.com/araliatienda',
  tiktok_url: process.env.ARALIA_TIKTOK || 'https://tiktok.com/@araliatienda',
  free_shipping_min: String(Number(process.env.ARALIA_FREE_SHIPPING || 150000))
};
function getSettings() {
  const stored = Object.fromEntries(db.prepare('SELECT key, value FROM store_settings').all().map(r => [r.key, r.value]));
  const topbarText = (stored.topbar_text || defaultSettings.topbar_text).trim();
  const whatsappNumber = (stored.whatsapp_number || defaultSettings.whatsapp_number).replace(/\D/g, '') || '573000000000';
  const whatsappMessage = (stored.whatsapp_message ?? defaultSettings.whatsapp_message).trim();
  const instagramUrl = (stored.instagram_url ?? defaultSettings.instagram_url).trim();
  const tiktokUrl = (stored.tiktok_url ?? defaultSettings.tiktok_url).trim();
  const freeShippingMin = Math.max(0, Number(stored.free_shipping_min ?? defaultSettings.free_shipping_min) || 0);
  const whatsappUrl = 'https://wa.me/' + whatsappNumber + (whatsappMessage ? '?text=' + encodeURIComponent(whatsappMessage) : '');
  return { topbarText, whatsappNumber, whatsappMessage, whatsappUrl, instagramUrl, tiktokUrl, freeShippingMin };
}
const publishedBrands = () => db.prepare("SELECT DISTINCT brand FROM products WHERE published=1 AND TRIM(brand)<>'' ORDER BY brand COLLATE NOCASE").all().map(r => r.brand);
const paymentLogos = `<div class="payment-logos" aria-label="Medios de pago aceptados">
  <span class="pay-logo" title="Wompi"><svg viewBox="0 0 74 20" aria-hidden="true"><text x="2" y="15" font-family="Jost,sans-serif" font-weight="600" font-size="14" fill="#2C2A29" letter-spacing="0.5">wompi</text></svg></span>
  <span class="pay-logo" title="Visa"><svg viewBox="0 0 46 16" aria-hidden="true"><text x="2" y="13" font-family="Georgia,serif" font-weight="700" font-style="italic" font-size="14" fill="#1A1F71">VISA</text></svg></span>
  <span class="pay-logo" title="Mastercard"><svg viewBox="0 0 34 20" aria-hidden="true"><circle cx="12" cy="10" r="7" fill="#EB001B"/><circle cx="22" cy="10" r="7" fill="#F79E1B" fill-opacity="0.88"/></svg></span>
  <span class="pay-logo" title="American Express"><svg viewBox="0 0 48 16" aria-hidden="true"><text x="2" y="12.5" font-family="Jost,sans-serif" font-weight="700" font-size="11" fill="#006FCF" letter-spacing="0.5">AMEX</text></svg></span>
  <span class="pay-logo" title="Nequi"><svg viewBox="0 0 54 16" aria-hidden="true"><rect x="1" y="4" width="6" height="6" rx="1" fill="#DA0081"/><text x="11" y="13" font-family="Jost,sans-serif" font-weight="600" font-size="12" fill="#200020">Nequi</text></svg></span>
  <span class="pay-logo" title="PSE"><svg viewBox="0 0 38 16" aria-hidden="true"><text x="3" y="13" font-family="Jost,sans-serif" font-weight="700" font-size="12" fill="#1D4E89" letter-spacing="1">PSE</text></svg></span>
  <span class="pay-logo" title="Bancolombia"><svg viewBox="0 0 86 16" aria-hidden="true"><rect x="1" y="3" width="4" height="10" fill="#FDDA24"/><rect x="6" y="3" width="4" height="10" fill="#00448D"/><rect x="11" y="3" width="4" height="10" fill="#E30613"/><text x="19" y="12.5" font-family="Jost,sans-serif" font-weight="600" font-size="10.5" fill="#2C2A29">Bancolombia</text></svg></span>
</div>`;
const esc = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
const money = new Intl.NumberFormat('es-CO', {style:'currency', currency:'COP', maximumFractionDigits:0});
const allSections = () => db.prepare('SELECT * FROM sections ORDER BY position, name, id').all();
const allProducts = () => db.prepare('SELECT * FROM products ORDER BY name, id').all();
const productVariants = id => db.prepare('SELECT * FROM product_variants WHERE product=? ORDER BY position, id').all(id);
function variantsByProduct(ids) {
  const map = new Map();
  if (!ids.length) return map;
  const rows = db.prepare(`SELECT * FROM product_variants WHERE product IN (${ids.map(() => '?').join(',')}) ORDER BY position, id`).all(...ids);
  for (const v of rows) {
    if (!map.has(v.product)) map.set(v.product, []);
    map.get(v.product).push(v);
  }
  return map;
}
const safeHex = hex => /^#[0-9a-fA-F]{6}$/.test(hex || '') ? hex.toUpperCase() : '#B4697A';
const swatchSvg = hex => `<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10.5" fill="${safeHex(hex)}"/></svg>`;
const checked = val => val ? ' checked' : '';
function fail(status, message) { throw Object.assign(new Error(message), {status}); }
function field(label, name, value, attrs='') {
  return `<label>${label}<input name="${name}" value="${esc(value)}" ${attrs}></label>`;
}
const adminUI = createAdmin({ db, esc, money, zones, rate, getSettings, allSections, allProducts, productVariants, fail, checked, field, swatchSvg });
function cartCount(owner) {
  return owner ? Number(db.prepare('SELECT COALESCE(SUM(qty),0) AS n FROM cart_items WHERE owner=?').get(owner)?.n || 0) : 0;
}
function cartSummary(owner) {
  const s = getSettings();
  const rows = owner ? shop.lines(owner) : [];
  const items = rows.map(p => ({
    id: p.id,
    variant: p.variant || 0,
    name: p.name,
    brand: p.brand || '',
    variantName: p.variant_name || '',
    variantHex: p.variant_hex ? safeHex(p.variant_hex) : '',
    photo: p.variant_photo || p.photo || '',
    price: p.price,
    qty: p.qty,
    lineTotal: p.price * p.qty,
    availableStock: p.published ? p.available_stock : 0
  }));
  const count = items.reduce((sum, i) => sum + i.qty, 0);
  const subtotal = items.reduce((sum, i) => sum + i.lineTotal, 0);
  return { ok: true, count, subtotal, freeShippingThreshold: s.freeShippingMin, items };
}
function layout(title, content, { owner = '', hideHeading = false, eyebrow = '', fullTop = '', current = '' } = {}) {
  const settings = getSettings();
  const count = cartCount(owner);
  const badge = count > 0 ? `<span class="cart-badge" aria-label="${count} en el carrito">${count}</span>` : '';
  const topMsg = esc(settings.topbarText);
  const marqueeUnit = `<span class="topbar-item">${topMsg}${iconSparkle}${topMsg}${iconSparkle}${topMsg}${iconSparkle}${topMsg}${iconSparkle}</span>`;
  const sections = allSections().filter(s => s.published);
  const topSections = sections.filter(s => !s.parent_id);
  const subByParent = new Map();
  for (const s of sections) {
    if (s.parent_id) {
      if (!subByParent.has(s.parent_id)) subByParent.set(s.parent_id, []);
      subByParent.get(s.parent_id).push(s);
    }
  }
  const brands = publishedBrands();
  const catDrop = topSections.length
    ? `<details class="nav-drop"><summary>Categorías ▾</summary><div class="nav-drop-menu">${topSections.map(s => {
        const subs = subByParent.get(s.id) || [];
        return `<a href="/secciones/${s.id}"${current === '/secciones/' + s.id ? ' aria-current="page"' : ''}>${esc(s.name)}</a>` +
          subs.map(sub => `<a class="nav-sub-link" href="/secciones/${sub.id}"${current === '/secciones/' + sub.id ? ' aria-current="page"' : ''}>↳ ${esc(sub.name)}</a>`).join('');
      }).join('')}</div></details>`
    : '';
  const brandDrop = brands.length
    ? `<details class="nav-drop"><summary>Marcas ▾</summary><div class="nav-drop-menu">${brands.map(b => `<a href="/catalogo?marca=${encodeURIComponent(b)}"${current === 'marca:' + b ? ' aria-current="page"' : ''}>${esc(b)}</a>`).join('')}</div></details>`
    : '';
  const setsSection = sections.find(s => /set|regalo/i.test(s.name));
  const setsLink = setsSection ? `<a href="/secciones/${setsSection.id}"${current === '/secciones/' + setsSection.id ? ' aria-current="page"' : ''}>${esc(setsSection.name)}</a>` : '';
  const heading = hideHeading ? '' : `<div class="page-head">${eyebrow ? `<p class="page-eyebrow">${esc(eyebrow)}</p>` : ''}<h1 class="page-title">${esc(title)}</h1></div>`;
  return `<!doctype html><html lang="es-CO"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>${esc(title)} · Aralía Beauty Store</title><link rel="stylesheet" href="/estilo.css"><script defer src="/tienda.js"></script></head><body>
  <div class="topbar" aria-label="${topMsg}"><div class="topbar-track">${marqueeUnit}${marqueeUnit}</div></div>
  <header class="site-header">
    <div class="site-header-inner">
      <div></div>
      <a class="brand-logo-link" href="/" aria-label="Aralía Beauty Store"><img class="brand-logo" src="/assets/logo-aralia.png" alt="Aralía Beauty Store"></a>
      <div class="header-actions">
        <button type="button" class="icon-btn" data-search-toggle aria-label="Buscar productos" aria-expanded="false" title="Buscar">${iconSearch}</button>
        <a class="icon-btn" href="/cuenta" aria-label="Mi perfil y pedidos" title="Mi perfil">${iconUser}</a>
        <a class="icon-btn" href="/carrito" data-cart-link aria-label="Carrito de compras" title="Carrito">${iconBag}${badge}</a>
      </div>
    </div>
    <div class="search-bar" data-search-bar hidden>
      <form class="search-bar-form" method="get" action="/catalogo">
        <input type="search" name="q" placeholder="Buscar labiales, bases, rubores, marcas…" aria-label="Buscar en Aralía">
        <button type="submit">Buscar</button>
      </form>
    </div>
    <div class="site-nav-bar"><nav class="site-nav" aria-label="Navegación principal">
      <a class="nav-home" href="/" aria-label="Inicio" title="Inicio"${current === '/' ? ' aria-current="page"' : ''}>${iconHome}</a>
      <a href="/catalogo"${current === '/catalogo' ? ' aria-current="page"' : ''}>Todo</a>
      ${catDrop}${brandDrop}${setsLink}
    </nav></div>
  </header>
  ${fullTop}
  <main class="site-main">${heading}${content}</main>
  <footer class="site-footer">
    <div class="site-footer-inner">
      <div class="footer-col">
        <img class="brand-logo-light" src="/assets/logo-aralia.png" alt="Aralía Beauty Store">
        <p class="footer-note">Todo tu maquillaje en un solo lugar. Selección curada con envíos seguros a toda Colombia.</p>
        <div class="social-links" aria-label="Redes sociales">
          ${settings.instagramUrl ? `<a class="social-btn" href="${esc(settings.instagramUrl)}" target="_blank" rel="noopener noreferrer" aria-label="Instagram de Aralía" title="Instagram">${iconInstagram}</a>` : ''}
          ${settings.tiktokUrl ? `<a class="social-btn" href="${esc(settings.tiktokUrl)}" target="_blank" rel="noopener noreferrer" aria-label="TikTok de Aralía" title="TikTok">${iconTikTok}</a>` : ''}
          <a class="social-btn" href="${esc(settings.whatsappUrl)}" target="_blank" rel="noopener noreferrer" aria-label="WhatsApp de Aralía" title="WhatsApp">${iconWhatsApp}</a>
        </div>
      </div>
      <div class="footer-col">
        <h3>Tienda</h3>
        <ul><li><a href="/catalogo">Todo el catálogo</a></li>${allSections().filter(s=>s.published).map(s=>`<li><a href="/secciones/${s.id}">${esc(s.name)}</a></li>`).join('')}</ul>
      </div>
      <div class="footer-col">
        <h3>Mi cuenta</h3>
        <ul><li><a href="/cuenta">Mis pedidos y perfil</a></li><li><a href="/carrito">Mi bolsa de compra</a></li></ul>
      </div>
      <div class="footer-col">
        <h3>Pagos seguros en Colombia</h3>
        ${paymentLogos}
      </div>
    </div>
    <div class="footer-bottom"><span>© ${new Date().getFullYear()} Aralía Beauty Store · Colombia</span><span>Transacciones protegidas y verificadas con Wompi</span></div>
  </footer>
  <div class="cart-toast" data-cart-toast role="status" aria-live="polite" hidden><span data-toast-msg></span><button type="button" class="toast-open" data-open-drawer>Ver bolsa</button></div>
  <div class="drawer-backdrop" data-drawer-backdrop hidden></div>
  <aside class="cart-drawer" data-cart-drawer aria-label="Bolsa de compra" aria-hidden="true" hidden>
    <div class="drawer-head">
      <div><p class="drawer-eyebrow">Aralía Beauty Store</p><h2 class="drawer-title">Tu bolsa <span data-drawer-count></span></h2></div>
      <button type="button" class="icon-btn drawer-close" data-drawer-close aria-label="Cerrar bolsa" title="Cerrar">✕</button>
    </div>
    <div class="drawer-shipping" data-drawer-shipping hidden>
      <p class="drawer-shipping-msg" data-drawer-shipping-msg></p>
      <progress class="shipping-progress" data-drawer-progress value="0" max="${settings.freeShippingMin || 150000}"></progress>
    </div>
    <div class="drawer-body" data-drawer-body></div>
    <div class="drawer-foot" data-drawer-foot hidden>
      <div class="drawer-subtotal"><span>Subtotal</span><strong data-drawer-subtotal>$0</strong></div>
      <p class="drawer-foot-note">Envío e impuestos calculados al elegir tu zona en el siguiente paso.</p>
      <a class="button button-full" href="/carrito">Finalizar compra</a>
      <button type="button" class="text drawer-continue" data-drawer-close>Seguir explorando</button>
    </div>
  </aside>
  <a class="wa-float" href="${esc(settings.whatsappUrl)}" target="_blank" rel="noopener noreferrer" aria-label="Escribir por WhatsApp a Aralía" title="WhatsApp">${iconWhatsApp}</a>
  </body></html>`;
}
function adminLayout(title, content, { loggedIn = true, eyebrow = 'Panel administrativo' } = {}) {
  return `<!doctype html><html lang="es-CO"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>${esc(title)} · Admin Aralía</title><link rel="stylesheet" href="/estilo.css"></head><body class="admin-body">
  <header class="admin-header"><div class="admin-header-inner">
    <a class="admin-brand" href="/admin"><img class="brand-logo-light" src="/assets/logo-aralia.png" alt="Aralía"><span class="admin-tag">Administración</span></a>
    <nav class="admin-nav">
      <a href="/" target="_blank" rel="noopener">Ver tienda ↗</a>
      ${loggedIn ? '<a href="/admin">Resumen</a><a href="/admin/productos/nuevo">+ Producto</a><a href="/admin/secciones/nuevo">+ Sección</a><form method="post" action="/salir"><button class="text">Salir</button></form>' : ''}
    </nav>
  </div></header>
  <main class="site-main"><div class="page-head"><p class="page-eyebrow">${esc(eyebrow)}</p><h1 class="page-title">${esc(title)}</h1></div>${content}</main>
  </body></html>`;
}
function panel(saved = '') {
  const products = allProducts(), sections = allSections();
  const publishedCount = products.filter(p => p.published).length;
  const orderCount = Number(db.prepare('SELECT COUNT(*) AS n FROM orders').get().n);
  const notice = saved === 'ajustes' ? '<p class="admin-notice" role="status">Ajustes de la tienda guardados correctamente.</p>'
    : saved === 'envios' ? '<p class="admin-notice" role="status">Tarifas de envío actualizadas.</p>' : '';
  const table = (rows, headings) => `<div class="scroll"><table><thead><tr>${headings.map(h=>'<th>'+h+'</th>').join('')}</tr></thead><tbody>${rows.join('')}</tbody></table></div>`;
  const stats = `<div class="stats-grid">
    <div class="stat-card"><p class="stat-label">Productos</p><p class="stat-value">${products.length}</p></div>
    <div class="stat-card"><p class="stat-label">Publicados</p><p class="stat-value">${publishedCount}</p></div>
    <div class="stat-card"><p class="stat-label">Secciones</p><p class="stat-value">${sections.length}</p></div>
    <div class="stat-card"><p class="stat-label">Pedidos</p><p class="stat-value">${orderCount}</p></div>
  </div>`;
  return adminLayout('Panel de Aralía', `${notice}${stats}<section><div class="bar"><h2>Inventario</h2><a class="button" href="/admin/productos/nuevo">Crear producto</a></div>${products.length ? table(products.map(p=>`<tr><td><a href="/admin/productos/${p.id}">${esc(p.name)}</a></td><td>${esc(p.sku)}</td><td>${p.stock}</td><td>${p.price===null?'Pendiente':money.format(p.price)}</td><td><span class="status-pill${p.published?' paid':''}">${p.published?'Publicado':'Borrador'}</span></td></tr>`),['Producto','SKU','Unidades','Precio','Estado']) : '<p>Aún no has cargado productos.</p>'}</section>
  <section><div class="bar"><h2>Secciones</h2><a class="button" href="/admin/secciones/nuevo">Crear sección</a></div>${sections.length ? table(sections.map(s=>`<tr><td><a href="/admin/secciones/${s.id}">${esc(s.name)}</a></td><td>${s.position}</td><td><span class="status-pill${s.published?' paid':''}">${s.published?'Publicada':'Borrador'}</span></td></tr>`),['Sección','Orden','Estado']) : '<p>Aún no has creado secciones.</p>'}</section>${shippingAdmin()}${settingsAdmin()}<section><h2>Pedidos</h2>${orderList()}</section>`);
}
function profilePage(owner) {
  const myOrders = db.prepare('SELECT id, customer, status, expires FROM orders WHERE owner=? ORDER BY id DESC').all(owner);
  const list = myOrders.length
    ? '<div class="scroll"><table><thead><tr><th>Pedido</th><th>Nombre</th><th>Estado</th><th>Acción</th></tr></thead><tbody>'
      + myOrders.map(o => `<tr><td>#${o.id}</td><td>${esc(o.customer)}</td><td><span class="status-pill${o.status==='Pagado'?' paid':o.status==='Vencido'?' warn':''}">${esc(o.status)}</span></td><td><a href="/pedidos/${o.id}">Ver detalle</a></td></tr>`).join('')
      + '</tbody></table></div>'
    : '<div class="empty-state"><p>Aún no tienes pedidos registrados en esta sesión.</p><a class="button" href="/">Explorar maquillaje</a></div>';
  return layout('Mi perfil', `<section><div class="bar"><h2>Mis pedidos recientes</h2><a class="button" href="/carrito">Ir al carrito</a></div>${list}</section>`, { owner, eyebrow: 'Área de clienta' });
}
function orderList() {
  const rows=db.prepare(`SELECT o.id,o.customer,o.status,
    COALESCE(d.is_gift,0) AS is_gift,
    (SELECT COUNT(*) FROM approved_payments WHERE order_id=o.id AND primary_payment=0) AS extras
    FROM orders o LEFT JOIN order_delivery d ON d.order_id=o.id ORDER BY o.id DESC`).all();
  return rows.length ? '<ul>'+rows.map(o=>`<li><a href="/pedidos/${o.id}">Pedido #${o.id}</a> · ${esc(o.customer)} · <span class="status-pill${o.status==='Pagado'?' paid':o.status.includes('revisar')?' warn':''}">${esc(o.status)}</span>${o.is_gift?' · <span class="status-pill">Regalo</span>':''}${o.extras?' · <span class="status-pill warn">Cobro doble ('+o.extras+')</span>':''}</li>`).join('')+'</ul>' : '<p>Todavía no hay pedidos.</p>';
}
function cartPage(owner, zone, couponInput = '') {
  const items=shop.lines(owner);
  if(!items.length)return layout('Tu carrito','<div class="empty-state"><p>Tu carrito está vacío por ahora.</p><a class="button" href="/">Explorar catálogo</a></div>',{owner, eyebrow:'Bolsa de compra'});
  const rows=items.map(p=>`<article class="cart-item"><div class="bar"><div><h3><a href="/productos/${p.id}${p.variant?'?tono='+p.variant:''}">${esc(p.name)}</a></h3>${p.variant_name?`<p class="cart-variant"><span class="swatch-mini">${swatchSvg(p.variant_hex)}</span>Tono: <strong>${esc(p.variant_name)}</strong></p>`:''}<p class="card-price">${money.format(p.price)} por unidad · ${p.published?p.available_stock:0} disponibles</p></div><strong>${money.format(p.price*p.qty)}</strong></div>
    <div class="cart-item-controls"><form method="post" action="/carrito/cantidad" class="cart-item-controls"><input type="hidden" name="id" value="${p.id}"><input type="hidden" name="variant" value="${p.variant||0}"><label>Cantidad<input type="number" name="qty" value="${p.qty}" min="0" max="3" required></label><button>Actualizar</button></form>
    <form method="post" action="/carrito/cantidad"><input type="hidden" name="id" value="${p.id}"><input type="hidden" name="variant" value="${p.variant||0}"><input type="hidden" name="qty" value="0"><button class="text">Quitar</button></form></div></article>`).join('');
  const s = getSettings();
  const subtotal = items.reduce((sum,p)=>sum+p.qty*p.price,0);
  const couponRes = couponInput ? shop.evaluateCoupon(couponInput, subtotal) : { code: '', discount: 0, error: '' };
  const netSubtotal = Math.max(0, subtotal - couponRes.discount);
  const rawRate = zones.has(zone) ? rate(zone) ?? null : null;
  const freeApplied = rawRate !== null && s.freeShippingMin > 0 && netSubtotal >= s.freeShippingMin;
  const amount = freeApplied ? 0 : rawRate;
  const couponBox = `<form class="coupon-form" action="/carrito">${zone ? `<input type="hidden" name="zona" value="${esc(zone)}">` : ''}<label>¿Tienes un cupón de descuento?<div class="coupon-row"><input name="cupon" value="${esc(couponRes.code || couponInput)}" maxlength="30" placeholder="Ej. ARALIA15"><button class="secondary">Aplicar</button></div></label>${couponRes.error ? `<p class="coupon-error">${esc(couponRes.error)}</p>` : couponRes.code ? `<p class="coupon-ok">Cupón <strong>${esc(couponRes.code)}</strong> aplicado: -${money.format(couponRes.discount)}</p>` : ''}</form>`;
  const right = `<section><h2>Resumen</h2><p class="product-price-lg">Subtotal: ${money.format(subtotal)}</p>${couponRes.discount ? `<p>Descuento (${esc(couponRes.code)}): <strong>-${money.format(couponRes.discount)}</strong></p>` : ''}${couponBox}${estimate(items,zone,amount,freeApplied)}${
    !zones.has(zone) ? '<p>Consulta tu zona de entrega para continuar con la reserva y el pago.</p>' :
    `<form class="editor" method="post" action="/pedidos"><input type="hidden" name="key" value="${randomBytes(16).toString('hex')}"><input type="hidden" name="quote" value="${shop.quote(items,zone,amount,couponRes.code,couponRes.discount)}">
    <input type="hidden" name="zone" value="${esc(zone)}">
    <input type="hidden" name="coupon_code" value="${esc(couponRes.code)}">
    ${field('Ciudad o municipio','city','','required maxlength="120" autocomplete="address-level2"')}
    ${field('Dirección de entrega','address','','required maxlength="250" autocomplete="street-address"')}
    ${field('Nombre completo','customer','','required maxlength="120" autocomplete="name"')}
    <div class="pair">
      ${field('Correo electrónico','email','','type="email" required maxlength="160" autocomplete="email" placeholder="tu@correo.com"')}
      ${field('WhatsApp / Teléfono','phone','','type="tel" required maxlength="40" autocomplete="tel" placeholder="300 123 4567"')}
    </div>
    <label class="check gift-toggle"><input type="checkbox" name="is_gift" data-gift-toggle>Es un regalo (empaque especial sin precios)</label>
    <div class="gift-note-wrap" data-gift-note-wrap hidden><label>Mensaje para la tarjeta (opcional)<textarea name="gift_note" rows="3" maxlength="240" placeholder="Escribe una dedicatoria para quien recibe este regalo…"></textarea></label></div>
    <p>Reservaremos tus piezas durante 30 minutos para que completes tu pago con Wompi.</p><button class="button-full">Reservar y continuar al pago</button></form>`
  }</section>`;
  return layout('Tu carrito',`<div class="cart-layout"><div>${rows}</div><div>${right}</div></div>`,{owner, eyebrow:'Bolsa de compra'});
}
function orderPage(id,owner,admin) {
  const order=admin?db.prepare('SELECT * FROM orders WHERE id=?').get(id):db.prepare('SELECT * FROM orders WHERE id=? AND owner=?').get(id,owner);
  if(!order)fail(404,'Pedido no encontrado.');
  const items=db.prepare('SELECT * FROM order_items WHERE order_id=? ORDER BY product').all(id);
  const delivery=db.prepare('SELECT * FROM order_delivery WHERE order_id=?').get(id);
  const subtotal=items.reduce((sum,i)=>sum+i.price*i.qty,0);
  const discount = Number(delivery?.discount || 0);
  const netSubtotal = Math.max(0, subtotal - discount);
  const pillClass = order.status==='Pagado'?' paid':order.status.includes('revisar')||order.status==='Vencido'?' warn':'';
  const giftBox = delivery?.is_gift ? `<div class="gift-box"><strong>Pedido para regalo</strong><p>Empaque especial Aralía sin precios visibles.</p>${delivery.gift_note ? `<p class="gift-quote">«${esc(delivery.gift_note)}»</p>` : ''}</div>` : '';
  const trackingBox = delivery && (delivery.carrier_name || delivery.tracking_number || (delivery.shipping_status && delivery.shipping_status !== 'Pendiente'))
    ? `<div class="tracking-box"><div class="bar"><strong>Seguimiento de envío</strong><span class="status-pill${delivery.shipping_status==='Entregado'||delivery.shipping_status==='Despachado'?' paid':''}">${esc(delivery.shipping_status || 'Pendiente')}</span></div>${delivery.carrier_name?`<p>Transportadora: <strong>${esc(delivery.carrier_name)}</strong></p>`:''}${delivery.tracking_number?`<p>Guía: <strong>${esc(delivery.tracking_number)}</strong></p>`:''}${delivery.tracking_url?`<p><a class="button secondary btn-sm" href="${esc(delivery.tracking_url)}" target="_blank" rel="noopener noreferrer">Rastrear mi pedido ↗</a></p>`:''}</div>` : '';
  let adminDispatch = '';
  if (admin && delivery) {
    const activeCarriers = db.prepare('SELECT id, name FROM shipping_carriers WHERE active=1 ORDER BY name').all();
    const statuses = ['Pendiente', 'Empacando', 'Despachado', 'Entregado'];
    const waShareMsg = `Hola ${order.customer}, tu pedido #${id} de Aralía Beauty Store ya fue actualizado (${delivery.shipping_status || 'Despachado'}).` +
      (delivery.carrier_name ? ` Transportadora: ${delivery.carrier_name}.` : '') +
      (delivery.tracking_number ? ` Guía: ${delivery.tracking_number}.` : '') +
      (delivery.tracking_url ? ` Rastréalo aquí: ${delivery.tracking_url}` : '');
    const waShareUrl = 'https://wa.me/?text=' + encodeURIComponent(waShareMsg);
    adminDispatch = `<section class="admin-card"><h2>Gestionar despacho y transportadora</h2>
      <form class="editor" method="post" action="/admin/pedidos/${id}/envio">
        <div class="pair">
          <label>Transportadora<select name="carrier_id"><option value="">Sin asignar / personalizada</option>${activeCarriers.map(c => `<option value="${c.id}"${delivery.carrier_name === c.name ? ' selected' : ''}>${esc(c.name)}</option>`).join('')}</select></label>
          <label>Estado del envío<select name="shipping_status">${statuses.map(st => `<option value="${st}"${(delivery.shipping_status || 'Pendiente') === st ? ' selected' : ''}>${st}</option>`).join('')}</select></label>
        </div>
        ${field('Número de guía', 'tracking_number', delivery.tracking_number || '', 'maxlength="80" placeholder="Ej. 00123456789"')}
        <div class="bar"><button>Guardar despacho</button>${delivery.tracking_number || delivery.carrier_name ? `<a class="button secondary" href="${esc(waShareUrl)}" target="_blank" rel="noopener noreferrer">Enviar guía por WhatsApp ↗</a>` : ''}<a href="/admin/pedidos">Volver a pedidos</a></div>
      </form></section>`;
  }
  const shipping=delivery ? `<section><h2>Entrega</h2><p>${esc(delivery.address)} · ${esc(delivery.city)} · ${esc(zones.get(delivery.zone))}</p>${discount ? `<p>Cupón <strong>${esc(delivery.coupon_code)}</strong>: -${money.format(discount)}</p>` : ''}${delivery.amount===null?'<p>Tarifa de envío pendiente de confirmar.</p>':'<p>Envío: '+(delivery.amount===0?'<strong>Gratis</strong>':money.format(delivery.amount))+'</p><p class="product-price-lg">Total con envío: '+money.format(netSubtotal+delivery.amount)+'</p>'}${trackingBox}${giftBox}</section>${adminDispatch}` : '';
  order.attempt=db.prepare('SELECT COUNT(*) AS n FROM failed_payment_attempts WHERE order_id=?').get(id).n;
  const checkout = owner === order.owner && sandboxCheckout(order, netSubtotal, delivery?.amount);
  const payment = checkout ? `<script defer src="/pago.js"></script>
    <p><button type="button" class="button-full" data-pago="${esc(checkout)}" data-intento="${order.attempt}">${order.attempt?'Reintentar pago con Wompi':'Pagar con Wompi'}</button></p>
    <dialog class="pago" aria-labelledby="titulo-pago"><div class="pago-bar"><strong id="titulo-pago">Pago del pedido #${id}</strong><form method="dialog"><button class="text">Cerrar</button></form></div>
    <p role="status" data-estado-pago></p><iframe title="Formulario de pago de Wompi" referrerpolicy="no-referrer" sandbox="allow-scripts allow-same-origin allow-forms allow-popups allow-popups-to-escape-sandbox"></iframe></dialog>` : '';
  return layout('Pedido #' +id,`<section><div class="bar"><p><strong>${esc(order.customer)}</strong></p><span class="status-pill${pillClass}">${esc(order.status)}</span></div><ul>${items.map(i=>'<li>'+esc(i.name)+(i.variant_name?' <em>('+esc(i.variant_name)+')</em>':'')+' × '+i.qty+' · <strong>'+money.format(i.price*i.qty)+'</strong></li>').join('')}</ul><p>Subtotal: ${money.format(subtotal)}</p>${order.status==='Reservado'?'<p>Reserva vigente hasta '+esc(new Date(order.expires).toLocaleString('es-CO',{timeZone:'America/Bogota'}))+' (Colombia).</p>':''}${payment}</section>${shipping}`,{admin, owner, eyebrow:'Confirmación y pago'});
}
function editor(kind,row={}) {
  const product = kind==='productos';
  const sectionIds = new Set(row.id && product ? db.prepare('SELECT section FROM placements WHERE product=?').all(row.id).map(r=>r.section) : []);
  const variants = row.id && product ? productVariants(row.id) : [];
  const variantsText = variants.map(v => v.photo ? `${v.name} | ${v.hex} | ${v.stock} | ${v.photo}` : `${v.name} | ${v.hex} | ${v.stock}`).join('\n');
  const variantsPreview = variants.length ? `<div class="admin-swatches">${variants.map(v => `<span class="admin-swatch-chip"><span class="swatch-mini">${swatchSvg(v.hex)}</span>${esc(v.name)} (${v.stock})</span>`).join('')}</div>` : '';
  const opts = allSections();
  return adminLayout((row.id?'Editar ':'Crear ')+(product?'producto':'sección'), `<form class="editor" method="post">
  <input type="hidden" name="version" value="${row.version || 0}">
  ${field('Nombre','name',row.name,'required maxlength="120"')}
  <label>Descripción<textarea name="description" maxlength="4000">${esc(row.description)}</textarea></label>
  ${product ? '<div class="pair">'+field('SKU','sku',row.sku,'required maxlength="80"')+field('Marca','brand',row.brand,'maxlength="80"')+'</div>'+
    '<div class="pair">'+field('Precio en COP','price',row.price,'type="number" min="0" step="1"')+field('Unidades disponibles (si no usa tonos)','stock',row.stock ?? 0,'type="number" min="0" step="1" required')+'</div>'+
    field('Foto (URL HTTPS o /assets/...)','photo',row.photo,'maxlength="2000"')+
    `${variantsPreview}<label>Tonos / variantes (opcional, uno por línea: Nombre | #HEX | Unidades | Foto opcional)<textarea name="variants" rows="4" maxlength="6000" placeholder="Rosa Velvet | #C26B7A | 8 | /assets/demo-labial.jpg&#10;Vino Aralía | #6E1E3A | 6 | /assets/demo-labial-vino.jpg">${esc(variantsText)}</textarea></label>`+
    (opts.length ? '<fieldset><legend>Secciones del producto</legend>'+opts.map(s=>`<label class="check"><input type="checkbox" name="section" value="${s.id}"${checked(sectionIds.has(s.id))}>${esc(s.name)}</label>`).join('')+'</fieldset>' : '') :
    field('Orden en la portada','position',row.position ?? 1,'type="number" min="0" required')}
  <label class="check"><input type="checkbox" name="published"${checked(row.published)}>Publicar en la tienda</label>
  <div class="bar"><button>Guardar</button><a href="/admin">Volver al panel</a></div></form>`);
}
function cards(products) {
  if (!products.length) return '<div class="empty-state" id="catalogo"><p>Todavía no hay productos publicados en esta selección.</p><a class="button" href="/catalogo">Ver todo el catálogo</a></div>';
  const vMap = variantsByProduct(products.map(p => p.id));
  return '<div class="grid" id="catalogo">'+products.map(p=>{
    const variants = vMap.get(p.id) || [];
    const active = variants.find(v => v.stock > 0) || variants[0] || null;
    const totalStock = variants.length ? variants.reduce((s, v) => s + v.stock, 0) : p.stock;
    const cardPhoto = active?.photo || p.photo;
    const onSale = p.compare_price && p.price !== null && p.compare_price > p.price;
    const pctOff = onSale ? Math.round(((p.compare_price - p.price) / p.compare_price) * 100) : 0;
    const swatchStrip = variants.length ? `<div class="card-swatches" data-card-swatches>${variants.slice(0, 6).map(v => `<button type="button" class="swatch-dot${active && v.id===active.id?' is-active':''}${v.stock?'':' is-out'}" data-swatch-id="${v.id}" data-swatch-name="${esc(v.name)}" data-swatch-stock="${v.stock}" data-swatch-photo="${esc(v.photo || p.photo)}" title="${esc(v.name)}${v.stock?'':' (Agotado)'}" aria-label="Tono ${esc(v.name)}" aria-pressed="${active && v.id===active.id?'true':'false'}">${swatchSvg(v.hex)}</button>`).join('')}${variants.length>6?`<span class="swatch-more">+${variants.length-6}</span>`:''}<span class="swatch-active-name" data-card-variant-label>${esc(active?.name || '')}</span></div>` : '';
    const variantInput = active ? `<input type="hidden" name="variant" value="${active.id}">` : '';
    const priceBlock = onSale ? `<p class="card-price"><span class="price-old">${money.format(p.compare_price)}</span> ${money.format(p.price)}</p>` : `<p class="card-price">${money.format(p.price)}</p>`;
    return `<article class="card" data-product-card><a class="card-media" href="/productos/${p.id}">${cardPhoto?`<img loading="lazy" data-product-img data-product-base-alt="${esc(p.name)}" src="${esc(cardPhoto)}" alt="${esc(p.name)}${active?' · '+esc(active.name):''}">`:'<span class="card-placeholder" aria-hidden="true">Aralía</span>'}<span class="card-badge${totalStock?'':' out'}">${totalStock?(onSale?'-'+pctOff+'%':'Disponible'):'Agotado'}</span></a><div class="card-body">${p.brand?`<p class="card-brand">${esc(p.brand)}</p>`:''}<h3 class="card-title"><a href="/productos/${p.id}">${esc(p.name)}</a></h3>${swatchStrip}${priceBlock}<div class="card-actions">${totalStock?`<form method="post" action="/carrito/agregar" data-ajax-add data-product-name="${esc(p.name)}" data-variant-name="${esc(active?.name || '')}"><input type="hidden" name="id" value="${p.id}">${variantInput}<input type="hidden" name="qty" value="1"><button class="button-full"${active && !active.stock?' disabled':''}>${active && !active.stock?'Tono agotado':'Agregar'}</button></form>`:`<a class="button button-full" href="/productos/${p.id}">Ver detalle</a>`}</div></div></article>`;
  }).join('')+'</div>';
}
function save(kind,id,data) {
  const product=kind==='productos', table=product?'products':'sections';
  function str(key,max,required=false) {
    const value=(data.get(key)||'').trim();
    if(value.length>max || (required && !value)) fail(422,'Revisa el campo '+key+'.');
    return value;
  }
  function num(key) {
    const raw=data.get(key) ?? '';
    if(!/^\d{1,12}$/.test(raw)) fail(422,'Introduce un número entero válido en '+key+'.');
    return Number(raw);
  }
  const pub = Number(data.get('published')==='on');
  let columns=['name','description','published'], values=[str('name',120,true),str('description',4000),pub];
  let parsedVariants = [];
  if(product){
    const rawJson = (data.get('variants_json') || '').trim();
    if (rawJson) {
      let arr;
      try { arr = JSON.parse(rawJson); } catch { fail(422, 'Formato de tonos inválido.'); }
      if (!Array.isArray(arr)) fail(422, 'Lista de tonos inválida.');
      const seen = new Set();
      parsedVariants = arr.map((item, idx) => {
        const vName = String(item?.name || '').trim();
        const vHex = String(item?.hex || '#C26B7A').trim().toUpperCase();
        const vStock = Number(item?.stock ?? 0);
        const vPhoto = String(item?.photo || '').trim();
        if (!vName || vName.length > 60) fail(422, 'Nombre de tono inválido.');
        if (!/^#[0-9A-F]{6}$/.test(vHex)) fail(422, 'Color inválido para ' + vName);
        if (!Number.isInteger(vStock) || vStock < 0 || vStock > 999999999) fail(422, 'Stock inválido para ' + vName);
        if (!isAllowedPhotoUrl(vPhoto)) fail(422, 'Foto inválida para el tono ' + vName);
        const key = vName.toLowerCase();
        if (seen.has(key)) fail(422, 'Tono duplicado: ' + vName);
        seen.add(key);
        return { name: vName, hex: vHex, stock: vStock, position: idx + 1, photo: vPhoto };
      });
    }
    const price=data.get('price')===''?null:num('price'), photo=str('photo',2000);
    const comparePrice=data.get('compare_price')===''||data.get('compare_price')===null?null:num('compare_price');
    if(pub && price===null) fail(422,'Añade un precio antes de publicar.');
    if(!isAllowedPhotoUrl(photo)) fail(422,'La foto necesita un enlace HTTPS válido o una imagen subida.');
    const totalStock = parsedVariants.length ? parsedVariants.reduce((sum, v) => sum + v.stock, 0) : num('stock');
    columns.push('sku','brand','price','compare_price','stock','photo');values.push(str('sku',80,true),str('brand',80),price,comparePrice,totalStock,photo);
  }else{
    const rawParent = (data.get('parent_id') || '').trim();
    const parentId = rawParent === '' ? null : Number(rawParent);
    if (parentId !== null) {
      if (!Number.isInteger(parentId) || parentId < 1 || parentId === id) fail(422, 'Categoría padre inválida.');
      const pRow = db.prepare('SELECT id, parent_id FROM sections WHERE id=?').get(parentId);
      if (!pRow || pRow.parent_id) fail(422, 'Solo se permiten subcategorías de una categoría principal.');
    }
    columns.push('position','parent_id');values.push(num('position'),parentId);
  }
  db.exec('BEGIN IMMEDIATE');
  try{
    if(id){
      const result=db.prepare(`UPDATE ${table} SET ${columns.map(c=>c+'=?').join(',')},version=version+1 WHERE id=? AND version=?`).run(...values,id,num('version'));
      if(!result.changes) fail(409,'El registro cambió desde que lo abriste. Vuelve al panel y revisa la versión actual.');
    }else{
      id=Number(db.prepare(`INSERT INTO ${table} (${columns.join(',')}) VALUES (${columns.map(()=>'?').join(',')})`).run(...values).lastInsertRowid);
    }
    if(product){
      const existing = productVariants(id);
      const byName = new Map(existing.map(v => [v.name.toLowerCase(), v]));
      const keepIds = new Set();
      for (const v of parsedVariants) {
        const match = byName.get(v.name.toLowerCase());
        if (match) {
          db.prepare('UPDATE product_variants SET name=?, hex=?, stock=?, position=?, photo=? WHERE id=?').run(v.name, v.hex, v.stock, v.position, v.photo, match.id);
          keepIds.add(match.id);
        } else {
          const ins = db.prepare('INSERT INTO product_variants(product,name,hex,stock,position,photo) VALUES(?,?,?,?,?,?)').run(id, v.name, v.hex, v.stock, v.position, v.photo);
          keepIds.add(Number(ins.lastInsertRowid));
        }
      }
      for (const old of existing) {
        if (!keepIds.has(old.id)) {
          db.prepare('DELETE FROM cart_items WHERE product=? AND variant=?').run(id, old.id);
          db.prepare('DELETE FROM product_variants WHERE id=?').run(old.id);
        }
      }
      db.prepare('DELETE FROM placements WHERE product=?').run(id);
      for(const sid of new Set(data.getAll('section'))){
        if(!/^\d+$/.test(sid)||!db.prepare('SELECT id FROM sections WHERE id=?').get(sid)) fail(422,'Sección desconocida.');
        db.prepare('INSERT INTO placements(product,section) VALUES(?,?)').run(id,sid);
      }
    }
    db.exec('COMMIT');
  }catch(err){
    db.exec('ROLLBACK');
    if(err.message.includes('UNIQUE constraint failed: products.sku')) fail(409,'Ya existe un producto con este SKU.');
    throw err;
  }
}
const server=http.createServer(async(req,res)=>{
  const send=(status,body,type='text/html; charset=utf-8')=>{res.writeHead(status,{'Content-Type':type});res.end(body);};
  const redirect=path=>{res.writeHead(303,{Location:path});res.end();};
  try{
    const reqPath=new URL(req.url,origin).pathname;
    if(req.method==='GET' && reqPath==='/salud') return send(200,'{"ok":true}','application/json');
    if(!allowedHosts.has(req.headers.host)) fail(403,'Host no autorizado.');
    res.setHeader('Cache-Control','no-store');
    res.setHeader('Content-Security-Policy',"default-src 'self'; img-src 'self' https:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    res.setHeader('X-Content-Type-Options','nosniff');
    const path=reqPath;
    if(req.method==='POST' && path==='/wompi/eventos'){
      const chunks=[];
      let size=0;
      for await(const chunk of req){
        size+=chunk.length;
        if(size>65536)fail(413,'Evento demasiado largo.');
        chunks.push(chunk);
      }
      let event;
      try {event=JSON.parse(Buffer.concat(chunks).toString());} catch {fail(400,'JSON inválido.');}
      if(!event || typeof event!=='object') fail(400,'Evento inválido.');
      await paymentEvent(db,event,process.env.WOMPI_EVENTS_SECRET);
      return send(200,'{}','application/json');
    }
    const token=req.headers.cookie?.match(/(?:^|; )aralia_admin=([a-f0-9]{64})(?:;|$)/)?.[1];
    const admin=Boolean(token && (db.prepare('SELECT expires FROM admin_sessions WHERE token=?').get(token)?.expires || 0) > Date.now());
    let owner=req.headers.cookie?.match(/(?:^|; )aralia_cart=([a-f0-9]{64})(?:;|$)/)?.[1];
    if(!owner) {
      owner=randomBytes(32).toString('hex');
      res.setHeader('Set-Cookie','aralia_cart='+owner+'; HttpOnly; SameSite=Lax; Path=/; Max-Age=2592000'+secureCookie);
    }
    if(path!=='/estilo.css')shop.expire();
    const route=path.match(/^\/admin\/(productos|categorias|secciones|banners|promos|transportadoras|clientas)\/(nuevo|[1-9]\d*)$/);
    const delRoute=path.match(/^\/admin\/(banners|promos|transportadoras)\/([1-9]\d*)\/eliminar$/);
    const dispatchRoute=path.match(/^\/admin\/pedidos\/([1-9]\d*)\/envio$/);
    const readNotifRoute=path.match(/^\/admin\/notificaciones\/([1-9]\d*)\/leer$/);
    if(req.method==='POST'){
      const validOrigins = new Set(['http://'+req.headers.host, 'https://'+req.headers.host, origin]);
      if(!validOrigins.has(req.headers.origin)) fail(403,'Origen no autorizado.');
      if(path==='/admin/subir-imagen'){
        if(!admin) fail(403,'Inicia sesión para subir imágenes.');
        const uploaded = await handleImageUpload(req, uploadsDir, fail);
        return send(200, JSON.stringify(uploaded), 'application/json');
      }
      if(!req.headers['content-type']?.startsWith('application/x-www-form-urlencoded')) fail(415,'Formulario inválido.');
      let body='';
      for await(const chunk of req){body+=chunk.toString('latin1');if(body.length>65536)fail(413,'Formulario demasiado largo.');}
      const data=new URLSearchParams(Buffer.from(body,'latin1').toString('utf8'));
      if(path==='/carrito/agregar'||path==='/carrito/cantidad'){
        const raw=data.get('qty') ?? '';
        const rawVariant=data.get('variant') ?? '0';
        if(!/^\d+$/.test(raw)||!/^\d+$/.test(rawVariant))fail(422,'Cantidad o tono inválido.');
        shop.change(owner,Number(data.get('id')),Number(raw),path==='/carrito/agregar',Number(rawVariant));
        if(req.headers.accept==='application/json') return send(200,JSON.stringify(cartSummary(owner)),'application/json');
        return redirect('/carrito');
      }
      if(path==='/aviso-stock'){
        checkRate('aviso:' + owner, 8, 15 * 60_000);
        const pid = Number(data.get('product') || 0);
        const contact = (data.get('contact') || '').trim();
        const vname = (data.get('variant_name') || '').trim().slice(0, 60);
        const prod = db.prepare('SELECT id, name FROM products WHERE id=? AND published=1').get(pid);
        if (!prod || !contact || contact.length > 160) fail(422, 'Ingresa un correo o WhatsApp válido.');
        const now = Date.now();
        db.prepare('INSERT INTO stock_alerts(product,variant_name,contact,created_at) VALUES(?,?,?,?)').run(prod.id, vname, contact, now);
        db.prepare('INSERT INTO notifications(kind,title,body,link,is_read,created_at) VALUES(?,?,?,?,0,?)')
          .run('agotado', 'Solicitud de aviso de stock', prod.name + (vname ? ' (' + vname + ')' : '') + ' · ' + contact, '/admin/notificaciones', now);
        return redirect('/productos/' + prod.id + '?aviso=ok');
      }
      if(path==='/pedidos'){
        checkRate('pedidos:'+owner, 10, 15*60_000);
        const s = getSettings();
        const id=shop.reserve(owner,data.get('key')||'',data.get('quote'),(data.get('customer')||'').trim(),{
          zone:data.get('zone'),city:(data.get('city')||'').trim(),address:(data.get('address')||'').trim(),
          email:(data.get('email')||'').trim(),phone:(data.get('phone')||'').trim(),
          isGift:data.get('is_gift')==='on',giftNote:(data.get('gift_note')||'').trim(),
          couponCode:(data.get('coupon_code')||'').trim()
        }, Date.now(), s.freeShippingMin);
        return redirect('/pedidos/'+id);
      }
      if(path==='/entrar'){
        checkRate('entrar:'+(req.socket.remoteAddress||'local'), 10, 15*60_000);
        if(!timingSafeEqual(password,digest(data.get('clave')||'')))fail(403,'Clave incorrecta.');
        db.prepare('DELETE FROM admin_sessions WHERE expires<=?').run(Date.now());
        const key=randomBytes(32).toString('hex');
        db.prepare('INSERT INTO admin_sessions(token,expires) VALUES(?,?)').run(key, Date.now()+8*3600000);
        res.setHeader('Set-Cookie','aralia_admin='+key+'; HttpOnly; SameSite=Strict; Path=/; Max-Age=28800'+secureCookie);return redirect('/admin');
      }
      if(!admin)fail(403,'Inicia sesión para guardar.');
      if(path==='/admin/envios'){
        const values=Array.from(zones.keys(),key=>{
          const raw=data.get(key);
          if(raw===null || !/^\d{0,9}$/.test(raw)) fail(422,'Ingresa una tarifa entera en pesos.');
          return [key,raw===''?null:Number(raw)];
        });
        db.exec('BEGIN IMMEDIATE');
        try {
          const write=db.prepare('INSERT INTO shipping_rates VALUES(?,?) ON CONFLICT(zone) DO UPDATE SET amount=excluded.amount');
          for(const pair of values) write.run(...pair);
          db.exec('COMMIT');
        } catch(err){db.exec('ROLLBACK');throw err;}
        return redirect('/admin/ajustes?guardado=envios');
      }
      if(path==='/admin/ajustes'){
        const topbarText=(data.get('topbar_text')||'').trim();
        const waNum=(data.get('whatsapp_number')||'').replace(/\D/g,'');
        const waMsg=(data.get('whatsapp_message')||'').trim();
        const ig=(data.get('instagram_url')||'').trim();
        const tt=(data.get('tiktok_url')||'').trim();
        const freeMinRaw=(data.get('free_shipping_min')||'0').trim();
        if(!topbarText||topbarText.length>80) fail(422,'El texto de la barra superior debe tener entre 1 y 80 caracteres.');
        if(!/^\d{8,15}$/.test(waNum)) fail(422,'Ingresa un número de WhatsApp válido con código de país (8 a 15 dígitos).');
        if(waMsg.length>200) fail(422,'El mensaje de WhatsApp es demasiado largo.');
        if(ig && (ig.length>250 || URL.parse(ig)?.protocol!=='https:')) fail(422,'La URL de Instagram debe iniciar con https://');
        if(tt && (tt.length>250 || URL.parse(tt)?.protocol!=='https:')) fail(422,'La URL de TikTok debe iniciar con https://');
        if(!/^\d{1,9}$/.test(freeMinRaw)) fail(422,'Ingresa un monto entero válido para envío gratis.');
        const pairs = [
          ['topbar_text', topbarText],
          ['whatsapp_number', waNum],
          ['whatsapp_message', waMsg],
          ['instagram_url', ig],
          ['tiktok_url', tt],
          ['free_shipping_min', String(Number(freeMinRaw))]
        ];
        db.exec('BEGIN IMMEDIATE');
        try {
          const upsert=db.prepare('INSERT INTO store_settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value');
          for(const [k,v] of pairs) upsert.run(k,v);
          db.exec('COMMIT');
        } catch(err){db.exec('ROLLBACK');throw err;}
        return redirect('/admin/ajustes?guardado=ajustes');
      }
      if(path==='/salir'){if(token)db.prepare('DELETE FROM admin_sessions WHERE token=?').run(token);res.setHeader('Set-Cookie','aralia_admin=; Max-Age=0; Path=/; HttpOnly; SameSite=Strict'+secureCookie);return redirect('/');}
      if(path==='/admin/notificaciones/leer-todas'){
        db.prepare('UPDATE notifications SET is_read=1 WHERE is_read=0').run();
        return redirect('/admin/notificaciones?guardado=notificaciones');
      }
      if(readNotifRoute){
        db.prepare('UPDATE notifications SET is_read=1 WHERE id=?').run(Number(readNotifRoute[1]));
        return redirect('/admin/notificaciones');
      }
      if(dispatchRoute){
        const orderId = Number(dispatchRoute[1]);
        const carrierId = Number(data.get('carrier_id') || 0);
        const trackingNumber = (data.get('tracking_number') || '').trim().slice(0, 80);
        const shipStatus = (data.get('shipping_status') || 'Pendiente').trim();
        if (!['Pendiente', 'Empacando', 'Despachado', 'Entregado'].includes(shipStatus)) fail(422, 'Estado de envío inválido.');
        let carrierName = '';
        let trackingUrl = '';
        if (carrierId > 0) {
          const c = db.prepare('SELECT name, tracking_url FROM shipping_carriers WHERE id=?').get(carrierId);
          if (c) {
            carrierName = c.name;
            if (c.tracking_url && trackingNumber) trackingUrl = c.tracking_url.replace('{guia}', encodeURIComponent(trackingNumber));
          }
        }
        db.prepare('UPDATE order_delivery SET carrier_name=?, tracking_number=?, tracking_url=?, shipping_status=? WHERE order_id=?')
          .run(carrierName, trackingNumber, trackingUrl, shipStatus, orderId);
        return redirect('/pedidos/' + orderId);
      }
      if(delRoute){
        const kind = delRoute[1], delId = Number(delRoute[2]);
        const tbl = kind === 'banners' ? 'banners' : kind === 'promos' ? 'coupons' : 'shipping_carriers';
        db.prepare('DELETE FROM ' + tbl + ' WHERE id=?').run(delId);
        if (kind === 'transportadoras') return redirect('/admin/ajustes?guardado=transportadora_eliminada');
        return redirect('/admin/' + kind + '?guardado=' + (kind === 'banners' ? 'banner_eliminado' : 'promo_eliminada'));
      }
      if(route){
        const kind = route[1], recId = route[2] === 'nuevo' ? 0 : Number(route[2]);
        if(kind === 'banners'){ adminUI.saveBanner(recId, data); return redirect('/admin/banners?guardado=banner'); }
        if(kind === 'promos'){ adminUI.saveCoupon(recId, data); return redirect('/admin/promos?guardado=promo'); }
        if(kind === 'transportadoras'){ adminUI.saveCarrier(recId, data); return redirect('/admin/ajustes?guardado=transportadora'); }
        if(kind === 'clientas'){ adminUI.saveCustomer(recId, data); return redirect('/admin/clientas?guardado=clienta'); }
        if(kind === 'productos'){ save('productos', recId, data); return redirect('/admin/productos?guardado=producto'); }
        save('secciones', recId, data);
        return redirect('/admin/categorias?guardado=categoria');
      }
    }else if(req.method==='GET'){
      if(path==='/pago-widget'){
        res.setHeader('Content-Security-Policy',"default-src 'self'; script-src 'self' https://checkout.wompi.co; frame-src https://checkout.wompi.co; style-src 'self' 'unsafe-inline'; frame-ancestors 'self'; base-uri 'none'");
        return send(200,'<!doctype html><html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Formulario Wompi</title><p role="status">Cargando el formulario de pago…</p><script defer src="https://checkout.wompi.co/widget.js"></script><script defer src="/widget.js"></script></html>');
      }
      if(fontFiles.has(path)){
        res.setHeader('Cache-Control','public, max-age=31536000, immutable');
        return send(200,fontFiles.get(path),'font/woff2');
      }
      const assetMatch=path.match(/^\/assets\/([a-z0-9-]+\.(png|jpg|webp|svg))$/);
      if(assetMatch){
        try {
          const buf=readFileSync(new URL('./assets/'+assetMatch[1], import.meta.url));
          res.setHeader('Cache-Control','public, max-age=86400');
          return send(200,buf,assetTypes.get(assetMatch[2]));
        } catch { fail(404,'Recurso no encontrado.'); }
      }
      const uploadMatch=path.match(/^\/uploads\/([a-z0-9._-]+\.(png|jpg|webp))$/i);
      if(uploadMatch){
        try {
          const buf=readFileSync(join(uploadsDir, uploadMatch[1]));
          res.setHeader('Cache-Control','public, max-age=31536000, immutable');
          return send(200,buf,assetTypes.get(uploadMatch[2].toLowerCase()));
        } catch { fail(404,'Imagen no encontrada.'); }
      }
      if(path==='/widget.js')return send(200,widgetScript,'text/javascript');
      if(path==='/pago.js')return send(200,paymentScript,'text/javascript');
      if(path==='/tienda.js')return send(200,storeScript,'text/javascript');
      if(path==='/admin.js')return send(200,adminScript,'text/javascript');
      if(path==='/estilo.css')return send(200,css,'text/css');
      if(path==='/cuenta')return send(200,profilePage(owner));
      if(path==='/catalogo'){
        const params=new URL(req.url,origin).searchParams;
        const brand=(params.get('marca')||'').trim();
        const q=(params.get('q')||'').trim().slice(0,80);
        const brands=publishedBrands();
        const sections=allSections().filter(s=>s.published);
        let rows;
        if(q){
          const like='%'+q.toLowerCase()+'%';
          rows=db.prepare('SELECT * FROM products WHERE published=1 AND (LOWER(name) LIKE ? OR LOWER(brand) LIKE ? OR LOWER(description) LIKE ?) ORDER BY name,id').all(like,like,like);
        } else if(brand){
          rows=db.prepare('SELECT * FROM products WHERE published=1 AND LOWER(brand)=LOWER(?) ORDER BY name,id').all(brand);
        } else {
          rows=db.prepare('SELECT * FROM products WHERE published=1 ORDER BY name,id').all();
        }
        const pills='<div class="catalog-filters"><div class="filter-pills"><a href="/catalogo"'+(brand||q?'':' aria-current="page"')+'>Todo</a>'
          +sections.map(s=>`<a href="/secciones/${s.id}">${esc(s.name)}</a>`).join('')
          +'</div>'+(brands.length?'<div class="filter-pills">'+brands.map(b=>`<a href="/catalogo?marca=${encodeURIComponent(b)}"${brand.toLowerCase()===b.toLowerCase()?' aria-current="page"':''}>${esc(b)}</a>`).join('')+'</div>':'')+'</div>';
        const pageTitle=q?'Resultados para «'+q+'»':brand?brand:'Todo el catálogo';
        const eyebrow=q?'Búsqueda':brand?'Marca':'Catálogo completo';
        return send(200,layout(pageTitle, pills+cards(rows), {owner, eyebrow, current:brand?'marca:'+brand:'/catalogo'}));
      }
      if(path==='/carrito/resumen')return send(200,JSON.stringify(cartSummary(owner)),'application/json');
      if(path==='/carrito'){
        const p = new URL(req.url,origin).searchParams;
        return send(200,cartPage(owner,p.get('zona'),p.get('cupon')||''));
      }
      const orderMatch=path.match(/^\/pedidos\/([1-9]\d*)$/);
      if(orderMatch){
        const id=Number(orderMatch[1]);
        if(req.headers.accept==='application/json'){
          const row=db.prepare(`SELECT status,(SELECT COUNT(*) FROM failed_payment_attempts WHERE order_id=o.id) AS attempt
            FROM orders o WHERE id=? AND owner=?`).get(id,owner);
          if(!row)fail(404,'Pedido no encontrado.');
          return send(200,JSON.stringify(row),'application/json');
        }
        const html=orderPage(id,owner,admin);
        if(!html.includes('data-pago') && db.prepare('SELECT status FROM orders WHERE id=?').get(id).status==='Reservado')res.setHeader('Refresh','10');
        return send(200,html);
      }
      if(path.startsWith('/admin')){
        if(!admin)return send(200,adminUI.adminLayout('Entrar al panel','<form class="editor admin-card" action="/entrar" method="post"><label>Clave de administración<input type="password" name="clave" required autocomplete="current-password"></label><button>Entrar</button></form>',{loggedIn:false, eyebrow:'Acceso privado'}));
        const saved = new URL(req.url,origin).searchParams.get('guardado')||'';
        if(path==='/admin')return send(200,adminUI.dashboard(saved));
        if(path==='/admin/productos')return send(200,adminUI.productsPage(saved));
        if(path==='/admin/categorias'||path==='/admin/secciones')return send(200,adminUI.categoriesPage(saved));
        if(path==='/admin/banners')return send(200,adminUI.bannersPage(saved));
        if(path==='/admin/promos')return send(200,adminUI.promosPage(saved));
        if(path==='/admin/pedidos/exportar.csv'){
          res.setHeader('Content-Disposition','attachment; filename="aralia-pedidos.csv"');
          return send(200, adminUI.exportOrdersCsv(), 'text/csv; charset=utf-8');
        }
        if(path==='/admin/clientas/exportar.csv'){
          res.setHeader('Content-Disposition','attachment; filename="aralia-clientas.csv"');
          return send(200, adminUI.exportCustomersCsv(), 'text/csv; charset=utf-8');
        }
        if(path==='/admin/notificaciones')return send(200,adminUI.notificationsPage(saved));
        if(path==='/admin/clientas')return send(200,adminUI.customersPage(saved));
        if(path==='/admin/reportes')return send(200,adminUI.reportsPage());
        if(path==='/admin/pedidos')return send(200,adminUI.ordersPage(new URL(req.url,origin).searchParams.get('estado')||''));
        if(path==='/admin/ajustes')return send(200,adminUI.settingsPage(saved));
        if(route){
          const kind = route[1], recId = route[2] === 'nuevo' ? 0 : Number(route[2]);
          if(kind==='productos'){
            const row = recId ? db.prepare('SELECT * FROM products WHERE id=?').get(recId) : {};
            if(!row) fail(404,'Producto no encontrado.');
            return send(200,adminUI.productEditor(row));
          }
          if(kind==='categorias'||kind==='secciones'){
            const row = recId ? db.prepare('SELECT * FROM sections WHERE id=?').get(recId) : {};
            if(!row) fail(404,'Categoría no encontrada.');
            return send(200,adminUI.categoryEditor(row));
          }
          if(kind==='banners'){
            const row = recId ? db.prepare('SELECT * FROM banners WHERE id=?').get(recId) : {};
            if(!row) fail(404,'Banner no encontrado.');
            return send(200,adminUI.bannerEditor(row));
          }
          if(kind==='promos'){
            const row = recId ? db.prepare('SELECT * FROM coupons WHERE id=?').get(recId) : {};
            if(!row) fail(404,'Cupón no encontrado.');
            return send(200,adminUI.promoEditor(row));
          }
          if(kind==='transportadoras'){
            const row = recId ? db.prepare('SELECT * FROM shipping_carriers WHERE id=?').get(recId) : {};
            if(!row) fail(404,'Transportadora no encontrada.');
            return send(200,adminUI.carrierEditor(row));
          }
          if(kind==='clientas'){
            const row = recId ? db.prepare('SELECT * FROM customers WHERE id=?').get(recId) : {};
            if(!row) fail(404,'Clienta no encontrada.');
            return send(200,adminUI.customerEditor(row));
          }
        }
      }
      if(path==='/'){
        const sections=allSections().filter(s=>s.published && !s.parent_id);
        const pubBanners=db.prepare('SELECT * FROM banners WHERE published=1 ORDER BY position, id').all();
        const primary = pubBanners[0] || { eyebrow:'Aralía Beauty Store', title:'Esta será tu tienda favorita.', subtitle:'Todo tu maquillaje, en un solo lugar', cta_label:'Ver todo el catálogo', cta_url:'/catalogo', photo:'/assets/hero-aralia.jpg' };
        const extraBanners = pubBanners.slice(1);
        const hero=`<section class="hero-full">${primary.photo?`<img class="hero-bg-img" src="${esc(primary.photo)}" alt="">`:''}<div class="hero-full-inner"><div class="hero-copy">${primary.eyebrow?`<p class="hero-eyebrow">${esc(primary.eyebrow)}</p>`:''}<div class="hero-rule" aria-hidden="true"></div><h1>${esc(primary.title)}</h1>${primary.subtitle?`<p class="hero-sub">${esc(primary.subtitle)}</p>`:''}<div class="hero-actions">${primary.cta_label?`<a class="hero-cta" href="${esc(primary.cta_url || '/catalogo')}">${esc(primary.cta_label)}</a>`:''}${sections.length?`<a class="hero-cta-ghost" href="#secciones">Explorar categorías</a>`:''}</div></div></div></section>`;
        const catTile=(s,dup=false)=>`<a class="cat-tile" href="/secciones/${s.id}"${dup?' tabindex="-1" aria-hidden="true"':''}><p class="cat-tile-eyebrow">Colección</p><p class="cat-tile-name">${esc(s.name)}</p></a>`;
        const catStrip=sections.length?`<div class="section-head" id="secciones"><div><p class="page-eyebrow">Colecciones</p><h2>Explora por categoría</h2></div></div><div class="cat-marquee"><div class="cat-track">${sections.map(s=>catTile(s)).join('')}${sections.map(s=>catTile(s,true)).join('')}</div></div>`:'';
        const catalogHead='<div class="section-head" id="catalogo"><div><p class="page-eyebrow">Destacados</p><h2>Favoritos de Aralía</h2></div></div>';
        const promoBannersHtml = extraBanners.map(b => `<section class="promo-banner">${b.photo?`<img class="promo-banner-img" src="${esc(b.photo)}" alt="">`:''}<div class="promo-banner-inner">${b.eyebrow?`<p class="hero-eyebrow">${esc(b.eyebrow)}</p>`:''}<h2>${esc(b.title)}</h2>${b.subtitle?`<p class="promo-banner-sub">${esc(b.subtitle)}</p>`:''}${b.cta_label?`<a class="hero-cta" href="${esc(b.cta_url || '/catalogo')}">${esc(b.cta_label)}</a>`:''}</div></section>`).join('');
        const trust=`<div class="trust-strip">
          <div class="trust-item"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2l3 7h7l-5.5 4.2 2 7L12 16l-6.5 4.2 2-7L2 9h7z"/></svg><div><strong>100% Original</strong><span>Marcas curadas con respaldo y calidad verificada.</span></div></div>
          <div class="trust-item"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="8" width="18" height="13" rx="2"/><path d="M12 8v13M3 12h18M7.5 8a2.5 2.5 0 0 1 0-5C10 3 12 8 12 8s2-5 4.5-5a2.5 2.5 0 0 1 0 5"/></svg><div><strong>Listo para regalar</strong><span>Empaque cuidado con detalle en cada pedido.</span></div></div>
          <div class="trust-item"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M1 3h15v13H1zM16 8h4l3 3v5h-7V8z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg><div><strong>Envíos a toda Colombia</strong><span>Tarifas claras para Medellín y envíos nacionales.</span></div></div>
          <div class="trust-item"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2l8 4v6c0 5-3.5 9-8 10-4.5-1-8-5-8-10V6l8-4z"/><path d="M9 12l2 2 4-4"/></svg><div><strong>Pago seguro Wompi</strong><span>Tarjeta, Nequi, PSE y Botón Bancolombia.</span></div></div>
        </div>`;
        return send(200,layout('Aralía Beauty Store', catStrip+catalogHead+cards(db.prepare('SELECT * FROM products WHERE published=1 ORDER BY name,id').all())+promoBannersHtml+trust, {owner, hideHeading:true, fullTop:hero, current:'/'}));
      }
      const item=path.match(/^\/(productos|secciones)\/(\d+)$/);
      if(item){
        const product=item[1]==='productos';
        const row=db.prepare('SELECT * FROM '+(product?'products':'sections')+' WHERE published=1 AND id=?').get(item[2]);
        if(!row)fail(404,'Página no encontrada.');
        if(product){
          const variants = productVariants(row.id);
          const requestedTone = Number(new URL(req.url, origin).searchParams.get('tono') || 0);
          const active = variants.find(v => v.id === requestedTone) || variants.find(v => v.stock > 0) || variants[0] || null;
          const currentStock = active ? active.stock : row.stock;
          const detailPhoto = active?.photo || row.photo;
          const media=detailPhoto?`<img data-product-img data-product-base-alt="${esc(row.name)}" src="${esc(detailPhoto)}" alt="${esc(row.name)}${active?' · '+esc(active.name):''}">`:'<span class="card-placeholder" aria-hidden="true">Aralía</span>';
          const picker = variants.length
            ? `<div class="variant-picker" data-variant-picker>
                <p class="variant-label">Tono: <strong data-variant-label>${esc(active.name)}</strong></p>
                <div class="variant-swatches" role="radiogroup" aria-label="Seleccionar tono">${variants.map(v => `<button type="button" class="swatch-btn${v.id===active.id?' is-active':''}${v.stock?'':' is-out'}" role="radio" aria-checked="${v.id===active.id?'true':'false'}" data-swatch-id="${v.id}" data-swatch-name="${esc(v.name)}" data-swatch-stock="${v.stock}" data-swatch-photo="${esc(v.photo || row.photo)}" title="${esc(v.name)}${v.stock?' ('+v.stock+' u.)':' (Agotado)'}">${swatchSvg(v.hex)}</button>`).join('')}</div>
              </div>`
            : '';
          const cta = (variants.length || row.stock)
            ? `<form method="post" action="/carrito/agregar" data-ajax-add data-product-name="${esc(row.name)}" data-variant-name="${esc(active?.name || '')}" data-detail-form><input type="hidden" name="id" value="${row.id}">${active?`<input type="hidden" name="variant" value="${active.id}">`:''}<input type="hidden" name="qty" value="1"><button class="button-full"${currentStock?'':' disabled'}>${currentStock?'Agregar al carrito':'Agotado en este tono'}</button></form>`
            : '<p><span class="status-pill warn">Agotado por ahora</span></p>';
          const detailPrice = row.compare_price && row.price !== null && row.compare_price > row.price
            ? `<p class="product-price-lg"><span class="price-old">${money.format(row.compare_price)}</span> ${money.format(row.price)}</p>`
            : `<p class="product-price-lg">${money.format(row.price)}</p>`;
          const hasOut = !currentStock || variants.some(v => v.stock === 0);
          const avisoOk = new URL(req.url, origin).searchParams.get('aviso') === 'ok';
          const stockAlertBox = avisoOk
            ? '<p class="admin-notice" role="status">¡Listo! Te avisaremos en cuanto vuelva a estar disponible.</p>'
            : hasOut
              ? `<form class="coupon-form" method="post" action="/aviso-stock"><input type="hidden" name="product" value="${row.id}"><input type="hidden" name="variant_name" value="${esc(active?.name || '')}"><label>¿Tono agotado? Déjanos tu WhatsApp o correo y te avisamos<div class="coupon-row"><input name="contact" required maxlength="160" placeholder="WhatsApp o tu@correo.com"><button class="secondary">Avisarme</button></div></label></form>`
              : '';
          const detail=`<div class="product-detail"><div class="product-media">${media}</div><div class="product-info"><p class="page-eyebrow">${esc(row.brand || 'Aralía')} · ${esc(row.sku)}</p><h1 class="page-title">${esc(row.name)}</h1>${detailPrice}<p><span class="status-pill${currentStock?' paid':' warn'}" data-stock-pill>${currentStock?'Disponible ('+currentStock+' u.)':'Agotado'}</span></p>${picker}${row.description?`<p class="description">${esc(row.description)}</p>`:''}${cta}${stockAlertBox}<ul class="trust-list"><li>Reserva garantizada de 30 minutos al iniciar tu pago</li><li>Pagos seguros en Colombia con Wompi</li><li>Envíos a Medellín, área metropolitana y resto del país</li></ul>${paymentLogos}</div></div>`;
          return send(200,layout(row.name, detail, {owner, hideHeading:true}));
        }
        const subs = db.prepare('SELECT * FROM sections WHERE published=1 AND parent_id=? ORDER BY position, name').all(row.id);
        const parentSec = row.parent_id ? db.prepare('SELECT * FROM sections WHERE id=?').get(row.parent_id) : null;
        const secIds = [row.id, ...subs.map(s => s.id)];
        const subPills = subs.length
          ? `<div class="filter-pills"><a href="/secciones/${row.id}" aria-current="page">Todo en ${esc(row.name)}</a>${subs.map(s => `<a href="/secciones/${s.id}">${esc(s.name)}</a>`).join('')}</div>`
          : parentSec ? `<div class="filter-pills"><a href="/secciones/${parentSec.id}">← Volver a ${esc(parentSec.name)}</a></div>` : '';
        const secProducts = db.prepare(`SELECT DISTINCT p.* FROM products p JOIN placements m ON m.product=p.id WHERE m.section IN (${secIds.map(() => '?').join(',')}) AND p.published=1 ORDER BY p.name,p.id`).all(...secIds);
        return send(200,layout(row.name, (row.description?`<p class="description">${esc(row.description)}</p>`:'')+subPills+cards(secProducts), {owner, eyebrow: parentSec ? parentSec.name : 'Colección curada', current:'/secciones/'+row.id}));
      }
    }
    fail(404,'Página no encontrada.');
  }catch(err){if(!err.status)console.error(err);if(req.headers.accept==='application/json')return send(err.status||500,JSON.stringify({error:err.status?err.message:'No se pudo completar la operación.'}),'application/json');send(err.status||500,layout('Aralía',esc(err.status?err.message:'No se pudo completar la operación.')));}
});
server.listen(port,host,()=>console.log('Tienda en '+origin+' · Panel en '+origin+'/admin'));
