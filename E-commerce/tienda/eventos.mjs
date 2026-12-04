import {createHash, timingSafeEqual} from 'node:crypto';

function reject(status, message) {
  throw Object.assign(new Error(message), {status});
}

export async function paymentEvent(db, event, secret, lookup = fetch) {
  const isProd = secret?.startsWith('prod_events_');
  const isTest = secret?.startsWith('test_events_');
  if (!isProd && !isTest) reject(503,'Falta configurar el secreto de eventos.');
  const expectedEnv = isProd ? 'prod' : 'test';
  const signature = event?.signature;
  const props = signature?.properties;
  if (event.environment !== expectedEnv || !Array.isArray(props) ||
      !Number.isSafeInteger(event.timestamp) || !/^[a-f0-9]{64}$/i.test(signature?.checksum || ''))
    reject(403,'Evento inválido.');
  const values = props.map(path => {
    if (typeof path !== 'string') reject(403,'Propiedad inválida.');
    const value = path.split('.').reduce((obj,key)=>obj && Object.hasOwn(obj,key) ? obj[key] : undefined,event.data);
    if (!['number','string','boolean'].includes(typeof value)) reject(403,'Propiedad inválida.');
    return value;
  });
  const hash = createHash('sha256').update(values.join('')+event.timestamp+secret).digest();
  if (!timingSafeEqual(hash,Buffer.from(signature.checksum,'hex'))) reject(403,'Firma inválida.');
  if (event.event !== 'transaction.updated') return;
  const id = event.data?.transaction?.id;
  if (!props.includes('transaction.id') || typeof id !== 'string' || !/^[\w-]{1,120}$/.test(id)) reject(403,'Transacción inválida.');
  // La referencia y moneda pueden quedar fuera de la firma del evento.
  return reconcileSandboxTransaction(db,id,lookup,isProd);
}

export async function reconcileSandboxTransaction(db,id,lookup=fetch,isProd=false) {
  if (typeof id !== 'string' || !/^[\w-]{1,120}$/.test(id)) reject(400,'ID de transacción inválido.');
  const apiBase = isProd ? 'https://production.wompi.co/v1/transactions/' : 'https://sandbox.wompi.co/v1/transactions/';
  const response = await lookup(apiBase+id,{signal:AbortSignal.timeout(8000)});
  if (!response.ok) reject(503,'Consulta de Wompi pendiente.');
  const tx = (await response.json()).data;
  if (tx?.id !== id) reject(409,'Transacción inconsistente.');
  if (!['APPROVED','DECLINED','VOIDED','ERROR'].includes(tx.status)) return;
  const match = /^AR-([1-9]\d*)-([a-f0-9]{32})(?:-([1-9]\d*))?$/.exec(tx.reference);
  if (!match) return;
  db.exec('BEGIN IMMEDIATE');
  try {
    const order=db.prepare(`SELECT o.status,o.expires,(SELECT COUNT(*) FROM failed_payment_attempts WHERE order_id=o.id) AS attempt,(d.amount+MAX(0,SUM(i.qty*i.price)-COALESCE(d.discount,0)))*100 AS cents FROM orders o
      JOIN order_delivery d ON d.order_id=o.id JOIN order_items i ON i.order_id=o.id
      WHERE o.id=? AND o.checkout_key=? GROUP BY o.id`).get(match[1],match[2]);
    if (order && (tx.currency!=='COP'||order.cents===null||tx.amount_in_cents!==order.cents)) reject(409,'El total del pago difiere del pedido.');
    const attempt=Number(match[3] || 0);
    if (order && attempt===order.attempt && tx.status!=='APPROVED' && order.status==='Reservado' && order.expires>Date.now()) {
      db.prepare('INSERT INTO failed_payment_attempts(order_id,attempt,transaction_id) VALUES(?,?,?)').run(match[1],attempt,id);
    }
    if (order && attempt<=order.attempt && tx.status==='APPROVED' && ['Reservado','Vencido'].includes(order.status)) {
      const late=order.status==='Vencido'||order.expires<=Date.now();
      if (order.status==='Reservado' && late) {
        db.prepare(`UPDATE products SET stock=stock+(SELECT qty FROM order_items WHERE product=products.id AND order_id=?),version=version+1
          WHERE id IN (SELECT product FROM order_items WHERE order_id=?)`).run(match[1],match[1]);
      }
      const status=late?'Pago tardío por revisar':'Pagado';
      db.prepare('UPDATE orders SET status=? WHERE id=?').run(status,match[1]);
      db.prepare('INSERT OR IGNORE INTO approved_payments(order_id,transaction_id,recorded_at,primary_payment) VALUES(?,?,?,1)').run(match[1],id,Date.now());
      db.prepare('INSERT INTO notifications(kind,title,body,link,is_read,created_at) VALUES(?,?,?,?,0,?)')
        .run(late ? 'alerta' : 'pago', late ? 'Pago tardío en pedido #' + match[1] : 'Pago aprobado · Pedido #' + match[1], 'Transacción Wompi ' + id, '/pedidos/' + match[1], Date.now());
    } else if (order && tx.status==='APPROVED' && ['Pagado','Pago tardío por revisar'].includes(order.status)) {
      const known=db.prepare('SELECT 1 FROM approved_payments WHERE transaction_id=?').get(id);
      if (!known) {
        db.prepare('INSERT OR IGNORE INTO approved_payments(order_id,transaction_id,recorded_at,primary_payment) VALUES(?,?,?,0)').run(match[1],id,Date.now());
        db.prepare('INSERT INTO notifications(kind,title,body,link,is_read,created_at) VALUES(?,?,?,?,0,?)')
          .run('alerta', 'Posible cobro doble · Pedido #' + match[1], 'Segunda transacción aprobada: ' + id, '/pedidos/' + match[1], Date.now());
      }
    }
    db.exec('COMMIT');
  } catch(err){db.exec('ROLLBACK');throw err;}
}
