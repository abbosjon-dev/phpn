// The post gallery's lightbox: a click on a picture opens it large in a <dialog> with the alt text, the position,
// previous / next (buttons, arrow keys, swipes) and close (button, Escape, a click beside the picture). Without
// JavaScript the links open the large picture itself. No libraries.
'use strict';

const gallery = document.querySelector('section.gallery');
if (gallery && typeof HTMLDialogElement === 'function') {
  const links = [...gallery.querySelectorAll('a[data-lightbox]')];
  const dialog = document.createElement('dialog');
  dialog.className = 'lightbox';
  dialog.setAttribute('aria-label', gallery.querySelector('h2').firstChild.textContent.trim());
  const figure = document.createElement('figure');
  const image = document.createElement('img');
  const caption = document.createElement('figcaption');
  const counter = document.createElement('span');
  counter.className = 'lightbox-counter';
  const text = document.createElement('span');
  caption.append(counter, text);
  figure.append(image, caption);
  const button = (name, label, symbol) => {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = `lightbox-${name}`;
    b.setAttribute('aria-label', label);
    b.textContent = symbol;
    return b;
  };
  const close = button('close', gallery.dataset.close, '×');
  const prev = button('prev', gallery.dataset.prev, '‹');
  const next = button('next', gallery.dataset.next, '›');
  dialog.append(figure, prev, next, close);
  document.body.append(dialog);

  let current = 0;
  const show = (index) => {
    current = (index + links.length) % links.length;
    const link = links[current];
    const thumb = link.querySelector('img');
    image.src = link.href;
    image.alt = thumb.alt;
    image.width = Number(thumb.getAttribute('width'));
    image.height = Number(thumb.getAttribute('height'));
    counter.textContent = gallery.dataset.counter.replace('{n}', String(current + 1)).replace('{total}', String(links.length));
    text.textContent = thumb.alt;
    prev.hidden = next.hidden = links.length < 2;
    // the neighbours load while this one is looked at
    [current - 1, current + 1].forEach((i) => { new Image().src = links[(i + links.length) % links.length].href; });
  };

  links.forEach((link, i) => link.addEventListener('click', (event) => {
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
      return; // a new tab: the browser's own way
    }
    event.preventDefault();
    show(i);
    dialog.showModal();
    close.focus();
  }));
  prev.addEventListener('click', () => show(current - 1));
  next.addEventListener('click', () => show(current + 1));
  close.addEventListener('click', () => dialog.close());
  dialog.addEventListener('click', (event) => {
    if (event.target === dialog) {
      dialog.close(); // the backdrop
    }
  });
  dialog.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowLeft') {
      show(current - 1);
    } else if (event.key === 'ArrowRight') {
      show(current + 1);
    }
  });
  let startX = null;
  dialog.addEventListener('touchstart', (event) => { startX = event.touches[0].clientX; }, { passive: true });
  dialog.addEventListener('touchend', (event) => {
    const dx = startX === null ? 0 : event.changedTouches[0].clientX - startX;
    if (Math.abs(dx) > 50) {
      show(current + (dx < 0 ? 1 : -1));
    }
    startX = null;
  });
  // back to the picture that was open
  dialog.addEventListener('close', () => links[current].focus());
}
