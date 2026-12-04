(() => {
  document.querySelectorAll('[data-paginate]').forEach((table) => {
    const isTable = table.tagName === 'TABLE';
    const body = isTable ? table.tBodies[0] : table;
    const head = isTable && table.tHead ? table.tHead.rows[0] : null;
    if (!body || (isTable && !head)) return;
    const rows = isTable ? [...body.rows].filter((row) => row.cells.length === head.cells.length)
      : [...body.children].filter((item) => item.hasAttribute('data-search-text'));
    if (!rows.length) return;
    const dataRows = new Set(rows);

    let pageSize = 10;
    const filter = table.dataset.filter ? document.getElementById(table.dataset.filter) : null;
    const controls = document.createElement('div');
    controls.className = 'table-pagination mt-3';
    const info = document.createElement('span');
    info.className = 'table-pagination-info';
    info.setAttribute('role', 'status');
    const sizeLabel = document.createElement('label');
    sizeLabel.className = 'table-pagination-size';
    sizeLabel.append(document.createTextNode(table.dataset.pageSizeLabel || 'Rows per page'));
    const sizeSelect = document.createElement('select');
    sizeSelect.className = 'form-select form-select-sm w-auto';
    [10, 25, 50, 100].forEach((size) => {
      const option = document.createElement('option');
      option.value = String(size);
      option.textContent = String(size);
      sizeSelect.append(option);
    });
    const allOption = document.createElement('option');
    allOption.value = 'all';
    allOption.textContent = 'All';
    sizeSelect.append(allOption);
    sizeSelect.value = '10';
    sizeLabel.append(sizeSelect);
    const nav = document.createElement('nav');
    nav.setAttribute('aria-label', table.dataset.paginationLabel || 'Table pagination');
    nav.className = 'table-pagination-nav';
    const previous = document.createElement('button');
    previous.type = 'button';
    previous.className = 'table-pagination-button table-pagination-previous';
    previous.textContent = 'Previous';
    const pageInfo = document.createElement('span');
    pageInfo.className = 'table-pagination-page';
    const next = document.createElement('button');
    next.type = 'button';
    next.className = 'table-pagination-button table-pagination-next';
    next.textContent = 'Next';
    nav.append(previous, pageInfo, next);
    controls.append(sizeLabel, info, nav);
    const container = isTable && table.parentElement.classList.contains('table-responsive') ? table.parentElement : table;

    const empty = document.createElement(isTable ? 'tr' : 'p');
    empty.hidden = true;
    if (isTable) {
      const emptyCell = document.createElement('td');
      emptyCell.colSpan = head.cells.length;
      emptyCell.className = 'text-center text-muted py-4';
      emptyCell.textContent = 'No matching results.';
      empty.append(emptyCell);
      body.append(empty);
      container.insertAdjacentElement('afterend', controls);
    } else {
      empty.className = 'text-center text-muted py-4';
      empty.textContent = 'No matching results.';
      container.insertAdjacentElement('afterend', empty);
      empty.insertAdjacentElement('afterend', controls);
    }
    let page = 1;

    const render = () => {
      const query = filter ? filter.value.toLocaleLowerCase().trim() : '';
      const terms = table.dataset.filterColumns === 'first' ? (query ? [query] : []) : query.split(/\s+/).filter(Boolean);
      const ordered = [...(isTable ? body.rows : body.children)].filter((row) => dataRows.has(row));
      const matches = ordered.filter((row) => {
        if (!isTable) return terms.every((term) => row.dataset.searchText.toLocaleLowerCase().includes(term));
        const cells = table.dataset.filterColumns === 'first' ? [...row.cells].slice(0, 1)
          : table.dataset.filterColumns === 'exclude-last' ? [...row.cells].slice(0, -1) : [...row.cells];
        const text = cells.map((cell) => cell.textContent).join(' ').toLocaleLowerCase();
        return terms.every((term) => text.includes(term));
      });
      const pages = Math.max(1, Math.ceil(matches.length / pageSize));
      page = Math.min(page, pages);
      const start = (page - 1) * pageSize;
      const visible = new Set(matches.slice(start, start + pageSize));
      rows.forEach((row) => { row.hidden = !visible.has(row); });
      empty.hidden = matches.length > 0;
      info.textContent = matches.length ? `Showing ${start + 1}–${Math.min(start + pageSize, matches.length)} of ${matches.length}` : 'No matching results';
      pageInfo.textContent = `Page ${page} of ${pages}`;
      nav.hidden = pages <= 1;
      previous.disabled = page === 1;
      next.disabled = page === pages;
    };

    const changePage = (direction) => {
      page += direction;
      render();
      body.classList.remove('table-pagination-transition');
      void body.offsetWidth;
      body.classList.add('table-pagination-transition');
    };
    previous.addEventListener('click', () => { if (!previous.disabled) changePage(-1); });
    next.addEventListener('click', () => { if (!next.disabled) changePage(1); });
    sizeSelect.addEventListener('change', () => {
      pageSize = sizeSelect.value === 'all' ? Math.max(rows.length, 1) : Number(sizeSelect.value);
      page = 1;
      render();
    });
    if (filter) filter.addEventListener('input', () => { page = 1; render(); });
    table.addEventListener('table:sorted', () => { page = 1; render(); });
    render();
  });
})();
