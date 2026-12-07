---
title: Playground
hide:
  - navigation
  - toc
---

# Playground

Pick an example and press **Run**: it was compiled by phpn to WebAssembly (PHP → C → `emcc`) when this site was
built, and runs in your browser — no PHP interpreter is involved. Press ++ctrl+enter++ in the editor to run.

<div id="phpn-playground" data-base="../demos/"></div>

!!! info "Editing needs a compile service"

    phpn compiles PHP ahead of time with a C compiler, which cannot run inside a static web page. The unmodified
    examples run from their pre-compiled builds; to run **your own code**, start a compile service and connect the
    playground to it (the **Pre-compiled examples only** button):

    ```bash
    bin/phpn playground                 # http://localhost:8090 — compiles with emscripten, never runs your code
    ```

    `phpn playground` also serves this playground itself at `http://localhost:8090/`. It can be deployed for a team
    with Docker: see [Deploying the playground](deploy/playground.md), and [Playground service](tools/playground.md)
    for its limits and security model. A link can carry the service: `playground/?server=https://play.example.com`.

**Share** gives a link to the program in the editor. Without a service the link carries the code itself
(`playground/#code=...`), so it works on this static site; with a service it is also stored there and gets a
short link (`playground/?s=ID`).

## How a run works

1. **Compile** (CI or the compile service): `phpn build main.php --target web -o main.js` → `main.js` (the
   emscripten loader) and `main.wasm` (your program, the phpn runtime and its garbage collector).
2. **Run** (your browser): both files go into a fresh `<iframe sandbox="allow-scripts">` — a separate, opaque origin
   with no access to this page, your cookies or storage, and a Content Security Policy that blocks network requests.
   A console program runs in a Web Worker inside it, so an endless loop does not freeze the page: it is stopped after
   15 seconds, or after 1 MB of output. Files live in memory and disappear with the frame.
3. **UI programs** (`Phpn\Ui`, `Phpn\App`) draw into a `<canvas>` in that frame, as on the
   [web target](platforms/web.md).

What the browser cannot do is the same as for any [web build](platforms/web.md#limitations): no processes, no raw
sockets or HTTP server; reading `STDIN` gets the text of the *Standard input* box.

More programs, with their native screenshots: [Examples gallery](gallery.md).
