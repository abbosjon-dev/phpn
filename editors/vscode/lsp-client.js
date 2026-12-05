// Minimal Language Server Protocol client for `phpn lsp` (stdio, JSON-RPC 2.0) — plain JavaScript, no
// dependencies. Maps the server's capabilities onto VS Code's provider API: diagnostics, hover, definition,
// references, completion, signature help, document/workspace symbols and rename.
'use strict';
const vscode = require('vscode');
const cp = require('child_process');

const SELECTOR = [
    { scheme: 'file', language: 'php' },
    { scheme: 'file', language: 'phpn-tpl' },
    { scheme: 'untitled', language: 'php' },
];

/** JSON-RPC connection over a child process' stdin/stdout with Content-Length framing */
class Connection {
    constructor(proc, log) {
        this.proc = proc;
        this.log = log;
        this.nextId = 1;
        this.pending = new Map();
        this.handlers = new Map();
        this.buf = Buffer.alloc(0);
        proc.stdout.on('data', chunk => this.onData(chunk));
        proc.stderr.on('data', chunk => log(String(chunk).trimEnd()));
    }

    onData(chunk) {
        this.buf = Buffer.concat([this.buf, chunk]);
        for (;;) {
            const sep = this.buf.indexOf('\r\n\r\n');
            if (sep < 0) return;
            const m = /Content-Length:\s*(\d+)/i.exec(this.buf.slice(0, sep).toString('ascii'));
            if (!m) { this.buf = this.buf.slice(sep + 4); continue; }
            const len = Number(m[1]);
            if (this.buf.length < sep + 4 + len) return;
            const body = this.buf.slice(sep + 4, sep + 4 + len).toString('utf8');
            this.buf = this.buf.slice(sep + 4 + len);
            let msg;
            try { msg = JSON.parse(body); } catch (e) { this.log(`bad message: ${e}`); continue; }
            this.dispatch(msg);
        }
    }

    dispatch(msg) {
        if (msg.id !== undefined && msg.method === undefined) {
            const p = this.pending.get(msg.id);
            if (!p) return;
            this.pending.delete(msg.id);
            if (msg.error) p.reject(new Error(msg.error.message)); else p.resolve(msg.result);
        } else if (msg.method) {
            const h = this.handlers.get(msg.method);
            const res = h ? h(msg.params) : null;
            if (msg.id !== undefined) this.write({ jsonrpc: '2.0', id: msg.id, result: res === undefined ? null : res });
        }
    }

    write(msg) {
        const body = Buffer.from(JSON.stringify(msg), 'utf8');
        this.proc.stdin.write(`Content-Length: ${body.length}\r\n\r\n`);
        this.proc.stdin.write(body);
    }

    request(method, params, token) {
        const id = this.nextId++;
        return new Promise((resolve, reject) => {
            this.pending.set(id, { resolve, reject });
            this.write({ jsonrpc: '2.0', id, method, params });
            if (token) token.onCancellationRequested(() => {
                if (this.pending.delete(id)) {
                    this.write({ jsonrpc: '2.0', method: '$/cancelRequest', params: { id } });
                    resolve(null);
                }
            });
        });
    }

    notify(method, params) { this.write({ jsonrpc: '2.0', method, params }); }
    on(method, fn) { this.handlers.set(method, fn); }
}

// ---- LSP <-> VS Code conversions ------------------------------------------------------------------------
const pos = p => new vscode.Position(p.line, p.character);
const range = r => new vscode.Range(pos(r.start), pos(r.end));
const loc = l => new vscode.Location(vscode.Uri.parse(l.uri), range(l.range));
const lspPos = p => ({ line: p.line, character: p.character });
const docPos = (doc, p) => ({ textDocument: { uri: doc.uri.toString() }, position: lspPos(p) });
const markup = c => {
    if (c == null) return '';
    if (typeof c === 'string') return c;
    if (Array.isArray(c)) return c.map(markup).join('\n\n');
    if (c.kind === 'markdown') return new vscode.MarkdownString(c.value);
    if (c.language) return new vscode.MarkdownString('```' + c.language + '\n' + c.value + '\n```');
    return c.value || '';
};
// LSP CompletionItemKind / SymbolKind are 1-based; VS Code's enums are 0-based
const completionKind = k => (k ? k - 1 : vscode.CompletionItemKind.Text);
const symbolKind = k => (k ? k - 1 : vscode.SymbolKind.Variable);
const severity = s => [vscode.DiagnosticSeverity.Error, vscode.DiagnosticSeverity.Error, vscode.DiagnosticSeverity.Warning,
    vscode.DiagnosticSeverity.Information, vscode.DiagnosticSeverity.Hint][s || 1];

function workspaceEdit(we) {
    const edit = new vscode.WorkspaceEdit();
    if (!we) return edit;
    for (const [uri, edits] of Object.entries(we.changes || {})) {
        for (const e of edits) edit.replace(vscode.Uri.parse(uri), range(e.range), e.newText);
    }
    for (const dc of we.documentChanges || []) {
        for (const e of dc.edits || []) edit.replace(vscode.Uri.parse(dc.textDocument.uri), range(e.range), e.newText);
    }
    return edit;
}

function symbols(list) {
    return (list || []).map(s => {
        if (s.location) {
            return new vscode.SymbolInformation(s.name, symbolKind(s.kind), s.containerName || '', loc(s.location));
        }
        const d = new vscode.DocumentSymbol(s.name, s.detail || '', symbolKind(s.kind), range(s.range), range(s.selectionRange || s.range));
        d.children = symbols(s.children);
        return d;
    });
}

function completionItem(it) {
    const item = new vscode.CompletionItem(it.label, completionKind(it.kind));
    item.detail = it.detail;
    if (it.documentation) item.documentation = markup(it.documentation);
    if (it.sortText) item.sortText = it.sortText;
    if (it.filterText) item.filterText = it.filterText;
    if (it.textEdit) {
        item.range = range(it.textEdit.range || it.textEdit.insert);
        item.insertText = it.textEdit.newText;
    } else if (it.insertText) {
        item.insertText = it.insertText;
    }
    if (it.insertTextFormat === 2 && typeof item.insertText === 'string') item.insertText = new vscode.SnippetString(item.insertText);
    if (it.command) item.command = it.command;
    return item;
}

/**
 * Starts `phpn lsp` and registers the providers. Returns a Disposable that stops the server.
 * @param {string} command path to phpn
 * @param {vscode.OutputChannel} output
 */
function start(command, output) {
    const log = s => output.appendLine(`[lsp] ${s}`);
    const folder = vscode.workspace.workspaceFolders && vscode.workspace.workspaceFolders[0];
    let proc;
    try {
        proc = cp.spawn(command, ['lsp'], { cwd: folder ? folder.uri.fsPath : undefined, stdio: ['pipe', 'pipe', 'pipe'] });
    } catch (e) {
        log(`cannot start ${command} lsp: ${e}`);
        return null;
    }
    const subs = [];
    const conn = new Connection(proc, log);
    const diagnostics = vscode.languages.createDiagnosticCollection('phpn-lsp');
    subs.push(diagnostics);
    let stopped = false;
    proc.on('error', e => {
        log(`${command} lsp: ${e.message}`);
        if (e.code === 'ENOENT') vscode.window.showWarningMessage(`phpn not found: "${command}". Set phpn.path in the settings.`);
    });
    proc.on('exit', code => {
        if (!stopped) log(`server exited (${code})`);
        for (const p of conn.pending.values()) p.resolve(null);
        conn.pending.clear();
    });

    conn.on('textDocument/publishDiagnostics', p => {
        diagnostics.set(vscode.Uri.parse(p.uri), (p.diagnostics || []).map(d => {
            const v = new vscode.Diagnostic(range(d.range), d.message, severity(d.severity));
            v.source = d.source || 'phpn';
            if (d.code !== undefined) v.code = d.code;
            return v;
        }));
    });
    conn.on('window/logMessage', p => log(p.message));
    conn.on('window/showMessage', p => vscode.window.showInformationMessage(p.message));
    conn.on('workspace/configuration', p => (p.items || []).map(() => null));
    conn.on('client/registerCapability', () => null);

    const tracked = doc => vscode.languages.match(SELECTOR, doc) > 0;
    const open = doc => {
        if (!tracked(doc)) return;
        conn.notify('textDocument/didOpen', { textDocument: { uri: doc.uri.toString(), languageId: doc.languageId, version: doc.version, text: doc.getText() } });
    };

    const ready = conn.request('initialize', {
        processId: process.pid,
        clientInfo: { name: 'vscode-phpn' },
        rootUri: folder ? folder.uri.toString() : null,
        workspaceFolders: (vscode.workspace.workspaceFolders || []).map(f => ({ uri: f.uri.toString(), name: f.name })),
        capabilities: {
            general: { positionEncodings: ['utf-16'] },
            textDocument: {
                synchronization: { didSave: true },
                hover: { contentFormat: ['markdown', 'plaintext'] },
                completion: { completionItem: { snippetSupport: true, documentationFormat: ['markdown', 'plaintext'] } },
                signatureHelp: { signatureInformation: { documentationFormat: ['markdown', 'plaintext'], parameterInformation: { labelOffsetSupport: true } } },
                documentSymbol: { hierarchicalDocumentSymbolSupport: true },
                rename: { prepareSupport: true },
                publishDiagnostics: {},
            },
            workspace: { symbol: {}, workspaceFolders: true },
        },
    }).then(res => {
        conn.notify('initialized', {});
        vscode.workspace.textDocuments.forEach(open);
        return (res && res.capabilities) || {};
    });

    subs.push(
        vscode.workspace.onDidOpenTextDocument(open),
        vscode.workspace.onDidChangeTextDocument(e => {
            if (!tracked(e.document) || e.contentChanges.length === 0) return;
            conn.notify('textDocument/didChange', {
                textDocument: { uri: e.document.uri.toString(), version: e.document.version },
                contentChanges: [{ text: e.document.getText() }],
            });
        }),
        vscode.workspace.onDidSaveTextDocument(doc => {
            if (tracked(doc)) conn.notify('textDocument/didSave', { textDocument: { uri: doc.uri.toString() }, text: doc.getText() });
        }),
        vscode.workspace.onDidCloseTextDocument(doc => {
            if (!tracked(doc)) return;
            conn.notify('textDocument/didClose', { textDocument: { uri: doc.uri.toString() } });
            diagnostics.delete(doc.uri);
        }),
    );

    const req = (method, params, token) => ready.then(() => conn.request(method, params, token)).catch(e => { log(`${method}: ${e.message}`); return null; });

    ready.then(caps => {
        const L = vscode.languages;
        if (caps.hoverProvider) subs.push(L.registerHoverProvider(SELECTOR, {
            provideHover: (doc, p, t) => req('textDocument/hover', docPos(doc, p), t)
                .then(h => (h ? new vscode.Hover(markup(h.contents), h.range ? range(h.range) : undefined) : null)),
        }));
        if (caps.definitionProvider) subs.push(L.registerDefinitionProvider(SELECTOR, {
            provideDefinition: (doc, p, t) => req('textDocument/definition', docPos(doc, p), t)
                .then(r => (r ? (Array.isArray(r) ? r : [r]).map(l => (l.targetUri ? new vscode.Location(vscode.Uri.parse(l.targetUri), range(l.targetSelectionRange || l.targetRange)) : loc(l))) : null)),
        }));
        if (caps.referencesProvider) subs.push(L.registerReferenceProvider(SELECTOR, {
            provideReferences: (doc, p, ctx, t) => req('textDocument/references', { ...docPos(doc, p), context: { includeDeclaration: ctx.includeDeclaration } }, t)
                .then(r => (r || []).map(loc)),
        }));
        if (caps.completionProvider) subs.push(L.registerCompletionItemProvider(SELECTOR, {
            provideCompletionItems: (doc, p, t, ctx) => req('textDocument/completion', {
                ...docPos(doc, p),
                context: { triggerKind: ctx.triggerKind + 1, triggerCharacter: ctx.triggerCharacter },
            }, t).then(r => {
                if (!r) return null;
                const items = Array.isArray(r) ? r : r.items || [];
                return new vscode.CompletionList(items.map(completionItem), !Array.isArray(r) && !!r.isIncomplete);
            }),
        }, ...(caps.completionProvider.triggerCharacters || [])));
        if (caps.signatureHelpProvider) subs.push(L.registerSignatureHelpProvider(SELECTOR, {
            provideSignatureHelp: (doc, p, t) => req('textDocument/signatureHelp', docPos(doc, p), t).then(s => {
                if (!s || !s.signatures || !s.signatures.length) return null;
                const help = new vscode.SignatureHelp();
                help.activeSignature = s.activeSignature || 0;
                help.activeParameter = s.activeParameter || 0;
                help.signatures = s.signatures.map(sig => {
                    const info = new vscode.SignatureInformation(sig.label, markup(sig.documentation));
                    info.parameters = (sig.parameters || []).map(pa => new vscode.ParameterInformation(pa.label, markup(pa.documentation)));
                    if (sig.activeParameter !== undefined) info.activeParameter = sig.activeParameter;
                    return info;
                });
                return help;
            }),
        }, ...(caps.signatureHelpProvider.triggerCharacters || ['(', ','])));
        if (caps.documentSymbolProvider) subs.push(L.registerDocumentSymbolProvider(SELECTOR, {
            provideDocumentSymbols: (doc, t) => req('textDocument/documentSymbol', { textDocument: { uri: doc.uri.toString() } }, t).then(symbols),
        }));
        if (caps.workspaceSymbolProvider) subs.push(L.registerWorkspaceSymbolProvider({
            provideWorkspaceSymbols: (q, t) => req('workspace/symbol', { query: q }, t).then(symbols),
        }));
        if (caps.renameProvider) subs.push(L.registerRenameProvider(SELECTOR, {
            prepareRename: (doc, p, t) => req('textDocument/prepareRename', docPos(doc, p), t).then(r => {
                if (!r) throw new Error('This symbol cannot be renamed');
                return r.range ? { range: range(r.range), placeholder: r.placeholder } : range(r);
            }),
            provideRenameEdits: (doc, p, newName, t) => req('textDocument/rename', { ...docPos(doc, p), newName }, t).then(workspaceEdit),
        }));
    }).catch(e => log(`initialize failed: ${e.message}`));

    return new vscode.Disposable(() => {
        stopped = true;
        subs.forEach(s => s.dispose());
        if (proc.exitCode === null) {
            conn.request('shutdown', null).then(() => conn.notify('exit', null), () => {});
            setTimeout(() => { if (proc.exitCode === null) proc.kill(); }, 2000);
        }
    });
}

module.exports = { start, Connection, completionKind, symbolKind };
