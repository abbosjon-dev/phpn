<?php

// __APP_TITLE__ — a blog compiled by phpn into one native binary.
//
//   phpn build            # -> ./__APP_NAME__
//   ./__APP_NAME__        # migrates blog.db, creates the first admin, serves http://127.0.0.1:8080
//   ./__APP_NAME__ help   # the other commands
//
// Code: src/ (namespace App), HTML: templates/, CSS: public/, texts: lang/*.json. See README.md.

declare(strict_types=1);

exit(App\Cli::main($argv));
