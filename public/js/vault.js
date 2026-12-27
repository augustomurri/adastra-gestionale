// Cassaforte: la password arriva dal server solo quando si preme «Mostra» (azione registrata),
// resta visibile 30 secondi e non viene mai scritta nella pagina in anticipo.
(function () {
  const box = document.querySelector('[data-vault]');
  if (!box) return;
  const token = box.dataset.token;
  const dialog = document.getElementById('vault-ask');
  const passwordInput = document.getElementById('vault-password');
  const errorBox = dialog.querySelector('[data-error]');
  const SHOW_SECONDS = 30;
  const timers = new WeakMap();

  function hide(entry) {
    clearInterval(timers.get(entry));
    const value = entry.querySelector('[data-value]');
    value.textContent = '';
    value.hidden = true;
    entry.querySelector('[data-dots]').hidden = false;
    entry.querySelector('[data-copy]').hidden = true;
    entry.querySelector('[data-timer]').hidden = true;
    entry.querySelector('[data-show]').textContent = 'Mostra';
    const notes = entry.parentElement.querySelector('[data-notes]');
    notes.textContent = '';
    notes.hidden = true;
  }

  function show(entry, data) {
    const value = entry.querySelector('[data-value]');
    value.textContent = data.secret;
    value.hidden = false;
    entry.querySelector('[data-dots]').hidden = true;
    entry.querySelector('[data-copy]').hidden = false;
    entry.querySelector('[data-show]').textContent = 'Nascondi';
    const notes = entry.parentElement.querySelector('[data-notes]');
    if (data.notes) {
      notes.textContent = data.notes;
      notes.hidden = false;
    }
    const timer = entry.querySelector('[data-timer]');
    let left = SHOW_SECONDS;
    timer.hidden = false;
    timer.textContent = 'si nasconde tra ' + left + ' s';
    clearInterval(timers.get(entry));
    timers.set(entry, setInterval(() => {
      left -= 1;
      if (left <= 0) hide(entry);
      else timer.textContent = 'si nasconde tra ' + left + ' s';
    }, 1000));
  }

  function askPassword(message) {
    return new Promise((resolve) => {
      errorBox.hidden = !message;
      errorBox.textContent = message || '';
      passwordInput.value = '';
      const form = dialog.querySelector('form');
      const done = (value) => {
        form.removeEventListener('submit', onSubmit);
        dialog.removeEventListener('close', onClose);
        resolve(value);
      };
      const onSubmit = () => done(passwordInput.value);
      const onClose = () => done(null);
      form.addEventListener('submit', onSubmit);
      dialog.addEventListener('close', onClose);
      dialog.showModal();
      passwordInput.focus();
    });
  }
  dialog.querySelector('[data-cancel]').addEventListener('click', () => dialog.close());

  async function reveal(entry, password) {
    const body = new URLSearchParams({ _token: token });
    if (password) body.set('password', password);
    let response, data;
    try {
      response = await fetch(entry.dataset.url, { method: 'POST', body, credentials: 'same-origin', cache: 'no-store', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
      data = await response.json();
    } catch (e) {
      alert('Non è stato possibile leggere la password. Ricarica la pagina e riprova.');
      return;
    }
    if (data.needPassword) {
      const typed = await askPassword(data.error);
      passwordInput.value = '';
      if (typed) await reveal(entry, typed);
      return;
    }
    if (!response.ok || typeof data.secret !== 'string') {
      alert(data.error || 'Non è stato possibile leggere la password.');
      return;
    }
    show(entry, data);
  }

  box.addEventListener('click', (e) => {
    const entry = e.target.closest('[data-entry]');
    if (!entry) return;
    if (e.target.closest('[data-show]')) {
      if (entry.querySelector('[data-value]').hidden) reveal(entry); else hide(entry);
    } else if (e.target.closest('[data-copy]')) {
      const button = e.target.closest('[data-copy]');
      navigator.clipboard.writeText(entry.querySelector('[data-value]').textContent).then(() => {
        button.textContent = 'Copiata';
        setTimeout(() => { button.textContent = 'Copia'; }, 1500);
      });
    }
  });
  // Uscendo dalla scheda o dalla pagina le password tornano nascoste
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) box.querySelectorAll('[data-entry]').forEach(hide);
  });
})();
