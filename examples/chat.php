<?php
// WebSocket chat: compiled to a native binary with phpn.
//   php bin/phpn build examples/chat.php -o chat && ./chat 8080
// Open http://127.0.0.1:8080 in several browser windows.

use Phpn\Http\Request;
use Phpn\Http\Response;
use Phpn\Http\Server;
use Phpn\Http\WebSocket;

$app = new Server();
$history = [];

$app->get('/', fn () => Response::html(PAGE));
$app->get('/status', function () use ($app, &$history) {
    return ['online' => count($app->clients('/ws')), 'messages' => count($history), 'pid' => getmypid()];
});

$app->ws('/ws',
    onOpen: function (WebSocket $ws) use (&$history) {
        $ws->data['name'] = 'guest' . $ws->id;
        foreach (array_slice($history, -20) as $x) {
            $ws->send($x);
        }
    },
    onMessage: function (WebSocket $ws, string $message) use ($app, &$history) {
        $d = json_decode($message, true);
        if (!is_array($d)) {
            return;
        }
        if (($d['type'] ?? '') === 'name') {
            $old = $ws->data['name'];
            $ws->data['name'] = mb_substr(trim((string)$d['name']), 0, 20) ?: $old;
            $out = json_encode(['type' => 'system', 'text' => "$old is now {$ws->data['name']}", 'online' => count($app->clients('/ws'))]);
        } else {
            $out = json_encode(['type' => 'message', 'from' => $ws->data['name'], 'text' => mb_substr((string)($d['text'] ?? ''), 0, 500),
                'time' => date('H:i')]);
            $history[] = $out;
        }
        $app->broadcast('/ws', $out);
    },
    onClose: function (WebSocket $ws) use ($app) {
        $app->broadcast('/ws', json_encode(['type' => 'system', 'text' => "{$ws->data['name']} left", 'online' => count($app->clients('/ws'))]));
    },
);

// every 30 seconds, send the time to all clients
$app->every(30, fn () => $app->broadcast('/ws', json_encode(['type' => 'system', 'text' => 'time ' . date('H:i:s')])));

const PAGE = <<<'HTML'
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>phpn chat</title><style>
*{box-sizing:border-box}body{margin:0;font:15px system-ui,sans-serif;background:#0f172a;color:#e2e8f0;display:flex;flex-direction:column;height:100vh}
header{padding:12px 16px;background:#1e293b;display:flex;gap:8px;align-items:center}header b{flex:1}
#log{flex:1;overflow:auto;padding:12px 16px;display:flex;flex-direction:column;gap:8px}
.m{background:#1e293b;border-radius:12px;padding:8px 12px;max-width:80%}.m.me{align-self:flex-end;background:#4f46e5}
.m small{opacity:.7;display:block;font-size:12px}.t{align-self:center;opacity:.6;font-size:13px}
form{display:flex;gap:8px;padding:12px;background:#1e293b}input{flex:1;padding:10px;border-radius:8px;border:0;background:#334155;color:#fff}
button{padding:10px 16px;border:0;border-radius:8px;background:#4f46e5;color:#fff;font-weight:600}#on{font-size:13px;opacity:.8}
</style></head><body><header><b>phpn chat</b><input id="nick" placeholder="your name" style="max-width:140px"><span id="on"></span></header>
<div id="log"></div><form id="f"><input id="msg" placeholder="message..." autocomplete="off"><button>Send</button></form>
<script>
const ws = new WebSocket(`ws://${location.host}/ws`); let me = '';
const log = document.getElementById('log');
function add(el){ log.appendChild(el); log.scrollTop = log.scrollHeight; }
ws.onmessage = e => { const d = JSON.parse(e.data); const el = document.createElement('div');
  if (d.type === 'system') { el.className = 't'; el.textContent = d.text; if (d.online) on.textContent = d.online + ' online'; }
  else { el.className = 'm' + (d.from === me ? ' me' : ''); el.innerHTML = '<small></small>'; el.firstChild.textContent = d.from + ' · ' + d.time; el.append(d.text); }
  add(el); };
nick.onchange = () => { me = nick.value.trim(); ws.send(JSON.stringify({type:'name', name: me})); };
f.onsubmit = e => { e.preventDefault(); if (!msg.value) return; ws.send(JSON.stringify({type:'message', text: msg.value})); msg.value=''; };
</script></body></html>
HTML;

$app->listen('127.0.0.1', (int)($argv[1] ?? 8080));
