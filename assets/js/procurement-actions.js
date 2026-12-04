(() => {
  const menus = document.querySelectorAll('.procurement-action-menu');
  if (!menus.length) return;

  const positionMenu = (menu) => {
    const button = menu.querySelector('summary').getBoundingClientRect();
    const list = menu.querySelector('.procurement-action-list');
    const bounds = list.getBoundingClientRect();
    const gap = 8;
    const left = Math.max(gap, Math.min(button.right - bounds.width, window.innerWidth - bounds.width - gap));
    const below = button.bottom + gap;
    const top = below + bounds.height <= window.innerHeight - gap
      ? below
      : Math.max(gap, button.top - bounds.height - gap);
    list.style.left = `${left}px`;
    list.style.top = `${top}px`;
  };

  menus.forEach((menu) => {
    menu.classList.add('is-floating');
    menu.addEventListener('toggle', () => {
      if (menu.open) {
        menus.forEach((other) => { if (other !== menu) other.open = false; });
        const section = menu.closest('section.section');
        if (section) section.classList.add('procurement-menu-ready');
        const body = menu.closest('tbody');
        if (body) body.classList.remove('table-pagination-transition');
        positionMenu(menu);
      }
    });
    menu.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && menu.open) {
        event.preventDefault();
        menu.open = false;
        menu.querySelector('summary').focus();
      }
    });
  });

  document.addEventListener('click', (event) => {
    const progress = document.getElementById('geminiSearchProgress');
    if (progress && (!progress.hidden || progress.contains(event.target))) return;
    menus.forEach((menu) => { if (!menu.contains(event.target)) menu.open = false; });
  });

  const reposition = () => {
    menus.forEach((menu) => {
      if (!menu.open) return;
      const button = menu.querySelector('summary').getBoundingClientRect();
      const progress = document.getElementById('geminiSearchProgress');
      if ((button.bottom <= 0 || button.top >= window.innerHeight) && (!progress || progress.hidden)) {
        menu.open = false;
        return;
      }
      positionMenu(menu);
    });
  };
  window.addEventListener('resize', reposition);
  document.addEventListener('scroll', reposition, true);
})();
