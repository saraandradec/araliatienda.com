import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { sandboxCheckout } from './wompi.mjs';

test('checkout de prueba firma el total y el vencimiento de la reserva', () => {
  const order = {id:1, checkout_key:'123', expires:1800000, status:'Reservado'};
  const config = {WOMPI_PUBLIC_KEY:'pub_test_demo', WOMPI_INTEGRITY_SECRET:'test_integrity_demo'};
  const url = new URL(sandboxCheckout(order, 10000, 9000, config, 0));
  assert.equal(url.searchParams.get('amount-in-cents'), '1900000');
  const expected = createHash('sha256').update('AR-1-1231900000COP1970-01-01T00:30:00.000Ztest_integrity_demo').digest('hex');
  assert.equal(url.searchParams.get('signature:integrity'), expected);
  assert.ok(!url.href.includes(config.WOMPI_INTEGRITY_SECRET));
  assert.equal(sandboxCheckout(order,10000,null,config,0),null);
  assert.equal(sandboxCheckout(order,10000,0,config,order.expires),null);
  assert.equal(sandboxCheckout(order,10000,0,{},0),null);
});

test('checkout de producción firma con llaves prod_ y rechaza llaves mezcladas', () => {
  const order = {id:2, checkout_key:'abc', expires:1800000, status:'Reservado'};
  const prod = {WOMPI_PUBLIC_KEY:'pub_prod_live', WOMPI_INTEGRITY_SECRET:'prod_integrity_live'};
  const url = new URL(sandboxCheckout(order, 50000, 10000, prod, 0));
  assert.equal(url.searchParams.get('public-key'), 'pub_prod_live');
  assert.equal(url.searchParams.get('amount-in-cents'), '6000000');
  assert.equal(sandboxCheckout(order, 50000, 10000, {WOMPI_PUBLIC_KEY:'pub_prod_live', WOMPI_INTEGRITY_SECRET:'test_integrity_demo'}, 0), null);
});
