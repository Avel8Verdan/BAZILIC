const propertyDate = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Samara' });

export function samaraDate(date = new Date()) {
  return propertyDate.format(date);
}

export function addNights(date, nights) {
  const midnight = new Date(`${date}T00:00:00Z`);
  midnight.setUTCDate(midnight.getUTCDate() + nights);
  return midnight.toISOString().slice(0, 10);
}

export function validGuestPhone(value) {
  const compact = value.replace(/[\s()-]/g, '');
  return /^\+?\d{7,15}$/.test(compact);
}

export function bookingMessage({ house, checkin, checkout, name, phone, addons }) {
  const lines = [
    'Здравствуйте! Хочу забронировать отдых в «БАЗИЛИК»:',
    `• Вариант: ${house}`,
    `• Даты: ${checkin} — ${checkout}`,
  ];
  if (addons.length > 0) lines.push(`• Дополнительно: ${addons.join(', ')}`);
  lines.push(`• Гость: ${name} (${phone})`);
  return lines.join('\n');
}
