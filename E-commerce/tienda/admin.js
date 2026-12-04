(() => {
  // 1. Upload helper (sends raw image binary to /admin/subir-imagen)
  async function uploadImageFile(file) {
    const res = await fetch('/admin/subir-imagen', {
      method: 'POST',
      headers: {
        'Content-Type': file.type || 'application/octet-stream',
        'Accept': 'application/json'
      },
      body: file
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.url) {
      throw new Error(data.error || 'No se pudo subir la imagen.');
    }
    return data.url;
  }

  // 2. Bind reusable image picker fields (Product main photo & Banners)
  for (const field of document.querySelectorAll('[data-image-field]')) {
    const fileInput = field.querySelector('[data-image-file]');
    const urlInput = field.querySelector('[data-image-url]');
    const preview = field.querySelector('[data-image-preview]');
    const empty = field.querySelector('[data-image-empty]');
    const clearBtn = field.querySelector('[data-image-clear]');
    const status = field.querySelector('[data-image-status]');

    function syncPreview(url) {
      const clean = (url || '').trim();
      if (preview) {
        if (clean) {
          preview.src = clean;
          preview.hidden = false;
        } else {
          preview.removeAttribute('src');
          preview.hidden = true;
        }
      }
      if (empty) empty.hidden = Boolean(clean);
      if (clearBtn) clearBtn.hidden = !clean;
    }

    if (urlInput) {
      urlInput.addEventListener('input', () => syncPreview(urlInput.value));
    }
    if (clearBtn) {
      clearBtn.addEventListener('click', () => {
        if (urlInput) urlInput.value = '';
        syncPreview('');
        if (status) status.textContent = 'Imagen eliminada.';
      });
    }
    if (fileInput) {
      fileInput.addEventListener('change', async () => {
        const file = fileInput.files?.[0];
        if (!file) return;
        if (status) status.textContent = 'Subiendo imagen…';
        try {
          const url = await uploadImageFile(file);
          if (urlInput) urlInput.value = url;
          syncPreview(url);
          if (status) status.textContent = 'Imagen cargada correctamente.';
        } catch (err) {
          if (status) status.textContent = err.message;
        } finally {
          fileInput.value = '';
        }
      });
    }
  }

  // 3. Visual Variants / Shades Builder inside Product Editor
  const builder = document.querySelector('[data-variants-builder]');
  const form = document.querySelector('[data-product-form]');
  if (builder && form) {
    const list = builder.querySelector('[data-variants-list]');
    const addBtn = builder.querySelector('[data-add-variant]');
    const seedEl = form.querySelector('[data-variants-seed]');
    const hiddenInput = form.querySelector('[data-variants-input]');
    let initial = [];
    try {
      initial = JSON.parse(seedEl?.textContent || '[]');
    } catch {
      initial = [];
    }

    function addVariantRow(v = {}) {
      const row = document.createElement('div');
      row.className = 'variant-row';
      row.dataset.variantRow = '1';

      const colorWrap = document.createElement('label');
      colorWrap.className = 'v-col-color';
      const colorSpan = document.createElement('span');
      colorSpan.textContent = 'Color';
      const colorInput = document.createElement('input');
      colorInput.type = 'color';
      colorInput.value = /^#[0-9a-fA-F]{6}$/.test(v.hex || '') ? v.hex : '#C26B7A';
      colorInput.dataset.vHex = '1';
      colorWrap.append(colorSpan, colorInput);

      const nameWrap = document.createElement('label');
      nameWrap.className = 'v-col-name';
      const nameSpan = document.createElement('span');
      nameSpan.textContent = 'Nombre del tono';
      const nameInput = document.createElement('input');
      nameInput.type = 'text';
      nameInput.required = true;
      nameInput.maxLength = 60;
      nameInput.placeholder = 'Ej. Rosa Velvet';
      nameInput.value = v.name || '';
      nameInput.dataset.vName = '1';
      nameWrap.append(nameSpan, nameInput);

      const stockWrap = document.createElement('label');
      stockWrap.className = 'v-col-stock';
      const stockSpan = document.createElement('span');
      stockSpan.textContent = 'Stock';
      const stockInput = document.createElement('input');
      stockInput.type = 'number';
      stockInput.min = '0';
      stockInput.step = '1';
      stockInput.required = true;
      stockInput.value = String(v.stock ?? 5);
      stockInput.dataset.vStock = '1';
      stockWrap.append(stockSpan, stockInput);

      const photoWrap = document.createElement('div');
      photoWrap.className = 'v-col-photo';
      const thumb = document.createElement('img');
      thumb.className = 'variant-thumb';
      thumb.alt = 'Foto del tono';
      if (v.photo) {
        thumb.src = v.photo;
      } else {
        thumb.hidden = true;
      }
      const photoUrl = document.createElement('input');
      photoUrl.type = 'hidden';
      photoUrl.value = v.photo || '';
      photoUrl.dataset.vPhoto = '1';

      const uploadLabel = document.createElement('label');
      uploadLabel.className = 'button secondary btn-sm img-upload-btn';
      uploadLabel.textContent = v.photo ? 'Cambiar foto' : 'Subir foto';
      const fileIn = document.createElement('input');
      fileIn.type = 'file';
      fileIn.accept = 'image/jpeg,image/png,image/webp';
      fileIn.hidden = true;
      uploadLabel.appendChild(fileIn);

      fileIn.addEventListener('change', async () => {
        const file = fileIn.files?.[0];
        if (!file) return;
        uploadLabel.firstChild.textContent = 'Subiendo…';
        try {
          const url = await uploadImageFile(file);
          photoUrl.value = url;
          thumb.src = url;
          thumb.hidden = false;
          uploadLabel.firstChild.textContent = 'Cambiar foto';
        } catch (err) {
          alert(err.message);
          uploadLabel.firstChild.textContent = photoUrl.value ? 'Cambiar foto' : 'Subir foto';
        } finally {
          fileIn.value = '';
        }
      });

      photoWrap.append(thumb, photoUrl, uploadLabel);

      const delBtn = document.createElement('button');
      delBtn.type = 'button';
      delBtn.className = 'icon-btn v-col-del';
      delBtn.title = 'Eliminar tono';
      delBtn.setAttribute('aria-label', 'Eliminar tono');
      delBtn.textContent = '✕';
      delBtn.addEventListener('click', () => row.remove());

      row.append(colorWrap, nameWrap, stockWrap, photoWrap, delBtn);
      list.appendChild(row);
    }

    for (const item of initial) addVariantRow(item);
    if (addBtn) {
      addBtn.addEventListener('click', () => addVariantRow({ name: '', hex: '#C26B7A', stock: 5, photo: '' }));
    }

    form.addEventListener('submit', () => {
      const rows = Array.from(list.querySelectorAll('[data-variant-row]')).map((r) => ({
        name: (r.querySelector('[data-v-name]')?.value || '').trim(),
        hex: (r.querySelector('[data-v-hex]')?.value || '#C26B7A').toUpperCase(),
        stock: Number(r.querySelector('[data-v-stock]')?.value || 0),
        photo: (r.querySelector('[data-v-photo]')?.value || '').trim()
      })).filter((v) => v.name);
      if (hiddenInput) hiddenInput.value = JSON.stringify(rows);
    });
  }

  // 4. Instant filter in /admin/productos
  const filterInput = document.querySelector('[data-admin-filter]');
  if (filterInput) {
    const rows = Array.from(document.querySelectorAll('[data-filter-row]'));
    filterInput.addEventListener('input', () => {
      const q = filterInput.value.trim().toLowerCase();
      for (const r of rows) {
        r.hidden = Boolean(q && !(r.dataset.filterRow || '').includes(q));
      }
    });
  }
  // 5. Mobile Admin Drawer toggle
  const sidebar = document.querySelector('[data-admin-sidebar]');
  const backdrop = document.querySelector('[data-admin-backdrop]');
  function openAdminMenu() {
    if (!sidebar || !backdrop) return;
    backdrop.hidden = false;
    requestAnimationFrame(() => {
      backdrop.classList.add('is-open');
      sidebar.classList.add('is-open');
    });
    document.body.classList.add('drawer-open');
    for (const b of document.querySelectorAll('[data-admin-menu-open]')) {
      b.setAttribute('aria-expanded', 'true');
    }
  }
  function closeAdminMenu() {
    if (!sidebar || !backdrop) return;
    backdrop.classList.remove('is-open');
    sidebar.classList.remove('is-open');
    document.body.classList.remove('drawer-open');
    for (const b of document.querySelectorAll('[data-admin-menu-open]')) {
      b.setAttribute('aria-expanded', 'false');
    }
    setTimeout(() => {
      if (!sidebar.classList.contains('is-open')) backdrop.hidden = true;
    }, 240);
  }
  document.addEventListener('click', (event) => {
    if (event.target.closest('[data-admin-menu-open]')) {
      openAdminMenu();
    } else if (event.target.closest('[data-admin-menu-close]') || event.target === backdrop) {
      closeAdminMenu();
    }
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') closeAdminMenu();
  });
})();
