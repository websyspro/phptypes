'use strict';

/**
 * Roda dentro de um VS Code de verdade:
 * code <pasta vazia> --extensionDevelopmentPath=<pasta> --extensionTestsPath=<pasta>/testes/vscode.js
 * O resultado vai para o arquivo em TPHP_RESULTADO.
 */
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vscode = require('vscode');

async function esperar(condicao, oque) {
    for (let i = 0; i < 100; i++) {
        const valor = await condicao();
        if (valor) {
            return valor;
        }
        await new Promise((r) => setTimeout(r, 100));
    }
    throw new Error(`não aconteceu em 10 s: ${oque}`);
}

exports.run = async () => {
    const linhas = [];
    const pasta = vscode.workspace.workspaceFolders[0].uri.fsPath;
    const rotulos = (lista) => lista.items.map((i) => i.label.label ?? i.label);
    try {
        const uri = vscode.Uri.file(path.join(pasta, 'a.tphp'));
        fs.writeFileSync(uri.fsPath, '<?php\n$teste: Cliente[] = [];\n$r = $x ? $teste : FOO;\n\n');
        const documento = await vscode.workspace.openTextDocument(uri);
        const editor = await vscode.window.showTextDocument(documento);
        assert.strictEqual(documento.languageId, 'tphp');
        linhas.push('ok linguagem');

        const tokens = await vscode.commands.executeCommand('_workbench.captureSyntaxTokens', uri);
        const lista = Array.isArray(tokens) ? tokens : tokens.tokens;
        const escopo = (texto) => lista.find((t) => t.c === texto)?.t ?? '';
        assert.match(escopo('Cliente'), /support\.class/);
        assert.doesNotMatch(escopo('FOO'), /support\.class/);
        linhas.push('ok cores');

        await editor.edit((e) => e.insert(new vscode.Position(3, 0), '$'));
        const sugestoes = await vscode.commands.executeCommand(
            'vscode.executeCompletionItemProvider', uri, new vscode.Position(3, 1), '$',
        );
        const teste = sugestoes.items.find((i) => i.label === '$teste');
        assert.strictEqual(teste?.detail, 'Cliente[]');
        linhas.push('ok sugestões');

        const [erro] = await esperar(() => {
            const d = vscode.languages.getDiagnostics(uri);
            return d.length > 0 && d;
        }, 'erro sublinhado');
        assert.strictEqual(erro.source, 'tphp');
        linhas.push(`ok erro sublinhado: linha ${erro.range.start.line + 1}: ${erro.message}`);

        await editor.edit((e) => e.insert(new vscode.Position(3, 1), 'teste;'));
        await esperar(() => vscode.languages.getDiagnostics(uri).length === 0, 'erro sumir');
        linhas.push('ok erro some ao corrigir');

        // Classe em outro arquivo, criada com o editor já aberto.
        fs.writeFileSync(
            path.join(pasta, 'Cliente.tphp'),
            '<?php\nclass Cliente { public $nome: string; function renomear($novo: string): static {} }\n',
        );
        await editor.edit((e) => e.insert(new vscode.Position(4, 0), '$teste[0]->'));
        const membros = await esperar(async () => {
            const l = await vscode.commands.executeCommand(
                'vscode.executeCompletionItemProvider', uri, new vscode.Position(4, 11), '>',
            );
            return rotulos(l).includes('nome') && l;
        }, 'membros de Cliente');
        const renomear = membros.items.find((i) => i.label.label === 'renomear');
        assert.strictEqual(renomear.insertText.value, 'renomear($0)');
        assert.strictEqual(renomear.kind, vscode.CompletionItemKind.Method);
        assert.strictEqual(membros.items.find((i) => i.label === 'nome').kind, vscode.CompletionItemKind.Property);
        linhas.push('ok membros de classe de outro arquivo');

        await editor.edit((e) => e.replace(new vscode.Range(4, 0, 4, 11), '$teste[] = 5;'));
        const [tipo] = await esperar(() => {
            const d = vscode.languages.getDiagnostics(uri);
            return d.some((x) => x.message.includes('esperado Cliente')) && d;
        }, 'erro de tipo');
        assert.strictEqual(documento.getText(tipo.range), '5');
        linhas.push(`ok erro de tipo: ${tipo.message}`);

        const fim = documento.lineAt(4).range.end;
        await editor.edit((e) => e.replace(new vscode.Range(4, 0, 4, fim.character), "$teste[0]->nomee = 'Ana Maria';"));
        const [membro] = await esperar(() => {
            const d = vscode.languages.getDiagnostics(uri);
            return d.some((x) => x.message.includes('nomee')) && d;
        }, 'membro inexistente');
        linhas.push(`ok membro inexistente: ${membro.message}`);

        await editor.edit((e) => e.replace(documento.lineAt(4).range, 'array_filter($teste, $c => $c->);'));
        const curta = await vscode.commands.executeCommand(
            'vscode.executeCompletionItemProvider', uri, new vscode.Position(4, 31), '>',
        );
        assert.ok(rotulos(curta).includes('nome'), rotulos(curta).join());
        linhas.push('ok função curta sabe o tipo de $c');

        await vscode.commands.executeCommand('tphp.reiniciar');
        const depois = await vscode.commands.executeCommand(
            'vscode.executeCompletionItemProvider', uri, new vscode.Position(3, 1), '$',
        );
        assert.ok(depois.items.some((i) => i.label === '$teste'));
        linhas.push('ok reiniciar servidor');

        // O próprio PHP
        const php = vscode.Uri.file(path.join(pasta, 'b.tphp'));
        fs.writeFileSync(php.fsPath, "<?php\nrequir\nnew Fulano\nrequire __DIR__ . '/';\n");
        fs.mkdirSync(path.join(pasta, 'src'), { recursive: true });
        fs.writeFileSync(path.join(pasta, 'src', 'Fulano.tphp'), '<?php\nnamespace App;\nclass Fulano {}\n');
        await vscode.workspace.openTextDocument(php);
        const pedir = (linha, coluna, gatilho) => vscode.commands.executeCommand('vscode.executeCompletionItemProvider', php, new vscode.Position(linha, coluna), gatilho);
        assert.ok(rotulos(await pedir(1, 6)).includes('require_once'));
        const fulano = await esperar(async () => (await pedir(2, 10)).items.find((i) => i.label === 'Fulano' || i.label.label === 'Fulano'), 'classe do projeto');
        assert.match(fulano.additionalTextEdits[0].newText, /use App\\Fulano;/);
        assert.ok(rotulos(await pedir(3, 20, '/')).includes('src/'));
        linhas.push('ok palavras, classes e arquivos do require');

        // Renomear a classe: F2 no código e pelo nome do arquivo.
        const loja = vscode.Uri.file(path.join(pasta, 'Loja.tphp'));
        fs.writeFileSync(loja.fsPath, '<?php\nclass Loja { public $c: Cliente[] = []; }\n');
        const docLoja = await vscode.workspace.openTextDocument(loja);
        await vscode.window.showTextDocument(docLoja);
        const resposta = await vscode.commands.executeCommand('vscode.executeDocumentRenameProvider', loja, new vscode.Position(1, 30), 'Pessoa');
        // Este comando devolve a troca do arquivo antes dos textos; o plugin manda depois, como aqui.
        const edicao = new vscode.WorkspaceEdit();
        resposta.entries().forEach(([onde, trocas]) => edicao.set(onde, trocas));
        edicao.renameFile(vscode.Uri.file(path.join(pasta, 'Cliente.tphp')), vscode.Uri.file(path.join(pasta, 'Pessoa.tphp')));
        assert.ok(await vscode.workspace.applyEdit(edicao));
        assert.match(docLoja.getText(), /\$c: Pessoa\[\]/);
        await esperar(() => fs.existsSync(path.join(pasta, 'Pessoa.tphp')), 'arquivo da classe acompanhar');
        const pessoa = vscode.Uri.file(path.join(pasta, 'Pessoa.tphp'));
        assert.match((await vscode.workspace.openTextDocument(pessoa)).getText(), /class Pessoa /);
        linhas.push('ok F2 renomeia a classe e o arquivo');
        await vscode.workspace.saveAll();
        const troca = new vscode.WorkspaceEdit();
        troca.renameFile(pessoa, vscode.Uri.file(path.join(pasta, 'Gente.tphp')));
        assert.ok(await vscode.workspace.applyEdit(troca));
        await esperar(() => /\$c: Gente\[\]/.test(docLoja.getText()), 'classe acompanhar o arquivo');
        linhas.push('ok renomear o arquivo renomeia a classe', 'TUDO CERTO');
    } catch (e) {
        linhas.push(`FALHOU ${e.stack}`);
        throw e;
    } finally {
        fs.writeFileSync(process.env.TPHP_RESULTADO, linhas.join('\n'));
        fs.rmSync(path.join(pasta, 'a.tphp'), { force: true });
        fs.rmSync(path.join(pasta, 'src'), { recursive: true, force: true });
        ['b', 'Cliente', 'Loja', 'Pessoa', 'Gente'].forEach((n) => fs.rmSync(path.join(pasta, `${n}.tphp`), { force: true }));
    }
};
