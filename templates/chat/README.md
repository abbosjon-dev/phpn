# __APP_TITLE__

Real-time chat: rooms and messages are stored in SQLite, new messages are broadcast as events over the server's
Pusher-protocol WebSocket, and presence channels show who is online. A browser page (`/`) and a native app both
connect to it; so would pusher-js or Laravel Echo.

```bash
phpn migrate --seed        # chat.db with three rooms
phpn run server.php        # http://localhost:8080 (open it twice: ?name=Ann, ?name=Bob), WebSocket ws://localhost:8080/app/phpn
phpn run                   # the chat app — start it twice (CHAT_NAME=Bo phpn run) to talk to yourself
phpn test
```

| Endpoint | What |
|---|---|
| `GET /api/rooms`, `POST /api/rooms {"name"}` | rooms (a new room is broadcast as `RoomCreated` on the channel `rooms`) |
| `GET /api/rooms/{id}/messages?after=ID` | the newest 50 messages (only newer than `after`) |
| `POST /api/rooms/{id}/messages {"author", "text"}` | post a message: broadcast as `MessageSent` on `presence-chat.{id}` to the others |
| `ws://host/app/phpn` | the broadcasting endpoint (Pusher protocol 7) |
| `POST /broadcasting/auth` | signs private/presence channel subscriptions (`routes/channels.php`) |
| `GET /broadcasting/echo.js` | a tiny Echo-like client for web pages |

| Path | What |
|---|---|
| `server.php` | the server |
| `routes/api.php`, `routes/web.php` | HTTP routes (`phpn route:list`); `api.php` is under `/api` |
| `routes/channels.php` | who may join which channel, and the member info presence shares |
| `config/app.php`, `.env.example` | settings (copy `.env.example` to `.env`; `phpn new` put a new `APP_KEY` there) |
| `app/Controllers/ChatController.php` | rooms and messages; `broadcast(new MessageSent($message))->toOthers()` |
| `app/Events/` | `MessageSent` (presence channel), `RoomCreated` (public channel) |
| `app/Models/` | `Room` (has many messages), `Message` |
| `app/Stores/ChatStore.php` | the app: `EchoClient::join(...)->here()/joining()/leaving()/listen()` |
| `views/web/Home.tpl` | the browser chat page (`/broadcasting/echo.js`, typing whispers) |
| `views/pages/` | `Rooms.tpl`, `Room.tpl`; `views/components/Bubble.tpl` |

Several workers (`PHPN_WORKERS=4`) share events through a local hub: a client on any worker gets every event.
See docs/server/broadcasting.md.
