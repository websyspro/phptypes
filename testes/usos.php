<?php

/** A assinatura sob o mouse e a contagem de referências, pelo servidor de verdade. Uso: php testes/usos.php */

declare(strict_types=1);

$falhas = 0;
$canos = [];
$pasta = str_replace('\\', '/', realpath(sys_get_temp_dir())) . '/.tphp-usos-' . getmypid();
$uri = fn (string $nome): string => 'file:///' . implode('/', array_map(rawurlencode(...), explode('/', ltrim("$pasta/$nome", '/'))));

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

function avisar(string $metodo, array $params): void
{
    global $canos;
    $json = json_encode(['jsonrpc' => '2.0', 'method' => $metodo, 'params' => $params]);
    fwrite($canos[0], 'Content-Length: ' . strlen($json) . "\r\n\r\n$json");
}

function pedir(string $metodo, array $params): mixed
{
    global $canos;
    static $id = 0;
    $json = json_encode(['jsonrpc' => '2.0', 'id' => ++$id, 'method' => $metodo, 'params' => $params]);
    fwrite($canos[0], 'Content-Length: ' . strlen($json) . "\r\n\r\n$json");
    do {
        $n = (int) substr((string) fgets($canos[1]), 15);
        fgets($canos[1]);
        $r = json_decode(stream_get_contents($canos[1], $n), true);
    } while (($r['id'] ?? null) !== $id);

    return $r['result'] ?? $r['error']['message'] ?? null;
}

function abrir(string $nome, string $texto): void
{
    global $uri;
    avisar('textDocument/didOpen', ['textDocument' => ['uri' => $uri($nome), 'text' => $texto]]);
}

/** @return array{line: int, character: int} onde está o trecho */
function posicao(string $texto, string $trecho): array
{
    $antes = substr($texto, 0, (int) strpos($texto, $trecho));
    $linha = substr($antes, (int) strrpos("\n$antes", "\n"));

    return ['line' => substr_count($antes, "\n"), 'character' => strlen(mb_convert_encoding($linha, 'UTF-16LE', 'UTF-8')) / 2];
}

/** O § marca o mouse. */
function assinatura(string $texto): ?string
{
    global $uri;
    $limpo = str_replace('§', '', $texto);
    abrir('mouse.tphp', $limpo);
    $r = pedir('textDocument/hover', ['textDocument' => ['uri' => $uri('mouse.tphp')], 'position' => posicao($texto, '§')]);

    return $r === null ? null : trim(str_replace(["```php\n", "\n```"], '', $r['contents']['value']));
}

/** @return array<string, string> nome => "certas" ou "certas+possíveis" */
function contagem(string $nome, string $texto): array
{
    global $uri;
    do {
        $r = pedir('tphp/usos', ['textDocument' => ['uri' => $uri($nome)]]);
    } while (!$r['completo']);
    $achados = [];
    foreach ($r['itens'] as ['range' => $i, 'total' => $total, 'possiveis' => $possiveis]) {
        $linha = explode("\n", $texto)[$i['start']['line']];
        $achados[substr($linha, $i['start']['character'], $i['end']['character'] - $i['start']['character'])] = $total . ($possiveis > 0 ? "+$possiveis" : '');
    }

    return $achados;
}

$arquivos = [
    'src/Conta.php' => <<<'T'
        <?php
        namespace App;
        final class Conta extends Base implements Pagavel
        {
            public function __construct(private string $dono, public ?Conta $mae = null, int ...$taxas) {}
            /** @param Conta[] $outras */
            public function somar(array $outras, int $limite = 10): float { return $this->taxa(); }
            private function taxa(): float { return 1.5; }
            public function pagar(): void {}
            public static function nova(): static { return new static('x'); }
            public function sobra(): void {}
            public function __toString(): string { return ''; }
        }
        T,
    'src/Base.php' => <<<'T'
        <?php
        namespace App;
        interface Pagavel { public function pagar(): void; }
        trait Datas { public function carimbar(): void {} }
        abstract class Base { use Datas; public function sobra(): void {} }
        class Outra { public function pagar(): void {} }
        function ajudar(int $n): string { return ''; }
        T,
    'uso.tphp' => <<<'T'
        <?php
        use App\{Conta, Pagavel};
        use function App\ajudar;
        use function count;
        (count([]));
        $c = new Conta('é😀'); $c->pagar(); $c->carimbar();
        $d: Conta = Conta::nova();
        $d->somar([$c])->x;
        function paga(Pagavel $p, $q) { $p->pagar(); $q->pagar(); $q->sobra(); }
        (new App\Outra)->pagar();
        ajudar(1);
        // $c->sobra() e new Conta em comentário não contam
        T,
    'vendor/x/X.php' => '<?php $c = new \App\Conta("x"); $c->pagar();',
];
foreach ($arquivos as $nome => $t) {
    @mkdir(dirname("$pasta/$nome"), 0777, true);
    file_put_contents("$pasta/$nome", $t);
}
$processo = proc_open([PHP_BINARY, '-d', 'display_startup_errors=0', dirname(__DIR__) . '/php-type-server'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $canos);
pedir('initialize', ['workspaceFolders' => [['uri' => $uri(''), 'name' => 'x']]]);
avisar('initialized', []);

$conta = "final class App\\Conta";
$construtor = "public function Conta::__construct(\n    string \$dono,\n    ?Conta \$mae = null,\n    int ...\$taxas\n)";
$usa = "<?php\nuse App\\Conta;\nfunction f(Conta \$c, \$n) {";
foreach ([
    'new mostra a classe e o construtor' => ["$usa new Con§ta('a'); }", "$conta\n\n$construtor"],
    'nome da classe em um tipo' => ["<?php\nuse App\\Conta;\nfunction f(Con§ta \$c) {}", $conta],
    'classe no use' => ["<?php\nuse App\\Con§ta;", $conta],
    'classe do PHP' => ['<?php $d = Date§Time::createFromFormat("", "");', 'class DateTime'],
    'interface' => ['<?php $x instanceof App\Pag§avel;', 'interface App\Pagavel'],
    'método' => ["$usa \$c->so§mar([]); }", "public function Conta::somar(\n    Conta[] \$outras,\n    int \$limite = 10\n): float"],
    'método estático' => ["$usa Conta::no§va(); }", 'public static function Conta::nova(): Conta'],
    'método de trait' => ["$usa \$c->cari§mbar(); }", 'public function Base::carimbar(): void'],
    'onde o método é declarado' => ['<?php class A { protected function f§az(int $a): void {} }', 'protected function A::faz(int $a): void'],
    'propriedade' => ["$usa \$c->ma§e; }", 'public ?Conta Conta::$mae'],
    'constante' => ['<?php class A { const B = 1; } A::B§;', 'public const A::B'],
    'caso de enum' => ['<?php enum E { case Um; } E::U§m;', 'case E::Um'],
    'função do projeto' => ['<?php \App\aju§dar(1);', 'function App\ajudar(int $n): string'],
    'função com outro nome' => ['<?php use function App\{ajudar as socorro}; socor§ro(1);', 'function App\ajudar(int $n): string'],
    'função do PHP' => ['<?php str_re§peat("a", 2);', "function str_repeat(\n    string \$string,\n    int \$times\n): string"],
    'variável' => ["$usa \$§c; }", 'Conta $c'],
    'variável com valor' => ['<?php $to§tal = 1 + 2;', 'int $total'],
    'variável sem tipo' => ["$usa \$§n; }", '$n'],
    'depois de acentos' => ["$usa \$x = 'é😀'; \$c->pa§gar(); }", 'public function Conta::pagar(): void'],
    'membro que não existe' => ["$usa \$c->na§da(); }", null],
    'texto' => ['<?php $x = "Con§ta";', null],
    'comentário' => ['<?php // Con§ta', null],
    'propriedade sem terminar' => ['<?php class §A { public $a,', 'class A'],
    'código incompleto' => ["$usa \$c->pag§ar(", 'public function Conta::pagar(): void'],
] as $caso => [$texto, $esperado]) {
    conferir("mouse: $caso", $esperado, assinatura($texto));
}
abrir('mouse.tphp', '<?php');

abrir('src/Conta.php', $arquivos['src/Conta.php']);
abrir('src/Base.php', $arquivos['src/Base.php']);
conferir('referências de Conta', [
    'Conta' => '5', // dois tipos no próprio arquivo (um no PHPDoc), new, $d: Conta e Conta::nova()
    '__construct' => '2', '$dono' => '0', '$mae' => '0', 'somar' => '1', 'taxa' => '1', 'pagar' => '2+1', 'nova' => '1', 'sobra' => '0+1',
], contagem('src/Conta.php', $arquivos['src/Conta.php']));
conferir('interface, trait, classe mãe e função', [
    'Pagavel' => '2', 'pagar' => '1+1', 'Datas' => '1', 'carimbar' => '1', 'Base' => '1', 'sobra' => '0+1', 'Outra' => '1', 'ajudar' => '1',
], array_diff_key(contagem('src/Base.php', str_replace('class Outra { public function pagar', 'class Outra { public function Pagar', $arquivos['src/Base.php'])), ['Pagar' => 1]));

$onde = fn (string $nome, string $trecho): array => array_map(
    fn (array $r) => basename($r['uri']) . ':' . ($r['range']['start']['line'] + 1) . ($r['possivel'] ? '? ' : ' ') . $r['trecho'],
    pedir('textDocument/references', ['textDocument' => ['uri' => $uri($nome)], 'position' => posicao($arquivos[$nome], $trecho)]),
);
abrir('mouse.tphp', '<?php class A { function f() {} } use function count; (count([]));');
conferir('use function antes de um parêntese', ['A' => '0', 'f' => '0'], contagem('mouse.tphp', '<?php class A { function f() {} } use function count; (count([]));'));
$membros = <<<'T'
    <?php
    namespace M;
    enum Cor: string { case As = 'a'; case Azul = 'b'; const PADRAO = self::Azul; const string FUNDO = 'x', LETRA = 'y'; }
    interface Forma { const LADOS = 0; public function area(): float; }
    class Caixa implements Forma {
        public $aberta: bool = false;
        protected static ?Caixa $ultima = null;
        private array $itens = [], $nomes = [];
        public string $nome { get => strtoupper($this->nome); set($v) { $this->nome = $v; } }
        public function __construct(public readonly Cor $cor, int $solto = 1) { $this->aberta = true; $x = $solto; }
        public function area(): float { self::$ultima = $this; return static::LADOS + self::LADOS; }
    }
    function pintar(Caixa $c, Forma $f, $n) {
        echo "{$c->cor->value} $c->nome", $c->cor === Cor::As, $n->cor, $n->Cor, $f::LADOS, $f->area(), Cor::class;
        $c?->aberta; $c->$n; $c::$n();
    }
    T;
abrir('mouse.tphp', $membros);
conferir('propriedades, constantes e casos', [
    'Cor' => '3', 'As' => '1', 'Azul' => '1', 'PADRAO' => '0', 'FUNDO' => '0', 'LETRA' => '0',
    'Forma' => '2', 'LADOS' => '3', 'area' => '1', // o "area" de Caixa sobrescreve o de Forma na lista
    'Caixa' => '2', '$aberta' => '2', '$ultima' => '1', '$itens' => '0', '$nomes' => '0', '$nome' => '3', '__construct' => '0', '$cor' => '2+1',
    'pintar' => '0',
], contagem('mouse.tphp', $membros));
abrir('mouse.tphp', '<?php');
/** O § marca o cursor. Devolve "arquivo:linha:coluna". */
$declaracao = function (string $texto) use ($uri): ?string {
    $limpo = str_replace('§', '', $texto);
    abrir('mouse.tphp', $limpo);
    $r = pedir('textDocument/definition', ['textDocument' => ['uri' => $uri('mouse.tphp')], 'position' => posicao($texto, '§')]);

    return is_array($r) ? basename($r['uri']) . ':' . ($r['range']['start']['line'] + 1) . ':' . ($r['range']['start']['character'] + 1) : $r;
};
foreach ([
    'classe no instanceof' => ["$usa \$c instanceof Con§ta; }", 'Conta.php:3:13'],
    'classe no use' => ["<?php\nuse App\\Con§ta;", 'Conta.php:3:13'],
    'interface' => ['<?php $x instanceof \App\Paga§vel;', 'Base.php:3:11'],
    'método' => ["$usa \$c->so§mar([]); }", 'Conta.php:7:21'],
    'método herdado de um trait' => ["$usa \$c->cari§mbar(); }", 'Base.php:4:31'],
    'propriedade do construtor' => ["$usa \$c->ma§e; }", 'Conta.php:5:69'],
    'função' => ['<?php \App\aju§dar(1);', 'Base.php:7:10'],
    'método mágico' => ["$usa \$c->__toStr§ing(); }", 'Conta.php:12:21'],
    'classe do mesmo arquivo' => ["<?php\nclass A {}\n\$x instanceof §A;", 'mouse.tphp:2:7'],
    'caso de enum' => ["<?php\nenum E { case Um; }\nE::U§m;", 'mouse.tphp:2:15'],
    'membro só do PHPDoc' => ["<?php\n/** @property int \$id */\nclass A {}\n(new A)->i§d;", 'mouse.tphp:3:7'],
    'a própria declaração' => ['<?php class §A {}', null],
    'classe do PHP' => ['<?php new Date§Time;', null],
    'função do PHP' => ['<?php cou§nt([]);', null],
    'classe que não existe' => ['<?php new Na§da;', null],
    'variável' => ["$usa \$§c; }", null],
] as $caso => [$texto, $esperado]) {
    conferir("declaração: $caso", $esperado, $declaracao($texto));
}
abrir('mouse.tphp', '<?php');
conferir('lista de um método', ['Conta.php:7 public function somar(array $outras, int $limite = 10): float { return $this->taxa(); }'], $onde('src/Conta.php', 'taxa(): float'));
conferir('lista de outro', ["uso.tphp:8 \$d->somar([\$c])->x;"], $onde('src/Conta.php', 'somar('));
conferir('lista fora de uma declaração', [], $onde('src/Conta.php', 'namespace'));

abrir('uso.tphp', $arquivos['uso.tphp'] . "\n\$c->somar([]);");
conferir('texto ainda não salvo', '2', contagem('src/Conta.php', $arquivos['src/Conta.php'])['somar']);
file_put_contents("$pasta/novo.php", '<?php (new App\Conta("a"))->somar([]);');
avisar('workspace/didChangeWatchedFiles', ['changes' => [['uri' => $uri('novo.php'), 'type' => 1]]]);
conferir('arquivo novo', '3', contagem('src/Conta.php', $arquivos['src/Conta.php'])['somar']);
unlink("$pasta/novo.php");
avisar('workspace/didChangeWatchedFiles', ['changes' => [['uri' => $uri('novo.php'), 'type' => 3]]]);
conferir('arquivo apagado', '2', contagem('src/Conta.php', $arquivos['src/Conta.php'])['somar']);
avisar('textDocument/didClose', ['textDocument' => ['uri' => $uri('uso.tphp')]]);
conferir('fechado sem salvar', '1', contagem('src/Conta.php', $arquivos['src/Conta.php'])['somar']);
$mudado = str_replace('function somar', 'function juntar', $arquivos['src/Conta.php']);
abrir('src/Conta.php', $mudado);
conferir('método com outro nome', '0', contagem('src/Conta.php', $mudado)['juntar']);

fclose($canos[0]);
proc_close($processo);
foreach (array_keys($arquivos) as $nome) {
    unlink("$pasta/$nome");
}
array_map(fn (string $d) => rmdir("$pasta/$d"), ['src', 'vendor/x', 'vendor', '']);

echo $falhas === 0 ? "\nTudo certo.\n" : "\n$falhas falha(s).\n";
exit($falhas === 0 ? 0 : 1);
