import { createHash } from 'node:crypto';

export function orders(db) {
  db.exec(`PRAGMA busy_timeout=5000;
    CREATE TABLE IF NOT EXISTS product_variants (
      id INTEGER PRIMARY KEY,
      product INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE,
      name TEXT NOT NULL,
      hex TEXT NOT NULL DEFAULT '#B4697A',
      stock INTEGER NOT NULL DEFAULT 0 CHECK(stock>=0),
      position INTEGER NOT NULL DEFAULT 0,
      photo TEXT NOT NULL DEFAULT ''
    );
    CREATE INDEX IF NOT EXISTS product_variants_product ON product_variants(product, position, id);
    CREATE TABLE IF NOT EXISTS cart_items (
      owner TEXT NOT NULL,
      product INTEGER NOT NULL REFERENCES products,
      variant INTEGER NOT NULL DEFAULT 0,
      qty INTEGER NOT NULL CHECK(qty BETWEEN 1 AND 3),
      PRIMARY KEY(owner,product,variant));
    CREATE TABLE IF NOT EXISTS orders (
      id INTEGER PRIMARY KEY, owner TEXT NOT NULL, checkout_key TEXT NOT NULL, customer TEXT NOT NULL,
      status TEXT NOT NULL DEFAULT 'Reservado', expires INTEGER NOT NULL, UNIQUE(owner,checkout_key));
    CREATE TABLE IF NOT EXISTS failed_payment_attempts (
      order_id INTEGER NOT NULL REFERENCES orders, attempt INTEGER NOT NULL, transaction_id TEXT NOT NULL UNIQUE,
      PRIMARY KEY(order_id,attempt));
    CREATE TABLE IF NOT EXISTS approved_payments (
      order_id INTEGER NOT NULL REFERENCES orders, transaction_id TEXT NOT NULL UNIQUE,
      recorded_at INTEGER NOT NULL, primary_payment INTEGER NOT NULL DEFAULT 0);
    CREATE INDEX IF NOT EXISTS orders_expiry ON orders(status,expires);
    CREATE TABLE IF NOT EXISTS shipping_rates (zone TEXT PRIMARY KEY, amount INTEGER CHECK(amount>=0));
    CREATE TABLE IF NOT EXISTS coupons (
      id INTEGER PRIMARY KEY,
      code TEXT NOT NULL COLLATE NOCASE UNIQUE,
      kind TEXT NOT NULL CHECK(kind IN ('percent','fixed')),
      value INTEGER NOT NULL CHECK(value > 0),
      min_subtotal INTEGER NOT NULL DEFAULT 0 CHECK(min_subtotal >= 0),
      active INTEGER NOT NULL DEFAULT 1,
      expires_at TEXT NOT NULL DEFAULT ''
    );
    CREATE TABLE IF NOT EXISTS banners (
      id INTEGER PRIMARY KEY,
      eyebrow TEXT NOT NULL DEFAULT '',
      title TEXT NOT NULL,
      subtitle TEXT NOT NULL DEFAULT '',
      cta_label TEXT NOT NULL DEFAULT '',
      cta_url TEXT NOT NULL DEFAULT '/catalogo',
      photo TEXT NOT NULL DEFAULT '',
      position INTEGER NOT NULL DEFAULT 1,
      published INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE IF NOT EXISTS customers (
      id INTEGER PRIMARY KEY,
      name TEXT NOT NULL,
      email TEXT NOT NULL DEFAULT '' COLLATE NOCASE,
      phone TEXT NOT NULL DEFAULT '',
      city TEXT NOT NULL DEFAULT '',
      notes TEXT NOT NULL DEFAULT '',
      created_at INTEGER NOT NULL DEFAULT 0,
      updated_at INTEGER NOT NULL DEFAULT 0
    );
    CREATE INDEX IF NOT EXISTS customers_email ON customers(email);
    CREATE TABLE IF NOT EXISTS notifications (
      id INTEGER PRIMARY KEY,
      kind TEXT NOT NULL DEFAULT 'info',
      title TEXT NOT NULL,
      body TEXT NOT NULL DEFAULT '',
      link TEXT NOT NULL DEFAULT '/admin',
      is_read INTEGER NOT NULL DEFAULT 0,
      created_at INTEGER NOT NULL
    );
    CREATE TABLE IF NOT EXISTS stock_alerts (
      id INTEGER PRIMARY KEY,
      product INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE,
      variant_name TEXT NOT NULL DEFAULT '',
      contact TEXT NOT NULL,
      created_at INTEGER NOT NULL
    );
    CREATE TABLE IF NOT EXISTS shipping_carriers (
      id INTEGER PRIMARY KEY,
      name TEXT NOT NULL,
      provider TEXT NOT NULL DEFAULT 'manual',
      zone_scope TEXT NOT NULL DEFAULT 'ambas' CHECK(zone_scope IN ('metro','nacional','ambas')),
      tracking_url TEXT NOT NULL DEFAULT '',
      api_endpoint TEXT NOT NULL DEFAULT '',
      api_key TEXT NOT NULL DEFAULT '',
      active INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE IF NOT EXISTS order_delivery (
      order_id INTEGER PRIMARY KEY REFERENCES orders, zone TEXT NOT NULL, city TEXT NOT NULL,
      address TEXT NOT NULL, amount INTEGER CHECK(amount>=0),
      is_gift INTEGER NOT NULL DEFAULT 0, gift_note TEXT NOT NULL DEFAULT '',
      coupon_code TEXT NOT NULL DEFAULT '', discount INTEGER NOT NULL DEFAULT 0,
      carrier_name TEXT NOT NULL DEFAULT '', tracking_number TEXT NOT NULL DEFAULT '',
      tracking_url TEXT NOT NULL DEFAULT '', shipping_status TEXT NOT NULL DEFAULT 'Pendiente');
    CREATE TABLE IF NOT EXISTS order_items (
      order_id INTEGER NOT NULL REFERENCES orders,
      product INTEGER NOT NULL REFERENCES products,
      variant INTEGER NOT NULL DEFAULT 0,
      sku TEXT NOT NULL,
      name TEXT NOT NULL,
      variant_name TEXT NOT NULL DEFAULT '',
      price INTEGER NOT NULL,
      qty INTEGER NOT NULL,
      PRIMARY KEY(order_id,product,variant));`);

  // Auto-migrate pre-variant cart_items and order_items tables seamlessly
  const variantCols = db.prepare('PRAGMA table_info(product_variants)').all();
  if (!variantCols.some(c => c.name === 'photo')) {
    db.exec("ALTER TABLE product_variants ADD COLUMN photo TEXT NOT NULL DEFAULT ''");
  }
  const deliveryCols = db.prepare('PRAGMA table_info(order_delivery)').all();
  if (!deliveryCols.some(c => c.name === 'is_gift')) {
    db.exec("ALTER TABLE order_delivery ADD COLUMN is_gift INTEGER NOT NULL DEFAULT 0");
  }
  if (!deliveryCols.some(c => c.name === 'gift_note')) {
    db.exec("ALTER TABLE order_delivery ADD COLUMN gift_note TEXT NOT NULL DEFAULT ''");
  }
  if (!deliveryCols.some(c => c.name === 'coupon_code')) {
    db.exec("ALTER TABLE order_delivery ADD COLUMN coupon_code TEXT NOT NULL DEFAULT ''");
  }
  if (!deliveryCols.some(c => c.name === 'discount')) {
    db.exec("ALTER TABLE order_delivery ADD COLUMN discount INTEGER NOT NULL DEFAULT 0");
  }
  if (!deliveryCols.some(c => c.name === 'carrier_name')) {
    db.exec("ALTER TABLE order_delivery ADD COLUMN carrier_name TEXT NOT NULL DEFAULT ''");
  }
  if (!deliveryCols.some(c => c.name === 'tracking_number')) {
    db.exec("ALTER TABLE order_delivery ADD COLUMN tracking_number TEXT NOT NULL DEFAULT ''");
  }
  if (!deliveryCols.some(c => c.name === 'tracking_url')) {
    db.exec("ALTER TABLE order_delivery ADD COLUMN tracking_url TEXT NOT NULL DEFAULT ''");
  }
  if (!deliveryCols.some(c => c.name === 'shipping_status')) {
    db.exec("ALTER TABLE order_delivery ADD COLUMN shipping_status TEXT NOT NULL DEFAULT 'Pendiente'");
  }
  if (!deliveryCols.some(c => c.name === 'email')) {
    db.exec("ALTER TABLE order_delivery ADD COLUMN email TEXT NOT NULL DEFAULT ''");
  }
  if (!deliveryCols.some(c => c.name === 'phone')) {
    db.exec("ALTER TABLE order_delivery ADD COLUMN phone TEXT NOT NULL DEFAULT ''");
  }
  const cartCols = db.prepare('PRAGMA table_info(cart_items)').all();
  if (!cartCols.some(c => c.name === 'variant')) {
    db.exec(`BEGIN IMMEDIATE;
      CREATE TABLE cart_items_v2 (
        owner TEXT NOT NULL, product INTEGER NOT NULL REFERENCES products,
        variant INTEGER NOT NULL DEFAULT 0, qty INTEGER NOT NULL CHECK(qty BETWEEN 1 AND 3),
        PRIMARY KEY(owner,product,variant));
      INSERT INTO cart_items_v2(owner,product,variant,qty) SELECT owner,product,0,qty FROM cart_items;
      DROP TABLE cart_items;
      ALTER TABLE cart_items_v2 RENAME TO cart_items;
      COMMIT;`);
  }
  const orderItemCols = db.prepare('PRAGMA table_info(order_items)').all();
  if (!orderItemCols.some(c => c.name === 'variant')) {
    db.exec(`BEGIN IMMEDIATE;
      CREATE TABLE order_items_v2 (
        order_id INTEGER NOT NULL REFERENCES orders, product INTEGER NOT NULL REFERENCES products,
        variant INTEGER NOT NULL DEFAULT 0, sku TEXT NOT NULL, name TEXT NOT NULL,
        variant_name TEXT NOT NULL DEFAULT '', price INTEGER NOT NULL, qty INTEGER NOT NULL,
        PRIMARY KEY(order_id,product,variant));
      INSERT INTO order_items_v2(order_id,product,variant,sku,name,variant_name,price,qty)
        SELECT order_id,product,0,sku,name,'',price,qty FROM order_items;
      DROP TABLE order_items;
      ALTER TABLE order_items_v2 RENAME TO order_items;
      COMMIT;`);
  }

  function transaction(work) {
    db.exec('BEGIN IMMEDIATE');
    try { const result = work(); db.exec('COMMIT'); return result; }
    catch (err) { db.exec('ROLLBACK'); throw err; }
  }
  function reject(message) { throw Object.assign(new Error(message), {status:409}); }
  function lines(owner) {
    return db.prepare(`SELECT p.*, c.qty, c.variant,
      COALESCE(v.name, '') AS variant_name,
      COALESCE(v.hex, '') AS variant_hex,
      COALESCE(v.photo, '') AS variant_photo,
      CASE WHEN c.variant > 0 THEN COALESCE(v.stock, 0) ELSE p.stock END AS available_stock
      FROM cart_items c
      JOIN products p ON p.id=c.product
      LEFT JOIN product_variants v ON v.id=c.variant AND v.product=c.product
      WHERE c.owner=? ORDER BY p.id, c.variant`).all(owner);
  }
  function evaluateCoupon(code, subtotal) {
    const clean = String(code || '').trim().toUpperCase();
    if (!clean) return { code: '', discount: 0, error: '' };
    const row = db.prepare('SELECT * FROM coupons WHERE UPPER(code)=?').get(clean);
    if (!row || !row.active) return { code: '', discount: 0, error: 'El cupón no existe o está inactivo.' };
    if (row.expires_at) {
      const exp = Date.parse(row.expires_at + 'T23:59:59-05:00');
      if (!Number.isNaN(exp) && Date.now() > exp) return { code: '', discount: 0, error: 'Este cupón ya venció.' };
    }
    if (subtotal < row.min_subtotal) return { code: '', discount: 0, error: 'Compra mínima de $' + row.min_subtotal.toLocaleString('es-CO') + ' para usar este cupón.' };
    const raw = row.kind === 'percent' ? Math.round((subtotal * Math.min(row.value, 90)) / 100) : row.value;
    return { code: row.code.toUpperCase(), discount: Math.min(raw, subtotal), error: '' };
  }
  function quote(items,zone,amount,couponCode='',discount=0) {
    const base = [zone,amount,items.map(p=>[p.id,p.variant||0,p.qty,p.price,p.published])];
    if (couponCode || discount) base.push(String(couponCode).toUpperCase(), Number(discount) || 0);
    return createHash('sha256').update(JSON.stringify(base)).digest('hex');
  }
  function syncProductStock(productId) {
    const sum = db.prepare('SELECT COALESCE(SUM(stock),0) AS total FROM product_variants WHERE product=?').get(productId).total;
    db.prepare('UPDATE products SET stock=?, version=version+1 WHERE id=?').run(sum, productId);
  }
  function expire(now=Date.now()) {
    if (!db.prepare("SELECT 1 FROM orders WHERE status='Reservado' AND expires<=? LIMIT 1").get(now)) return;
    transaction(()=>{
      const expired=db.prepare("UPDATE orders SET status='Vencido' WHERE status='Reservado' AND expires<=? RETURNING id").all(now);
      const restoreProduct=db.prepare('UPDATE products SET stock=stock+?,version=version+1 WHERE id=?');
      const restoreVariant=db.prepare('UPDATE product_variants SET stock=stock+? WHERE id=? AND product=?');
      for(const order of expired){
        for(const item of db.prepare('SELECT product,variant,qty FROM order_items WHERE order_id=?').all(order.id)) {
          if (item.variant > 0) {
            const res = restoreVariant.run(item.qty, item.variant, item.product);
            if (res.changes) syncProductStock(item.product);
            else restoreProduct.run(item.qty, item.product);
          } else {
            restoreProduct.run(item.qty, item.product);
          }
        }
      }
    });
  }
  function change(owner,id,qty,add,variantId=0) {
    transaction(()=>{
      const vid = Number(variantId) || 0;
      if(!Number.isSafeInteger(id)||id<1||!Number.isSafeInteger(vid)||vid<0||!Number.isInteger(qty)||qty<0||qty>3) reject('Elige una cantidad entre cero y tres.');
      if(!add && qty===0){db.prepare('DELETE FROM cart_items WHERE owner=? AND product=? AND variant=?').run(owner,id,vid);return;}
      const product=db.prepare('SELECT stock,published,price FROM products WHERE id=?').get(id);
      const hasVariants=Boolean(db.prepare('SELECT 1 FROM product_variants WHERE product=? LIMIT 1').get(id));
      let available = product?.stock ?? 0;
      let effectiveVariant = 0;
      if (hasVariants) {
        if (!vid) reject('Elige un tono antes de agregar este producto.');
        const variant = db.prepare('SELECT id, stock FROM product_variants WHERE id=? AND product=?').get(vid, id);
        if (!variant) reject('El tono seleccionado no existe.');
        available = variant.stock;
        effectiveVariant = variant.id;
      } else if (vid !== 0) {
        reject('Este producto no maneja tonos.');
      }
      const current=db.prepare('SELECT qty FROM cart_items WHERE owner=? AND product=? AND variant=?').get(owner,id,effectiveVariant);
      const next=add?(current?.qty||0)+qty:qty;
      if(!product?.published||product.price===null||next<1||next>3||next>available) reject('Revisa las unidades disponibles. Puedes llevar hasta tres de cada producto.');
      db.prepare('INSERT INTO cart_items(owner,product,variant,qty) VALUES(?,?,?,?) ON CONFLICT(owner,product,variant) DO UPDATE SET qty=excluded.qty').run(owner,id,effectiveVariant,next);
    });
  }
  function reserve(owner,key,expected,customer,delivery,now=Date.now(),freeShippingMin=0) {
    if(!/^[a-f0-9]{32}$/.test(key)||!customer||customer.length>120) reject('Revisa el nombre y vuelve al carrito.');
    return transaction(()=>{
      const prior=db.prepare('SELECT id FROM orders WHERE owner=? AND checkout_key=?').get(owner,key);
      if(prior)return prior.id;
      const {zone,city,address}=delivery;
      const isGift = delivery.isGift ? 1 : 0;
      const giftNote = isGift ? String(delivery.giftNote || '').trim().slice(0, 240) : '';
      const email = String(delivery.email || '').trim().toLowerCase().slice(0, 160);
      const phone = String(delivery.phone || '').trim().slice(0, 40);
      if(!['metro','nacional'].includes(zone)||!city||city.length>120||!address||address.length>250)
        reject('Selecciona la zona e ingresa la ciudad y la dirección de entrega.');
      const rawAmount=db.prepare('SELECT amount FROM shipping_rates WHERE zone=?').get(zone)?.amount ?? null;
      const items=lines(owner);
      const subtotal=items.reduce((sum,p)=>sum+p.price*p.qty,0);
      const couponRes = delivery.couponCode ? evaluateCoupon(delivery.couponCode, subtotal) : { code: '', discount: 0, error: '' };
      if (delivery.couponCode && couponRes.error) reject(couponRes.error);
      const netSubtotal = Math.max(0, subtotal - couponRes.discount);
      const amount = rawAmount !== null && freeShippingMin > 0 && netSubtotal >= freeShippingMin ? 0 : rawAmount;
      if(!items.length||quote(items,zone,amount,couponRes.code,couponRes.discount)!==expected) reject('La tarifa, el carrito o los precios cambiaron. Revísalos antes de reservar.');
      const {lastInsertRowid:id}=db.prepare('INSERT INTO orders(owner,checkout_key,customer,expires) VALUES(?,?,?,?)').run(owner,key,customer,now+30*60_000);
      db.prepare('INSERT INTO order_delivery(order_id,zone,city,address,amount,is_gift,gift_note,coupon_code,discount,email,phone) VALUES(?,?,?,?,?,?,?,?,?,?,?)').run(id,zone,city,address,amount,isGift,giftNote,couponRes.code,couponRes.discount,email,phone);
      const lowStockAlerts = [];
      for(const item of items){
        if (item.variant > 0) {
          const prod = db.prepare('SELECT published, price FROM products WHERE id=?').get(item.id);
          if (!prod?.published || prod.price === null) reject('Uno de los productos ya no está disponible.');
          const updated = db.prepare('UPDATE product_variants SET stock=stock-? WHERE id=? AND product=? AND stock>=?').run(item.qty, item.variant, item.id, item.qty);
          if (!updated.changes) reject('Ya no quedan suficientes unidades de '+item.name+(item.variant_name?' ('+item.variant_name+')':'')+'. Revisa tu carrito.');
          syncProductStock(item.id);
          const rem = db.prepare('SELECT stock FROM product_variants WHERE id=?').get(item.variant)?.stock ?? 0;
          if (rem <= 2) lowStockAlerts.push({ id: item.id, label: item.name + (item.variant_name ? ' (' + item.variant_name + ')' : ''), rem });
        } else {
          const updated=db.prepare('UPDATE products SET stock=stock-?,version=version+1 WHERE published=1 AND price IS NOT NULL AND stock>=? AND id=?').run(item.qty,item.qty,item.id);
          if(!updated.changes)reject('Ya no quedan suficientes unidades de '+item.name+'. Revisa tu carrito.');
          const rem = db.prepare('SELECT stock FROM products WHERE id=?').get(item.id)?.stock ?? 0;
          if (rem <= 2) lowStockAlerts.push({ id: item.id, label: item.name, rem });
        }
        db.prepare('INSERT INTO order_items(order_id,product,variant,sku,name,variant_name,price,qty) VALUES(?,?,?,?,?,?,?,?)').run(id,item.id,item.variant||0,item.sku,item.name,item.variant_name||'',item.price,item.qty);
      }
      // Upsert into customers CRM directory
      if (email || phone) {
        const existingCust = email
          ? db.prepare('SELECT id FROM customers WHERE LOWER(email)=LOWER(?)').get(email)
          : db.prepare('SELECT id FROM customers WHERE phone=?').get(phone);
        if (existingCust) {
          db.prepare('UPDATE customers SET name=?, email=COALESCE(NULLIF(?,\'\'),email), phone=COALESCE(NULLIF(?,\'\'),phone), city=?, updated_at=? WHERE id=?')
            .run(customer, email, phone, city, now, existingCust.id);
        } else {
          db.prepare('INSERT INTO customers(name,email,phone,city,created_at,updated_at) VALUES(?,?,?,?,?,?)')
            .run(customer, email, phone, city, now, now);
        }
      }
      // Record automatic notifications for admin
      db.prepare('INSERT INTO notifications(kind,title,body,link,is_read,created_at) VALUES(?,?,?,?,0,?)')
        .run('pedido', 'Nuevo pedido #' + Number(id), customer + ' · ' + city + (isGift ? ' · Regalo' : ''), '/pedidos/' + Number(id), now);
      for (const a of lowStockAlerts) {
        db.prepare('INSERT INTO notifications(kind,title,body,link,is_read,created_at) VALUES(?,?,?,?,0,?)')
          .run('stock', a.rem === 0 ? 'Producto agotado' : 'Stock bajo (' + a.rem + ' u.)', a.label, '/admin/productos/' + a.id, now);
      }
      db.prepare('DELETE FROM cart_items WHERE owner=?').run(owner);
      return Number(id);
    });
  }
  return {lines,quote,change,reserve,expire,evaluateCoupon};
}
