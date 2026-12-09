<?php

// A blog: server-rendered HTML, a JSON API, SQLite or PostgreSQL — compiled by phpn into one native binary.
//
//   phpn build blog.php -o blog
//   ./blog migrate && ./blog seed && ./blog serve --port 8080
//
// Classes are in src/ (namespace Blog, PSR-4 in phpn.json), templates in templates/, static files in public/,
// translations in lang/. See README.md.

declare(strict_types=1);

exit(Blog\Cli::main($argv));
