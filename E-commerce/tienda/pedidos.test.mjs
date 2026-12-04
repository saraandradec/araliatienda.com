import test from 'node:test';
import assert from 'node:assert/strict';
import {DatabaseSync} from 'node:sqlite';
import {orders} from './pedidos.mjs';

test('dos carritos compiten por la última unidad, con reintento y vencimiento', () => {
  const db = new DatabaseSync(':memory:');
  db.exec("CREATE TABLE products(id INTEGER PRIMARY KEY, name TEXT, sku TEXT, price INTEGER, published INTEGER, stock INTEGER, version INTEGER); INSERT INTO products VALUES(1,'Anillo','A',12000,1,1,1)");
  const shop = orders(db);
  for (const owner of ['ana','luz']) shop.change(owner,1,1,true);
  const delivery={zone:'metro',city:'Medellín',address:'Calle de prueba 12'};
  const quote = shop.quote(shop.lines('ana'),'metro',null);
  const reserve = owner => shop.reserve(owner,'a'.repeat(32),quote,owner,delivery,0);
  db.exec("INSERT INTO shipping_rates VALUES('metro',8000)");
  assert.throws(()=>reserve('ana'), /tarifa/);
  db.exec("UPDATE shipping_rates SET amount=NULL");
  assert.equal(reserve('ana'),reserve('ana'));
  const saved=db.prepare('SELECT * FROM order_delivery').get();
  assert.equal(saved.amount,null);
  assert.equal(saved.address,delivery.address);
  assert.throws(()=>reserve('luz'), /suficientes unidades/);
  assert.equal(shop.lines('luz').length,1);
  assert.equal(db.prepare('SELECT count(*) AS n FROM orders').get().n,1);
  db.exec('UPDATE products SET price=14000');
  shop.expire(1800000);
  shop.expire(1800001);
  assert.equal(db.prepare('SELECT stock FROM products').get().stock,1);
  assert.equal(db.prepare('SELECT price FROM order_items').get().price,12000);
  assert.throws(()=>reserve('luz'), /precios cambiaron/);
  db.close();
});

test('tonos/variantes: valida selección, descuenta stock por tono y restaura al vencer', () => {
  const db = new DatabaseSync(':memory:');
  db.exec("CREATE TABLE products(id INTEGER PRIMARY KEY, name TEXT, sku TEXT, price INTEGER, published INTEGER, stock INTEGER, version INTEGER); INSERT INTO products VALUES(1,'Labial Velvet','LAB-1',42000,1,3,1)");
  const shop = orders(db);
  db.exec("INSERT INTO product_variants(id,product,name,hex,stock,position) VALUES(10,1,'Rosa Velvet','#C26B7A',1,1),(11,1,'Nude Canela','#B77C68',2,2)");
  assert.throws(() => shop.change('sara', 1, 1, true, 0), /Elige un tono/);
  shop.change('sara', 1, 1, true, 10);
  shop.change('sara', 1, 2, true, 11);
  const cart = shop.lines('sara');
  assert.equal(cart.length, 2);
  assert.equal(cart[0].variant_name, 'Rosa Velvet');
  assert.equal(cart[1].variant_name, 'Nude Canela');
  db.exec("INSERT INTO shipping_rates VALUES('metro',10000)");
  const quote = shop.quote(cart, 'metro', 10000);
  const orderId = shop.reserve('sara', 'b'.repeat(32), quote, 'Sara', {zone:'metro',city:'Medellín',address:'Cra 43A #1-50'}, 0);
  assert.equal(orderId, 1);
  assert.equal(db.prepare('SELECT stock FROM product_variants WHERE id=10').get().stock, 0);
  assert.equal(db.prepare('SELECT stock FROM product_variants WHERE id=11').get().stock, 0);
  assert.equal(db.prepare('SELECT stock FROM products WHERE id=1').get().stock, 0);
  const orderItems = db.prepare('SELECT variant_name, qty FROM order_items WHERE order_id=? ORDER BY variant').all(orderId);
  assert.deepEqual(orderItems.map(r => [r.variant_name, r.qty]), [['Rosa Velvet', 1], ['Nude Canela', 2]]);
  shop.expire(1800000);
  assert.equal(db.prepare('SELECT stock FROM product_variants WHERE id=10').get().stock, 1);
  assert.equal(db.prepare('SELECT stock FROM product_variants WHERE id=11').get().stock, 2);
  assert.equal(db.prepare('SELECT stock FROM products WHERE id=1').get().stock, 3);
  db.close();
});

test('envío gratis automático por umbral y opción de regalo', () => {
  const db = new DatabaseSync(':memory:');
  db.exec("CREATE TABLE products(id INTEGER PRIMARY KEY, name TEXT, sku TEXT, price INTEGER, published INTEGER, stock INTEGER, version INTEGER); INSERT INTO products VALUES(1,'Set Regalo','SET-1',160000,1,5,1)");
  const shop = orders(db);
  db.exec("INSERT INTO shipping_rates VALUES('nacional',18000)");
  shop.change('sara', 1, 1, true, 0);
  const cart = shop.lines('sara');
  const quote = shop.quote(cart, 'nacional', 0);
  const orderId = shop.reserve('sara', 'c'.repeat(32), quote, 'Sara', {
    zone: 'nacional', city: 'Bogotá', address: 'Cra 7 #71-21', isGift: true, giftNote: 'Feliz cumpleaños'
  }, 0, 150000);
  const delivery = db.prepare('SELECT amount, is_gift, gift_note FROM order_delivery WHERE order_id=?').get(orderId);
  assert.equal(delivery.amount, 0);
  assert.equal(delivery.is_gift, 1);
  assert.equal(delivery.gift_note, 'Feliz cumpleaños');
  db.close();
});

test('cupones de descuento: aplica porcentaje, valida mínimo y registra en pedido', () => {
  const db = new DatabaseSync(':memory:');
  db.exec("CREATE TABLE products(id INTEGER PRIMARY KEY, name TEXT, sku TEXT, price INTEGER, published INTEGER, stock INTEGER, version INTEGER); INSERT INTO products VALUES(1,'Base Silk','BAS-1',100000,1,5,1)");
  const shop = orders(db);
  db.exec("INSERT INTO shipping_rates VALUES('metro',10000)");
  db.exec("INSERT INTO coupons(code,kind,value,min_subtotal,active,expires_at) VALUES('ARALIA15','percent',15,80000,1,'')");
  shop.change('sara', 1, 1, true, 0);
  const cart = shop.lines('sara');
  const res = shop.evaluateCoupon('aralia15', 100000);
  assert.equal(res.code, 'ARALIA15');
  assert.equal(res.discount, 15000);
  const low = shop.evaluateCoupon('ARALIA15', 50000);
  assert.match(low.error, /Compra mínima/);
  const quote = shop.quote(cart, 'metro', 10000, res.code, res.discount);
  const orderId = shop.reserve('sara', 'd'.repeat(32), quote, 'Sara', {
    zone: 'metro', city: 'Medellín', address: 'Cra 43A', couponCode: 'ARALIA15'
  }, 0, 150000);
  const delivery = db.prepare('SELECT coupon_code, discount, amount FROM order_delivery WHERE order_id=?').get(orderId);
  assert.equal(delivery.coupon_code, 'ARALIA15');
  assert.equal(delivery.discount, 15000);
  assert.equal(delivery.amount, 10000);
  db.close();
});
