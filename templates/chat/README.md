# __APP_TITLE__

Real-time chat: rooms and messages are stored in SQLite, new messages go to every connected client over a
WebSocket, and the app shows the rooms and a live message list.

```bash
phpn migrate --seed        # chat.db with three rooms
phpn run server.php        # http://localhost:8080, WebSocket ws://localhost:8080/chat
phpn run                   # the chat app — start it twice (CHAT_NAME=Bo phpn run) to talk to yourself
phpn test
```

| Endpoint | What |
|---|---|
| `GET /api/rooms`, `POST /api/rooms {"name"}` | rooms (a new room is announced to every client) |
| `GET /api/rooms/{id}/messages?after=ID` | the newest 50 messages (only newer than `after`) |
| `POST /api/rooms/{id}/messages {"author", "text"}` | post a message over HTTP |
| `ws://host/chat` | send `{"type": "message", "room": 1, "author": "Ann", "text": "Hi"}`; receive `{"type": "message", "message": {...}}` and `{"type": "room", ...}` |

| Path | What |
|---|---|
| `server.php` | the server and the WebSocket handler |
| `routes/api.php`, `routes/web.php` | HTTP routes (`phpn route:list`); `api.php` is under `/api` |
| `config/app.php`, `.env.example` | settings (copy `.env.example` to `.env`) |
| `app/Controllers/ChatController.php` | rooms, messages, `receive()` for WebSocket frames, `broadcast()` |
| `app/Models/` | `Room` (has many messages), `Message` |
| `app/Stores/ChatStore.php` | the app: `ws()` connection, rooms and messages |
| `views/pages/` | `Rooms.tpl`, `Room.tpl`; `views/components/Bubble.tpl` |

The server runs one worker: `broadcast()` reaches the clients of its own process.
