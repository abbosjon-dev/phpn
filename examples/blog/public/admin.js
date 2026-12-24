// Admin pages: confirm deletions, live Markdown preview, the editor's language tabs, image uploads and autosave in
// the editor, the gallery's order, the bulk-action bar of the post list, the publishing calendar.
'use strict';

document.querySelectorAll('form[data-confirm]').forEach((form) => {
  form.addEventListener('submit', (event) => {
    if (!window.confirm(form.dataset.confirm)) {
      event.preventDefault();
    }
  });
});

// the default language's text (images are inserted there); every text with a preview gets it live
const body = document.querySelector('textarea[data-preview]');
document.querySelectorAll('textarea[data-preview]').forEach((area) => {
  const target = document.querySelector(area.dataset.preview);
  let timer = 0;
  let sent = 0;
  area.addEventListener('input', () => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
      const id = ++sent;
      const response = await fetch('/admin/preview', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': area.dataset.csrf },
        body: new URLSearchParams({ body: area.value }),
        credentials: 'same-origin',
      });
      if (response.ok && id === sent) {
        target.innerHTML = await response.text(); // the server's Markdown renderer escapes raw HTML
      }
    }, 250);
  });
});

// Language tabs of the editor (WAI-ARIA tabs: arrow keys, Home, End). Without JavaScript every language's fields
// are shown one after the other. A field the browser finds invalid opens its tab.
const tabList = document.querySelector('[data-tabs]');
if (tabList) {
  const tabs = [...tabList.querySelectorAll('[role=tab]')];
  const panels = tabs.map((tab) => document.getElementById(tab.getAttribute('aria-controls')));
  const select = (index, focus) => {
    tabs.forEach((tab, i) => {
      const on = i === index;
      tab.setAttribute('aria-selected', on ? 'true' : 'false');
      tab.tabIndex = on ? 0 : -1;
      panels[i].hidden = !on;
    });
    if (focus) {
      tabs[index].focus();
    }
  };
  tabList.hidden = false;
  panels.forEach((panel) => panel.querySelector('.panel-heading')?.classList.add('js-hidden'));
  const fromHash = tabs.findIndex((tab) => `#${tab.getAttribute('aria-controls')}` === window.location.hash);
  select(fromHash >= 0 ? fromHash : Math.max(0, tabs.findIndex((tab) => tab.getAttribute('aria-selected') === 'true')), false);
  tabs.forEach((tab, i) => {
    tab.addEventListener('click', () => select(i, false));
    tab.addEventListener('keydown', (event) => {
      const next = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 }[event.key];
      if (next !== undefined) {
        event.preventDefault();
        select((next + tabs.length) % tabs.length, true);
      }
    });
  });
  panels.forEach((panel, i) => panel.addEventListener('invalid', () => { if (panel.hidden) { select(i, false); } }, true));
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
// (the field is in the site's time zone, Admin, Settings).
const publishAt = document.querySelector('input[name=publish_at]');
if (publishAt) {
  const hint = document.getElementById('publish-at-local');
  const radios = [...document.querySelectorAll('input[name=status]')];
  const update = () => {
    const scheduled = radios.some((r) => r.checked && r.value === 'scheduled');
    publishAt.closest('label').classList.toggle('muted', !scheduled);
    publishAt.required = scheduled;
    if (publishAt.value) {
      // the field is in the site's time zone (its offset now: data-offset)
      const local = new Date(publishAt.value + ':00' + (publishAt.dataset.offset || 'Z'));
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

// Publishing calendar: a scheduled post is dragged to another day, or moved with Alt + arrow keys (a day; up and
// down: a week) while it has the focus; either way the move is posted to /admin/calendar/reschedule with the
// session's CSRF token in X-CSRF-Token and the post keeps its time of day. Without JavaScript (or for another time)
// the "Reschedule" form of each post does the same.
const calendar = document.getElementById('calendar');
if (calendar) {
  const status = document.getElementById('calendar-status');
  const cellOf = (date) => calendar.querySelector(`td[data-date="${date}"]`);
  const announce = (text, error) => {
    status.textContent = text;
    status.classList.toggle('error', Boolean(error));
  };
  const shift = (date, days) => {
    const d = new Date(`${date}T12:00:00Z`);
    d.setUTCDate(d.getUTCDate() + days);
    return d.toISOString().slice(0, 10);
  };
  const move = async (item, date) => {
    const from = item.closest('td').dataset.date;
    if (date === from) {
      return;
    }
    if (date < calendar.dataset.today) {
      announce(calendar.dataset.past, true);
      return;
    }
    item.classList.add('saving');
    try {
      const response = await fetch('/admin/calendar/reschedule', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json', 'X-CSRF-Token': calendar.dataset.csrf },
        body: new URLSearchParams({ post: item.dataset.post, date, time: item.dataset.time }),
      });
      const json = await response.json().catch(() => ({}));
      if (!response.ok) {
        throw new Error(json.error || calendar.dataset.failed);
      }
      const cell = cellOf(json.date);
      if (cell) {
        cell.querySelector('.day-posts').append(item);
      } else {
        item.remove(); // moved out of the days shown
      }
      item.dataset.time = json.time;
      item.querySelector('.cal-time').textContent = json.time;
      const form = item.querySelector('form');
      if (form) {
        form.elements.date.value = json.date;
        form.elements.time.value = json.time;
      }
      announce(json.message || '');
      if (cell) {
        item.focus();
      }
    } catch (error) {
      announce(error.message, true);
    } finally {
      item.classList.remove('saving');
    }
  };
  let dragged = null;
  calendar.querySelectorAll('li[data-post]').forEach((item) => {
    item.addEventListener('dragstart', (event) => {
      dragged = item;
      item.classList.add('dragging');
      event.dataTransfer.effectAllowed = 'move';
      event.dataTransfer.setData('text/plain', item.dataset.post);
    });
    item.addEventListener('dragend', () => {
      item.classList.remove('dragging');
      calendar.querySelectorAll('td.drop').forEach((td) => td.classList.remove('drop'));
      dragged = null;
    });
    item.addEventListener('keydown', (event) => {
      const days = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[event.key];
      if (event.altKey && days !== undefined && event.target === item) {
        event.preventDefault();
        move(item, shift(item.closest('td').dataset.date, days));
      }
    });
  });
  calendar.querySelectorAll('td[data-date]').forEach((td) => {
    td.addEventListener('dragover', (event) => {
      if (dragged && td.dataset.date >= calendar.dataset.today) {
        event.preventDefault();
        td.classList.add('drop');
      }
    });
    td.addEventListener('dragleave', () => td.classList.remove('drop'));
    td.addEventListener('drop', (event) => {
      event.preventDefault();
      td.classList.remove('drop');
      if (dragged) {
        move(dragged, td.dataset.date);
      }
    });
  });
}
