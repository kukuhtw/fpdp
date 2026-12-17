(() => {
  // Translated UI text (window.fpdpT from the page head); the Indonesian fallback keeps the page readable without it.
  const t = window.fpdpT || ((k, p, f) => Object.keys(p || {}).reduce((s, n) => s.split(`:${n}`).join(p[n]), f));
  const numberLocale = window.FPDP_LOCALE === 'en' ? 'en-US' : 'id-ID';
  const tokenKey = 'fpdp_visitor_token';
  const heading = document.querySelector('#payment-heading');
  const message = document.querySelector('#payment-message');
  const details = document.querySelector('#payment-details');
  const actions = document.querySelector('#payment-actions');
  const status = document.querySelector('#payment-status');

  const INTERVAL_MS = 3000;
  const MAX_ATTEMPTS = 15; // ~45s of polling before falling back to a manual re-check

  const api = async (path, options = {}, binary = false) => {
    const headers = { ...(options.headers || {}) };
    const token = sessionStorage.getItem(tokenKey);
    if (token) headers.Authorization = `Bearer ${token}`;
    if (options.body) headers['Content-Type'] = 'application/json';
    const response = await fetch(path, { ...options, headers });
    if (binary) {
      if (!response.ok) {
        // A failed file download still carries a JSON error with the reason.
        const failure = await response.json().catch(() => null);
        throw new Error(failure?.error?.message || t('common.request_failed', { status: response.status }, `Request failed (${response.status})`));
      }
      return response.blob();
    }
    const payload = response.status === 204 ? null : await response.json();
    if (!response.ok) throw new Error(payload?.error?.message || t('common.request_failed', { status: response.status }, `Request failed (${response.status})`));
    return payload;
  };

  const escapeHtml = (text) => String(text).replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));

  const downloadBlob = async (path, filename, trigger) => {
    if (trigger) trigger.disabled = true;
    status.textContent = t('checkout.preparing', {}, 'Menyiapkan file Anda… untuk buku yang besar ini bisa sampai satu menit, mohon tunggu.');
    status.className = 'status';
    try {
      const blob = await api(path, {}, true);
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = filename || 'download';
      link.click();
      setTimeout(() => URL.revokeObjectURL(url), 1000);
      status.textContent = t('checkout.download_ready', {}, 'File siap; unduhan dimulai.');
      status.className = 'status success';
    } catch (error) {
      status.textContent = error.message;
      status.className = 'status error';
    } finally {
      if (trigger) trigger.disabled = false;
    }
  };

  const addAction = (label, href, onClick) => {
    const el = document.createElement(onClick ? 'button' : 'a');
    el.className = 'button';
    el.textContent = label;
    if (href) el.href = href;
    if (onClick) { el.type = 'button'; el.addEventListener('click', onClick); }
    actions.append(el);
    actions.classList.remove('hidden');
  };

  // ---- Order (product purchase) ----
  const kindLabels = {
    PDF: t('checkout.download_pdf', {}, 'Download PDF'),
    SOURCE_CODE: t('checkout.download_source', {}, 'Download source code'),
  };

  const orderIdText = (order) => {
    const orderRef = t('thankyou.order_id', { id: order.public_id }, `ID pesanan: ${order.public_id}`);
    const txRef = order.transaction_id ? ` · ${t('thankyou.transaction_id', { id: order.transaction_id }, `ID transaksi: ${order.transaction_id}`)}` : '';
    return orderRef + txRef;
  };

  const renderOrderDetails = async (order, handle) => {
    details.replaceChildren();
    const idLine = document.createElement('p');
    idLine.className = 'muted';
    const orderRef = t('thankyou.order_id', { id: order.public_id }, `ID pesanan: ${order.public_id}`);
    idLine.textContent = orderIdText(order);
    details.append(idLine);
    const list = document.createElement('ul');
    list.className = 'content-list';
    (order.items || []).forEach((item) => {
      const snapshot = JSON.parse(item.product_snapshot || '{}');
      const li = document.createElement('li');
      li.innerHTML = `<span>${item.quantity}x ${escapeHtml(snapshot.title || t('thankyou.product_fallback', {}, 'Produk'))}</span><span class="count">${escapeHtml(order.currency)} ${Number(item.subtotal).toLocaleString(numberLocale)}</span>`;
      list.append(li);
    });
    details.append(list);
    const total = document.createElement('p');
    const totalText = document.createElement('strong');
    const amount = `${order.currency} ${Number(order.total_amount).toLocaleString(numberLocale)}`;
    totalText.textContent = t('thankyou.total', { amount }, `Total: ${amount}`);
    total.append(totalText);
    details.append(total);

    if (order.status !== 'COMPLETED') return;

    for (const item of order.items || []) {
      const snapshot = JSON.parse(item.product_snapshot || '{}');
      if (!snapshot.public_id) continue;
      let isDigital = false;
      let offered = 0;
      try {
        const product = (await api(`/api/v1/products/${encodeURIComponent(snapshot.public_id)}`)).data;
        if (product.product_type !== 'DIGITAL') continue;
        isDigital = true;
        const download = await api(`/api/v1/products/${encodeURIComponent(snapshot.public_id)}/download`);
        if (download.data.digital_asset_url) {
          addAction(t('thankyou.download_item', { title: snapshot.title }, `Download: ${snapshot.title}`), download.data.digital_asset_url);
          offered += 1;
        }
        (download.data.digital_assets || []).forEach((asset) => {
          const label = `${kindLabels[asset.kind] || asset.kind}: ${snapshot.title}`;
          offered += 1;
          if (asset.download_url) {
            // Signed link: a native download, which also works on phones and in-app browsers.
            addAction(label, asset.download_url);
            return;
          }
          addAction(
            label,
            null,
            (event) => downloadBlob(`/api/v1/products/${encodeURIComponent(snapshot.public_id)}/digital-assets/${encodeURIComponent(asset.kind)}/download`, asset.original_filename, event.currentTarget),
          );
        });
      } catch (error) {
        // A physical item needs no download; for a digital one say why nothing is offered.
        if (isDigital) {
          status.textContent = t('thankyou.download_failed', { reason: error.message }, `Link download belum bisa ditampilkan: ${error.message}. Buka halaman produk setelah login.`);
          status.className = 'status error';
        }
      }
      if (isDigital) {
        if (offered === 0 && status.textContent === '') {
          status.textContent = t('thankyou.no_files', {}, 'Pembayaran diterima, tetapi penjual belum mengunggah file untuk produk ini. Hubungi penjual.');
          status.className = 'status error';
        }
        // Downloads always live on the product page too (signed-in buyers only).
        addAction(t('thankyou.open_product', { title: snapshot.title }, `Buka halaman produk: ${snapshot.title}`), `/shop/${encodeURIComponent(snapshot.public_id)}`);
      }
    }
    addAction(t('thankyou.view_shop', {}, 'Lihat halaman toko'), `/@${encodeURIComponent(handle)}`);
  };

  const checkOrder = async (ref, handle) => {
    const result = await api(`/api/v1/orders/${encodeURIComponent(ref)}`);
    const order = result.data;
    if (order.status === 'COMPLETED') {
      heading.textContent = t('thankyou.paid', {}, 'Pembayaran berhasil!');
      message.textContent = t('thankyou.order_received', {}, 'Terima kasih, pesanan Anda sudah kami terima.');
      await renderOrderDetails(order, handle);
      return true;
    }
    if (order.status === 'CANCELLED' || order.status === 'REFUNDED') {
      heading.textContent = t('thankyou.order_not_completed', {}, 'Pesanan tidak selesai');
      message.textContent = t('thankyou.order_status', { status: order.status }, `Status pesanan: ${order.status}.`);
      addAction(t('thankyou.back_to_shop', {}, 'Kembali ke toko'), `/@${encodeURIComponent(handle)}`);
      return true;
    }
    heading.textContent = t('thankyou.waiting', {}, 'Menunggu konfirmasi pembayaran…');
    message.textContent = t('thankyou.order_pending', {}, 'Status saat ini: PENDING. Halaman ini akan otomatis diperbarui begitu pembayaran dikonfirmasi.');
    // Show which order this page follows (each press of Buy creates a new order).
    details.replaceChildren();
    const idLine = document.createElement('p');
    idLine.className = 'muted';
    idLine.textContent = orderIdText(order);
    details.append(idLine);
    return false;
  };

  // ---- Chatbot wallet top-up ----
  const checkWallet = async (handle, before) => {
    const result = await api(`/api/v1/profiles/${encodeURIComponent(handle)}/wallet`);
    const balance = Number(result.data.balance_amount);
    if (before === null || balance > before) {
      heading.textContent = t('thankyou.topup_success', {}, 'Top up berhasil!');
      const amount = `${result.data.currency} ${balance.toLocaleString(numberLocale)}`;
      message.textContent = t('thankyou.balance_now', { amount }, `Saldo Anda sekarang: ${amount}.`);
      addAction(t('thankyou.back_to_chat', {}, 'Kembali ke chat'), `/@${encodeURIComponent(handle)}`);
      return true;
    }
    heading.textContent = t('thankyou.waiting', {}, 'Menunggu konfirmasi pembayaran…');
    message.textContent = t('thankyou.topup_pending', {}, 'Halaman ini akan otomatis diperbarui begitu top up dikonfirmasi.');
    return false;
  };

  // ---- Driver ----
  const params = new URLSearchParams(location.search);
  const type = params.get('type');
  const handle = params.get('handle');
  const ref = params.get('ref');
  const before = params.get('before') !== null ? Number(params.get('before')) : null;

  let attempts = 0;

  const showTimeout = () => {
    heading.textContent = t('thankyou.still_processing', {}, 'Masih diproses');
    message.textContent = t('thankyou.still_processing_message', {}, 'Pembayaran Anda mungkin masih diproses (misalnya transfer manual yang menunggu konfirmasi pemilik toko). Coba cek ulang beberapa saat lagi.');
    actions.replaceChildren();
    addAction(t('thankyou.recheck', {}, 'Cek ulang'), null, () => { attempts = 0; actions.replaceChildren(); actions.classList.add('hidden'); tick(); });
  };

  const tick = async () => {
    attempts += 1;
    try {
      let done = false;
      if (type === 'order' && ref) done = await checkOrder(ref, handle);
      else if (type === 'wallet' && handle) done = await checkWallet(handle, before);
      else {
        heading.textContent = t('thankyou.thanks', {}, 'Terima kasih');
        message.textContent = t('thankyou.unknown', {}, 'Status pembayaran tidak dapat ditentukan dari halaman ini.');
        return;
      }
      if (done) return;
    } catch (error) {
      status.textContent = error.message;
      status.className = 'status error';
    }
    if (attempts >= MAX_ATTEMPTS) {
      showTimeout();
      return;
    }
    setTimeout(tick, INTERVAL_MS);
  };

  tick();
})();
