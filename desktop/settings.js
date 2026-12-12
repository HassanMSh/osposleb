'use strict';

const form = document.querySelector('#settings-form');
const addressInput = document.querySelector('#shop-address');
const receiptSelect = document.querySelector('#receipt-printer');
const labelSelect = document.querySelector('#label-printer');
const missingMessage = document.querySelector('#missing-printer');
const errorMessage = document.querySelector('#form-error');

function addPrinterOptions(select, printers, selectedName) {
  select.replaceChildren();
  const missing = Boolean(selectedName && !printers.some((printer) => printer.name === selectedName));
  const empty = document.createElement('option');
  empty.value = '';
  empty.textContent = 'Not used | غير مستخدمة';
  select.append(empty);

  if (missing) {
    const gone = document.createElement('option');
    gone.value = selectedName;
    gone.textContent = `Missing: ${selectedName} | غير متوفرة`;
    gone.disabled = true;
    select.append(gone);
  }

  for (const printer of printers) {
    const option = document.createElement('option');
    option.value = printer.name;
    option.textContent = printer.displayName && printer.displayName !== printer.name
      ? `${printer.displayName} (${printer.name})`
      : printer.name;
    select.append(option);
  }

  select.value = missing ? '' : selectedName;
  return missing;
}

async function loadSettings() {
  const [settings, printers] = await Promise.all([
    window.settingsApi.get(),
    window.settingsApi.printers()
  ]);

  addressInput.value = settings.shopAddress;
  const missingReceipt = addPrinterOptions(receiptSelect, printers, settings.receiptPrinter);
  const missingLabel = addPrinterOptions(labelSelect, printers, settings.labelPrinter);
  const missingLabels = [];
  if (missingReceipt) missingLabels.push(`receipt printer "${settings.receiptPrinter}"`);
  if (missingLabel) missingLabels.push(`label printer "${settings.labelPrinter}"`);
  missingMessage.hidden = missingLabels.length === 0;
  if (missingLabels.length) {
    missingMessage.textContent = `Saved ${missingLabels.join(' and ')} is not available. Choose a new printer. | الطابعة المحفوظة غير متوفرة. اختر طابعة جديدة.`;
  }
}

form.addEventListener('submit', async (event) => {
  event.preventDefault();
  errorMessage.textContent = '';

  try {
    await window.settingsApi.save({
      shopAddress: addressInput.value,
      receiptPrinter: receiptSelect.value,
      labelPrinter: labelSelect.value
    });
    window.settingsApi.close();
  } catch (error) {
    // Electron puts its own text in front of the message.
    errorMessage.textContent = error.message.replace(/^.*?Error: /, '');
  }
});

document.querySelector('#cancel').addEventListener('click', () => window.settingsApi.close());

loadSettings().catch((error) => {
  errorMessage.textContent = error.message || 'Printer list could not be loaded.';
});
