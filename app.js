
document.addEventListener('DOMContentLoaded', () => {
  const toggle = document.getElementById('filterToggle');
  const panel = document.getElementById('filterPanel');
  if (toggle && panel) toggle.addEventListener('click', () => panel.classList.toggle('expanded'));
  document.querySelectorAll('[data-favorite]').forEach(btn => {
    btn.addEventListener('click', () => {
      btn.classList.toggle('is-favorite');
      btn.textContent = btn.classList.contains('is-favorite') ? '♥' : '♡';
    });
  });
});

