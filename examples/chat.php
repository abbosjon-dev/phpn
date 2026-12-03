<?php
// WebSocket chat: phpn bilan native binarga kompilyatsiya qilinadi.
//   php bin/phpn build examples/chat.php -o chat && ./chat 8080
// Brauzerda http://127.0.0.1:8080 ni bir nechta oynada oching.

use Phpn\Http\Request;
use Phpn\Http\Response;
use Phpn\Http\Server;
use Phpn\Http\WebSocket;

$app = new Server();
$tarix = [];

$app->get('/', fn () => Response::html(SAHIFA));
$app->get('/holat', function () use ($app, &$tarix) {
    return ['onlayn' => count($app->clients('/ws')), 'xabarlar' => count($tarix), 'pid' => getmypid()];
});

$app->ws('/ws',
    onOpen: function (WebSocket $ws) use (&$tarix) {
        $ws->data['ism'] = 'mehmon' . $ws->id;
        foreach (array_slice($tarix, -20) as $x) {
            $ws->send($x);
        }
    },
    onMessage: function (WebSocket $ws, string $xabar) use ($app, &$tarix) {
        $d = json_decode($xabar, true);
        if (!is_array($d)) {
            return;
        }
        if (($d['tur'] ?? '') === 'ism') {
            $eski = $ws->data['ism'];
            $ws->data['ism'] = mb_substr(trim((string)$d['ism']), 0, 20) ?: $eski;
            $out = json_encode(['tur' => 'tizim', 'matn' => "$eski endi {$ws->data['ism']}", 'onlayn' => count($app->clients('/ws'))]);
        } else {
            $out = json_encode(['tur' => 'xabar', 'kim' => $ws->data['ism'], 'matn' => mb_substr((string)($d['matn'] ?? ''), 0, 500),
                'vaqt' => date('H:i')]);
            $tarix[] = $out;
        }
        $app->broadcast('/ws', $out);
    },
    onClose: function (WebSocket $ws) use ($app) {
        $app->broadcast('/ws', json_encode(['tur' => 'tizim', 'matn' => "{$ws->data['ism']} chiqdi", 'onlayn' => count($app->clients('/ws'))]));
    },
);

// har 30 soniyada hamma mijozlarga vaqt
$app->every(30, fn () => $app->broadcast('/ws', json_encode(['tur' => 'tizim', 'matn' => 'soat ' . date('H:i:s')])));

const SAHIFA = <<<'HTML'
<!doctype html><html lang="uz"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>phpn chat</title><style>
*{box-sizing:border-box}body{margin:0;font:15px system-ui,sans-serif;background:#0f172a;color:#e2e8f0;display:flex;flex-direction:column;height:100vh}
header{padding:12px 16px;background:#1e293b;display:flex;gap:8px;align-items:center}header b{flex:1}
#log{flex:1;overflow:auto;padding:12px 16px;display:flex;flex-direction:column;gap:8px}
.m{background:#1e293b;border-radius:12px;padding:8px 12px;max-width:80%}.m.men{align-self:flex-end;background:#4f46e5}
.m small{opacity:.7;display:block;font-size:12px}.t{align-self:center;opacity:.6;font-size:13px}
form{display:flex;gap:8px;padding:12px;background:#1e293b}input{flex:1;padding:10px;border-radius:8px;border:0;background:#334155;color:#fff}
button{padding:10px 16px;border:0;border-radius:8px;background:#4f46e5;color:#fff;font-weight:600}#on{font-size:13px;opacity:.8}
</style></head><body><header><b>phpn chat</b><input id="ism" placeholder="ismingiz" style="max-width:140px"><span id="on"></span></header>
<div id="log"></div><form id="f"><input id="matn" placeholder="xabar..." autocomplete="off"><button>Yuborish</button></form>
<script>
const ws = new WebSocket(`ws://${location.host}/ws`); let men = '';
const log = document.getElementById('log');
function add(el){ log.appendChild(el); log.scrollTop = log.scrollHeight; }
ws.onmessage = e => { const d = JSON.parse(e.data); const el = document.createElement('div');
  if (d.tur === 'tizim') { el.className = 't'; el.textContent = d.matn; if (d.onlayn) on.textContent = d.onlayn + ' onlayn'; }
  else { el.className = 'm' + (d.kim === men ? ' men' : ''); el.innerHTML = '<small></small>'; el.firstChild.textContent = d.kim + ' · ' + d.vaqt; el.append(d.matn); }
  add(el); };
ism.onchange = () => { men = ism.value.trim(); ws.send(JSON.stringify({tur:'ism', ism: men})); };
f.onsubmit = e => { e.preventDefault(); if (!matn.value) return; ws.send(JSON.stringify({tur:'xabar', matn: matn.value})); matn.value=''; };
</script></body></html>
HTML;

$app->listen('127.0.0.1', (int)($argv[1] ?? 8080));
