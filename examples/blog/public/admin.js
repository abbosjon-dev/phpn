// Admin pages: confirm deletions, live Markdown preview in the editor.
'use strict';

document.querySelectorAll('form[data-confirm]').forEach((form) => {
  form.addEventListener('submit', (event) => {
    if (!window.confirm(form.dataset.confirm)) {
      event.preventDefault();
    }
  });
});

const body = document.querySelector('textarea[data-preview]');
if (body) {
  const target = document.querySelector(body.dataset.preview);
  let timer = 0;
  let sent = 0;
  body.addEventListener('input', () => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
      const id = ++sent;
      const response = await fetch('/admin/preview', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': body.dataset.csrf },
        body: new URLSearchParams({ body: body.value }),
        credentials: 'same-origin',
      });
      if (response.ok && id === sent) {
        target.innerHTML = await response.text(); // the server's Markdown renderer escapes raw HTML
      }
    }, 250);
  });
}
