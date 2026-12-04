(() => {
  const table = document.getElementById('supplierOffersTable');
  if (!table) return;

  const body = table.tBodies[0];
  const rows = [...body.rows].filter((row) => row.cells.length === table.tHead.rows[0].cells.length);
  const buttons = [...table.querySelectorAll('.supplier-sort')];
  const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

  buttons.forEach((button) => {
    button.addEventListener('click', () => {
      const header = button.closest('th');
      const index = header.cellIndex;
      const ascending = header.getAttribute('aria-sort') !== 'ascending';
      buttons.forEach((other) => {
        other.closest('th').setAttribute('aria-sort', 'none');
        other.querySelector('span').textContent = '↕';
      });
      header.setAttribute('aria-sort', ascending ? 'ascending' : 'descending');
      button.querySelector('span').textContent = ascending ? '▲' : '▼';
      rows.sort((a, b) => {
        const left = a.cells[index];
        const right = b.cells[index];
        if (button.dataset.sort === 'number') {
          const x = left.dataset.sortValue;
          const y = right.dataset.sortValue;
          if (x === '' || y === '') return x === y ? 0 : x === '' ? 1 : -1;
          return (ascending ? 1 : -1) * (Number(x) - Number(y));
        }
        return (ascending ? 1 : -1) * collator.compare(left.textContent.trim(), right.textContent.trim());
      });
      rows.forEach((row) => body.appendChild(row));
      table.dispatchEvent(new Event('table:sorted'));
    });
  });
})();
