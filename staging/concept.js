const heroCopy = document.querySelector('.hero-copy');
const bookingTrigger = heroCopy?.querySelector('[data-open-booking]');
const onlineBooking = heroCopy?.querySelector('.cta-row a');

if (bookingTrigger && typeof HTMLDialogElement !== 'undefined') {
  const popup = document.createElement('dialog');
  popup.id = 'availabilityDialog';
  popup.className = 'availability-dialog';
  popup.setAttribute('aria-labelledby', 'availabilityTitle');
  popup.setAttribute('aria-describedby', 'availabilityDescription');
  popup.innerHTML = `
    <div class="availability-panel">
      <img class="availability-photo" src="/assets/responsive/18_pool_sunset-640.webp"
        width="640" height="853" loading="lazy" decoding="async" alt="">
      <div class="availability-copy">
        <button type="button" class="availability-dismiss" aria-label="Закрыть">✕</button>
        <h2 id="availabilityTitle">Когда хотите приехать?</h2>
        <p id="availabilityDescription">Выберите дом и даты, чтобы администратор подтвердил доступность.</p>
        <button type="button" class="btn btn-primary" data-availability-continue>Выбрать дом и даты</button>
      </div>
    </div>`;

  if (onlineBooking) {
    const onlineLink = onlineBooking.cloneNode(false);
    onlineLink.className = 'text-link';
    onlineLink.textContent = 'Посмотреть даты на Яндекс Путешествиях';
    popup.querySelector('.availability-copy').append(onlineLink);
  }

  const trigger = document.createElement('button');
  trigger.className = 'availability-trigger';
  trigger.type = 'button';
  trigger.textContent = 'Уточнить свободные даты';
  trigger.setAttribute('aria-haspopup', 'dialog');
  trigger.setAttribute('aria-controls', popup.id);
  const arrow = document.createElement('span');
  arrow.setAttribute('aria-hidden', 'true');
  arrow.textContent = '↗';
  trigger.append(arrow);

  trigger.addEventListener('click', () => popup.showModal());
  popup.querySelector('.availability-dismiss').addEventListener('click', () => popup.close());
  popup.addEventListener('click', (event) => {
    if (event.target === popup) popup.close();
  });
  popup.querySelector('[data-availability-continue]').addEventListener('click', () => {
    popup.close();
    bookingTrigger.click();
  });

  document.body.append(popup);
  heroCopy.append(trigger);
}
