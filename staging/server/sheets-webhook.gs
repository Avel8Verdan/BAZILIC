function doPost(event) {
  const respond = (ok) => ContentService.createTextOutput(JSON.stringify({ ok }))
    .setMimeType(ContentService.MimeType.JSON);
  if (!event || !event.postData || event.postData.contents.length > 4096) {
    return respond(false);
  }
  try {
    const request = JSON.parse(event.postData.contents);
    const config = PropertiesService.getScriptProperties();
    if (!sameSecret(request.secret, config.getProperty('BAZILIC_SECRET'))) {
      return respond(false);
    }
    const lead = request.lead;
    const fields = ['requestId', 'receivedAt', 'house', 'checkin', 'checkout', 'name', 'phone'];
    if (!lead || fields.some((field) => typeof lead[field] !== 'string')
      || !/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/.test(lead.requestId)
      || (lead.contactMethod !== undefined && !['message', 'callback'].includes(lead.contactMethod))
      || !Array.isArray(lead.addons) || lead.addons.some((addon) => typeof addon !== 'string')) {
      return respond(false);
    }

    const lock = LockService.getScriptLock();
    lock.waitLock(5000);
    try {
      const workbook = SpreadsheetApp.openById(config.getProperty('BAZILIC_SPREADSHEET_ID'));
      const sheet = workbook.getSheetByName('Заявки') || workbook.insertSheet('Заявки');
      if (sheet.getLastRow() === 0) {
        sheet.appendRow(['ID', 'Дата заявки (UTC)', 'Дом', 'Заезд', 'Выезд', 'Имя', 'Телефон', 'Дополнительно']);
        sheet.setFrozenRows(1);
      }
      const count = sheet.getLastRow() - 1;
      if (count > 0 && sheet.getRange(2, 1, count, 1).createTextFinder(lead.requestId).matchEntireCell(true).findNext()) {
        return respond(true);
      }

      const row = fields.map((field) => literalCell(lead[field]));
      row.push(literalCell(lead.addons.join(', ')));
      const contactHeading = 'Способ связи';
      const lastColumn = sheet.getLastColumn();
      const headings = sheet.getRange(1, 1, 1, lastColumn).getDisplayValues()[0];
      let contactColumn = headings.indexOf(contactHeading, row.length) + 1;
      if (contactColumn === 0) {
        contactColumn = lastColumn + 1;
        if (contactColumn > sheet.getMaxColumns()) {
          sheet.insertColumnsAfter(lastColumn, 1);
        }
        sheet.getRange(1, contactColumn).setValue(contactHeading);
      }
      while (row.length < contactColumn) {
        row.push('');
      }
      row[contactColumn - 1] = lead.contactMethod === 'callback' ? 'Перезвонить' : '';
      sheet.getRange(count + 2, 1, 1, row.length).setNumberFormat('@').setValues([row]);
      SpreadsheetApp.flush();
      return respond(true);
    } finally {
      lock.releaseLock();
    }
  } catch {
    return respond(false);
  }
}

function sameSecret(input, expected) {
  if (typeof input !== 'string' || typeof expected !== 'string' || input.length !== 64 || expected.length !== 64) {
    return false;
  }
  let mismatch = 0;
  for (let index = 0; index < 64; index++) {
    mismatch |= input.charCodeAt(index) ^ expected.charCodeAt(index);
  }
  return mismatch === 0;
}

function literalCell(value) {
  return /^[\s]*[=+\-@]/.test(value) ? "'" + value : value;
}
