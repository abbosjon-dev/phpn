// Protocol compatibility of the phpn broadcasting server with the official clients: pusher-js + Laravel Echo (node).
//   cd <scratch dir> && npm install pusher-js@8 laravel-echo@1
//   php bin/phpn build tests/cases/74_broadcast/server.php -o /tmp/bsrv && (cd tests/cases/74_broadcast && PORT=8090 /tmp/bsrv &)
//   NODE_PATH=<scratch dir>/node_modules node tests/broadcast_pusher.mjs 8090
// Private channel authorization (allowed and refused), presence here/joining/leaving with member info, whispers
// (client events), toOthers() and an event without a class on a public channel. Exit code 0 when everything matched.
import { createRequire } from 'node:module';

const require = createRequire(process.env.NODE_PATH ? process.env.NODE_PATH + '/' : import.meta.url);
const Pusher = require('pusher-js');
const EchoModule = require('laravel-echo');
const Echo = EchoModule.default || EchoModule.Echo || EchoModule;

const port = Number(process.argv[2] || 8080);
const base = `http://127.0.0.1:${port}`;
const log = [];
const say = (s) => { log.push(s); console.log(s); };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
async function until(fn, ms = 5000) {
  const t = Date.now();
  while (!fn() && Date.now() - t < ms) await sleep(20);
  return fn();
}

function client(user) {
  return new Echo({
    broadcaster: 'pusher',
    Pusher,
    key: 'phpn',
    cluster: 'mt1',
    wsHost: '127.0.0.1',
    wsPort: port,
    forceTLS: false,
    enabledTransports: ['ws'],
    disableStats: true,
    authEndpoint: `${base}/broadcasting/auth`,
    auth: { headers: user ? { 'X-User': String(user) } : {} },
  });
}

async function post(path, body, headers = {}) {
  const r = await fetch(base + path, { method: 'POST', headers: { 'Content-Type': 'application/json', ...headers }, body: JSON.stringify(body) });
  return r.status;
}

const ann = client(1);
const bob = client(2);
const got = { ann: [], bob: [] };

await until(() => ann.socketId() && bob.socketId());
say(`connected: ${/^\d+\.\d+$/.test(ann.socketId())} ${/^\d+\.\d+$/.test(bob.socketId())}`);

// private channel: Ann owns order 3, Bob does not
let annOk = false;
let bobError = null;
ann.private('orders.3').subscribed(() => { annOk = true; }).listen('OrderShipped', (e) => got.ann.push(`order ${e.order} ${e.status}`));
bob.private('orders.3').error((e) => { bobError = e; });
await until(() => annOk && bobError);
say(`private: ann subscribed=${annOk}, bob refused=${bobError !== null} (status ${bobError && bobError.status})`);

// toOthers(): the request carries Ann's socket id, so Ann does not get it; then without the header she does
say(`ship (from ann) -> ${await post('/orders/3/ship', {}, { 'X-Socket-ID': ann.socketId() })}`);
await sleep(300);
say(`ann got after toOthers: ${JSON.stringify(got.ann)}`);
say(`ship (server) -> ${await post('/orders/3/ship', {})}`);
await until(() => got.ann.length === 1);
say(`ann got: ${JSON.stringify(got.ann)}`);

// presence: here / joining / leaving with the member info from routes/channels.php
let annHere = null;
const annJoined = [];
const annLeft = [];
const room = ann.join('room.1')
  .here((users) => { annHere = users.map((u) => u.name); })
  .joining((u) => annJoined.push(u.name))
  .leaving((u) => annLeft.push(u.name))
  .listen('.chat.message', (e) => got.ann.push(`${e.from}: ${e.text}`))
  .listenForWhisper('typing', (e) => got.ann.push(`typing ${e.name}`));
await until(() => annHere !== null);
say(`ann here: ${JSON.stringify(annHere)}`);
let bobHere = null;
const bobRoom = bob.join('room.1').here((users) => { bobHere = users.map((u) => u.name).sort(); });
await until(() => bobHere !== null && annJoined.length === 1);
say(`bob here: ${JSON.stringify(bobHere)}; ann saw joining: ${JSON.stringify(annJoined)}`);
say(`members (pusher-js): ${room.subscription.members.count}`);

// a client event and a broadcastAs() event on the presence channel
await sleep(100);
bobRoom.whisper('typing', { name: 'Bob' });
say(`message -> ${await post('/rooms/1/messages', { text: 'hi', from: 'Bob' })}`);
await until(() => got.ann.length === 3);
say(`ann got: ${JSON.stringify(got.ann.slice(1).sort())}`);

// a public channel and an anonymous event
let news = null;
let newsOk = false;
bob.channel('news').subscribed(() => { newsOk = true; }).listen('.Published', (e) => { news = e.title; });
await until(() => newsOk);
say(`news -> ${await post('/news', { title: 'Hello' })}`);
await until(() => news !== null);
say(`bob got news: ${news}`);

// Bob leaves: Ann sees leaving
bob.leave('room.1');
await until(() => annLeft.length === 1);
say(`ann saw leaving: ${JSON.stringify(annLeft)}`);
ann.disconnect();
bob.disconnect();

const expected = [
  'connected: true true',
  'private: ann subscribed=true, bob refused=true (status 403)',
  'ship (from ann) -> 201',
  'ann got after toOthers: []',
  'ship (server) -> 201',
  'ann got: ["order 3 shipped"]',
  'ann here: ["Ann"]',
  'bob here: ["Ann","Bob"]; ann saw joining: ["Bob"]',
  'members (pusher-js): 2',
  'message -> 201',
  'ann got: ["Bob: hi","typing Bob"]',
  'news -> 201',
  'bob got news: Hello',
  'ann saw leaving: ["Bob"]',
];
const ok = JSON.stringify(log) === JSON.stringify(expected);
console.log(ok ? 'pusher-js compatibility: OK' : 'pusher-js compatibility: MISMATCH');
process.exit(ok ? 0 : 1);
