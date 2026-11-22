# Runbook — Doble cobro (alerta `duplicate_charge`; T064, PCI 6.4, spec FR-058)

**Qué significa**: Wompi aprobó DOS cobros distintos (dos transacciones, normalmente de intentos distintos) para el mismo pedido. El pedido se paga una sola vez; el cobro de más hay que devolverlo. El código **nunca** reembolsa ni anula en Wompi: lo hace Sara en el panel de Wompi.

**Dónde se ve**: alerta crítica `duplicate_charge` (una vez por transacción), nota «Posible doble cobro…» en el pedido y la meta `_ara_double_charges` (lista de transacciones de más).

## Pasos (hoy mismo; el dinero de la clienta está retenido dos veces)

1. Abrir el pedido en WordPress y leer la nota: da el id de la transacción de más. El id de la transacción que SÍ pagó el pedido está en «ID de transacción».
2. Entrar al panel de Wompi y buscar las dos transacciones (por referencia `<pedido>-<n>`). Confirmar en Wompi que las dos están **Aprobadas**, con el mismo monto. Si la de más figura Declinada o Anulada, no hay cobro de más: pasar al paso 5.
3. Decidir cuál queda: normalmente la que ya pagó el pedido. Devolver la OTRA desde el panel de Wompi (anulación/reembolso). No devolver la del pedido. Si la devuelves por anulación, el sistema recibe el aviso de Wompi (VOIDED), marca ese cobro como **resuelto** solo y **no** cambia el estado del pedido (sigue pagado). Si por error anulas la que SÍ pagó el pedido y la otra sigue aprobada (verificada contra Wompi), el pedido sigue pagado: la otra pasa a ser su pago (el «ID de transacción» del pedido cambia), recibes la alerta `payment_voided` («la original y queda otra aprobada») y solo debes comprobar en Wompi que la nueva sigue Aprobada; si no hay ninguna otra aprobada, el pedido pasa a reembolsado como siempre. Si el pedido llegara a quedar «reembolsado» sin que hayas anulado la transacción que lo pagó, abrir un incidente.
4. Avisar a la clienta por el canal que usó (correo o WhatsApp): que se detectó un cobro duplicado, que ya se está devolviendo y en cuántos días hábiles se ve (los tiempos dependen del banco). No pedirle datos de tarjeta.
5. Dejar constancia en el pedido (solo si no se marcó sola, p. ej. un reembolso que no genera aviso). Entrar por SSH a Hostinger, ir a la carpeta de WordPress y ejecutar (cambia `123` por el número del pedido y `TX-EXTRA` por el id de la transacción de más; el texto no puede llevar comillas): `wp eval 'var_dump( Aralia\Orders\DoubleCharge::resolve( 123, "TX-EXTRA", "Reembolsado en Wompi" ) );'` — debe imprimir `bool(true)`; si imprime `bool(false)`, ese cobro no existe o ya estaba resuelto. Si no hay cobro de más (figura Declinada o Anulada), no hace falta nada. Queda una nota y el cobro pasa a «resuelto» (hasta que exista la pantalla de administración, Fase 3).
6. **Pago tardío retenido (alerta `late_after_reorder`)**: llegó un pago aprobado a un pedido cancelado al que la clienta YA había vuelto con «Volver a mi carrito». El sistema NO revive ese pedido: lo deja cancelado, sin tocar el stock ni mandar correos, y retiene el pago (la clienta ve «estamos revisando tu pago», no «reserva vencida»). **La clienta pagó y no ha recibido nada: decídelo hoy y escríbele (paso 4).**
   - `wp aralia late-hold list` muestra los pedidos y las transacciones retenidas (un pedido puede tener varias: la segunda queda además como cobro de más y dispara `duplicate_charge`).
   - Mira en WordPress si la clienta hizo otro pedido.
   - **Si NO lo hizo, o el otro no está pagado**: el pago vale para este pedido. **Primero cancela o elimina el otro pedido pendiente** (si ella lo paga después serían dos pedidos pagados) y luego `wp aralia late-hold release 123`. El comando vuelve a consultar a Wompi: solo libera si la transacción sigue APROBADA con el monto del pedido; pasa a `processing` (o `ara-nostock` si ya no hay stock). Si Wompi no responde (`unverified`), reintenta; si ninguna sigue aprobada (`not_approved`), usa `dismiss`.
   - **Si el otro pedido ya está pagado** (o ella lo prefiere): el pago sobra → devuélvelo en el panel de Wompi y deja constancia con `wp aralia late-hold dismiss 123 --reason="ya compro en el pedido 456"` (el motivo es obligatorio; queda en `_ara_refund_log` y esa transacción no se vuelve a retener aunque Wompi la reenvíe).
   - Tras un `release`, **no despaches en los minutos siguientes**: si anulaste el pago en Wompi justo antes y su aviso (VOIDED) aún no llegó, el pedido pasa a `processing` y el aviso lo dejará `refunded` al llegar.
   - `dismiss` deja el reembolso como **pendiente** en `_ara_refund_log` (`pendiente: true`) hasta que Wompi avise de la anulación; ahí pasa a confirmado y se anota en el pedido. Si pasan días y sigue pendiente, revisa en Wompi si de verdad lo devolviste.
   - Un pago tardío de más de 24 h que solo aparece en la conciliación (sin evento) NO se retiene: solo alerta `late_payment`; resuélvelo a mano con la misma lógica.
   - **Nunca hagas `release` después de devolver o anular el pago en Wompi.** Si lo anulas antes de decidir, el sistema recibe el aviso (VOIDED) y saca el pago de la retención solo (alerta `payment_voided`); si no llega, `release` lo detecta y se niega.
   - Un pedido cancelado que luego se reembolsa o se revierte ya no admite `dismiss`/`release`: el pago queda bloqueado y alertado (`blocked_transition`); devolver el cobro en Wompi.
7. Una alerta «(sin registrar)» significa que no se pudo guardar la nota en el pedido (candado ocupado): el paso 1 no tendrá nota; usar el id de la alerta y el panel de Wompi.

## Causas probables (para evitar que se repita)

- La clienta abrió el pago en dos pestañas o repitió el pago mientras el primero estaba «en proceso» (PSE, Nequi). `order-pay` bloquea un segundo intento si el anterior está pendiente o aprobado; revisar si ese bloqueo falló.
- El pago aprobado llegó tarde (evento perdido) y la clienta ya había reintentado: revisar la conciliación (T063) y las alertas `deferred_unresolved`.
- Si pasa más de una vez, abrir un incidente: guardar los ids de transacción, las horas y capturas del panel.

## Qué NO hacer

- No cambiar el estado del pedido a mano para «arreglarlo»: el pedido ya está pagado.
- No compartir ids de transacción ni datos de la clienta por canales no seguros.
