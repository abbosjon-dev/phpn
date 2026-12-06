<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>__APP_TITLE__</title>
  <style>
    :root { --primary: #2563EB; --border: #E5E7EB; --muted: #6B7280; --bg: #F9FAFB }
    * { box-sizing: border-box }
    body { font-family: system-ui, -apple-system, sans-serif; margin: 0; color: #111827; background: var(--bg); height: 100vh; display: flex; flex-direction: column }
    header { display: flex; align-items: center; gap: 12px; padding: 12px 16px; background: #fff; border-bottom: 1px solid var(--border) }
    header h1 { font-size: 17px; margin: 0; flex: 1 }
    header input { width: 140px }
    .state { font-size: 12px; color: var(--muted) }
    .state.on { color: #16A34A }
    main { flex: 1; display: grid; grid-template-columns: 180px 1fr 170px; min-height: 0 }
    aside { background: #fff; border-right: 1px solid var(--border); padding: 12px; overflow: auto }
    aside.people { border-right: 0; border-left: 1px solid var(--border) }
    h2 { font-size: 11px; letter-spacing: .06em; color: var(--muted); margin: 4px 0 8px }
    .room { display: block; padding: 7px 10px; border-radius: 8px; color: inherit; text-decoration: none; margin-bottom: 2px }
    .room.active { background: #EFF6FF; color: var(--primary); font-weight: 600 }
    .person { padding: 5px 0; font-size: 14px }
    .person::before { content: "●"; color: #16A34A; margin-right: 6px; font-size: 11px }
    #chat { display: flex; flex-direction: column; min-height: 0 }
    #messages { flex: 1; overflow: auto; padding: 16px; display: flex; flex-direction: column; gap: 8px }
    .msg { max-width: 70%; background: #fff; border: 1px solid var(--border); border-radius: 14px; padding: 8px 12px }
    .msg.mine { align-self: flex-end; background: var(--primary); border-color: var(--primary); color: #fff }
    .msg b { font-size: 12px; display: block; margin-bottom: 2px }
    .msg.mine b { color: #DBEAFE }
    .empty { color: var(--muted); text-align: center; margin-top: 40px }
    form { display: flex; gap: 8px; padding: 12px 16px; background: #fff; border-top: 1px solid var(--border) }
    input { font: inherit; padding: 8px 10px; border: 1px solid var(--border); border-radius: 8px }
    form input { flex: 1 }
    button { font: inherit; padding: 8px 16px; border: 0; border-radius: 8px; background: var(--primary); color: #fff; cursor: pointer }
    .typing { font-size: 12px; color: var(--muted); padding: 0 16px 6px; height: 18px }
  </style>
</head>
<body>
  <header>
    <h1>__APP_TITLE__</h1>
    <span id="state" class="state">connecting…</span>
    <input id="name" aria-label="Your name" placeholder="Your name">
  </header>
  <main>
    <aside>
      <h2>ROOMS</h2>
      <nav id="rooms">
      {foreach $rooms as $room}
        <a class="room" href="#{$room->id}" data-id="{$room->id}">#{$room->name}</a>
      {foreachelse}
        <p class="empty">No rooms yet</p>
      {/foreach}
      </nav>
    </aside>
    <section id="chat">
      <div id="messages"><p class="empty">Pick a room</p></div>
      <div id="typing" class="typing"></div>
      <form id="send"><input id="text" placeholder="Message" autocomplete="off"><button>Send</button></form>
    </section>
    <aside class="people">
      <h2>ONLINE</h2>
      <div id="people"></div>
    </aside>
  </main>
  <!-- live updates: the Pusher-protocol endpoint of this server (pusher-js / Laravel Echo work too) -->
  <script src="/broadcasting/echo.js"></script>
  {literal}
  <script>
    const $ = (id) => document.getElementById(id);
    const params = new URLSearchParams(location.search);
    const me = params.get('name') || localStorage.getItem('chat-name') || 'guest' + Math.floor(100 + Math.random() * 900);
    $('name').value = me;
    const echo = new Echo({ auth: { params: { name: () => $('name').value } } });
    echo.onState((s) => { $('state').textContent = s === 'connected' ? '● connected' : 'reconnecting…'; $('state').className = 'state' + (s === 'connected' ? ' on' : ''); });
    let room = 0, messages = [], channel = null, typingTimer = null;

    const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    function render() {
      $('messages').innerHTML = messages.length ? messages.map((m) =>
        `<div class="msg${m.author === $('name').value ? ' mine' : ''}"><b>${esc(m.author)}</b>${esc(m.text)}</div>`).join('')
        : '<p class="empty">No messages yet — say hello!</p>';
      $('messages').scrollTop = 1e9;
    }
    function people() {
      const list = channel ? Object.values(channel.members).map((u) => u.name).sort() : [];
      $('people').innerHTML = list.map((n) => `<div class="person">${esc(n)}</div>`).join('');
    }
    function add(m) {
      if (m.room_id !== room || messages.some((x) => x.id === m.id)) return;
      messages.push(m);
      render();
    }

    async function open(id) {
      if (channel) echo.leave('chat.' + room);
      room = id;
      document.querySelectorAll('.room').forEach((a) => a.classList.toggle('active', Number(a.dataset.id) === id));
      messages = [];
      channel = echo.join('chat.' + id)
        .here(people).joining(people).leaving(people)
        .listen('MessageSent', (e) => add(e.message))
        .listenForWhisper('typing', (e) => {
          $('typing').textContent = e.name + ' is typing…';
          clearTimeout(typingTimer);
          typingTimer = setTimeout(() => { $('typing').textContent = ''; }, 1500);
        });
      const list = await (await fetch(`/api/rooms/${id}/messages`)).json();
      list.forEach(add);
      render();
    }

    $('rooms').addEventListener('click', (e) => {
      const a = e.target.closest('.room');
      if (a) { e.preventDefault(); open(Number(a.dataset.id)); }
    });
    $('text').addEventListener('input', () => channel && channel.whisper('typing', { name: $('name').value }));
    $('name').addEventListener('change', () => { localStorage.setItem('chat-name', $('name').value); if (room) open(room); });
    $('send').addEventListener('submit', async (e) => {
      e.preventDefault();
      const text = $('text').value.trim();
      if (!text || !room) return;
      $('text').value = '';
      // fetch() carries X-Socket-ID (echo.js), so broadcast(...)->toOthers() skips this page: the reply is shown instead
      const r = await fetch(`/api/rooms/${room}/messages`, { method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ author: $('name').value, text }) });
      if (r.ok) add(await r.json());
    });
    echo.channel('rooms').listen('RoomCreated', (e) => {
      const a = document.createElement('a');
      a.className = 'room';
      a.href = '#' + e.room.id;
      a.dataset.id = e.room.id;
      a.textContent = '#' + e.room.name;
      $('rooms').appendChild(a);
    });
    const first = document.querySelector('.room');
    const start = Number(location.hash.slice(1)) || (first ? Number(first.dataset.id) : 0);
    if (start) open(start);
  </script>
  {/literal}
</body>
</html>
