const payment = document.querySelector('[data-pago]');
if (payment) {
  const dialog = document.querySelector('dialog.pago');
  const frame = dialog.querySelector('iframe');
  const status = dialog.querySelector('[data-estado-pago]');
  let attempt = Number(payment.dataset.intento);
  let checking = false;
  let timer;
  function openCheckout() {
    if (!dialog.open) dialog.showModal();
    status.textContent = attempt ? 'El intento anterior fue rechazado. Puedes volver a pagar este pedido.' : '';
    frame.src = '/pago-widget#' + new URL(payment.dataset.pago).searchParams.toString();
  }
  async function checkOrder() {
    if (checking) return;
    checking = true;
    clearTimeout(timer);
    try {
      const response = await fetch(location.pathname, {cache:'no-store',headers:{Accept:'application/json'}});
      if (!response.ok) return;
      const order = await response.json();
      if (order.status !== 'Reservado') { location.reload(); return; }
      if (order.attempt > attempt) {
        const html = await fetch(location.pathname,{cache:'no-store'});
        if (!html.ok) return;
        const next = new DOMParser().parseFromString(await html.text(),'text/html').querySelector('[data-pago]');
        if (!next) { location.reload(); return; }
        attempt = Number(next.dataset.intento);
        payment.dataset.pago = next.dataset.pago;
        payment.textContent = next.textContent;
        openCheckout();
      }
    } finally {
      checking = false;
      timer = setTimeout(refresh,3000);
    }
  }
  function refresh() { checkOrder().catch(() => {}); }
  payment.addEventListener('click',openCheckout);
  dialog.addEventListener('close',()=>frame.removeAttribute('src'));
  window.addEventListener('message',event=>{
    if(event.origin===location.origin && event.source===frame.contentWindow && event.data==='consultar-pedido')refresh();
  });
  if(attempt>0)openCheckout();
  window.addEventListener('focus',refresh);
  window.addEventListener('pageshow',refresh);
  timer=setTimeout(refresh,3000);
}
