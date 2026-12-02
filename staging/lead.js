const form = document.getElementById('bookingForm');
const dialog = document.getElementById('bookingDialog');
const review = document.getElementById('bookingSuccess');

if (form && dialog && review && globalThis.crypto?.randomUUID) {
  const sendLabel = 'Отправить заявку';
  const primary = form.querySelector('button[type="submit"]');
  const summary = document.getElementById('bookingSummaryText');
  const heading = review.querySelector('h3');
  const actions = review.querySelector('.cta-row');
  const whatsapp = document.getElementById('waSendLink');
  const send = document.createElement('button');
  const status = document.createElement('p');
  let request;

  primary.textContent = 'Проверить заявку';
  form.querySelector('p.body-small').textContent = 'Проверьте данные перед отправкой. Имя и телефон помогут администратору связаться с вами и уточнить даты.';

  status.className = 'body-small';
  status.setAttribute('role', 'status');
  send.className = 'btn btn-primary';
  send.type = 'button';
  actions.before(status);
  actions.prepend(send);
  whatsapp.classList.replace('btn-primary', 'btn-outline-dark');

  function resetReceipt() {
    request = undefined;
    heading.textContent = 'Заявка готова к отправке';
    status.textContent = '';
    status.hidden = true;
    send.hidden = false;
    send.disabled = false;
    send.textContent = sendLabel;
  }

  resetReceipt();
  form.addEventListener('reset', resetReceipt);
  dialog.addEventListener('close', resetReceipt);

  document.addEventListener('submit', (event) => {
    // The existing form handler opens the review only after validation.
    if (event.target !== form || !form.hidden || review.hidden) return;
    const fields = new FormData(form);
    request = {
      requestId: crypto.randomUUID(),
      house: fields.get('house'),
      checkin: fields.get('checkin'),
      checkout: fields.get('checkout'),
      name: fields.get('guestName').trim(),
      phone: fields.get('phone').trim(),
      addons: fields.getAll('addon'),
    };
    summary.textContent = summary.textContent.replace(' Нажмите кнопку ниже, чтобы отправить готовую заявку напрямую администратору.', '');
    send.focus();
  });

  send.addEventListener('click', async () => {
    if (!request || send.disabled) return;
    const currentRequest = request;
    send.disabled = true;
    status.hidden = false;
    status.textContent = 'Отправляем заявку…';
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 10000);

    try {
      const response = await fetch('/api/booking.php', {
        method: 'POST',
        mode: 'same-origin',
        cache: 'no-store',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(currentRequest),
        signal: controller.signal,
      });
      const receipt = await response.json();
      if (!response.ok || receipt?.ok !== true || receipt.status !== 'accepted') {
        throw new Error('Booking receipt unavailable');
      }
      if (request !== currentRequest) return;
      request = undefined;
      heading.textContent = 'Заявка принята';
      status.textContent = 'Доступность дат подтвердит администратор.';
      send.hidden = true;
      whatsapp.focus();
    } catch {
      if (request !== currentRequest) return;
      status.textContent = 'Не удалось подтвердить отправку. Попробуйте ещё раз или свяжитесь с администратором в WhatsApp.';
      send.textContent = 'Повторить отправку';
      send.disabled = false;
    } finally {
      clearTimeout(timeout);
    }
  });
}
