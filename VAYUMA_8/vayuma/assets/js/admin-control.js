(() => {
  const sidebar = document.getElementById('adminNavigation');
  const open = document.querySelector('[data-admin-open]');
  const close = document.querySelector('[data-admin-close]');
  if (!sidebar || !open || !close) return;
  const setOpen = (value) => {
    sidebar.classList.toggle('is-open', value);
    close.hidden = !value;
    open.setAttribute('aria-expanded', value ? 'true' : 'false');
    document.body.classList.toggle('admin-nav-open', value);
    if (value) sidebar.querySelector('a')?.focus();
    else open.focus();
  };
  open.addEventListener('click', () => setOpen(true));
  close.addEventListener('click', () => setOpen(false));
  sidebar.addEventListener('click', (event) => {
    if (event.target.closest('a') && window.matchMedia('(max-width: 760px)').matches) setOpen(false);
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && sidebar.classList.contains('is-open')) setOpen(false);
  });
})();
