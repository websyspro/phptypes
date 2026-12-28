<?php

/** Projetos com phptypes.json: o que é compilado, a dist e os .tphp antigos. Uso: php testes/projeto.php */

declare(strict_types=1);

require dirname(__DIR__) . '/src/Fonte.php';

$raiz = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phptypes-' . bin2hex(random_bytes(6));
$falhas = 0;

function conferir(string $nome, bool $certo, string $detalhe = ''): void
{
    global $falhas;
    $falhas += $certo ? 0 : 1;
    echo $certo ? 'ok     ' : 'FALHOU ', $nome, $certo ? '' : "\n$detalhe", PHP_EOL;
}

/** @param array<string, string> $arquivos */
function criar(string $nome, array $arquivos): string
{
    global $raiz;
    foreach ($arquivos as $caminho => $texto) {
        $inteiro = "$raiz/$nome/$caminho";
        is_dir(dirname($inteiro)) || mkdir(dirname($inteiro), recursive: true);
        file_put_contents($inteiro, $texto);
    }

    return realpath("$raiz/$nome");
}

/** @return array{int, string} */
function rodar(string ...$argumentos): array
{
    $comando = [PHP_BINARY, '-d', 'display_startup_errors=0', dirname(__DIR__) . '/php-type', ...$argumentos];
    exec(implode(' ', array_map(escapeshellarg(...), $comando)) . ' 2>&1', $linhas, $codigo);

    return [$codigo, implode("\n", $linhas)];
}

function apagar(string $pasta): void
{
    $itens = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pasta, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($itens as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($pasta);
}

$comTipos = "<?php\n\$nome: string = 'Ana';\necho \$nome;\n";
$pagina = "<h1>Oi</h1>\n<?php \$total: int = 2; ?>\n<p><?= \$total ?></p>\n";
$texto = fn (string $caminho): string => (string) @file_get_contents($caminho);

$p = criar('tipos', [
    'phptypes.json' => "\u{FEFF}{ \"tipos\": true }",
    'index.php' => $comTipos,
    'pagina.html' => $pagina,
    'pura.html' => '<p>só HTML</p>',
    'estilo.css' => 'p {}',
    'antigo.tphp' => $comTipos,
    'antigo.php' => 'velho',
    'vendor/a/b.php' => $comTipos,
    '.ferramenta.php' => 'x',
]);
[$codigo, $saida] = rodar('--build', $p);
conferir('dist: compila', $codigo === 0, $saida);
conferir('dist: o .php vira PHP comum', str_contains($texto("$p/dist/index.php"), '/** @var string $nome */'), $texto("$p/dist/index.php"));
conferir('dist: o PHP do .html também', str_contains($texto("$p/dist/pagina.html"), '/** @var int $total */') && str_contains($texto("$p/dist/pagina.html"), '<h1>Oi</h1>'));
conferir('dist: o resto vai como está', $texto("$p/dist/pura.html") === '<p>só HTML</p>' && $texto("$p/dist/estilo.css") === 'p {}');
conferir('dist: o .tphp antigo ainda gera o .php', str_contains($texto("$p/dist/antigo.php"), '/** @var string $nome */') && !is_file("$p/dist/antigo.tphp"));
conferir('dist: sem o phptypes.json, os de ferramentas e o vendor', !is_file("$p/dist/phptypes.json") && !is_file("$p/dist/.ferramenta.php") && !is_dir("$p/dist/vendor"));
conferir('os originais ficam como estavam', $texto("$p/index.php") === $comTipos && $texto("$p/pagina.html") === $pagina);
conferir('a segunda dist é igual', rodar('--build', $p)[0] === 0 && is_file("$p/dist/index.php"));

[$codigo, $saida] = rodar($p);
conferir('sem saída, recusa', $codigo === 1 && $texto("$p/index.php") === $comTipos, $saida);
[$codigo, $saida] = rodar($p, "--saida=$p");
conferir('a saída não pode ser o projeto', $codigo === 1 && $texto("$p/index.php") === $comTipos, $saida);
[$codigo, $saida] = rodar("$p/index.php");
conferir('um arquivo não é gravado sobre ele mesmo', $codigo === 1 && $texto("$p/index.php") === $comTipos, $saida);
[$codigo, $saida] = rodar("$p/pagina.html", "--projeto=$p", "--saida=$raiz/copia");
conferir('um arquivo só, com --saida', $codigo === 0 && str_contains($texto("$raiz/copia/pagina.html"), '@var int'), $saida);

$p = criar('erro', ['phptypes.json' => '{"tipos": true}', 'a.html' => "<p>\n<?php \$n: int = 'x'; ?>"]);
[$codigo, $saida] = rodar('--build', $p);
conferir('erro de tipo no .html, com a linha', $codigo === 1 && str_contains($saida, 'a.html:2: ') && !is_dir("$p/dist"), $saida);

foreach (['false' => '{"tipos": false}', 'sem a marca' => '{}', 'com erro' => '{'] as $nome => $json) {
    $p = criar("padrao $nome", ['phptypes.json' => $json, 'index.php' => $comTipos]);
    conferir("tipos $nome: o .php vai como está", rodar('--build', $p)[0] === 0 && $texto("$p/dist/index.php") === $comTipos);
}

$p = criar('legado', ['tphp.json' => '{}', 'a.tphp' => $comTipos, 'b.php' => '<?php echo 1;']);
conferir('legado: o .php sai ao lado do .tphp', rodar($p)[0] === 0 && str_contains($texto("$p/a.php"), '@var string') && $texto("$p/b.php") === '<?php echo 1;');

$p = criar('perto', ['phptypes.json' => '{"tipos": true}', 'src/a.php' => '', 'vendor/x/b.php' => '', 'comum/phptypes.json' => '{}', 'comum/c.php' => '']);
conferir('vale o phptypes.json mais próximo', Fonte::doProjetoComTipos("$p/src/a.php") && !Fonte::doProjetoComTipos("$p/comum/c.php"));
conferir('o vendor já vem pronto', !Fonte::doProjetoComTipos("$p/vendor/x/b.php"));

apagar($raiz);
echo $falhas === 0 ? "\nTudo certo.\n" : "\n$falhas falha(s).\n";
exit($falhas === 0 ? 0 : 1);
