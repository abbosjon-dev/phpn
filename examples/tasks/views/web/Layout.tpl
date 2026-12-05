<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>{block title}phpn{/block}</title>
  <style>
    body { font-family: system-ui, sans-serif; background: #F5F3FF; margin: 0; color: #1F2937 }
    main { max-width: 560px; margin: 40px auto; background: #fff; border-radius: 14px; padding: 24px 28px; box-shadow: 0 2px 10px #0001 }
    h1 { margin: 0 0 4px; color: #6D28D9 }
    li { padding: 8px 0; border-bottom: 1px solid #EEE; list-style: none }
    .done { text-decoration: line-through; color: #9CA3AF }
    small { color: #6B7280 }
    .error { color: #B91C1C }
  </style>
</head>
<body>
  <main>{block content}{/block}</main>
</body>
</html>
