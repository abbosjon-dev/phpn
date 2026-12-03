# phpn — VS Code kengaytmasi

- **phpn: Ishga tushirish** (`Ctrl+F5`, yoki muharrir tepasidagi ▶ tugma) — joriy faylni `phpn run` bilan
- **phpn: Native dastur yasash** — `phpn build`
- **phpn: Android APK yasash** — `phpn apk`
- Fayl saqlanganda `phpn check --format=json` ishlaydi va kompilyatsiya xatolari *Problems* panelida
  (qator, ustun va "balki ... demoqchisiz?" maslahati bilan) ko'rinadi.

O'rnatish: `npx @vscode/vsce package` → `code --install-extension phpn-0.1.0.vsix`,
yoki papkani `~/.vscode/extensions/phpn` ga nusxalash.

Sozlamalar: `phpn.path`, `phpn.checkOnSave`, `phpn.buildArgs`.
