(() => {
  let modalEl;
  let modal;
  let resolver;

  const ensure = () => {
    if (modalEl) return;
    modalEl = document.createElement('div');
    modalEl.className = 'modal fade';
    modalEl.tabIndex = -1;
    modalEl.setAttribute('aria-hidden', 'true');
    modalEl.innerHTML = '<div class="modal-dialog modal-dialog-centered"><div class="modal-content text-center p-3 border-0 shadow">'
      + '<div class="modal-body"><i class="bi fs-1" data-role="icon"></i><h5 class="mt-2" data-role="title"></h5><p class="text-muted mb-0" data-role="message"></p></div>'
      + '<div class="d-flex justify-content-center gap-2 pb-2"><button type="button" class="btn btn-secondary" data-role="cancel">Cancel</button><button type="button" class="btn" data-role="ok"></button></div>'
      + '</div></div>';
    document.body.appendChild(modalEl);
    modal = new bootstrap.Modal(modalEl);
    const done = (value) => {
      const resolve = resolver;
      resolver = null;
      if (resolve) resolve(value);
      modal.hide();
    };
    modalEl.querySelector('[data-role="ok"]').addEventListener('click', () => done(true));
    modalEl.querySelector('[data-role="cancel"]').addEventListener('click', () => done(false));
    modalEl.addEventListener('hidden.bs.modal', () => {
      if (resolver) { resolver(false); resolver = null; }
    });
  };

  const open = ({ icon, title, message, confirm, style, cancel }) => {
    ensure();
    const part = (role) => modalEl.querySelector('[data-role="' + role + '"]');
    part('icon').className = 'bi fs-1 ' + icon;
    part('title').textContent = title;
    part('message').textContent = message || '';
    part('message').hidden = !message;
    part('ok').className = 'btn ' + style;
    part('ok').textContent = confirm;
    part('cancel').hidden = !cancel;
    if (resolver) resolver(false);
    return new Promise((resolve) => { resolver = resolve; modal.show(); });
  };

  window.appAlert = (message, title = 'Heads up') => open({
    icon: 'bi-exclamation-circle text-warning', title, message, confirm: 'OK', style: 'btn-primary', cancel: false,
  });

  document.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!form.matches || !form.matches('form[data-dialog-title]') || form.dataset.dialogOk) return;
    event.preventDefault();
    const submitter = event.submitter;
    const ok = await open({
      icon: form.dataset.dialogIcon || 'bi-question-circle text-primary',
      title: form.dataset.dialogTitle,
      message: form.dataset.dialogMessage,
      confirm: form.dataset.dialogConfirm || 'Confirm',
      style: form.dataset.dialogStyle || 'btn-primary',
      cancel: true,
    });
    if (!ok) return;
    form.dataset.dialogOk = '1';
    form.requestSubmit(submitter);
  });
})();
