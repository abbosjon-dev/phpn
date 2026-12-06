<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{$title}</title>
  <link rel="alternate" type="application/rss+xml" title="__APP_TITLE__" href="/feed.xml">
  <style>
    :root { --primary: #0F766E; --text: #1F2937; --muted: #6B7280; --line: #E5E7EB; --soft: #F0FDFA }
    * { box-sizing: border-box }
    body { margin: 0; font: 17px/1.65 Georgia, 'Times New Roman', serif; color: var(--text); background: #FAFAF9 }
    header, main, footer { max-width: 720px; margin: 0 auto; padding: 0 20px }
    header { display: flex; align-items: baseline; gap: 20px; padding-top: 28px; padding-bottom: 12px; border-bottom: 1px solid var(--line) }
    header .brand { font: 700 24px system-ui, sans-serif; color: var(--text); text-decoration: none }
    header nav { margin-left: auto; font: 15px system-ui, sans-serif }
    header nav a { margin-left: 14px }
    a { color: var(--primary) }
    h1, h2, h3 { font-family: system-ui, sans-serif; line-height: 1.25 }
    article { padding: 24px 0; border-bottom: 1px solid var(--line) }
    article h2 { margin: 0 0 6px }
    article h2 a { color: var(--text); text-decoration: none }
    .meta { font: 14px system-ui, sans-serif; color: var(--muted) }
    .tag { display: inline-block; font: 13px system-ui, sans-serif; background: var(--soft); color: var(--primary); padding: 1px 9px; border-radius: 99px; margin-right: 4px; text-decoration: none }
    .pager { display: flex; justify-content: space-between; align-items: center; gap: 16px; padding: 24px 0; font: 15px system-ui, sans-serif }
    .pagination { display: flex; flex-wrap: wrap; gap: 6px }
    .pagination a, .pagination span { padding: 2px 10px; border-radius: 6px; text-decoration: none }
    .pagination [aria-current] { background: var(--primary); color: #fff }
    .pagination .disabled { color: var(--muted) }
    pre { background: #111827; color: #F9FAFB; padding: 14px 16px; border-radius: 8px; overflow-x: auto; font-size: 14px }
    code { font-family: ui-monospace, Menlo, monospace; font-size: 0.9em }
    p code, li code { background: #F3F4F6; padding: 1px 5px; border-radius: 4px }
    blockquote { margin: 0; padding: 4px 18px; border-left: 4px solid var(--primary); color: #374151; background: var(--soft) }
    img { max-width: 100% }
    .comment { padding: 12px 0; border-top: 1px solid var(--line) }
    form { display: grid; gap: 12px; font: 15px system-ui, sans-serif }
    input[type=text], textarea { width: 100%; padding: 10px 12px; font: inherit; border: 1px solid #D1D5DB; border-radius: 8px; background: #fff }
    textarea { min-height: 120px; font-family: ui-monospace, Menlo, monospace; font-size: 14px }
    button, .button { justify-self: start; background: var(--primary); color: #fff; border: 0; border-radius: 8px; padding: 9px 18px; font: 600 15px system-ui, sans-serif; cursor: pointer; text-decoration: none }
    .danger { background: #B91C1C }
    .error { color: #B91C1C; font-size: 14px }
    table { width: 100%; border-collapse: collapse; font: 15px system-ui, sans-serif }
    td, th { text-align: left; padding: 10px 6px; border-bottom: 1px solid var(--line) }
    footer { padding: 32px 20px; font: 14px system-ui, sans-serif; color: var(--muted) }
  </style>
</head>
<body>
  <header>
    <a class="brand" href="/">__APP_TITLE__</a>
    <nav><a href="/">Posts</a><a href="/feed.xml">RSS</a><a href="/admin">Admin</a></nav>
  </header>
  <main>{block content}{/block}</main>
  <footer>Built with phpn · <a href="/feed.xml">RSS feed</a> · <a href="/api/posts">JSON API</a></footer>
</body>
</html>
