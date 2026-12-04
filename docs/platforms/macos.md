# macOS

```bash
brew install php pcre2 pkg-config
bin/phpn build main.php -o my-app
```

Clang, Mach-O. Generators work on ARM64 and x86_64. UI is Cocoa (NSWindow + CGImage, Retina, trackpad).

!!! warning
    The macOS port is only compiled and tested in CI (`macos-latest`); it has not been tested by hand on a real Mac.
