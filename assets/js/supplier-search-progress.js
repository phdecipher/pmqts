(() => {
  const forms = document.querySelectorAll('.gemini-search-form');
  const progress = document.getElementById('geminiSearchProgress');
  const label = document.getElementById('geminiSearchProgressLabel');
  const cancel = document.getElementById('cancelSupplierSearch');
  const cancelled = document.getElementById('supplierSearchCancelled');
  if (!forms.length || !progress || !label || !cancel || !cancelled) return;

  const labels = [
    'Getting the shopping list ready...',
    'Browsing virtual storefronts...',
    'Imagining a chat with the clerks...',
    'Checking the digital shelves...',
    'Taking a stroll through the online marketplace...',
    'Peeking into another virtual shop...',
    'Looking around the virtual aisles...',
    'Keeping an eye out for possibilities...',
    'Giving the shopping list another look...',
    'Wandering past a few more storefronts...',
    'Picturing a friendly shopkeeper...',
    'Seeing what the online market has to offer...',
    'Taking the scenic route through the aisles...',
    'Window-shopping from the comfort of your desk...',
    'Making room in the virtual shopping cart...',
    'Hunting around for more options...',
    'Following a trail of virtual price tags...',
    'Browsing one more imaginary aisle...',
    'Gathering possible offers...',
    'Putting together the shopping notes...',
    'Making the rounds in the marketplace...',
    'Still searching for useful sources...',
  ];
  let submitting = false;
  let timer;
  let activeForm;
  let requestId = 0;

  const reset = () => {
    window.clearInterval(timer);
    submitting = false;
    progress.hidden = true;
    forms.forEach((form) => {
      form.removeAttribute('aria-busy');
      form.querySelector('button[type="submit"]').disabled = false;
    });
  };

  cancel.addEventListener('click', () => {
    if (!submitting) return;
    requestId++;
    window.stop();
    reset();
    cancelled.hidden = false;
    activeForm.querySelector('button[type="submit"]').focus();
  });

  forms.forEach((form) => {
    form.addEventListener('submit', (event) => {
      if (submitting) {
        event.preventDefault();
        return;
      }
      event.preventDefault();
      submitting = true;
      activeForm = form;
      const currentRequest = ++requestId;
      let step = 0;
      label.textContent = labels[step];
      label.removeAttribute('data-animation');
      progress.hidden = false;
      cancelled.hidden = true;
      form.setAttribute('aria-busy', 'true');
      forms.forEach((searchForm) => {
        searchForm.querySelector('button[type="submit"]').disabled = true;
      });
      timer = window.setInterval(() => {
        step = (step + 1) % labels.length;
        label.textContent = labels[step];
        label.setAttribute('data-animation', step % 2 ? 'odd' : 'even');
      }, 5000);
      window.requestAnimationFrame(() => {
        window.setTimeout(() => {
          if (submitting && currentRequest === requestId) form.submit();
        }, 0);
      });
    });
  });

  window.addEventListener('pageshow', () => {
    requestId++;
    reset();
  });
})();
