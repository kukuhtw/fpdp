(() => {
  // Translated UI text (window.fpdpT from the page head); the Indonesian fallback keeps the page readable without it.
  const t = window.fpdpT || ((k, p, f) => Object.keys(p || {}).reduce((s, n) => s.split(`:${n}`).join(p[n]), f));
  const numberLocale = window.FPDP_LOCALE === 'en' ? 'en-US' : 'id-ID';
  const tokenKey = 'fpdp_visitor_token';
  const handle = document.body.dataset.profileHandle;
  const productId = document.body.dataset.productId;
  const details = document.querySelector('#product-details');
  const actions = document.querySelector('#product-actions');
  const status = document.querySelector('#product-status');
  const googleLogin = document.querySelector('#google-login');
  const buyerIdentity = document.querySelector('#buyer-identity');
  const quantityField = document.querySelector('#quantity-field');
  const quantityInput = document.querySelector('#quantity-input');
  const recipientNameField = document.querySelector('#recipient-name-field');
  const recipientNameInput = document.querySelector('#recipient-name-input');
  const recipientPhoneField = document.querySelector('#recipient-phone-field');
  const recipientPhoneInput = document.querySelector('#recipient-phone-input');
  const shippingAddressField = document.querySelector('#shipping-address-field');
  const shippingAddressInput = document.querySelector('#shipping-address-input');
  const orderNotesField = document.querySelector('#order-notes-field');
  const orderNotesInput = document.querySelector('#order-notes-input');
  const buyButton = document.querySelector('#buy-button');
  const downloadButton = document.querySelector('#download-button');
  const digitalAssetsButtons = document.querySelector('#digital-assets-buttons');
  let product = null;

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

  const kindLabels = {
    PDF: t('checkout.download_pdf', {}, 'Download PDF'),
    SOURCE_CODE: t('checkout.download_source', {}, 'Download source code'),
  };
  const downloadGatedAsset = async (kind, filename, trigger) => {
    if (trigger) trigger.disabled = true;
    message(t('checkout.preparing', {}, 'Menyiapkan file Anda… untuk buku yang besar ini bisa sampai satu menit, mohon tunggu.'));
    try {
      const blob = await api(`/api/v1/products/${encodeURIComponent(productId)}/digital-assets/${encodeURIComponent(kind)}/download`, {}, true);
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = filename || kind.toLowerCase();
      link.click();
      setTimeout(() => URL.revokeObjectURL(url), 1000);
      message(t('checkout.download_ready', {}, 'File siap; unduhan dimulai.'));
    } catch (error) {
      message(error.message, true);
    } finally {
      if (trigger) trigger.disabled = false;
    }
  };

  const message = (text, error = false) => {
    status.textContent = text;
    status.className = `status ${error ? 'error' : 'success'}`;
  };

  const confirmLink = document.querySelector('#payment-confirm-link');
  const showConfirmLink = (orderPublicId) => {
    if (!confirmLink) return;
    confirmLink.innerHTML = '';
    const link = document.createElement('a');
    link.className = 'button secondary';
    link.href = `/payment/thank-you?type=order&ref=${encodeURIComponent(orderPublicId)}&handle=${encodeURIComponent(handle)}`;
    link.textContent = t('checkout.confirm_link', {}, 'Sudah transfer? Cek status pembayaran →');
    confirmLink.append(link);
  };

  const formatPrice = (price, currency) => {
    const amount = Number(price);
    if (!amount) return t('checkout.free', {}, 'Gratis');
    return `${currency} ${amount.toLocaleString(numberLocale)}`;
  };

  const typeLabel = {
    PHYSICAL: t('checkout.type_physical', {}, 'Barang fisik'),
    DIGITAL: t('checkout.type_digital', {}, 'Barang digital'),
    SERVICE: t('checkout.type_service', {}, 'Jasa'),
  };


  const checkoutBadge = (checkout) => {
    if (!checkout) return null;
    const wrap = document.createElement('p');
    wrap.className = 'muted';
    const badge = document.createElement('span');
    badge.className = 'status-badge';
    badge.textContent = checkout.purchasable
      ? t('shop.available', {}, 'Bisa dibeli')
      : t('shop.unavailable', {}, 'Belum bisa dibeli');
    wrap.append(badge);
    const detail = checkout.purchasable
      ? (checkout.gateway ? t('shop.pay_via', { gateway: checkout.gateway }, `Pembayaran via ${checkout.gateway}`) : '')
      : t(`shop.reason_${checkout.reason}`, {}, checkout.reason === 'free_pdf_required' ? 'PDF versi gratis belum diunggah' : 'Metode pembayaran belum diaktifkan');
    if (detail) wrap.append(` ${detail}`);
    return wrap;
  };

  const howToBuy = () => {
    if (!product || !product.checkout) return null;
    const checkout = product.checkout;
    const box = document.createElement('div');
    box.className = 'muted';
    const heading = document.createElement('strong');
    heading.textContent = t('product.how_title', {}, 'Cara membeli');
    const list = document.createElement('ol');
    const free = !Number(product.price);
    const manual = checkout.gateway_code === 'MANUAL-TRANSFER';
    const pay = free
      ? null
      : manual
        ? t('product.how_pay_manual', {}, 'Transfer sesuai instruksi yang tampil, lalu klik "Cek status pembayaran". Pemilik toko akan mengonfirmasi pembayaran Anda.')
        : t('product.how_pay_gateway', { gateway: checkout.gateway || '' }, `Anda diarahkan ke halaman pembayaran ${checkout.gateway || ''}. Pilih metode bayar yang tersedia dan selesaikan pembayaran.`);
    const steps = [
      t('product.how_login', {}, 'Masuk dengan akun Google.'),
      t('product.how_click', {}, 'Klik tombol "Beli".'),
      pay,
      product.product_type === 'DIGITAL' ? t('product.how_download', {}, 'Setelah pembayaran terkonfirmasi, buka kembali halaman ini: tombol Download PDF akan muncul.') : null,
    ].filter(Boolean);
    steps.forEach((text) => { const li = document.createElement('li'); li.textContent = text; list.append(li); });
    box.append(heading, list);
    return box;
  };

  const renderDetails = () => {
    details.innerHTML = '';
    const photoUrl = product.media && product.media[0] && product.media[0].url;
    if (photoUrl) {
      const img = document.createElement('img');
      img.src = photoUrl;
      img.alt = product.title;
      img.style.cssText = 'width:100%;max-height:420px;object-fit:cover;border-radius:12px;border:1px solid var(--line);margin-bottom:16px';
      details.append(img);
    }
    const title = document.createElement('h1');
    title.textContent = product.title;
    const price = document.createElement('p');
    price.innerHTML = `<strong>${formatPrice(product.price, product.currency)}</strong> · ${typeLabel[product.product_type] || product.product_type}`;
    details.append(title, price);
    const info = checkoutBadge(product.checkout);
    if (info) details.append(info);
    const how = howToBuy();
    if (how) details.append(how);
    if (product.description) {
      const desc = document.createElement('p');
      desc.className = 'product-description';
      desc.textContent = product.description;
      details.append(desc);
    }
    if (product.has_free_pdf) {
      const free = document.createElement('a');
      free.className = 'button secondary';
      free.href = `/api/v1/products/${encodeURIComponent(productId)}/free-pdf`;
      free.textContent = t('checkout.download_free_pdf', {}, 'Unduh PDF versi gratis');
      details.append(free);
    }
  };

  const updateAuthUi = async () => {
    const signedIn = Boolean(sessionStorage.getItem(tokenKey));
    googleLogin.classList.toggle('hidden', signedIn);
    actions.classList.remove('hidden');

    if (!signedIn) {
      buyerIdentity.classList.add('hidden');
      quantityField.classList.add('hidden');
      recipientNameField.classList.add('hidden');
      recipientPhoneField.classList.add('hidden');
      shippingAddressField.classList.add('hidden');
      orderNotesField.classList.add('hidden');
      // Always offer the buy button: pressing it while signed out sends the visitor to Google login first.
      buyButton.classList.remove('hidden');
      buyButton.disabled = product.checkout ? !product.checkout.purchasable : false;
      downloadButton.classList.add('hidden');
      return;
    }

    const visitorName = sessionStorage.getItem('fpdp_visitor_name');
    const visitorEmail = sessionStorage.getItem('fpdp_visitor_email');
    if (visitorEmail) {
      const who = `${visitorName ? `${visitorName} ` : ''}(${visitorEmail})`;
      buyerIdentity.textContent = t('checkout.signed_in_as', { who }, `Masuk sebagai: ${who}`);
      buyerIdentity.classList.remove('hidden');
    }

    if (product.product_type === 'DIGITAL') {
      try {
        const download = await api(`/api/v1/products/${encodeURIComponent(productId)}/download`);
        digitalAssetsButtons.replaceChildren();
        if (download.data.digital_asset_url) {
          downloadButton.href = download.data.digital_asset_url;
          downloadButton.classList.remove('hidden');
        } else {
          downloadButton.classList.add('hidden');
        }
        (download.data.digital_assets || []).forEach((asset) => {
          const label = kindLabels[asset.kind] || t('checkout.download_kind', { kind: asset.kind }, `Download ${asset.kind}`);
          if (asset.download_url) {
            // A plain link to a short-lived signed URL: the browser downloads
            // it natively, which also works on phones and in-app browsers
            // where saving a JavaScript blob silently does nothing.
            const link = document.createElement('a');
            link.className = 'button';
            link.href = asset.download_url;
            link.textContent = label;
            if (asset.original_filename) link.setAttribute('download', asset.original_filename);
            digitalAssetsButtons.append(link);
            return;
          }
          const button = document.createElement('button');
          button.type = 'button';
          button.className = 'button';
          button.textContent = label;
          button.addEventListener('click', () => downloadGatedAsset(asset.kind, asset.original_filename, button));
          digitalAssetsButtons.append(button);
        });
        quantityField.classList.add('hidden');
        recipientNameField.classList.add('hidden');
        recipientPhoneField.classList.add('hidden');
        shippingAddressField.classList.add('hidden');
        orderNotesField.classList.add('hidden');
        buyButton.classList.add('hidden');
        return;
      } catch (_) {
        // not purchased yet — fall through to showing the buy button
      }
    }

    downloadButton.classList.add('hidden');
    digitalAssetsButtons.replaceChildren();
    quantityField.classList.remove('hidden');
    const isPhysical = product.product_type === 'PHYSICAL';
    recipientNameField.classList.toggle('hidden', !isPhysical);
    recipientPhoneField.classList.toggle('hidden', !isPhysical);
    shippingAddressField.classList.toggle('hidden', !isPhysical);
    orderNotesField.classList.remove('hidden');
    buyButton.classList.remove('hidden');
    buyButton.disabled = product.checkout ? !product.checkout.purchasable : false;
  };

  const load = async () => {
    try {
      product = (await api(`/api/v1/products/${encodeURIComponent(productId)}`)).data;
      renderDetails();
      await updateAuthUi();
    } catch (error) {
      const notFound = document.createElement('p');
      notFound.className = 'muted';
      notFound.textContent = t('product.not_found', {}, 'Produk tidak ditemukan.');
      details.replaceChildren(notFound);
      message(error.message, true);
    }
  };

  buyButton.addEventListener('click', async () => {
    if (!sessionStorage.getItem(tokenKey)) {
      location.href = googleLogin.href;
      return;
    }
    const quantity = Math.max(1, parseInt(quantityInput.value, 10) || 1);
    const notes = orderNotesInput.value.trim();
    let shippingAddress = '';
    if (product.product_type === 'PHYSICAL') {
      const recipientName = recipientNameInput.value.trim();
      const recipientPhone = recipientPhoneInput.value.trim();
      const addressLine = shippingAddressInput.value.trim();
      if (!recipientName || !recipientPhone || !addressLine) {
        return message(t('product.fill_shipping', {}, 'Isi nama penerima, nomor telepon, dan alamat lengkap terlebih dahulu.'), true);
      }
      shippingAddress = `Nama: ${recipientName}\nTelepon: ${recipientPhone}\nAlamat: ${addressLine}`;
    }
    buyButton.disabled = true;
    message(t('product.processing', {}, 'Memproses pembelian…'));
    try {
      const body = { items: [{ product_id: productId, quantity }] };
      if (shippingAddress) body.shipping_address = shippingAddress;
      if (notes) body.notes = notes;
      const result = await api(`/api/v1/profiles/${encodeURIComponent(handle)}/orders`, {
        method: 'POST',
        body: JSON.stringify(body),
      });
      const { order, payment } = result.data;
      if (order.status === 'COMPLETED') {
        message(t('product.paid', {}, 'Pembayaran berhasil. Terima kasih!'));
        await updateAuthUi();
        return;
      }
      if (payment?.payment_url) {
        message(t('checkout.redirecting', {}, 'Mengalihkan ke halaman pembayaran…'));
        location.href = payment.payment_url;
        return;
      }
      const transactionId = payment?.order_id || payment?.payment_id;
      const withId = (text) => (transactionId ? `${text}\n${t('checkout.transaction_id', { id: transactionId }, `ID transaksi: ${transactionId}`)}` : text);
      if (payment?.instructions) {
        message(withId(payment.instructions));
        status.style.whiteSpace = 'pre-line';
        showConfirmLink(order.public_id);
        return;
      }
      message(withId(t('product.order_pending', {}, 'Pesanan dibuat, menunggu konfirmasi pembayaran.')));
      status.style.whiteSpace = 'pre-line';
      showConfirmLink(order.public_id);
    } catch (error) {
      message(error.message, true);
    } finally {
      buyButton.disabled = false;
    }
  });

  load();
})();
