<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>__APP_TITLE__ server</title>
  <style>
    body { font-family: system-ui, sans-serif; max-width: 620px; margin: 40px auto; padding: 0 20px; color: #1F2937 }
    code { background: #F3F4F6; padding: 2px 6px; border-radius: 4px }
  </style>
</head>
<body>
  <h1>__APP_TITLE__ server</h1>
  <p>WebSocket: <code>ws://this-host/chat</code> · API: <a href="/api/rooms">/api/rooms</a></p>
  <ul>
  {foreach $rooms as $room}
    <li>#{$room->name} — <a href="/api/rooms/{$room->id}/messages">messages</a></li>
  {foreachelse}
    <li>No rooms yet</li>
  {/foreach}
  </ul>
  <p>Open the app: <code>phpn run</code></p>
</body>
</html>
