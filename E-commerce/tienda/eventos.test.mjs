import test from 'node:test';
import assert from 'node:assert/strict';
import {DatabaseSync} from 'node:sqlite';
import {createHash} from 'node:crypto';
import {paymentEvent} from './eventos.mjs';
import {orders} from './pedidos.mjs';

for(const late of [true,false]) test('Confirmación aprobada y duplicada, vencido='+late,async()=>{
  const db=new DatabaseSync(':memory:');
  const key='a'.repeat(32);
  db.exec("CREATE TABLE products(id INTEGER PRIMARY KEY,stock INTEGER,version INTEGER); INSERT INTO products VALUES(1,0,1)");
  orders(db);
  db.prepare("INSERT INTO orders VALUES(1,'a',?,'Ana','Reservado',?)").run(key,Date.now()+(late?-60000:60000));
  db.exec("INSERT INTO order_items(order_id,product,sku,name,price,qty) VALUES(1,1,'A','A',10000,1); INSERT INTO order_delivery(order_id,zone,city,address,amount) VALUES(1,'metro','Medellín','Calle',2000)");
  const secret='test_events_demo';
  const event={event:'transaction.updated',environment:'test',timestamp:123,data:{transaction:{id:'demo'}},signature:{properties:['transaction.id'],checksum:createHash('sha256').update('demo123'+secret).digest('hex')}};
  const tx={id:'demo',status:'APPROVED',reference:'AR-1-'+key,currency:'COP',amount_in_cents:1200000};
  const lookup=async()=>({ok:true,json:async()=>({data:tx})});
  await assert.rejects(paymentEvent(db,event,secret+'x',lookup),/Firma/);
  for(let i=0;i<2;i++) await paymentEvent(db,event,secret,lookup);
  assert.equal(db.prepare('SELECT stock FROM products').get().stock,late?1:0);
  assert.equal(db.prepare('SELECT status FROM orders').get().status,late?'Pago tardío por revisar':'Pagado');
  db.close();
});

test('un rechazo duplicado habilita un solo reintento para la misma reserva', async()=>{
  const db=new DatabaseSync(':memory:');
  orders(db);
  const key='b'.repeat(32), secret='test_events_demo';
  db.prepare("INSERT INTO orders VALUES(1,'cliente',?,'Ana','Reservado',?)").run(key,Date.now()+60000);
  db.exec("CREATE TABLE products(id INTEGER PRIMARY KEY); INSERT INTO products VALUES(1); INSERT INTO order_items(order_id,product,sku,name,price,qty) VALUES(1,1,'A','Anillo',10000,1); INSERT INTO order_delivery(order_id,zone,city,address,amount) VALUES(1,'metro','Medellín','Calle',0)");
  async function notify(id,status,reference){
    const event={event:'transaction.updated',environment:'test',timestamp:123,data:{transaction:{id}},signature:{properties:['transaction.id'],checksum:createHash('sha256').update(id+'123'+secret).digest('hex')}};
    const tx={id,status,reference,currency:'COP',amount_in_cents:1000000};
    await paymentEvent(db,event,secret,async()=>({ok:true,json:async()=>({data:tx})}));
  }
  const ref='AR-1-'+key;
  await notify('primero','ERROR',ref);
  await notify('primero','ERROR',ref);
  assert.equal(db.prepare('SELECT COUNT(*) AS n FROM failed_payment_attempts').get().n,1);
  await notify('segundo','APPROVED',ref+'-1');
  assert.equal(db.prepare('SELECT status FROM orders').get().status,'Pagado');
  await notify('segundo','APPROVED',ref+'-1');
  assert.equal(db.prepare('SELECT COUNT(*) AS n FROM approved_payments WHERE order_id=1 AND primary_payment=0').get().n,0);
  await notify('tercero','APPROVED',ref+'-1');
  assert.equal(db.prepare('SELECT COUNT(*) AS n FROM approved_payments WHERE order_id=1 AND primary_payment=0').get().n,1);
  db.close();
});
