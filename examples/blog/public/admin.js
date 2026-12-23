// Admin pages: confirm deletions, live Markdown preview, image uploads and autosave in the editor, the gallery's
// order, the bulk-action bar of the post list.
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

// Inserts text into the editor at the cursor (or replaces the selection) and refreshes the preview.
function insertIntoBody(text) {
  if (!body) {
    return;
  }
  const start = body.selectionStart ?? body.value.length;
  const end = body.selectionEnd ?? start;
  const before = body.value.slice(0, start);
  const after = body.value.slice(end);
  const block = (before === '' || before.endsWith('\n\n') ? '' : before.endsWith('\n') ? '\n' : '\n\n') + text + (after.startsWith('\n') ? '\n' : '\n\n');
  body.value = before + block + after;
  body.selectionStart = body.selectionEnd = before.length + block.length;
  body.focus();
  body.dispatchEvent(new Event('input', { bubbles: true }));
}

// Image uploads: the form posts multipart/form-data like it does without JavaScript, but through fetch(), so the
// editor keeps its unsaved text; the answer's Markdown goes in at the cursor. Dropping an image on the text works too.
const uploadForm = document.getElementById('upload-form');
if (uploadForm) {
  const status = document.getElementById('upload-status');
  const list = document.getElementById('image-list');
  const fileInput = uploadForm.querySelector('input[type=file]');
  const token = uploadForm.querySelector('input[name=_token]').value;
  const addInsertButton = (button) => {
    button.hidden = false;
    button.addEventListener('click', () => insertIntoBody(button.dataset.markdown));
  };
  list.querySelectorAll('button.insert-image').forEach(addInsertButton);

  const upload = async (file) => {
    if (file.size > Number(uploadForm.dataset.max)) {
      status.textContent = uploadForm.dataset.tooLarge;
      status.className = 'upload-status error';
      return;
    }
    const data = new FormData();
    data.append('post', uploadForm.querySelector('input[name=post]').value);
    data.append('image', file, file.name);
    status.textContent = uploadForm.dataset.uploading;
    status.className = 'upload-status';
    try {
      const response = await fetch(uploadForm.action, {
        method: 'POST', body: data, credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-CSRF-Token': token },
      });
      const json = await response.json();
      if (!response.ok) {
        throw new Error(json.error || response.statusText);
      }
      insertIntoBody(json.markdown);
      const item = document.createElement('li');
      const img = document.createElement('img');
      Object.assign(img, { src: json.url, alt: json.alt, width: json.width, height: json.height });
      const label = document.createElement('span');
      const name = document.createElement('strong');
      name.textContent = json.alt;
      const code = document.createElement('code');
      code.textContent = json.markdown;
      label.append(name, document.createElement('br'), code);
      const button = document.createElement('button');
      Object.assign(button, { type: 'button', className: 'link insert-image', textContent: uploadForm.dataset.insert });
      button.dataset.markdown = json.markdown;
      addInsertButton(button);
      item.append(img, label, button);
      list.append(item);
      status.textContent = uploadForm.dataset.inserted;
      uploadForm.reset();
    } catch (error) {
      status.textContent = error.message;
      status.className = 'upload-status error';
    }
  };
  uploadForm.addEventListener('submit', (event) => {
    event.preventDefault();
    if (fileInput.files.length > 0) {
      upload(fileInput.files[0]);
    }
  });
  if (body) {
    body.addEventListener('dragover', (event) => event.preventDefault());
    body.addEventListener('drop', (event) => {
      const file = [...(event.dataTransfer?.files ?? [])].find((f) => f.type.startsWith('image/'));
      if (file) {
        event.preventDefault();
        upload(file);
      }
    });
  }
}

// Status and schedule: the time field matters only for "Scheduled"; under it, the time in the reader's own zone
// (the server stores and shows UTC).
const publishAt = document.querySelector('input[name=publish_at]');
if (publishAt) {
  const hint = document.getElementById('publish-at-local');
  const radios = [...document.querySelectorAll('input[name=status]')];
  const update = () => {
    const scheduled = radios.some((r) => r.checked && r.value === 'scheduled');
    publishAt.closest('label').classList.toggle('muted', !scheduled);
    publishAt.required = scheduled;
    if (publishAt.value) {
      const local = new Date(publishAt.value + ':00Z');
      if (!Number.isNaN(local.getTime())) {
        hint.textContent = publishAt.dataset.local.replace('{time}', local.toLocaleString(document.documentElement.lang,
          { dateStyle: 'medium', timeStyle: 'short' }));
      }
    }
  };
  radios.forEach((r) => r.addEventListener('change', update));
  publishAt.addEventListener('input', () => {
    if (publishAt.value) {
      radios.forEach((r) => { r.checked = r.value === 'scheduled'; });
    }
    update();
  });
  update();
}

// Autosave: every 5 seconds (when something changed) and when a field loses focus, the editor's fields go to
// /admin/drafts. Saving the form itself is untouched: without JavaScript it posts as always.
const editor = document.querySelector('form[data-autosave]');
if (editor) {
  const indicator = document.getElementById('autosave');
  const token = editor.querySelector('input[name=_token]').value;
  // the text fields only: the cover image goes with the form itself
  const snapshot = () => new URLSearchParams([...new FormData(editor)].filter(([, value]) => typeof value === 'string')).toString();
  let saved = snapshot();
  let busy = false;
  let stopped = false;
  const save = async () => {
    const current = snapshot();
    if (stopped || busy || current === saved) {
      return;
    }
    busy = true;
    indicator.textContent = editor.dataset.saving;
    indicator.classList.remove('error');
    try {
      const response = await fetch(editor.dataset.autosave, {
        method: 'POST', body: current, credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json', 'X-CSRF-Token': token },
      });
      if (!response.ok) {
        throw new Error(String(response.status));
      }
      const json = await response.json();
      saved = current;
      const time = new Date(json.saved_at).toLocaleTimeString(document.documentElement.lang, { hour: '2-digit', minute: '2-digit', second: '2-digit' });
      indicator.textContent = editor.dataset.saved.replace('{time}', time);
    } catch (error) {
      indicator.textContent = editor.dataset.failed;
      indicator.classList.add('error');
    } finally {
      busy = false;
    }
  };
  setInterval(save, 5000);
  editor.addEventListener('focusout', save);
  document.addEventListener('visibilitychange', () => document.visibilityState === 'hidden' && save());
  editor.addEventListener('submit', () => { stopped = true; });
}

// Bulk actions (the post list, the comment queue): the bar counts the ticked rows, "select all" ticks the page, the
// tag field shows for "Add a tag". The server asks for confirmation on a page of its own, so all of this works
// without JavaScript too.
document.querySelectorAll('form.bulk-bar[id]').forEach((bulk) => {
  const boxes = [...document.querySelectorAll(`input[name="ids[]"][form="${bulk.id}"]`)];
  const all = document.getElementById('bulk-all') && bulk.id === 'bulk' ? document.getElementById('bulk-all') : bulk.querySelector('.bulk-all');
  const count = bulk.querySelector('.bulk-count');
  const action = bulk.querySelector('select[name=action]');
  const tag = bulk.querySelector('.bulk-tag');
  const apply = bulk.querySelector('button');
  const update = () => {
    const n = boxes.filter((b) => b.checked).length;
    count.textContent = bulk.dataset.count.replace('{n}', String(n));
    bulk.classList.toggle('active', n > 0);
    apply.disabled = n === 0;
    if (all) {
      all.checked = n > 0 && n === boxes.length;
      all.indeterminate = n > 0 && n < boxes.length;
    }
    boxes.forEach((b) => b.closest('tr, li').classList.toggle('selected', b.checked));
    if (tag) {
      tag.hidden = action.value !== 'tag';
      tag.querySelector('input').required = action.value === 'tag';
    }
  };
  if (all) {
    all.hidden = boxes.length === 0;
    all.addEventListener('change', () => { boxes.forEach((b) => { b.checked = all.checked; }); update(); });
  }
  boxes.forEach((b) => b.addEventListener('change', update));
  action.addEventListener('change', update);
  update();
});

// Gallery order: arrows and drag and drop move the rows; the position fields follow, so "Save the gallery" posts
// the order (without JavaScript the numbers are typed instead).
const galleryList = document.getElementById('gallery-list');
if (galleryList) {
  const form = document.getElementById('gallery-form');
  const renumber = () => {
    [...galleryList.children].forEach((li, i) => { li.querySelector('input[type=number]').value = String(i + 1); });
    let note = form.querySelector('.moved');
    if (!note) {
      note = document.createElement('p');
      note.className = 'moved hint';
      note.setAttribute('role', 'status');
      form.querySelector('.form-actions').before(note);
    }
    note.textContent = form.dataset.moved;
  };
  let dragged = null;
  [...galleryList.children].forEach((li) => {
    li.querySelector('.move').hidden = false;
    li.querySelector('.position').classList.add('js-hidden');
    li.draggable = true;
    li.querySelector('.move-up').addEventListener('click', () => {
      if (li.previousElementSibling) {
        li.previousElementSibling.before(li);
        renumber();
        li.querySelector('.move-up').focus();
      }
    });
    li.querySelector('.move-down').addEventListener('click', () => {
      if (li.nextElementSibling) {
        li.nextElementSibling.after(li);
        renumber();
        li.querySelector('.move-down').focus();
      }
    });
    li.addEventListener('dragstart', (event) => {
      dragged = li;
      li.classList.add('dragging');
      event.dataTransfer.effectAllowed = 'move';
    });
    li.addEventListener('dragend', () => {
      li.classList.remove('dragging');
      dragged = null;
    });
    li.addEventListener('dragover', (event) => {
      if (!dragged || dragged === li) {
        return;
      }
      event.preventDefault();
      const box = li.getBoundingClientRect();
      const after = event.clientY > box.top + box.height / 2;
      if (after ? li.nextElementSibling !== dragged : li.previousElementSibling !== dragged) {
        (after ? li.after(dragged) : li.before(dragged));
        renumber();
      }
    });
  });
}
