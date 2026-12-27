// Modulo di preventivi e fatture: righe dinamiche e totali calcolati mentre si scrive.
// I totali definitivi li ricalcola sempre il server al salvataggio.
(function () {
  const table = document.getElementById('lines');
  if (!table) return;
  const tbody = table.tBodies[0];
  const template = document.getElementById('line-template');
  const fmt = new Intl.NumberFormat('it-IT', { style: 'currency', currency: 'EUR' });
  let counter = tbody.rows.length;

  // "1.234,50" e "1234.5" valgono entrambi 1234,5
  const num = (value) => {
    let s = String(value || '').replace(/[^\d,.\-]/g, '');
    if (s.includes(',')) s = s.replace(/\./g, '').replace(',', '.');
    const n = parseFloat(s);
    return Number.isFinite(n) ? n : 0;
  };
  const round2 = (n) => Math.round((n + Number.EPSILON * Math.sign(n)) * 100) / 100;
  const field = (row, name) => row.querySelector('[name$="[' + name + ']"]');

  function grow(area) {
    area.style.height = 'auto';
    area.style.height = Math.max(38, area.scrollHeight + 2) + 'px';
  }

  function recalc() {
    const byRate = new Map();
    for (const row of tbody.rows) {
      const qtyField = field(row, 'quantity');
      const qty = qtyField.value.trim() === '' ? 1 : num(qtyField.value);
      const net = round2(qty * num(field(row, 'unitPrice').value) * (1 - num(field(row, 'discount').value) / 100));
      const rate = num(field(row, 'vatRate').value);
      row.querySelector('[data-total]').textContent = fmt.format(net);
      field(row, 'nature').hidden = rate !== 0;
      byRate.set(rate, (byRate.get(rate) || 0) + net);
    }
    let net = 0, vat = 0;
    for (const [rate, taxable] of byRate) {
      net += taxable;
      vat += round2(taxable * rate / 100);
    }
    net = round2(net); vat = round2(vat);
    document.getElementById('t-net').textContent = fmt.format(net);
    document.getElementById('t-vat').textContent = fmt.format(vat);
    document.getElementById('t-gross').textContent = fmt.format(net + vat);
    const split = document.getElementById('splitPayment');
    const dueRow = document.getElementById('t-due-row');
    dueRow.hidden = !(split && split.checked);
    document.getElementById('t-due').textContent = fmt.format(net);
  }

  function addLine() {
    const html = template.innerHTML.replace(/__i__/g, String(counter++));
    tbody.insertAdjacentHTML('beforeend', html);
    const row = tbody.rows[tbody.rows.length - 1];
    field(row, 'description').focus();
    recalc();
  }

  // Listino: il servizio scelto riempie la prima riga ancora vuota, oppure ne aggiunge una
  const pick = document.getElementById('service-pick');
  if (pick) {
    pick.addEventListener('change', () => {
      const option = pick.selectedOptions[0];
      if (!option || !option.value) return;
      let row = Array.from(tbody.rows).find((r) => field(r, 'description').value.trim() === '' && field(r, 'unitPrice').value.trim() === '');
      if (!row) {
        addLine();
        row = tbody.rows[tbody.rows.length - 1];
      }
      const area = field(row, 'description');
      area.value = option.dataset.description;
      field(row, 'quantity').value = '1';
      field(row, 'unit').value = option.dataset.unit || '';
      field(row, 'unitPrice').value = String(option.dataset.price || '').replace('.', ',');
      field(row, 'vatRate').value = String(option.dataset.vat || '').replace('.', ',');
      grow(area);
      pick.value = '';
      recalc();
      field(row, 'quantity').focus();
    });
  }

  document.getElementById('add-line').addEventListener('click', addLine);
  tbody.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-remove]');
    if (!btn) return;
    btn.closest('tr').remove();
    if (tbody.rows.length === 0) addLine();
    recalc();
  });
  tbody.addEventListener('input', (e) => {
    if (e.target.tagName === 'TEXTAREA') grow(e.target);
    recalc();
  });
  tbody.querySelectorAll('textarea').forEach(grow);

  // Cliente: propone scissione dei pagamenti e scadenza secondo la sua anagrafica
  const customer = document.getElementById('customer');
  const split = document.getElementById('splitPayment');
  const date = document.getElementById('date');
  const due = document.getElementById('dueDate');
  function proposeDue() {
    const option = customer.selectedOptions[0];
    if (!due || !option || !option.value || !date.value) return;
    const d = new Date(date.value + 'T12:00:00');
    d.setDate(d.getDate() + parseInt(option.dataset.days || '0', 10));
    due.value = d.toISOString().slice(0, 10);
  }
  if (customer) {
    customer.addEventListener('change', () => {
      const option = customer.selectedOptions[0];
      if (split && option) split.checked = option.dataset.split === '1';
      proposeDue();
      recalc();
    });
  }
  if (date && due) date.addEventListener('change', proposeDue);
  if (split) split.addEventListener('change', recalc);

  recalc();
})();
