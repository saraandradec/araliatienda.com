const params = new URLSearchParams(location.hash.slice(1));
const message = document.querySelector('[role=status]');
try {
  const widget = new WidgetCheckout({
    currency: 'COP',
    amountInCents: Number(params.get('amount-in-cents')),
    reference: params.get('reference'),
    publicKey: params.get('public-key'),
    signature: {integrity: params.get('signature:integrity')},
    expirationTime: params.get('expiration-time')
  });
  widget.open(() => {
    message.textContent = 'Puedes cerrar el formulario para consultar el pedido.';
    parent.postMessage('consultar-pedido', location.origin);
  });
  message.textContent = '';
} catch {
  message.textContent = 'Wompi no pudo cargar. Cierra el formulario y pulsa el botón de pago para intentarlo de nuevo.';
}
