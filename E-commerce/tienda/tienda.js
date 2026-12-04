(() => {
  // 1. Dropdown menus: only one open at a time, close on outside click or Escape
  const drops = Array.from(document.querySelectorAll('details.nav-drop'));
  for (const drop of drops) {
    drop.addEventListener('toggle', () => {
      if (drop.open) {
        for (const other of drops) {
          if (other !== drop) other.open = false;
        }
      }
    });
  }
  document.addEventListener('click', (event) => {
    for (const drop of drops) {
      if (drop.open && !drop.contains(event.target)) drop.open = false;
    }
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      for (const drop of drops) drop.open = false;
      if (searchBar && !searchBar.hidden) searchBar.hidden = true;
      closeDrawer();
    }
  });

  // 2. Toggle search bar in header
  const searchToggle = document.querySelector('[data-search-toggle]');
  const searchBar = document.querySelector('[data-search-bar]');
  if (searchToggle && searchBar) {
    searchToggle.addEventListener('click', () => {
      const opening = searchBar.hidden;
      searchBar.hidden = !opening;
      searchToggle.setAttribute('aria-expanded', String(opening));
      if (opening) {
        const input = searchBar.querySelector('input[name="q"]');
        if (input) input.focus();
      }
    });
  }

  // 3. Slide-over Cart Drawer & AJAX add-to-cart
  const cop = new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 });
  const drawer = document.querySelector('[data-cart-drawer]');
  const backdrop = document.querySelector('[data-drawer-backdrop]');
  const drawerBody = document.querySelector('[data-drawer-body]');
  const drawerFoot = document.querySelector('[data-drawer-foot]');
  const drawerCount = document.querySelector('[data-drawer-count]');
  const drawerSubtotal = document.querySelector('[data-drawer-subtotal]');
  const drawerShipping = document.querySelector('[data-drawer-shipping]');
  const drawerShippingMsg = document.querySelector('[data-drawer-shipping-msg]');
  const drawerProgress = document.querySelector('[data-drawer-progress]');

  let toastTimer;
  const toast = document.querySelector('[data-cart-toast]');
  function showToast(text) {
    if (!toast) return;
    const msg = toast.querySelector('[data-toast-msg]');
    if (msg) msg.textContent = text;
    toast.hidden = false;
    toast.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => {
      toast.classList.remove('show');
      setTimeout(() => { toast.hidden = true; }, 260);
    }, 3600);
  }

  function updateBadge(count) {
    const link = document.querySelector('[data-cart-link]');
    if (!link) return;
    let badge = link.querySelector('.cart-badge');
    if (count > 0) {
      if (!badge) {
        badge = document.createElement('span');
        badge.className = 'cart-badge';
        link.appendChild(badge);
      }
      badge.textContent = String(count);
      badge.setAttribute('aria-label', count + ' en el carrito');
      badge.classList.remove('pop');
      void badge.offsetWidth;
      badge.classList.add('pop');
    } else if (badge) {
      badge.remove();
    }
  }

  function createSwatchSvg(hex) {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    const c = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
    c.setAttribute('cx', '12');
    c.setAttribute('cy', '12');
    c.setAttribute('r', '10.5');
    c.setAttribute('fill', /^#[0-9A-Fa-f]{6}$/.test(hex) ? hex : '#B4697A');
    svg.appendChild(c);
    return svg;
  }

  function renderDrawer(summary) {
    if (!drawer || !drawerBody) return;
    const items = Array.isArray(summary?.items) ? summary.items : [];
    const count = Number(summary?.count || 0);
    const subtotal = Number(summary?.subtotal || 0);
    const threshold = Number(summary?.freeShippingThreshold || 150000);
    updateBadge(count);
    if (drawerCount) drawerCount.textContent = count > 0 ? '(' + count + ')' : '';
    if (drawerSubtotal) drawerSubtotal.textContent = cop.format(subtotal);

    if (drawerShipping && drawerShippingMsg && drawerProgress) {
      if (count > 0 && threshold > 0) {
        drawerShipping.hidden = false;
        drawerProgress.max = threshold;
        drawerProgress.value = Math.min(subtotal, threshold);
        const remaining = threshold - subtotal;
        if (remaining > 0) {
          drawerShipping.classList.remove('is-unlocked');
          drawerShippingMsg.textContent = 'Te faltan ' + cop.format(remaining) + ' para envío gratis';
        } else {
          drawerShipping.classList.add('is-unlocked');
          drawerShippingMsg.textContent = '¡Desbloqueaste envío gratis en tu pedido!';
        }
      } else {
        drawerShipping.hidden = true;
      }
    }

    drawerBody.textContent = '';
    if (!items.length) {
      if (drawerFoot) drawerFoot.hidden = true;
      const empty = document.createElement('div');
      empty.className = 'drawer-empty';
      const p = document.createElement('p');
      p.textContent = 'Tu bolsa está vacía por ahora.';
      const cta = document.createElement('a');
      cta.className = 'button';
      cta.href = '/catalogo';
      cta.textContent = 'Explorar catálogo';
      empty.append(p, cta);
      drawerBody.appendChild(empty);
      return;
    }

    if (drawerFoot) drawerFoot.hidden = false;
    for (const item of items) {
      const row = document.createElement('article');
      row.className = 'drawer-item';

      const thumbLink = document.createElement('a');
      thumbLink.className = 'drawer-thumb';
      thumbLink.href = '/productos/' + item.id + (item.variant ? '?tono=' + item.variant : '');
      if (item.photo) {
        const img = document.createElement('img');
        img.src = item.photo;
        img.alt = item.name;
        img.loading = 'lazy';
        thumbLink.appendChild(img);
      } else {
        const ph = document.createElement('span');
        ph.textContent = 'Aralía';
        thumbLink.appendChild(ph);
      }

      const info = document.createElement('div');
      info.className = 'drawer-item-info';

      const title = document.createElement('a');
      title.className = 'drawer-item-name';
      title.href = thumbLink.href;
      title.textContent = item.name;
      info.appendChild(title);

      if (item.variantName) {
        const varLine = document.createElement('p');
        varLine.className = 'drawer-item-variant';
        const dot = document.createElement('span');
        dot.className = 'swatch-mini';
        dot.appendChild(createSwatchSvg(item.variantHex));
        varLine.append(dot, document.createTextNode(item.variantName));
        info.appendChild(varLine);
      }

      const price = document.createElement('p');
      price.className = 'drawer-item-price';
      price.textContent = cop.format(item.lineTotal);
      info.appendChild(price);

      const controls = document.createElement('div');
      controls.className = 'drawer-item-controls';

      const stepper = document.createElement('div');
      stepper.className = 'qty-stepper';

      const minus = document.createElement('button');
      minus.type = 'button';
      minus.className = 'stepper-btn';
      minus.textContent = '−';
      minus.setAttribute('aria-label', 'Reducir cantidad');
      minus.dataset.cartQtyId = String(item.id);
      minus.dataset.cartQtyVariant = String(item.variant || 0);
      minus.dataset.cartQtyNext = String(item.qty - 1);

      const qtyVal = document.createElement('span');
      qtyVal.className = 'stepper-val';
      qtyVal.textContent = String(item.qty);

      const plus = document.createElement('button');
      plus.type = 'button';
      plus.className = 'stepper-btn';
      plus.textContent = '+';
      plus.setAttribute('aria-label', 'Aumentar cantidad');
      const maxAllowed = Math.min(3, Number(item.availableStock || 0));
      plus.disabled = item.qty >= maxAllowed;
      plus.dataset.cartQtyId = String(item.id);
      plus.dataset.cartQtyVariant = String(item.variant || 0);
      plus.dataset.cartQtyNext = String(item.qty + 1);

      stepper.append(minus, qtyVal, plus);

      const remove = document.createElement('button');
      remove.type = 'button';
      remove.className = 'drawer-remove';
      remove.textContent = 'Quitar';
      remove.dataset.cartQtyId = String(item.id);
      remove.dataset.cartQtyVariant = String(item.variant || 0);
      remove.dataset.cartQtyNext = '0';

      controls.append(stepper, remove);
      info.appendChild(controls);

      row.append(thumbLink, info);
      drawerBody.appendChild(row);
    }
  }

  function openDrawer(summary) {
    if (!drawer || !backdrop) return;
    if (summary) renderDrawer(summary);
    backdrop.hidden = false;
    drawer.hidden = false;
    drawer.setAttribute('aria-hidden', 'false');
    requestAnimationFrame(() => {
      backdrop.classList.add('is-open');
      drawer.classList.add('is-open');
    });
    document.body.classList.add('drawer-open');
  }

  function closeDrawer() {
    if (!drawer || !backdrop || drawer.hidden) return;
    backdrop.classList.remove('is-open');
    drawer.classList.remove('is-open');
    drawer.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('drawer-open');
    setTimeout(() => {
      if (!drawer.classList.contains('is-open')) {
        drawer.hidden = true;
        backdrop.hidden = true;
      }
    }, 260);
  }

  async function fetchAndOpenDrawer() {
    openDrawer();
    if (drawerBody && !drawerBody.children.length) {
      const loading = document.createElement('p');
      loading.className = 'drawer-loading';
      loading.textContent = 'Cargando tu bolsa…';
      drawerBody.appendChild(loading);
    }
    try {
      const res = await fetch('/carrito/resumen', { headers: { Accept: 'application/json' } });
      if (res.ok) renderDrawer(await res.json());
    } catch {
      window.location.href = '/carrito';
    }
  }

  const cartLink = document.querySelector('[data-cart-link]');
  if (cartLink && drawer && window.location.pathname !== '/carrito') {
    cartLink.addEventListener('click', (event) => {
      event.preventDefault();
      fetchAndOpenDrawer();
    });
  }

  if (backdrop) backdrop.addEventListener('click', closeDrawer);
  document.addEventListener('click', async (event) => {
    if (event.target.closest('[data-drawer-close]')) {
      closeDrawer();
      return;
    }
    if (event.target.closest('[data-open-drawer]')) {
      fetchAndOpenDrawer();
      return;
    }
    const qtyBtn = event.target.closest('[data-cart-qty-id]');
    if (qtyBtn) {
      qtyBtn.disabled = true;
      try {
        const body = new URLSearchParams({
          id: qtyBtn.dataset.cartQtyId || '',
          variant: qtyBtn.dataset.cartQtyVariant || '0',
          qty: qtyBtn.dataset.cartQtyNext || '0'
        });
        const res = await fetch('/carrito/cantidad', {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
          body
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) showToast(data.error || 'No se pudo actualizar la cantidad.');
        else renderDrawer(data);
      } catch {
        window.location.href = '/carrito';
      }
    }
  });

  document.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.matches('[data-ajax-add]')) return;
    event.preventDefault();
    const btn = form.querySelector('button');
    const original = btn ? btn.textContent : '';
    if (btn) { btn.disabled = true; btn.textContent = 'Agregando…'; }
    try {
      const body = new URLSearchParams(new FormData(form));
      const res = await fetch(form.action, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded',
          'Accept': 'application/json'
        },
        body
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) {
        showToast(data.error || 'No se pudo agregar este producto.');
      } else {
        openDrawer(data);
      }
    } catch {
      form.submit();
      return;
    } finally {
      if (btn) { btn.disabled = false; btn.textContent = original; }
    }
  });

  // 4. Interactive shade / variant swatches (product cards & product detail)
  function swapProductImage(container, photoUrl, variantName) {
    if (!container || !photoUrl) return;
    const img = container.querySelector('[data-product-img]');
    if (!img) return;
    const baseAlt = img.dataset.productBaseAlt || img.alt;
    img.alt = variantName ? baseAlt + ' · ' + variantName : baseAlt;
    if (img.getAttribute('src') === photoUrl) return;
    img.classList.add('is-swapping');
    const done = () => img.classList.remove('is-swapping');
    img.addEventListener('load', done, { once: true });
    img.addEventListener('error', done, { once: true });
    img.setAttribute('src', photoUrl);
    if (img.complete) done();
  }

  document.addEventListener('click', (event) => {
    const btn = event.target.closest('[data-swatch-id]');
    if (!btn) return;
    const vid = btn.dataset.swatchId || '';
    const vname = btn.dataset.swatchName || '';
    const stock = Number(btn.dataset.swatchStock || 0);
    const photo = btn.dataset.swatchPhoto || '';

    // Product detail picker
    const picker = btn.closest('[data-variant-picker]');
    if (picker) {
      for (const s of picker.querySelectorAll('[data-swatch-id]')) {
        const active = s === btn;
        s.classList.toggle('is-active', active);
        s.setAttribute('aria-checked', String(active));
      }
      const label = picker.querySelector('[data-variant-label]');
      if (label) label.textContent = vname;
      const detail = picker.closest('.product-detail');
      swapProductImage(detail, photo, vname);
      const info = picker.closest('.product-info');
      const pill = info?.querySelector('[data-stock-pill]');
      if (pill) {
        pill.textContent = stock > 0 ? 'Disponible (' + stock + ' u.)' : 'Agotado en este tono';
        pill.className = 'status-pill ' + (stock > 0 ? 'paid' : 'warn');
      }
      const form = info?.querySelector('[data-detail-form]');
      if (form) {
        const input = form.querySelector('input[name="variant"]');
        if (input) input.value = vid;
        form.dataset.variantName = vname;
        const submit = form.querySelector('button');
        if (submit) {
          submit.disabled = stock <= 0;
          submit.textContent = stock > 0 ? 'Agregar al carrito' : 'Agotado en este tono';
        }
      }
      return;
    }

    // Product card swatches
    const card = btn.closest('[data-product-card]');
    if (card) {
      for (const s of card.querySelectorAll('[data-swatch-id]')) {
        const active = s === btn;
        s.classList.toggle('is-active', active);
        s.setAttribute('aria-pressed', String(active));
      }
      const label = card.querySelector('[data-card-variant-label]');
      if (label) label.textContent = vname;
      swapProductImage(card, photo, vname);
      const form = card.querySelector('form[data-ajax-add]');
      if (form) {
        const input = form.querySelector('input[name="variant"]');
        if (input) input.value = vid;
        form.dataset.variantName = vname;
        const submit = form.querySelector('button');
        if (submit) {
          submit.disabled = stock <= 0;
          submit.textContent = stock > 0 ? 'Agregar' : 'Tono agotado';
        }
      }
    }
  });

  // 5. Gift option toggle in checkout
  const giftToggle = document.querySelector('[data-gift-toggle]');
  const giftWrap = document.querySelector('[data-gift-note-wrap]');
  if (giftToggle && giftWrap) {
    const syncGift = () => { giftWrap.hidden = !giftToggle.checked; };
    giftToggle.addEventListener('change', syncGift);
    syncGift();
  }

  // 6. Subtle scroll-reveal entrance (respects reduced motion)
  const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const items = Array.from(document.querySelectorAll('.card, .trust-item'));
  if (!reduced && 'IntersectionObserver' in window && items.length) {
    const io = new IntersectionObserver((entries) => {
      for (const entry of entries) {
        if (entry.isIntersecting) {
          entry.target.classList.add('is-visible');
          io.unobserve(entry.target);
        }
      }
    }, { threshold: 0.08 });
    for (const el of items) {
      el.classList.add('reveal');
      io.observe(el);
    }
  }
})();
