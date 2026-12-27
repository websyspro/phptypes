<?php

/** Renomeia classes em projetos de mentira, pelo servidor de verdade. Uso: php testes/renomear.php */

declare(strict_types=1);

$falhas = 0;
$canos = [];

function conferir(string $caso, mixed $esperado, mixed $obtido): void
{
    global $falhas;
    $ok = $esperado === $obtido;
    $falhas += $ok ? 0 : 1;
    echo $ok ? 'ok     ' : 'FALHOU ', $caso, PHP_EOL;
    if (!$ok) {
        echo "  esperado: ", is_string($esperado) ? $esperado : json_encode($esperado), PHP_EOL,
             "  obtido:   ", is_string($obtido) ? $obtido : json_encode($obtido), PHP_EOL;
    }
}

/** @param list<array> $mensagens a última é um pedido; devolve a resposta dele */
function conversar(array $mensagens): array
{
    $p = proc_open([PHP_BINARY, '-d', 'display_startup_errors=0', dirname(__DIR__) . '/php-type-server'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $canos);
    foreach ($mensagens as $m) {
        $json = json_encode(['jsonrpc' => '2.0'] + $m);
        fwrite($canos[0], 'Content-Length: ' . strlen($json) . "\r\n\r\n$json");
    }
    do {
        $n = (int) substr((string) fgets($canos[1]), 15);
        fgets($canos[1]);
        $r = json_decode(stream_get_contents($canos[1], $n), true);
    } while (($r['id'] ?? null) !== end($mensagens)['id']);
    fclose($canos[0]);
    proc_close($p);

    return $r;
}

$pasta = str_replace('\\', '/', realpath(sys_get_temp_dir())) . '/.tphp-renomear á-' . getmypid();
$uri = fn (string $nome): string => 'file:///' . implode('/', array_map(rawurlencode(...), explode('/', ltrim("$pasta/$nome", '/'))));

function limpar(string $pasta): void
{
    foreach (array_diff(@scandir($pasta) ?: [], ['.', '..']) as $f) {
        is_dir("$pasta/$f") ? limpar("$pasta/$f") : unlink("$pasta/$f");
    }
    @rmdir($pasta);
}

/**
 * Os trechos entre « e » são os que devem mudar.
 * @param array<string, string> $arquivos
 * @return array{?string, array<string, string>, list<string>} erro, textos depois da troca, arquivos renomeados
 */
function renomear(array $arquivos, array $pedido, array $abertos = []): array
{
    global $pasta, $uri;
    limpar($pasta);
    $textos = array_map(fn (string $t) => str_replace(['«', '»'], '', $t), $arquivos);
    foreach ($textos as $nome => $t) {
        @mkdir(dirname("$pasta/$nome"), 0777, true);
        file_put_contents("$pasta/$nome", $t);
    }
    $mensagens = [
        ['id' => 1, 'method' => 'initialize', 'params' => ['workspaceFolders' => [['uri' => $uri(''), 'name' => 'x']]]],
        ['method' => 'initialized', 'params' => []],
    ];
    foreach ($abertos as $nome => $t) {
        $textos[$nome] = str_replace(['«', '»'], '', $t);
        $mensagens[] = ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $uri($nome), 'text' => $textos[$nome]]]];
    }
    $r = conversar([...$mensagens, ['id' => 9] + $pedido]);
    if (isset($r['error'])) {
        return [$r['error']['message'], $textos, []];
    }
    $renomeados = [];
    foreach ($r['result']['documentChanges'] ?? [] as $m) {
        if (($m['kind'] ?? '') === 'rename') {
            $renomeados[] = basename(rawurldecode($m['oldUri'])) . ' > ' . basename(rawurldecode($m['newUri']));
            continue;
        }
        $nome = array_values(array_filter(array_keys($textos), fn (string $n) => strcasecmp($uri($n), $m['textDocument']['uri']) === 0))[0];
        // De trás para a frente, contando colunas em UTF-16 como o editor.
        foreach (array_reverse($m['edits']) as ['range' => $i, 'newText' => $novo]) {
            $linhas = explode("\n", $textos[$nome]);
            $l = mb_convert_encoding($linhas[$i['start']['line']], 'UTF-16LE', 'UTF-8');
            $l = substr($l, 0, $i['start']['character'] * 2) . mb_convert_encoding($novo, 'UTF-16LE', 'UTF-8') . substr($l, $i['end']['character'] * 2);
            $linhas[$i['start']['line']] = mb_convert_encoding($l, 'UTF-8', 'UTF-16LE');
            $textos[$nome] = implode("\n", $linhas);
        }
    }

    return [null, $textos, $renomeados];
}

$arquivo = fn (string $de, string $para) => ['method' => 'workspace/willRenameFiles', 'params' => ['files' => [['oldUri' => $uri($de), 'newUri' => $uri($para)]]]];
$f2 = function (string $nome, string $texto, string $novo) use ($uri): array { // o § marca o cursor
    $antes = strstr(str_replace(['«', '»'], '', $texto), '§', true);
    $linha = substr($antes, (int) strrpos("\n$antes", "\n"));

    return ['method' => 'textDocument/rename', 'params' => [
        'textDocument' => ['uri' => $uri($nome)], 'newName' => $novo,
        'position' => ['line' => substr_count($antes, "\n"), 'character' => strlen(mb_convert_encoding($linha, 'UTF-16LE', 'UTF-8')) / 2],
    ]];
};

/** Confere cada arquivo contra as marcas. */
function comparar(string $caso, array $arquivos, string $novo, array $resultado): void
{
    conferir("$caso: sem erro", null, $resultado[0]);
    foreach ($arquivos as $nome => $t) {
        conferir("$caso: $nome", preg_replace('/«[^»]*»/u', $novo, $t), $resultado[1][$nome]);
    }
}

$projeto = [
    'src/ProdutoEntity.tphp' => <<<'T'
        <?php
        namespace Loja\Modelos;

        /** ProdutoEntity guarda um produto. @see «ProdutoEntity»::comDesconto */
        final class «ProdutoEntity» implements \JsonSerializable
        {
            public const ProdutoEntity = 'constante';
            public static $criados: int = 0;
            private $parecidos: «ProdutoEntity»[] = [];

            public function __construct(public readonly $nome: string, public $preco: float) { «ProdutoEntity»::$criados++; }
            public static function novo($nome: string): static { return new self($nome, 1); }
            public function ProdutoEntity(): string { return 'método'; }
            public function juntar(?«ProdutoEntity» $outro, «ProdutoEntity»|int $x = 0): «ProdutoEntity»[] { return [$this, ...array_filter([$outro])]; }
            public function jsonSerialize(): mixed { return $this->nome; }
        }
        T,
    // Mesmo namespace, sem "use".
    'src/Estoque.tphp' => <<<'T'
        <?php
        namespace Loja\Modelos;
        function ProdutoEntity(): int { return 7; }
        #[\Attribute] class Marca { public function __construct(public $c: string = '') {} }
        #[Marca(«ProdutoEntity»::class)]
        class Estoque extends \ArrayObject
        {
            public $itens: («ProdutoEntity»|null)[] = [];
            /**
             * O ProdutoEntity desta frase é só texto.
             * @param array<int, «ProdutoEntity»> $lista produtos ProdutoEntity
             * @return «ProdutoEntity»|null
             */
            public function primeiro(array $lista) { return $lista[0] ?? null; }
            public function achar(callable $f): ?«ProdutoEntity»
            {
                try {
                    foreach ($this->itens as $p) { if ($p instanceof «ProdutoEntity» && $f($p)) { return $p; } }
                } catch (\RuntimeException | \LogicException $e) { }
                return ProdutoEntity() === 7 ? null : new «ProdutoEntity»('', 0);
            }
        }
        T,
    // Importada, em grupo, junto de um texto e de um emoji antes na linha.
    'public/index.tphp' => <<<'T'
        <h1>ProdutoEntity</h1>
        <?php
        use Loja\Modelos\{Estoque, «ProdutoEntity»};
        use function Loja\Modelos\ProdutoEntity;
        foreach (['Modelos/ProdutoEntity', 'Modelos/Estoque'] as $c) { require_once is_file($x = __DIR__ . "/../src/" . basename($c) . '.php') ? $x : __DIR__ . '/../src/Produto.php'; }
        /* é😀 */ $p: «ProdutoEntity» = new «ProdutoEntity»('Caneta', 2.5);
        $e = new Estoque(); $e->itens = $p->juntar(«ProdutoEntity»::novo('Lápis'));
        $caro = fn («ProdutoEntity» $q) => $q->preco > 2;
        $nomes: string[] = array_map($q => $q->nome, $e->itens);
        echo implode(',', $nomes), ' ', $e->achar($caro)?->nome, ' ', «ProdutoEntity»::$criados, ' ', $p->ProdutoEntity(), ' ', «ProdutoEntity»::ProdutoEntity, ' ', ProdutoEntity(), ' ', "ProdutoEntity {$p->nome}";
        T,
    // Com apelido, só o import muda.
    'src/Apelido.tphp' => <<<'T'
        <?php
        namespace Loja\Outro;
        use Loja\Modelos\«ProdutoEntity» as Item, Loja\Modelos\Estoque;
        class Apelido { public $i: Item; public function f(Item $a): Item { return Item::novo('x'); } }
        T,
    // Apelido de namespace, nome completo e um arquivo .php comum.
    'src/velho.php' => <<<'T'
        <?php
        use Loja\Modelos;
        $a = new Modelos\«ProdutoEntity»('a', 1);
        /** @var \Loja\Modelos\«ProdutoEntity»[] $b */
        $b = [new \Loja\Modelos\«ProdutoEntity»('b', 1)];
        T,
    // Outra classe com o mesmo nome curto.
    'src/Fiscal.tphp' => <<<'T'
        <?php
        namespace Loja\Fiscal;
        class ProdutoEntity { public $p: ?\Loja\Modelos\«ProdutoEntity» = null; }
        $x: ProdutoEntity[] = [new ProdutoEntity()];
        T,
    'src/ProdutoEntity.php' => '<?php /* gerado */ namespace Loja\Modelos; class ProdutoEntity {}',
    'dist/.registro.json' => '{}',
    'dist/src/ProdutoEntity.php' => '<?php namespace Loja\Modelos; class ProdutoEntity {}',
    'vendor/a/b.php' => '<?php use Loja\Modelos\ProdutoEntity; new ProdutoEntity;',
];

$r = renomear($projeto, $arquivo('src/ProdutoEntity.tphp', 'src/Produto.tphp'));
comparar('arquivo', $projeto, 'Produto', $r);
conferir('arquivo: quem pediu já troca o nome dele', [], $r[2]);

// O programa renomeado compila e faz a mesma coisa.
$rodar = function (array $textos, string $modelo) use (&$pasta): string {
    limpar($pasta);
    foreach ($textos as $nome => $t) {
        if (str_ends_with($nome, '.tphp') && !str_contains($nome, 'Fiscal') && !str_contains($nome, 'Apelido')) {
            $nome = str_replace('ProdutoEntity', $modelo, $nome);
            @mkdir(dirname("$pasta/$nome"), 0777, true);
            file_put_contents("$pasta/$nome", $t);
        }
    }
    $php = escapeshellarg(PHP_BINARY) . ' -d display_startup_errors=0 ';
    exec($php . escapeshellarg(dirname(__DIR__) . '/php-type') . ' ' . escapeshellarg($pasta) . ' 2>&1', $s, $codigo);

    return $codigo !== 0 ? implode("\n", $s) : (string) shell_exec($php . escapeshellarg("$pasta/public/index.php") . ' 2>&1');
};
$sem = array_map(fn (string $t) => str_replace(['«', '»'], '', $t), $projeto);
$esperado = "<h1>ProdutoEntity</h1>\nCaneta,Lápis Caneta 2 método constante 7 ProdutoEntity Caneta";
conferir('programa antes', $esperado, $rodar($sem, 'ProdutoEntity'));
conferir('programa depois', $esperado, $rodar($r[1], 'Produto'));

// F2 no código, em um uso: a classe muda em todo lugar, e o arquivo dela também.
$comCursor = str_replace('$caro = fn («ProdutoEntity»', '$caro = fn («Prod§utoEntity»', $projeto['public/index.tphp']);
$r = renomear($projeto, $f2('public/index.tphp', $comCursor, 'Produto'), ['public/index.tphp' => $projeto['public/index.tphp']]);
comparar('F2', $projeto, 'Produto', $r);
conferir('F2: o arquivo acompanha', ['ProdutoEntity.tphp > Produto.tphp'], $r[2]);

// O texto aberto, ainda não salvo, vale mais que o do disco.
$aberto = "<?php\n// linha nova\nuse Loja\\Modelos\\«ProdutoEntity»;\n\$z = new «ProdutoEntity»('z', 1);\n";
$r = renomear($projeto, $arquivo('src/ProdutoEntity.tphp', 'src/Produto.tphp'), ['public/index.tphp' => $aberto]);
comparar('não salvo', ['public/index.tphp' => $aberto], 'Produto', $r);

// Só maiúsculas, e apelido igual ao nome.
$p = ['a/Nota.tphp' => "<?php\nnamespace A;\nclass «Nota» {}\n", 'b.tphp' => "<?php\nuse A\\«Nota» as «Nota»;\nnew «Nota»; new «nota»;\n"];
comparar('só maiúsculas', $p, 'NOTA', renomear($p, $arquivo('a/Nota.tphp', 'a/NOTA.tphp')));
$p = ['A.tphp' => "\xEF\xBB\xBF<?php class «A» {} interface B {} class C extends «A» implements B {}\r\n\$x: «A» = new «A»;\r\n"];
[$erro, $textos] = renomear($p, $arquivo('A.tphp', 'Novo.tphp'));
// O editor não vê a marca do começo: as posições são as do texto sem ela.
$p['A.tphp'] = substr($p['A.tphp'], 3);
comparar('CRLF', $p, 'Novo', renomear($p, $arquivo('A.tphp', 'Novo.tphp')));
conferir('UTF-8 com marca: posição sem contar a marca', 12, (function () use ($arquivo, $pasta, $uri) {
    file_put_contents("$pasta/A.tphp", "\xEF\xBB\xBF<?php class A {}");
    $r = conversar([
        ['id' => 1, 'method' => 'initialize', 'params' => ['workspaceFolders' => [['uri' => $uri(''), 'name' => 'x']]]],
        ['id' => 9] + $arquivo('A.tphp', 'B.tphp'),
    ]);

    return $r['result']['documentChanges'][0]['edits'][0]['range']['start']['character'];
})());

// O que não é classe, mesmo com o nome igual.
$p = ['Cor.tphp' => <<<'T'
    <?php
    enum «Cor»: string { case Cor = 'a'; const Outra = self::Cor; public static function Cor(): «Cor» { return «Cor»::Cor; } }
    interface I { const Cor = 1, X = 2; const int Cor2 = 3; }
    trait T { public $Cor; function x() { return $this->Cor + $this?->Cor() + I::Cor; } }
    function f($Cor, $y = 0) { return $Cor; }
    $v = Cor; f(Cor: 1); $z = [Cor => 1, 'Cor' => 2]; $w = $y ? Cor : 2; echo Cor; f(Cor, 2);
    class U { use T { x as Cor; T::x as protected; } public function g(«Cor» &$a, «Cor» ...$b): static|«Cor» { return $a; } }
    $k = match (true) { $y instanceof «Cor» => «Cor»::from('a'), default => «Cor»::class };
    $q = $y ? $y instanceof «Cor» : false;
    abstract class V { abstract protected «Cor» $h { get; } private static ?«Cor» $s = null; }
    /** @method static «Cor»[] todas(«Cor» $c) devolve Cor
     *  @property-read «Cor» $cor @template T of «Cor» */
    class W {}
    T];
comparar('nomes iguais', $p, 'Tinta', renomear($p, $arquivo('Cor.tphp', 'Tinta.tphp')));

// Recusas: nada muda.
$recusa = function (string $caso, string $mensagem, array $arquivos, array $pedido, array $abertos = []): void {
    conferir("recusa: $caso", $mensagem, renomear($arquivos, $pedido, $abertos)[0]);
};
$dois = ['A.tphp' => "<?php namespace N; class A {}", 'B.tphp' => '<?php namespace N; class B {}'];
$recusa('classe existente', 'Já existe a classe B.', $dois, $arquivo('A.tphp', 'B.tphp'));
$recusa('outra com esse nome no arquivo', 'c.tphp já usa outra classe chamada Novo.', $dois + ['c.tphp' => '<?php use N\A; use Z\Novo; new A; new Novo;'], $arquivo('A.tphp', 'Novo.tphp'));
$comNome = ['c.tphp' => '<?php use Z\Novo; new \N\A; new Novo;'];
conferir('nome completo não conflita', null, renomear($dois + $comNome, $arquivo('A.tphp', 'Novo.tphp'))[0]);
$t = "<?php\n\$x = new \\Date§Time(); \$x->format('a'); class Z {}";
$recusa('classe do PHP', 'DateTime é do próprio PHP.', ['z.tphp' => ''], $f2('z.tphp', $t, 'Q'), ['z.tphp' => str_replace('§', '', $t)]);
$t = "<?php\n\$x§ = 1;";
$recusa('variável', 'Por enquanto, só dá para renomear classes.', ['z.tphp' => ''], $f2('z.tphp', $t, 'Q'), ['z.tphp' => str_replace('§', '', $t)]);
$t = '<?php class Z§ {}';
foreach (['1a', 'class', 'a b', 'string', ''] as $ruim) {
    $recusa("nome '$ruim'", "$ruim não serve como nome de classe.", ['z.tphp' => ''], $f2('z.tphp', $t, $ruim), ['z.tphp' => str_replace('§', '', $t)]);
}
conferir('arquivo sem a classe do nome', [null, []], array_intersect_key(renomear(['util.tphp' => '<?php class Outra {}'], $arquivo('util.tphp', 'Novo.tphp')), [0 => 1, 2 => 1]) === [0 => null, 2 => []] ? [null, []] : 'mudou');

limpar($pasta);
echo $falhas === 0 ? "\nTudo certo.\n" : "\n$falhas falha(s).\n";
exit($falhas === 0 ? 0 : 1);
