// phpn VS Code kengaytmasi — tashqi bog'liqliksiz, oddiy JavaScript.
'use strict';
const vscode = require('vscode');
const cp = require('child_process');
const path = require('path');

let diagnostics;
let output;

function cfg() {
    return vscode.workspace.getConfiguration('phpn');
}

/** phpn check --format=json natijasini Problems paneliga o'tkazish */
function parseCheck(stdout) {
    let data;
    try {
        data = JSON.parse(stdout.trim().split('\n').pop());
    } catch (e) {
        return null;
    }
    const byFile = new Map();
    for (const d of data.diagnostics || []) {
        const line = Math.max(0, (d.line || 1) - 1);
        const col = Math.max(0, (d.col || 1) - 1);
        const end = d.endCol ? d.endCol - 1 : (d.col ? col + 1 : Number.MAX_SAFE_INTEGER);
        const range = new vscode.Range(line, d.col ? col : 0, line, end);
        const diag = new vscode.Diagnostic(range, d.message + (d.hint ? `\n${d.hint}` : ''), vscode.DiagnosticSeverity.Error);
        diag.source = 'phpn';
        if (!byFile.has(d.file)) byFile.set(d.file, []);
        byFile.get(d.file).push(diag);
    }
    return byFile;
}

function check(doc) {
    if (doc.languageId !== 'php' || doc.uri.scheme !== 'file') return;
    const file = doc.uri.fsPath;
    cp.execFile(cfg().get('path'), ['check', '--format=json', file], { cwd: path.dirname(file), timeout: 60000 },
        (err, stdout) => {
            const res = parseCheck(stdout || '');
            if (res === null) {
                if (err && err.code === 'ENOENT') {
                    vscode.window.showWarningMessage(`phpn topilmadi: "${cfg().get('path')}". Sozlamalarda phpn.path ni ko'rsating.`);
                }
                return;
            }
            diagnostics.clear();
            for (const [f, list] of res) diagnostics.set(vscode.Uri.file(f), list);
        });
}

function runInTerminal(sub, extra) {
    const ed = vscode.window.activeTextEditor;
    if (!ed || ed.document.languageId !== 'php') {
        vscode.window.showErrorMessage('Avval PHP faylni oching');
        return;
    }
    ed.document.save().then(() => {
        const file = ed.document.uri.fsPath;
        let term = vscode.window.terminals.find(t => t.name === 'phpn');
        if (!term) term = vscode.window.createTerminal({ name: 'phpn', cwd: path.dirname(file) });
        term.show(true);
        const q = s => `'${String(s).replace(/'/g, `'\\''`)}'`;
        term.sendText([q(cfg().get('path')), sub, ...(extra || []).map(q), q(file)].join(' '));
    });
}

function activate(context) {
    diagnostics = vscode.languages.createDiagnosticCollection('phpn');
    output = vscode.window.createOutputChannel('phpn');
    context.subscriptions.push(diagnostics, output,
        vscode.commands.registerCommand('phpn.run', () => runInTerminal('run')),
        vscode.commands.registerCommand('phpn.build', () => runInTerminal('build', cfg().get('buildArgs'))),
        vscode.commands.registerCommand('phpn.apk', () => runInTerminal('apk')),
        vscode.commands.registerCommand('phpn.check', () => {
            const ed = vscode.window.activeTextEditor;
            if (ed) check(ed.document);
        }),
        vscode.workspace.onDidSaveTextDocument(doc => { if (cfg().get('checkOnSave')) check(doc); }),
        vscode.workspace.onDidCloseTextDocument(doc => diagnostics.delete(doc.uri)),
    );
    if (vscode.window.activeTextEditor && cfg().get('checkOnSave')) check(vscode.window.activeTextEditor.document);
}

function deactivate() {}

module.exports = { activate, deactivate, parseCheck };
