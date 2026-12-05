// phpn (web): input extras and the accessibility mirror for the canvas UI (runtime/ui_web.c).
// Events go to the queue the C side reads (Module.phpnEvents, web_ui_next): codes 9 and up carry a string first.
//   9 compose [text, caret] · 10 dragover [x, y] · 11 dragleave · 12 drop [paths "\n", x, y]
//   13 a11y action ["action\nvalue", id] · 14 pointer with a button or touch ["down"/"up"/"move", x, y, button, touch]
// Module['…'] for the names the C side calls: Closure Compiler (release builds) renames dotted ones.

// Right / middle buttons, touch (long press opens context menus), IME composition, files dropped on the canvas.
Module['phpnInputExtras'] = function (canvas, input, q) {
  var dpr = Module.phpnDpr || 1;
  var pos = function (e) {
    var r = canvas.getBoundingClientRect();
    return [(e.clientX - r.left) * dpr, (e.clientY - r.top) * dpr];
  };
  // the page's own context menu stays away: the app opens its menu on right click
  canvas.addEventListener('contextmenu', function (e) { e.preventDefault(); });
  // pointers the plain handlers do not describe (secondary buttons, touch): taken here first, at the capture phase
  var mine = {};
  var take = function (type) {
    return function (e) {
      var own = type === 'down' ? (e.button > 0 || e.pointerType === 'touch') : mine[e.pointerId];
      if (!own) return;
      if (type === 'down') {
        mine[e.pointerId] = 1;
        canvas.setPointerCapture(e.pointerId);
        if (e.button === 0) input.focus({preventScroll: true});
      } else if (type === 'up') {
        delete mine[e.pointerId];
      }
      var p = pos(e);
      var b = e.button === 2 ? 3 : e.button === 1 ? 2 : 1;
      q.push([14, type, p[0], p[1], type === 'move' ? 0 : b, e.pointerType === 'touch' ? 1 : 0]);
      e.stopImmediatePropagation();
      e.preventDefault();
    };
  };
  canvas.addEventListener('pointerdown', take('down'), {capture: true});
  canvas.addEventListener('pointermove', take('move'), {capture: true});
  canvas.addEventListener('pointerup', take('up'), {capture: true});
  canvas.addEventListener('pointercancel', take('up'), {capture: true});

  // IME: the composition is drawn by the app at its caret; the text is typed when the input method commits it
  var composing = false;
  input.addEventListener('compositionstart', function () { composing = true; q.push([9, '', -1]); });
  input.addEventListener('compositionupdate', function (e) {
    var t = e.data || '';
    q.push([9, t, Array.from(t).length]);
  });
  input.addEventListener('compositionend', function (e) {
    composing = false;
    q.push([9, '', -1]);
    if (e.data) q.push([6, e.data]);
    input.value = '';
  });
  // while composing, the input's value is the preedit, not typed text (the plain "input" handler skips it)
  input.addEventListener('input', function (e) {
    if (composing || e.isComposing) e.stopImmediatePropagation();
  }, {capture: true});

  // files dropped on the canvas: written to the in-memory file system (/drop/NAME), then one "drop" event
  canvas.addEventListener('dragover', function (e) {
    e.preventDefault();
    if (e.dataTransfer) e.dataTransfer.dropEffect = 'copy';
    var p = pos(e);
    q.push([10, '', p[0], p[1]]);
  });
  canvas.addEventListener('dragleave', function () { q.push([11, '']); });
  canvas.addEventListener('drop', function (e) {
    e.preventDefault();
    var p = pos(e);
    var files = e.dataTransfer ? Array.prototype.slice.call(e.dataTransfer.files || []) : [];
    var fs = Module['FS'] || (typeof FS !== 'undefined' ? FS : null);
    Promise.all(files.map(function (f) {
      return f.arrayBuffer().then(function (buf) {
        var path = '/drop/' + f.name.replace(/[\/\\]/g, '_');
        try {
          if (fs) {
            try { fs.mkdir('/drop'); } catch (err) { /* exists */ }
            fs.writeFile(path, new Uint8Array(buf));
          }
        } catch (err) {
          console.error('phpn: could not store the dropped file', f.name, err);
        }
        return path;
      });
    })).then(function (paths) { q.push([12, paths.join('\n'), p[0], p[1]]); });
  });
};

// The caret rect of the focused field (logical px): the hidden input moves there, so the input method's
// candidate window (and the phone's text selection UI) opens next to the text being edited.
Module['phpnImeRect'] = function (x, y, w, h) {
  var input = Module.phpnInput, canvas = Module['canvas'];
  if (!input || !canvas) return;
  if (h <= 0) {
    input.style.left = '-1000px';
    return;
  }
  var r = canvas.getBoundingClientRect();
  input.style.left = (r.left + x) + 'px';
  input.style.top = (r.top + y) + 'px';
  input.style.height = h + 'px';
};

// Accessibility: the app's semantic tree (JSON: {id, role, label, value, states, actions, b: [x, y, w, h], c: [...]})
// mirrored as invisible DOM elements over the canvas, with ARIA roles and states, so screen readers can read and
// activate the UI. Elements keep their identity across updates (by node id), so focus and the reading position stay.
// Focus sync: while the DOM focus is inside the mirror (a screen reader or Tab moved there), the element of the
// app's focused node takes it whenever the app's focus changes. Pointer and keyboard use of the canvas (the hidden
// input has the focus) is left alone.
Module['phpnA11y'] = function (json) {
  var canvas = Module['canvas'];
  var q = Module.phpnEvents;
  if (!canvas || !q) return;
  var tree;
  try { tree = JSON.parse(json); } catch (err) { return; }
  var st = Module.phpnA11yState;
  if (!st) {
    var root = document.createElement('div');
    root.id = 'phpn-a11y';
    root.style.cssText = 'position:absolute;overflow:hidden;pointer-events:none;opacity:0;z-index:1';
    document.body.appendChild(root);
    st = Module.phpnA11yState = {root: root, els: {}};
    // named keys pressed on a mirror element go to the app (Tab moves the app's focus; the mirror follows)
    root.addEventListener('keydown', function (e) {
      var names = {'Tab': 'Tab', 'Escape': 'Escape', 'ArrowUp': 'Up', 'ArrowDown': 'Down', 'Home': 'Home', 'End': 'End'};
      var n = names[e.key];
      var t = e.target;
      if (t && t.tagName === 'INPUT' && n !== 'Tab' && n !== 'Escape') return; // a text field edits itself
      if (t && t.dataset.steps && (n === 'Up' || n === 'Down')) { // sliders, reorder handles
        // a slider grows upwards; a reorder handle "increments" its row's index: down
        var up = t.getAttribute('role') === 'slider' ? 'Up' : 'Down';
        q.push([13, n === up ? 'increment\n' : 'decrement\n', +t.dataset.id]);
        e.preventDefault();
        return;
      }
      if (n) {
        q.push([5, n, 0]);
        e.preventDefault();
      }
    });
  }
  var place = function () {
    var r = canvas.getBoundingClientRect();
    st.root.style.left = (r.left + window.scrollX) + 'px';
    st.root.style.top = (r.top + window.scrollY) + 'px';
    st.root.style.width = r.width + 'px';
    st.root.style.height = r.height + 'px';
  };
  place();
  var roles = {'window': 'region', 'button': 'button', 'checkbox': 'checkbox', 'switch': 'switch', 'heading': 'heading',
    'list': 'list', 'menu': 'menu', 'menuitem': 'menuitem', 'image': 'img', 'progressbar': 'progressbar', 'slider': 'slider',
    'combobox': 'combobox', 'dialog': 'dialog', 'toolbar': 'toolbar', 'tablist': 'tablist', 'group': 'group', 'link': 'link',
    'radiogroup': 'radiogroup'};
  var act = function (id, action, value) { q.push([13, action + '\n' + (value == null ? '' : value), id]); };
  var seen = {};
  var focused = null;
  var build = function (n, parent, ox, oy, idx) {
    var textbox = n['role'] === 'textbox';
    var clickable = !textbox && (n['actions'] || []).indexOf('tap') >= 0;
    var tag = textbox ? 'input' : clickable ? 'button' : n['role'] === 'text' ? 'span' : 'div';
    var el = st.els[n['id']];
    if (!el || el.tagName.toLowerCase() !== tag) {
      if (el && el.parentNode) el.parentNode.removeChild(el);
      el = document.createElement(tag);
      el.dataset.id = n['id'];
      if (textbox) {
        el.type = 'text';
        el.addEventListener('focus', function () { act(+el.dataset.id, 'focus'); });
        el.addEventListener('input', function () { act(+el.dataset.id, 'set', el.value); });
      } else if (clickable) {
        el.type = 'button';
        el.addEventListener('click', function () { act(+el.dataset.id, 'tap'); });
      }
      st.els[n['id']] = el;
    }
    seen[n['id']] = true;
    var b = n['b'] || [0, 0, 0, 0];
    el.style.cssText = 'position:absolute;margin:0;padding:0;border:0;background:none;color:transparent;font-size:1px;' +
      'left:' + (b[0] - ox) + 'px;top:' + (b[1] - oy) + 'px;width:' + b[2] + 'px;height:' + b[3] + 'px';
    var role = roles[n['role']];
    if (role && !(clickable && role === 'button')) el.setAttribute('role', role); else el.removeAttribute('role');
    if (n['role'] === 'heading') el.setAttribute('aria-level', '2');
    var states = n['states'] || [];
    var has = function (s) { return states.indexOf(s) >= 0; };
    if (n['label']) el.setAttribute('aria-label', n['label']); else el.removeAttribute('aria-label');
    if (n['role'] === 'text') el.textContent = n['label'] || '';
    if (textbox) {
      var ty = has('protected') ? 'password' : 'text';
      if (el.type !== ty) el.type = ty;
      if (document.activeElement !== el) el.value = n['value'] || '';
      el.readOnly = has('readonly');
      if (has('multiline')) el.setAttribute('aria-multiline', 'true');
    } else if (n['value'] != null && n['value'] !== '') {
      if (role === 'progressbar' || role === 'slider') el.setAttribute('aria-valuetext', n['value']);
      else el.setAttribute('aria-description', n['value']);
    }
    if (n['role'] === 'checkbox' || n['role'] === 'switch') el.setAttribute('aria-checked', has('checked') ? 'true' : 'false');
    has('disabled') ? el.setAttribute('aria-disabled', 'true') : el.removeAttribute('aria-disabled');
    has('expanded') ? el.setAttribute('aria-expanded', 'true') : el.removeAttribute('aria-expanded');
    has('invalid') ? el.setAttribute('aria-invalid', 'true') : el.removeAttribute('aria-invalid');
    has('busy') ? el.setAttribute('aria-busy', 'true') : el.removeAttribute('aria-busy');
    if (n['role'] === 'dialog') el.setAttribute('aria-modal', 'true');
    var steps = (n['actions'] || []).indexOf('increment') >= 0;
    if (steps) el.dataset.steps = '1'; else delete el.dataset.steps;
    if (!textbox && !clickable && (steps || n['role'] === 'menuitem')) el.tabIndex = steps ? 0 : -1;
    if (has('focused')) focused = el;
    // moved only when out of place (moving an element takes the DOM focus away from it)
    if (parent.children[idx] !== el) parent.insertBefore(el, parent.children[idx] || null);
    var kids = n['c'] || [];
    for (var i = 0; i < kids.length; i++) build(kids[i], el, b[0], b[1], i);
    while (el.children.length > kids.length) {
      el.removeChild(el.children[kids.length]); // put back by its new parent later in this pass, or dropped below
    }
  };
  build(tree, st.root, 0, 0, 0);
  for (var id in st.els) {
    if (!seen[id]) {
      var gone = st.els[id];
      if (gone.parentNode) gone.parentNode.removeChild(gone);
      delete st.els[id];
    }
  }
  // only when the app's focus moved: a screen reader's own navigation is not pulled back
  var fid = focused ? focused.dataset.id : null;
  if (fid !== st.focusId) {
    st.focusId = fid;
    if (focused && st.root.contains(document.activeElement) && document.activeElement !== focused) focused.focus({preventScroll: true});
  }
};
