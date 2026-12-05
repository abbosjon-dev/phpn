// phpn VS Code extension — plain JavaScript, no external dependencies.
//   language server: `phpn lsp` (lsp-client.js) for .php and .tpl
//   debugger:        type "phpn" -> `phpn dap` (gdb behind it)
//   tasks:           type "phpn" (run, build, test, check, profile, apk, doctor) with the $phpn problem matcher
'use strict';
const vscode = require('vscode');
const cp = require('child_process');
const path = require('path');
const lsp = require('./lsp-client');

let diagnostics;
let output;
let server = null;

function cfg() {
    return vscode.workspace.getConfiguration('phpn');
}

/** forward phpn check --format=json output to the Problems panel (used when the language server is off) */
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
                    vscode.window.showWarningMessage(`phpn not found: "${cfg().get('path')}". Set phpn.path in the settings.`);
                }
                return;
            }
            diagnostics.clear();
            for (const [f, list] of res) diagnostics.set(vscode.Uri.file(f), list);
        });
}

const quote = s => `'${String(s).replace(/'/g, `'\\''`)}'`;

function currentPhpFile() {
    const ed = vscode.window.activeTextEditor;
    if (!ed || !['php', 'phpn-tpl'].includes(ed.document.languageId)) {
        vscode.window.showErrorMessage('Open a PHP file first');
        return null;
    }
    return ed.document.save().then(() => ed.document.uri.fsPath);
}

function runInTerminal(sub, extra, withFile = true) {
    const pending = withFile ? currentPhpFile() : Promise.resolve(null);
    if (pending === null) return;
    pending.then(file => {
        const cwd = file ? path.dirname(file) : folderPath();
        let term = vscode.window.terminals.find(t => t.name === 'phpn');
        if (!term) term = vscode.window.createTerminal({ name: 'phpn', cwd });
        term.show(true);
        term.sendText([quote(cfg().get('path')), sub, ...(extra || []).map(quote), ...(file ? [quote(file)] : [])].join(' '));
    });
}

function folderPath() {
    const f = vscode.workspace.workspaceFolders && vscode.workspace.workspaceFolders[0];
    return f ? f.uri.fsPath : undefined;
}

// ---- language server --------------------------------------------------------------------------------------
function startServer() {
    stopServer();
    if (!cfg().get('languageServer')) return;
    server = lsp.start(cfg().get('path'), output);
    diagnostics.clear();
}

function stopServer() {
    if (server) server.dispose();
    server = null;
}

// ---- tasks ----------------------------------------------------------------------------------------------
function makeTask(def, scope) {
    const args = [def.command];
    if (def.command === 'build') args.push(...(cfg().get('buildArgs') || []));
    args.push(...(def.args || []));
    if (def.file) args.push(def.file);
    const exec = new vscode.ProcessExecution(cfg().get('path'), args, { cwd: folderPath() });
    const task = new vscode.Task(def, scope || vscode.TaskScope.Workspace, def.label || `${def.command}${def.file ? ' ' + path.basename(def.file) : ''}`, 'phpn', exec, ['$phpn']);
    if (def.command === 'build' || def.command === 'apk') task.group = vscode.TaskGroup.Build;
    if (def.command === 'test') task.group = vscode.TaskGroup.Test;
    return task;
}

const taskProvider = {
    provideTasks() {
        const ed = vscode.window.activeTextEditor;
        const file = ed && ed.document.languageId === 'php' ? '${file}' : undefined;
        const tasks = [makeTask({ type: 'phpn', command: 'test' }), makeTask({ type: 'phpn', command: 'doctor' })];
        if (file) {
            for (const command of ['run', 'build', 'check', 'profile']) tasks.push(makeTask({ type: 'phpn', command, file, label: `${command} current file` }));
        }
        return tasks;
    },
    resolveTask(task) {
        return task.definition.command ? makeTask(task.definition, task.scope) : undefined;
    },
};

// ---- debugger -------------------------------------------------------------------------------------------
const debugConfigProvider = {
    resolveDebugConfiguration(folder, config) {
        if (!config.type && !config.request && !config.name) {
            const ed = vscode.window.activeTextEditor;
            if (!ed || ed.document.languageId !== 'php') return config;
            config.type = 'phpn';
            config.name = 'phpn: debug current file';
            config.request = 'launch';
            config.program = '${file}';
            config.cwd = '${fileDirname}';
        }
        if (!config.program) {
            return vscode.window.showErrorMessage('phpn debug: set "program" to the PHP entry file').then(() => undefined);
        }
        return config;
    },
};

const debugAdapterFactory = {
    createDebugAdapterDescriptor() {
        return new vscode.DebugAdapterExecutable(cfg().get('path'), ['dap'], { cwd: folderPath() });
    },
};

function activate(context) {
    diagnostics = vscode.languages.createDiagnosticCollection('phpn');
    output = vscode.window.createOutputChannel('phpn');
    context.subscriptions.push(diagnostics, output,
        vscode.commands.registerCommand('phpn.run', () => runInTerminal('run')),
        vscode.commands.registerCommand('phpn.build', () => runInTerminal('build', cfg().get('buildArgs'))),
        vscode.commands.registerCommand('phpn.test', () => runInTerminal('test', [], false)),
        vscode.commands.registerCommand('phpn.profile', () => runInTerminal('profile')),
        vscode.commands.registerCommand('phpn.apk', () => runInTerminal('apk')),
        vscode.commands.registerCommand('phpn.doctor', () => runInTerminal('doctor', [], false)),
        vscode.commands.registerCommand('phpn.debug', () => {
            const ed = vscode.window.activeTextEditor;
            if (!ed || ed.document.languageId !== 'php') return vscode.window.showErrorMessage('Open a PHP file first');
            const file = ed.document.uri.fsPath;
            return vscode.debug.startDebugging(vscode.workspace.getWorkspaceFolder(ed.document.uri),
                { type: 'phpn', request: 'launch', name: `phpn: ${path.basename(file)}`, program: file, cwd: path.dirname(file) });
        }),
        vscode.commands.registerCommand('phpn.check', () => {
            const ed = vscode.window.activeTextEditor;
            if (ed) check(ed.document);
        }),
        vscode.commands.registerCommand('phpn.restartServer', startServer),
        vscode.workspace.onDidSaveTextDocument(doc => { if (!server && cfg().get('checkOnSave')) check(doc); }),
        vscode.workspace.onDidCloseTextDocument(doc => diagnostics.delete(doc.uri)),
        vscode.workspace.onDidChangeConfiguration(e => {
            if (e.affectsConfiguration('phpn.languageServer') || e.affectsConfiguration('phpn.path')) startServer();
        }),
        vscode.tasks.registerTaskProvider('phpn', taskProvider),
        vscode.debug.registerDebugConfigurationProvider('phpn', debugConfigProvider),
        vscode.debug.registerDebugAdapterDescriptorFactory('phpn', debugAdapterFactory),
        { dispose: stopServer },
    );
    startServer();
    if (!server && vscode.window.activeTextEditor && cfg().get('checkOnSave')) check(vscode.window.activeTextEditor.document);
}

function deactivate() {
    stopServer();
}

module.exports = { activate, deactivate, parseCheck };
