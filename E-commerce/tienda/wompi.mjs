import { createHash } from 'node:crypto';

export function sandboxCheckout(order, subtotal, shipping, config = process.env, now = Date.now()) {
  const key = config.WOMPI_PUBLIC_KEY;
  const secret = config.WOMPI_INTEGRITY_SECRET;
  const isTest = key?.startsWith('pub_test_') && secret?.startsWith('test_integrity_');
  const isProd = key?.startsWith('pub_prod_') && secret?.startsWith('prod_integrity_');
  if (!isTest && !isProd) return null;
  if (order.status !== 'Reservado' || order.expires <= now || shipping == null) return null;

  const cents = (subtotal + shipping) * 100;
  if (!Number.isSafeInteger(cents) || cents <= 0) return null;
  const reference = 'AR-' + order.id + '-' + order.checkout_key + (order.attempt ? '-'+order.attempt : '');
  const expiration = new Date(order.expires).toISOString();
  const signature = createHash('sha256').update(reference + cents + 'COP' + expiration + secret).digest('hex');
  const params = new URLSearchParams({
    'public-key': key, reference, currency: 'COP', 'amount-in-cents': String(cents),
    'expiration-time': expiration, 'signature:integrity': signature
  });
  return 'https://checkout.wompi.co/p/?' + params;
}
