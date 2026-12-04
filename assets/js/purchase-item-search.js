(() => {
  const select = document.getElementById('purchaseItem');
  const search = document.getElementById('purchaseItemSearch');
  const input = document.getElementById('purchaseItemFilter');
  const list = document.getElementById('purchaseItemOptions');
  const status = document.getElementById('purchaseItemSearchStatus');
  const label = document.querySelector('label[for="purchaseItem"]');
  const toggle = search && search.querySelector('.purchase-item-toggle');
  if (!select || !search || !input || !list || !status || !label || !toggle) return;

  const options = [...select.options].filter((option) => option.value).map((option) => ({
    value: option.value,
    label: option.dataset.available !== undefined
      ? option.value.slice('inventory:'.length) : option.textContent.trim(),
    available: option.dataset.available,
  }));
  let visible = [];
  let active = -1;
  let editing = false;

  const close = () => {
    list.hidden = true;
    input.setAttribute('aria-expanded', 'false');
    toggle.setAttribute('aria-expanded', 'false');
    input.removeAttribute('aria-activedescendant');
    active = -1;
  };
  const setActive = (index) => {
    active = index;
    list.querySelectorAll('[role="option"]').forEach((element, i) => {
      element.classList.toggle('is-active', i === index);
    });
    if (index < 0) {
      input.removeAttribute('aria-activedescendant');
    } else {
      const element = document.getElementById('purchaseItemOption' + index);
      input.setAttribute('aria-activedescendant', element.id);
      element.scrollIntoView({ block: 'nearest' });
    }
  };
  const render = () => {
    const query = editing ? input.value.trim().toLocaleLowerCase() : '';
    const inventory = options.filter((option) => option.value !== 'custom' && option.label.toLocaleLowerCase().includes(query));
    const custom = options.find((option) => option.value === 'custom');
    visible = custom ? [...inventory, custom] : inventory;
    const fragment = document.createDocumentFragment();
    if (!inventory.length) {
      const empty = document.createElement('div');
      empty.className = 'purchase-item-empty';
      empty.textContent = 'No matching inventory items.';
      fragment.append(empty);
    }
    visible.forEach((option, index) => {
      const element = document.createElement('div');
      element.id = 'purchaseItemOption' + index;
      element.className = 'purchase-item-option' + (option.value === 'custom' ? ' is-custom' : '');
      element.dataset.index = String(index);
      element.setAttribute('role', 'option');
      element.setAttribute('aria-selected', String(option.value === select.value));
      const name = document.createElement('span');
      name.textContent = option.value === 'custom' ? '+ ' + option.label : option.label;
      element.append(name);
      if (option.available !== undefined) {
        const available = document.createElement('span');
        available.className = 'purchase-item-available';
        available.textContent = option.available + ' available';
        element.append(available);
      }
      fragment.append(element);
    });
    list.replaceChildren(fragment);
    status.textContent = `${inventory.length} matching inventory ${inventory.length === 1 ? 'item' : 'items'}.`;
    active = -1;
    input.removeAttribute('aria-activedescendant');
  };
  const open = () => {
    render();
    list.hidden = false;
    input.setAttribute('aria-expanded', 'true');
    toggle.setAttribute('aria-expanded', 'true');
  };
  const choose = (index) => {
    const option = visible[index];
    if (!option) return;
    select.value = option.value;
    input.value = option.label;
    input.setCustomValidity('');
    editing = false;
    select.dispatchEvent(new Event('change', { bubbles: true }));
    close();
    if (option.value === 'custom') document.getElementById('customPurchaseItem').focus();
    else input.focus();
  };

  const initial = options.find((option) => option.value === select.value);
  input.value = initial ? initial.label : '';
  input.required = true;
  input.setCustomValidity(initial ? '' : 'Select an item from the list.');
  label.htmlFor = input.id;
  select.required = false;
  select.hidden = true;
  search.hidden = false;

  input.addEventListener('click', () => { if (list.hidden) open(); });
  input.addEventListener('input', () => {
    editing = true;
    if (select.value) {
      select.value = '';
      select.dispatchEvent(new Event('change', { bubbles: true }));
    }
    input.setCustomValidity('Select an item from the list.');
    open();
  });
  input.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      if (list.hidden) open();
      if (visible.length) setActive(event.key === 'ArrowDown'
        ? Math.min(active + 1, visible.length - 1) : active < 0 ? visible.length - 1 : Math.max(active - 1, 0));
    } else if (event.key === 'Enter' && !list.hidden) {
      event.preventDefault();
      if (active >= 0) choose(active);
    } else if (event.key === 'Escape' && !list.hidden) {
      event.preventDefault();
      event.stopPropagation();
      close();
    } else if (event.key === 'Tab') {
      close();
    }
  });
  toggle.addEventListener('mousedown', (event) => event.preventDefault());
  toggle.addEventListener('click', () => {
    if (list.hidden) open();
    else close();
    input.focus();
  });
  list.addEventListener('mousedown', (event) => event.preventDefault());
  list.addEventListener('click', (event) => {
    const option = event.target.closest('[role="option"]');
    if (option && list.contains(option)) choose(Number(option.dataset.index));
  });
  document.addEventListener('pointerdown', (event) => {
    if (!search.contains(event.target)) close();
  });
})();
