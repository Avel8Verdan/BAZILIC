const endpoint = 'https://telegram.bazilic63.ru/booking.php';
const form = document.getElementById('bookingForm');
const review = document.getElementById('bookingSuccess');

if (form && review && globalThis.crypto?.randomUUID) {
  const heading = review.querySelector('h3');
  const summary = document.getElementById('bookingSummaryText');
  const whatsapp = document.getElementById('waSendLink');
  const actions = review.querySelector('.cta-row');
  const send = document.createElement('button');
  const status = document.createElement('p');
  let request;

  form.querySelector('button[type="submit"]').textContent = 'Проверить заявку';
  form.querySelector('p.body-small').textContent = 'Имя и телефон передадим в рабочий чат администратора в Telegram, чтобы он мог ответить на заявку.';
  form.parentElement.querySelector(':scope > p.body-small').textContent = 'Администратор подтвердит доступность дат и время заезда. Выезд до 12:00.';
  heading.tabIndex = -1;
  whatsapp.classList.replace('btn-primary', 'btn-outline-dark');
  send.className = 'btn btn-primary';
  send.type = 'button';
  status.className = 'body-small';
  status.setAttribute('role', 'status');
  actions.before(status);
  actions.prepend(send);

  function resetReceipt() {
    request = undefined;
    heading.textContent = 'Заявка готова к отправке';
    status.textContent = '';
    status.hidden = true;
    send.textContent = 'Отправить заявку';
    send.hidden = false;
    send.disabled = false;
    whatsapp.textContent = 'Отправить в WhatsApp';
  }

  resetReceipt();
  form.addEventListener('reset', resetReceipt);
  form.addEventListener('booking:review', ({ detail }) => {
    request = { requestId: crypto.randomUUID(), ...detail.details };
    summary.textContent = detail.summary;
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
      const response = await fetch(endpoint, {
        method: 'POST',
        mode: 'cors',
        credentials: 'omit',
        cache: 'no-store',
        redirect: 'error',
        referrerPolicy: 'no-referrer',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(currentRequest),
        signal: controller.signal,
      });
      const receipt = await response.json();
      if (response.status !== 202 || receipt?.ok !== true || receipt.status !== 'accepted'
          || ('requestId' in receipt && receipt.requestId !== currentRequest.requestId)) {
        throw new Error('Booking receipt unavailable');
      }
      if (request !== currentRequest) return;

      request = undefined;
      heading.textContent = 'Заявка принята';
      status.textContent = 'Доступность дат подтвердит администратор.';
      send.hidden = true;
      const contact = new URL(whatsapp.href);
      contact.search = '';
      whatsapp.href = contact.href;
      whatsapp.textContent = 'Написать в WhatsApp';
      heading.focus();
    } catch {
      if (request !== currentRequest) return;
      status.textContent = 'Не удалось подтвердить отправку. Попробуйте ещё раз, напишите в WhatsApp или позвоните администратору.';
      send.textContent = 'Повторить отправку';
      send.disabled = false;
    } finally {
      clearTimeout(timeout);
    }
  });
}
