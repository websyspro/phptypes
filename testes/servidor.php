<?php

/** Abre o php-type-server de verdade e conversa com ele como um editor. Uso: php testes/servidor.php */

declare(strict_types=1);

$processo = proc_open(
    [PHP_BINARY, dirname(__DIR__) . '/php-type-server'],
    [['pipe', 'r'], ['pipe', 'w'], STDERR],
    $canos,
);
$falhas = 0;

function enviar(array $m): void
{
    global $canos;
    $json = json_encode(['jsonrpc' => '2.0'] + $m);
    fwrite($canos[0], 'Content-Length: ' . strlen($json) . "\r\n\r\n$json");
}

function receber(): array
{
    global $canos;
    $n = (int) substr((string) fgets($canos[1]), 15);
    fgets($canos[1]);

    return json_decode(stream_get_contents($canos[1], $n), true);
}

/** Abre o texto e devolve o primeiro erro como "linha:coluna-coluna mensagem", ou ''. */
function erro(string $texto): string
{
    enviar(['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => 'file:///a.tphp', 'text' => $texto]]]);
    $d = receber()['params']['diagnostics'][0] ?? null;

    return $d === null ? '' : sprintf(
        '%d:%d-%d %s',
        $d['range']['start']['line'],
        $d['range']['start']['character'],
        $d['range']['end']['character'],
        $d['message'],
    );
}

/** O § marca o cursor. Devolve "nome:tipo" sem as superglobais. */
function sugestoes(string $texto, bool $cru = false): array
{
    [$antes, $depois] = explode('§', $texto);
    erro($antes . $depois);
    $linha = substr($antes, (int) strrpos("\n$antes", "\n"));
    enviar(['id' => 7, 'method' => 'textDocument/completion', 'params' => [
        'textDocument' => ['uri' => 'file:///a.tphp'],
        'position' => ['line' => substr_count($antes, "\n"), 'character' => strlen(mb_convert_encoding($linha, 'UTF-16LE', 'UTF-8')) / 2],
    ]]);
    $itens = receber()['result'];
    if ($cru) {
        return $itens;
    }
    $itens = array_filter($itens, fn ($i) => $i['sortText'][0] === '0');
    $nomes = array_map(fn ($i) => $i['label'] . (isset($i['detail']) ? ":$i[detail]" : ''), $itens);
    sort($nomes);

    return $nomes;
}

function conferir(string $caso, mixed $esperado, mixed $obtido): void
{
    global $falhas;
    $ok = $esperado === $obtido;
    $falhas += $ok ? 0 : 1;
    echo $ok ? 'ok     ' : 'FALHOU ', $caso, PHP_EOL;
    if (!$ok) {
        echo '  esperado: ', json_encode($esperado, JSON_UNESCAPED_UNICODE), PHP_EOL,
             '  obtido:   ', json_encode($obtido, JSON_UNESCAPED_UNICODE), PHP_EOL;
    }
}

// Um projeto de mentira, com .tphp e .php, em uma pasta que tem ponto no caminho.
$pasta = str_replace('\\', '/', sys_get_temp_dir()) . '/.tphp-teste-' . getmypid();
$uriDaPasta = 'file:///' . str_replace(':', '%3A', ltrim($pasta, '/'));
$arquivos = [
    'Cliente.tphp' => <<<'T'
        <?php
        namespace App\Modelos;
        use App\Base;
        class Cliente extends Base {
            public $nome: string = '';
            private $senha: string = '';
            public ?Cliente $indicadoPor = null;
            public function __construct(public readonly Pedido[] $pedidos = []) {}
            public function renomear($novo: string): static { return $this; }
            public static function todos(): Cliente[] { return []; }
            public const LIMITE = 10;
            public static $total: int = 0;
        }
        T,
    'Pedido.php' => <<<'T'
        <?php
        namespace App\Modelos;
        enum Situacao: string { case Aberto = 'a'; case Pago = 'p'; public function rotulo(): string { return ''; } }
        class Pedido {
            public Situacao $situacao;
            /** @var array<int, Cliente> */
            public array $clientes = [];
            /** @return list<Pedido>|null */
            public function filhos() {}
        }
        T,
    'Base.php' => <<<'T'
        <?php
        namespace App;
        trait Datas { public \DateTime $criadoEm; private function carimbar(): void {} }
        abstract class Base { use Datas; public int $id = 0; protected function salvar(): bool { return true; } private $so; }
        function achar(int $id): Modelos\Cliente { }
        T,
    'vendor/x/X.php' => '<?php namespace App; class DoVendor { public $x; }',
    'vendor/composer/autoload_psr4.php' => <<<'T'
        <?php
        file_put_contents(__DIR__ . '/EXECUTOU', '1');
        return array(
            'Acme\\Banco\\' => array($vendorDir . '/acme/banco/src', $vendorDir . '/acme/extra'),
            'App\\' => array($baseDir . '/app'),
        );
        T,
    'vendor/composer/autoload_classmap.php' => <<<'T'
        <?php
        return array(
            'Antiga_Classe' => $vendorDir . '/antiga/lib.inc.php',
        );
        T,
    'vendor/composer/autoload_files.php' => <<<'T'
        <?php
        return array(
            'abc123' => $vendorDir . '/acme/banco/helpers.php',
        );
        T,
    'vendor/acme/banco/src/Model.php' => <<<'T'
        <?php
        namespace Acme\Banco;
        /** @mixin \Acme\Banco\Consulta */
        abstract class Model { public function salvar(array $opcoes = []): bool {} public static function __callStatic($m, $a) {} public function __call($m, $a) {} }
        T,
    'vendor/acme/extra/Consulta.php' => <<<'T'
        <?php
        namespace Acme\Banco;
        class Consulta {
            /** @return $this */
            public function onde(string $campo, $valor) {}
            /** @param string $nome */
            public function ordenar($nome) {}
            public function limite(int $n): static {}
            protected function interno() {}
        }
        T,
    'vendor/acme/banco/src/DB.php' => <<<'T'
        <?php
        namespace Acme\Banco;
        /**
         * @method static \Acme\Banco\Consulta tabela(string $nome, string|null $como = null)
         * @method static void limpar()
         * @property-read Model $modelo
         */
        class DB { public static function __callStatic($m, $a) {} }
        T,
    'vendor/acme/banco/helpers.php' => "<?php\nif (! function_exists('consulta')) {\n    function consulta(): \\Acme\\Banco\\Consulta {}\n}",
    'vendor/antiga/lib.inc.php' => '<?php class Antiga_Classe { public $velha; }',
    'Usuario.tphp' => '<?php namespace App; use Acme\Banco\Model; class Usuario extends Model { public $email: string = ""; }',
    'Cliente.php' => '<?php namespace App\Modelos; class Cliente { public $GERADO; }',
];
foreach ($arquivos as $nome => $conteudo) {
    @mkdir(dirname("$pasta/$nome"), 0777, true);
    file_put_contents("$pasta/$nome", $conteudo);
}

enviar(['id' => 1, 'method' => 'initialize', 'params' => ['workspaceFolders' => [['uri' => $uriDaPasta, 'name' => 'x']]]]);
conferir('initialize', ['$', '>', ':', '\\', '/', "'", '"'], receber()['result']['capabilities']['completionProvider']['triggerCharacters']);

enviar(['method' => 'initialized', 'params' => []]);

conferir('arquivo certo não tem erro', '', erro("<?php\n\$x: int[] = [1];\n"));
conferir('tipo sem valor', "1:10-11 esperado '=' depois de '\$x: int[]'", erro("<?php\n  \$x: int[];\n"));
conferir('coluna em UTF-16', "1:20-21 esperado '=' depois de '\$x: int[]'", erro("<?php\n/* é😀 */   \$x: int[];\n"));
conferir('colchete aberto', "1:12-13 '[' não foi fechado", erro("<?php\n\$x: int[] = [1;\n"));
conferir(
    'erro de sintaxe na linha original, mesmo com PHPDoc de várias linhas',
    '2:2-11',
    substr(erro("<?php\nfunction f(int[] \$a, int[] \$b): int[] { return \$a; }\n  echo 1 2;\n"), 0, 6),
);

conferir('arquivo', ['$a:Cliente[]', '$b:int'], sugestoes("<?php\n\$a: Cliente[] = [];\n\$b = 1;\n\$§\n\$depois = 1;"));
conferir('função não vê o arquivo', ['$dentro:int', '$p:Cliente[]', '$q:?int'], sugestoes(
    "<?php\n\$fora = 1;\nfunction f(Cliente[] \$p, \$q: ?int) {\n if (\$p) { \$dentro = 1; }\n \$§\n}\n",
));
conferir('método tem $this', ['$n:(A|B)[]', '$this:A'], sugestoes(
    "<?php\nclass A { public int[] \$prop = [];\n function m((A|B)[] \$n) { \$§ }\n}\n",
));
conferir('método estático não tem $this', ['$n'], sugestoes("<?php\nclass A { public static function m(\$n) { \$§ } }"));
conferir('closure só vê o use', ['$c', '$u:int'], sugestoes("<?php\n\$u = 1; \$v = 2;\n\$f = function (\$c) use (\$u) { \$§ };"));
conferir('dentro do use, vê o de fora', ['$f', '$u:int'], sugestoes("<?php\n\$u = 1;\n\$f = function (\$c) use (\$§) { };"));
conferir('fn vê o de fora', ['$c:int', '$f', '$u:int'], sugestoes("<?php\n\$u = 1;\n\$f = fn (int \$c) => \$§;"));
conferir('variável de fn não vaza', ['$f:Closure', '$u:int'], sugestoes("<?php\n\$u = 1;\n\$f = fn (\$c) => \$c;\n\$§"));
conferir('código incompleto', ['$a', '$p'], sugestoes("<?php\nfunction f(\$p) {\n \$a = [1, foo(\n \$§\n}\nfunction g(\$z) {}\n"));
conferir('ternário não vira tipo', ['$a:int', '$b'], sugestoes("<?php\n\$a = 1; \$b = \$a ? \$b : C;\n\$§"));
conferir('dentro de aspas duplas', ['$a:int'], sugestoes("<?php\n\$a = 1; echo \"oi \$§\";"));
conferir('comentário', [], sugestoes("<?php\n\$a = 1; // \$§\n"));
conferir('aspas simples', [], sugestoes("<?php\n\$a = 1; echo '\$§';"));
conferir('depois de ->', [], sugestoes("<?php\n\$a = 1; \$a->§"));
conferir('corpo da classe', [], sugestoes("<?php\n\$a = 1; class A { public \$§ }"));

/** Nomes sugeridos em um arquivo que usa o projeto. */
function membros(string $codigo): string
{
    $itens = sugestoes("<?php\nnamespace App;\nuse App\\Modelos\\{Cliente, Pedido as P};\n$codigo", true);
    $nomes = array_diff(array_column($itens, 'label'), ['class']); // "::class" tem um caso só dele
    sort($nomes);

    return implode(' ', $nomes);
}

$cliente = 'criadoEm id indicadoPor nome pedidos renomear';
$pedido = 'clientes filhos situacao';
conferir('lista tipada: $teste[0]->', $cliente, membros('$teste: Cliente[] = []; $teste[0]->§'));
conferir('foreach em lista tipada', $cliente, membros('$teste: Cliente[] = []; foreach ($teste as $k => $c) { $c->§ }'));
conferir('a lista em si não tem membros', '', membros('$teste: Cliente[] = []; $teste->§'));
conferir('começando a digitar', $cliente, membros('$c = new Cliente(); $c->no§'));
conferir('new entre parênteses', $cliente, membros('(new Cliente())->§'));
conferir('new sem parênteses', $cliente, membros('$c = new Cliente; $c->§'));
conferir('corrente de métodos', $pedido, membros("\$c = new Cliente();\n\$c->renomear('x')\n  ->indicadoPor?->pedidos[0]\n  ->§"));
conferir('apelido no use e PHPDoc array<int, Cliente>', $cliente, membros('$p = new P(); foreach ($p->clientes as $c) $c->§'));
conferir('PHPDoc list<Pedido>|null', $pedido, membros('$p = new P(); $p->filhos()[1]->§'));
conferir('enum', 'name rotulo value', membros('$p = new P(); $p->situacao->§'));
conferir('método estático que devolve lista', $cliente, membros('Cliente::todos()[0]->§'));
conferir('depois de ::', '$total LIMITE todos', membros('Cliente::§'));
conferir('::class', true, in_array('class', array_column(sugestoes("<?php\nclass A {}\nA::§", true), 'label'), true));
conferir('depois de ::$', '$total', membros('Cliente::$§'));
conferir('casos de enum', 'Aberto Pago cases from tryFrom', membros('\App\Modelos\Situacao::§'));
conferir('função do projeto', $cliente, membros('achar(1)->§'));
conferir('array_filter mantém o tipo', $cliente, membros('$t: Cliente[] = []; foreach (array_filter($t, fn ($x) => $x) as $c) { $c->§ }'));
conferir('literal de lista', $cliente, membros('$t = [new Cliente(), new Cliente()]; $t[0]->§'));
conferir('coalesce com null', $cliente, membros('$c = $x->y ?? new Cliente(); $c->§'));
conferir('ternário une os tipos', "$pedido", membros('$c = $x ? new P() : null; $c->§'));
conferir('união', 'clientes criadoEm filhos id indicadoPor nome pedidos renomear situacao', membros('function f(Cliente|P $x) { $x->§ }'));
conferir('parâmetro com @param', $cliente, membros('/** @param Cliente[] $l */ function f(array $l) { $l[0]->§ }'));
conferir('comentário @var', $cliente, membros('/** @var Cliente $c */ $c = algo(); $c->§'));
conferir('fn enxerga o de fora', $cliente, membros('$c = new Cliente(); $f = fn () => $c->§;'));
conferir('closure com use', $cliente, membros('$c = new Cliente(); $f = function () use ($c) { $c->§ };'));
conferir('usar a própria variável na atribuição', $cliente, membros('$c = new Cliente(); $c = $c->§;'));
conferir('catch', 'aviso', membros('class E { public $aviso; } try {} catch (E $e) { $e->§ }'));
conferir(
    '$this vê privados e protegidos, inclusive do pai',
    'carimbar criadoEm g id meu privado salvar',
    membros('class Z extends Base { use Datas; private $meu: int = 1; private function privado() {} function g() { $this->§ } }'),
);
conferir('de fora não vê privados', 'g', membros('class Z { private $meu; protected $p; function g() {} } (new Z)->§'));
conferir('parent::', '__construct f', membros('class M { function __construct() {} function f() {} } class N extends M { function g() { parent::§ } }'));
conferir('classe do vendor ainda não é lida', '', membros('(new DoVendor)->§'));
conferir('$c sabe o tipo em array_filter', $cliente, membros('$t: Cliente[] = []; array_filter($t, $c => $c->§)'));
conferir('com o código ainda aberto', $cliente, membros('$t: Cliente[] = []; $x = array_filter($t, $c => str_starts_with($c->§'));
conferir('parâmetro com tipo e sem fn', $cliente, membros('$x = (Cliente $c) => $c->§;'));
conferir('lista que vem de array_map', $cliente, membros('$t: Cliente[] = []; array_map($p => $p->indicadoPor, $t)[0]->§'));
conferir('em um método, com $this', $cliente, membros('class R { private Cliente[] $l = []; function f($letra: string) { return array_filter($this->l, $c => $c->§); } }'));
conferir('variáveis dentro da função curta', ['$c:Cliente', '$l:Cliente[]'], sugestoes("<?php\nclass Cliente {}\n\$l: Cliente[] = [];\narray_filter(\$l, \$c => \$§);"));

$consulta = 'limite onde ordenar';
conferir('vendor: pai pelo psr-4 e @mixin', "email $consulta salvar", membros('(new Usuario)->§'));
conferir('vendor: @mixin chamado como estático', $consulta, membros('Usuario::§'));
conferir('vendor: corrente que começa no @mixin', $consulta, membros('Usuario::onde("a", 1)->limite(2)->§'));
conferir('vendor: facade com @method', 'limpar tabela', membros('\Acme\Banco\DB::§'));
conferir('vendor: retorno de @method', $consulta, membros('\Acme\Banco\DB::tabela("x")->§'));
conferir('vendor: @property-read', "$consulta salvar", membros('(new \Acme\Banco\DB)->modelo->§'));
conferir('vendor: função de helpers', $consulta, membros('consulta()->§'));
conferir('vendor: classmap', 'velha', membros('(new \Antiga_Classe)->§'));
conferir('vendor: o mapa do Composer é lido, não executado', false, is_file("$pasta/vendor/composer/EXECUTOU"));
conferir('PHP: DateTime', true, str_contains(membros('$d = new \DateTime(); $d->modify("+1 day")->§'), 'format'));
conferir('PHP: PDO', true, str_contains(membros('$p: \PDO = conectar(); $p->query("x")->§'), 'fetchAll'));
conferir('PHP: constante de classe', true, str_contains(membros('\PDO::§'), 'FETCH_ASSOC'));

$comVendor = "<?php\nnamespace App;\nuse Acme\\Banco\\DB;\n";
conferir('vendor: uso certo não tem aviso', '', erro($comVendor . 'Usuario::onde("a", 1)->ordenar(5)->limite("3"); DB::qualquer(); (new Usuario)->magico()->x; DB::tabela("a")->onde(1, 2);'));
conferir('vendor: método errado', "3:21-27 'ordnar' não existe em Consulta. Seria 'ordenar'?", erro($comVendor . 'DB::tabela("clien")->ordnar("a");'));
conferir('vendor: argumento impossível', '3:19-21 parâmetro $n: esperado int, recebido array', erro($comVendor . 'consulta()->limite([]);'));

conferir('tipo desconhecido fica quieto', '', membros('$x = qualquer(); $x->§'));
conferir('conta não vira o tipo do último operando', '', membros('$c = 1 + new Cliente(); $c->§'));
conferir('herança circular não trava', 'a b', membros('class A1 extends B1 { public $a; } class B1 extends A1 { public $b; } (new A1)->§'));

$itens = array_column(sugestoes("<?php\nclass A { function um(\$x, \$y) {} function zero(): ?A {} }\n(new A)->§", true), null, 'label');
conferir('método com parâmetros', ['um($0)', '($x, $y)'], [$itens['um']['textEdit']['newText'], $itens['um']['labelDetails']['detail']]);
conferir('método sem parâmetros', ['zero()', '?A'], [$itens['zero']['textEdit']['newText'], $itens['zero']['detail']]);

conferir('tipo de classe de outro arquivo', "3:21-28 item de \$t: esperado Cliente, recebido Pedido", erro(
    "<?php\nnamespace App;\nuse App\\Modelos\\{Cliente, Pedido as P};\n\$t: Cliente[] =     [new P()];",
));

file_put_contents("$pasta/Pedido.php", '<?php namespace App\Modelos; class Pedido { public $mudou; }');
enviar(['method' => 'workspace/didChangeWatchedFiles', 'params' => ['changes' => [['uri' => "$uriDaPasta/Pedido.php", 'type' => 2]]]]);
receber(); // o arquivo aberto é conferido de novo
conferir('arquivo mudou no disco', 'mudou', membros('(new P)->§'));
unlink("$pasta/Pedido.php");
enviar(['method' => 'workspace/didChangeWatchedFiles', 'params' => ['changes' => [['uri' => "$uriDaPasta/Pedido.php", 'type' => 3]]]]);
receber(); // o arquivo aberto é conferido de novo
conferir('arquivo apagado', '', membros('(new P)->§'));

$item = sugestoes("<?php\n\$teste = 1;\n/* é😀 */ \$te§", true)[0];
conferir('troca o prefixo digitado', [10, 13], [
    $item['textEdit']['range']['start']['character'],
    $item['textEdit']['range']['end']['character'],
]);

// Com "tipos" no phptypes.json, o .php segue as regras dos tipos; sem ele, só as do PHP.
$uriDoPhp = "$uriDaPasta/pagina.php";
$errosDoPhp = fn (): array => array_column(receber()['params']['diagnostics'], 'message');
$comAviso = function (string $json) use ($pasta, $uriDaPasta, $uriDoPhp): array {
    file_put_contents("$pasta/phptypes.json", $json);
    enviar(['method' => 'workspace/didChangeWatchedFiles', 'params' => ['changes' => [['uri' => "$uriDaPasta/phptypes.json", 'type' => 2]]]]);
    do {
        $r = receber()['params'];
    } while ($r['uri'] !== $uriDoPhp);

    return array_column($r['diagnostics'], 'message');
};
enviar(['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $uriDoPhp, 'text' => "<?php\n\$n: int = 'x';"]]]);
conferir('.php sem o phptypes.json', 1, count($errosDoPhp()));
conferir('.php com tipos', ['esperado int, recebido string'], array_map(fn ($m) => preg_replace('/^.*?: /', '', $m), $comAviso('{"tipos": true}')));
conferir('.php sem tipos de novo', true, !str_contains(implode('', $comAviso('{"tipos": false}')), 'esperado int'));
unlink("$pasta/phptypes.json");

enviar(['id' => 2, 'method' => 'foo/bar']);
conferir('método desconhecido', -32601, receber()['error']['code']);
enviar(['id' => 3, 'method' => 'shutdown']);
receber();
enviar(['method' => 'exit']);
conferir('encerra limpo', 0, proc_close($processo));

foreach (array_keys($arquivos) as $nome) {
    @unlink("$pasta/$nome");
}
array_map(fn ($d) => @rmdir("$pasta/$d"), [
    'vendor/x', 'vendor/composer', 'vendor/acme/banco/src', 'vendor/acme/banco', 'vendor/acme/extra', 'vendor/acme',
    'vendor/antiga', 'vendor', '',
]);

echo $falhas === 0 ? "\nTudo certo.\n" : "\n$falhas falha(s).\n";
exit($falhas === 0 ? 0 : 1);
