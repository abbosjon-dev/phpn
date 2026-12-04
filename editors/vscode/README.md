# phpn — VS Code extension

- **phpn: Run** (`Ctrl+F5`, or the ▶ button at the top of the editor) — runs the current file with `phpn run`
- **phpn: Build native program** — `phpn build`
- **phpn: Build Android APK** — `phpn apk`
- On save, `phpn check --format=json` runs and compile errors appear in the *Problems* panel
  (with line, column and a "did you mean ...?" hint).

Install: `npx @vscode/vsce package` → `code --install-extension phpn-0.1.0.vsix`,
or copy the folder to `~/.vscode/extensions/phpn`.

Settings: `phpn.path`, `phpn.checkOnSave`, `phpn.buildArgs`.
