'use strict';

const path = require('path');
const vscode = require('vscode');
const { Cliente } = require('./cliente');

const RAIZ = path.join(__dirname, '..');
const PAUSA_NA_DIGITACAO = 150; // ms

let cliente;
let erros;
let registro;
/** Documentos alterados que o servidor ainda não recebeu. */
const alterados = new Set();
let espera;

function activate(contexto) {
    erros = vscode.languages.createDiagnosticCollection('tphp');
    registro = vscode.window.createOutputChannel('tphp');

    contexto.subscriptions.push(
        erros,
        registro,
        vscode.workspace.onDidOpenTextDocument(abrir),
        vscode.workspace.onDidChangeTextDocument(({ document, contentChanges }) => {
            if (ehTphp(document) && contentChanges.length > 0) {
                alterados.add(document);
                clearTimeout(espera);
                espera = setTimeout(enviarAlterados, PAUSA_NA_DIGITACAO);
            }
        }),
        vscode.workspace.onDidCloseTextDocument((documento) => {
            alterados.delete(documento);
            if (ehTphp(documento)) {
                cliente?.notificar('textDocument/didClose', { textDocument: { uri: documento.uri.toString() } });
            }
        }),
        vscode.languages.registerCompletionItemProvider('tphp', { provideCompletionItems: completar }, '$', '>', ':', '\\', '/', "'", '"'),
        vscode.languages.registerRenameProvider('tphp', { prepareRename: prepararNome, provideRenameEdits: renomear }),
        vscode.workspace.onWillRenameFiles((e) => e.waitUntil(aoRenomearArquivos(e.files))),
        vigiarArquivos(),
        vscode.workspace.onDidChangeWorkspaceFolders(reiniciar),
        vscode.commands.registerCommand('tphp.reiniciar', reiniciar),
        vscode.workspace.onDidChangeConfiguration((e) => {
            if (e.affectsConfiguration('tphp.php')) {
                reiniciar();
            }
        }),
    );

    iniciar();
}

async function deactivate() {
    await cliente?.parar();
}

function iniciar() {
    const php = vscode.workspace.getConfiguration('tphp').get('php') || 'php';
    cliente = new Cliente(php, path.join(RAIZ, 'php-type-server'), {
        cwd: RAIZ,
        aoNotificar: (metodo, params) => {
            if (metodo === 'textDocument/publishDiagnostics') {
                erros.set(vscode.Uri.parse(params.uri), params.diagnostics.map(paraDiagnostico));
            }
        },
        aoRegistrar: (texto) => registro.append(texto),
        aoCair: (erro) => avisarQueda(php, erro),
    });
    // O servidor atende na ordem de chegada, então não é preciso esperar a resposta.
    cliente.pedir('initialize', {
        processId: process.pid,
        rootUri: null,
        capabilities: {},
        workspaceFolders: (vscode.workspace.workspaceFolders ?? []).map((p) => ({ uri: p.uri.toString(), name: p.name })),
    }).catch(() => {});
    cliente.notificar('initialized', {});
    vscode.workspace.textDocuments.forEach(abrir);
}

/** Avisa o servidor quando uma classe do projeto muda fora do editor. */
function vigiarArquivos() {
    const vigia = vscode.workspace.createFileSystemWatcher('**/*.{php,tphp}');
    const avisar = (type) => (uri) => cliente?.notificar('workspace/didChangeWatchedFiles', {
        changes: [{ uri: uri.toString(), type }],
    });
    vigia.onDidCreate(avisar(1));
    vigia.onDidChange(avisar(2));
    vigia.onDidDelete(avisar(3));
    return vigia;
}

async function reiniciar() {
    await cliente?.parar();
    erros.clear();
    iniciar();
}

async function avisarQueda(php, erro) {
    erros.clear();
    registro.appendLine(String(erro));
    const mensagem = erro.code === 'ENOENT'
        ? `tphp: não encontrei o PHP em "${php}".`
        : `tphp: ${erro.message}.`;
    const escolha = await vscode.window.showErrorMessage(mensagem, 'Configurar', 'Reiniciar', 'Ver detalhes');
    if (escolha === 'Configurar') {
        vscode.commands.executeCommand('workbench.action.openSettings', 'tphp.php');
    } else if (escolha === 'Reiniciar') {
        reiniciar();
    } else if (escolha === 'Ver detalhes') {
        registro.show();
    }
}

function abrir(documento) {
    if (ehTphp(documento)) {
        cliente?.notificar('textDocument/didOpen', {
            textDocument: {
                uri: documento.uri.toString(),
                languageId: 'tphp',
                version: documento.version,
                text: documento.getText(),
            },
        });
    }
}

function enviarAlterados() {
    clearTimeout(espera);
    for (const documento of alterados) {
        cliente?.notificar('textDocument/didChange', {
            textDocument: { uri: documento.uri.toString(), version: documento.version },
            contentChanges: [{ text: documento.getText() }],
        });
    }
    alterados.clear();
}

async function completar(documento, posicao, _cancelamento, contexto) {
    enviarAlterados(); // as sugestões precisam do texto de agora
    const itens = await cliente.pedir('textDocument/completion', {
        textDocument: { uri: documento.uri.toString() },
        position: { line: posicao.line, character: posicao.character },
        // O VS Code conta os gatilhos a partir de 0; o protocolo, a partir de 1.
        context: { triggerKind: contexto.triggerKind + 1, triggerCharacter: contexto.triggerCharacter },
    }).catch(() => []);

    return itens.map((i) => {
        const item = new vscode.CompletionItem(
            i.labelDetails ? { label: i.label, detail: i.labelDetails.detail } : i.label,
            i.kind - 1, // idem: a mesma lista, a partir de 0
        );
        item.detail = i.detail;
        item.filterText = i.filterText;
        item.sortText = i.sortText;
        item.insertText = i.insertTextFormat === 2
            ? new vscode.SnippetString(i.textEdit.newText)
            : i.textEdit.newText;
        item.range = paraIntervalo(i.textEdit.range);
        item.documentation = i.documentation && new vscode.MarkdownString().appendCodeblock(i.documentation, 'php');
        item.additionalTextEdits = i.additionalTextEdits?.map((e) => new vscode.TextEdit(paraIntervalo(e.range), e.newText));
        item.command = i.command;
        item.tags = i.tags; // 1: em desuso
        return item;
    });
}

const noCursor = (documento, posicao) => ({
    textDocument: { uri: documento.uri.toString() },
    position: { line: posicao.line, character: posicao.character },
});

async function prepararNome(documento, posicao) {
    enviarAlterados();
    const { range, placeholder } = await cliente.pedir('textDocument/prepareRename', noCursor(documento, posicao));
    return { range: paraIntervalo(range), placeholder };
}

async function renomear(documento, posicao, newName) {
    enviarAlterados();
    return paraEdicao(await cliente.pedir('textDocument/rename', { ...noCursor(documento, posicao), newName }));
}

/** O arquivo mudou de nome no Explorer: a classe que tem o nome dele acompanha. */
async function aoRenomearArquivos(arquivos) {
    enviarAlterados(); // depois de um F2, a classe já mudou e não há mais o que trocar
    try {
        return paraEdicao(await cliente.pedir('workspace/willRenameFiles', {
            files: arquivos.map(({ oldUri, newUri }) => ({ oldUri: oldUri.toString(), newUri: newUri.toString() })),
        }));
    } catch (e) {
        vscode.window.showWarningMessage(`tphp: a classe não foi renomeada. ${e.message}`);
        return new vscode.WorkspaceEdit();
    }
}

function paraEdicao(resposta) {
    const edicao = new vscode.WorkspaceEdit();
    for (const mudanca of resposta?.documentChanges ?? []) {
        if (mudanca.kind === 'rename') {
            edicao.renameFile(vscode.Uri.parse(mudanca.oldUri), vscode.Uri.parse(mudanca.newUri));
        } else {
            edicao.set(
                vscode.Uri.parse(mudanca.textDocument.uri),
                mudanca.edits.map((e) => new vscode.TextEdit(paraIntervalo(e.range), e.newText)),
            );
        }
    }
    return edicao;
}

function paraDiagnostico(d) {
    const diagnostico = new vscode.Diagnostic(
        paraIntervalo(d.range),
        d.message,
        vscode.DiagnosticSeverity.Error,
    );
    diagnostico.source = d.source;
    return diagnostico;
}

function paraIntervalo({ start, end }) {
    return new vscode.Range(start.line, start.character, end.line, end.character);
}

function ehTphp(documento) {
    return documento.languageId === 'tphp';
}

module.exports = { activate, deactivate };
