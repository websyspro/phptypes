<?php

/** Confere o que a checagem acusa e, principalmente, o que ela não pode acusar. Uso: php testes/tipos.php */

declare(strict_types=1);

foreach (['Fonte', 'Setas', 'Compilador', 'Tipos', 'Escopo', 'Declaracoes', 'Nativas', 'Vendor', 'Projeto', 'Inferencia', 'Checagem'] as $classe) {
    require dirname(__DIR__) . "/src/$classe.php";
}
set_error_handler(function (int $_, string $mensagem, string $arquivo, int $linha): never {
    throw new ErrorException($mensagem, 0, 1, $arquivo, $linha);
});

const BASE = <<<'T'
    <?php
    namespace App;
    interface TemNome {}
    interface Outra {}
    class Pessoa implements TemNome { public $nome: string = ''; public $idade: ?int = null; public static $total: int = 0; }
    class Cliente extends Pessoa {
        public Pedido[] $pedidos = [];
        public function __construct(string $nome = '', int ...$notas) {}
        public function add(Pedido $p, $vezes: int = 1): static { return $this; }
        public function primeiro(): ?Pedido { return null; }
    }
    class Pedido { public function __toString(): string { return ''; } }
    class Loja { public $dono: Cliente; }
    enum Cor: string { case Azul = 'a'; }
    function buscar(int $id): ?Cliente { return null; }
    function lista(Cliente[] $c): void {}
    function porRef(&$x) {}
    T;

/** @return string[] "trecho sublinhado | mensagem" */
function erros(string $codigo): array
{
    $fonte = BASE . "\n" . $codigo;
    (new Compilador($fonte))->compilar(); // o próprio teste precisa ser código válido
    $escopo = new Escopo($fonte);
    $aqui = new Declaracoes($escopo);
    $projeto = new Projeto();
    $projeto->atualizar('teste.tphp', $aqui);

    return array_map(
        fn (array $e) => substr($fonte, $e['de'], $e['ate'] - $e['de']) . ' | ' . $e['mensagem'],
        (new Checagem($escopo, $aqui, $projeto))->erros(),
    );
}

$acusa = [
    // código => o que deve ser acusado
    '$t: Cliente[] = [new Pedido()];' => 'new Pedido() | item de $t: esperado Cliente, recebido Pedido',
    '$i: int = \'dez\';' => "'dez' | \$i: esperado int, recebido string",
    '$t: Cliente[] = [new Cliente(), new Pedido(), new Cliente()];' => 'new Pedido() | item de $t: esperado Cliente, recebido Pedido',
    '$t: Cliente[] = []; $t[] = new Pedido();' => 'new Pedido() | item de $t: esperado Cliente, recebido Pedido',
    '$t: Cliente[] = new Cliente();' => 'new Cliente() | $t: esperado Cliente[], recebido Cliente',
    '$t: int[][] = [[1], [\'a\']];' => "'a' | item de \$t: esperado int, recebido string",
    '$c: Cliente = null;' => 'null | $c: esperado Cliente, recebido null',
    '$c: Cliente = new Cliente(); $c = new Pedido();' => 'new Pedido() | $c: esperado Cliente, recebido Pedido',
    '$i: int = 1; if ($i) { $i = "a $i"; }' => '"a $i" | $i: esperado int, recebido string',
    '$p = new Pedido(); $c: Cliente = $p;' => '$p | $c: esperado Cliente, recebido Pedido',
    '$l: Pedido[] = []; foreach ($l as $p) { $c: Cliente = $p; }' => '$p | $c: esperado Cliente, recebido Pedido',
    'lista([new Pedido()]);' => 'new Pedido() | item de parâmetro $c: esperado Cliente, recebido Pedido',
    'buscar(\'1\');' => "'1' | parâmetro \$id: esperado int, recebido string",
    '(new Cliente())->add(new Cliente());' => 'new Cliente() | parâmetro $p: esperado Pedido, recebido Cliente',
    '(new Cliente())->add(new Pedido(), vezes: \'x\');' => "'x' | parâmetro \$vezes: esperado int, recebido string",
    'new Cliente(\'a\', 1, \'b\');' => "'b' | parâmetro \$notas: esperado int, recebido string",
    '$p = new Pessoa(); $p->nome = 5;' => '5 | propriedade nome: esperado string, recebido int',
    'Pessoa::$total = \'x\';' => "'x' | \$total: esperado int, recebido string",
    '$l: Loja = new Loja(); $l->dono->pedidos[] = new Cliente();' => 'new Cliente() | item de pedidos: esperado Pedido, recebido Cliente',
    'function f(): int { return \'a\'; }' => "'a' | retorno: esperado int, recebido string",
    'function f(): Cliente[] { return [new Pedido()]; }' => 'new Pedido() | item de retorno: esperado Cliente, recebido Pedido',
    'class Z { public $x: int = \'a\'; }' => "'a' | \$x: esperado int, recebido string",
    'class Z { private $x: int = 1; function g() { $this->x = true; } }' => 'true | propriedade x: esperado int, recebido bool',
    '$i: int = strlen(\'a\') > 1;' => "strlen('a') > 1 | \$i: esperado int, recebido bool",
    '$s: string = strlen(\'a\');' => "strlen('a') | \$s: esperado string, recebido int",
    '$i: int = 1 + 2.5;' => '1 + 2.5 | $i: esperado int, recebido float',
    '$c: Cor = \'a\';' => "'a' | \$c: esperado Cor, recebido string",
    '$c: Cliente = Cor::Azul;' => 'Cor::Azul | $c: esperado Cliente, recebido Cor',
    '$c: Cliente = $x ? new Pedido() : null;' => '$x ? new Pedido() : null | $c: esperado Cliente, recebido Pedido|null',
    '$d: \DateTimeInterface = new Cliente();' => 'new Cliente() | $d: esperado DateTimeInterface, recebido Cliente',
    '$t: string|int = [];' => '[] | $t: esperado string|int, recebido array',
    '$t: Cliente[] = [new Cliente()]; $t[0]->nomee = \'Ana\';' => "nomee | 'nomee' não existe em Cliente. Seria 'nome'?",
    '(new Cliente())->ad(new Pedido());' => "ad | 'ad' não existe em Cliente. Seria 'add'?",
    '$c = new Cliente(); echo "oi $c->nom";' => "nom | 'nom' não existe em Cliente. Seria 'nome'?",
    '$c = buscar(1); $c->zzzzzz;' => "zzzzzz | 'zzzzzz' não existe em Cliente",
    'Cor::Azu;' => "Azu | 'Azu' não existe em Cor. Seria 'Azul'?",
    'Pessoa::$totla;' => "\$totla | '\$totla' não existe em Pessoa. Seria 'total'?",
    'class Z { function g() { $this->semDeclarar = 1; } }' => "semDeclarar | 'semDeclarar' não existe em Z",
    'class Z extends \Exception {} (new Z())->getMesage();' => "getMesage | 'getMesage' não existe em Z. Seria 'getMessage'?",
    'function f(TemNome $x) { $x->add(); }' => "add | 'add' não existe em TemNome",
    '$d = new \DateTime(); $d->formt("Y");' => "formt | 'formt' não existe em DateTime. Seria 'format'?",
    '$d = new \DateTime(); $c: Cliente = $d->diff($d);' => '$d->diff($d) | $c: esperado Cliente, recebido DateInterval',
    '\PDO::FETCH_ASOC;' => "FETCH_ASOC | 'FETCH_ASOC' não existe em PDO. Seria 'FETCH_ASSOC'?",
    '(new \DateTime())->setTime([], 1);' => '[] | parâmetro $hour: esperado int, recebido array',
    'new \ArrayObject(new Cliente(), "x", 5); new \DateTime(new Cliente());' => 'new Cliente() | parâmetro $datetime: esperado string, recebido Cliente',
    '$l: Cliente[] = []; array_filter($l, $c => $c->nomee);' => "nomee | 'nomee' não existe em Cliente. Seria 'nome'?",
    '$l: Cliente[] = []; array_filter($l, (Cliente $c) => $c->nomee);' => "nomee | 'nomee' não existe em Cliente. Seria 'nome'?",
    '$l: Cliente[] = []; array_filter($l, fn ($c) => $c->nomee);' => "nomee | 'nomee' não existe em Cliente. Seria 'nome'?",
    '$l: Cliente[] = []; array_filter($l, function ($c) { return $c->nomee; });' => "nomee | 'nomee' não existe em Cliente. Seria 'nome'?",
    '$l: Cliente[] = []; usort($l, ($a, $b) => $a->nome <=> $b->nomee);' => "nomee | 'nomee' não existe em Cliente. Seria 'nome'?",
    '$l: Cliente[] = []; $n: int[] = array_map($c => $c->nome, $l);' => 'array_map($c => $c->nome, $l) | $n: esperado int[], recebido string[]',
    '$l: Cliente[] = []; $p: Pedido[] = array_filter($l, $c => $c->idade);' => 'array_filter($l, $c => $c->idade) | $p: esperado Pedido[], recebido Cliente[]',
    '$l: Cliente[] = []; array_map($c => array_filter($c->pedidos, $p => $p->xyzw), $l);' => "xyzw | 'xyzw' não existe em Pedido",
    'function f(Cliente ...$c) { $p: Pedido[] = $c; $c[0]->nomee; }' => '$c | $p: esperado Pedido[], recebido Cliente[]' . "\n" . "nomee | 'nomee' não existe em Cliente. Seria 'nome'?",
];

$aceita = [
    'combina' => '$t: Cliente[] = [new Cliente()]; $i: int = 1; $f: float = 1; $s: string = "a" . 1; $n: ?int = null;',
    'filha no lugar da mãe' => '$p: Pessoa = new Cliente(); $l: Pessoa[] = [new Cliente()]; $n: TemNome = new Cliente();',
    'lista vazia e lista desconhecida' => '$t: Cliente[] = []; $t = carregar(); $t = $x["a"]; $t = array_map($f, []);',
    'espalhar lista' => '$a: Cliente[] = []; $b: Cliente[] = [...$a, new Cliente()];',
    'chaves' => '$m: Cliente[] = [\'a\' => new Cliente(), 2 => new Cliente()];',
    'classe fora do projeto' => '$r: \Vendor\Request = new Cliente(); $c: Cliente = new \Vendor\X();',
    'classe que herda do vendor' => 'class V extends \Vendor\Base {} $t: TemNome = new V();',
    'nativas' => '$d: \DateTimeInterface = new \DateTimeImmutable(); $f: callable = fn () => 1; $e: \Throwable = new \RuntimeException(); $i: iterable = [];',
    'pode ser null, mas pode não ser' => '$c: Cliente = buscar(1); $p: Pedido = $c->primeiro();',
    'coalesce' => '$c: Cliente = buscar(1) ?? new Cliente(); $s: string = $_GET["a"] ?? null; $c = buscar(1) ?? throw new \Exception();',
    'ternário com lado desconhecido' => '$i: int = $x ? \'a\' : algo();',
    'atribuída em um if' => '$x = null; if ($a) { $x = new Cliente(); } $c: Cliente = $x;',
    'mudou só em um if' => '$x = new Cliente(); if ($a) { $x = null; } $c: Cliente = $x;',
    'if sem chaves' => '$x = null; if ($a) $x = new Cliente(); $c: Cliente = $x;',
    'if: endif' => '$x = null; if ($a): $x = new Cliente(); else: $x = 1; endif; $c: Cliente = $x;',
    'switch' => 'switch ($a) { case 1: $x = new Cliente(); break; case 2: $x = 1; break; } $c: Cliente = $x;',
    'próxima volta do laço' => '$x = null; foreach ([1, 2] as $i) { if ($x) { $c: Cliente = $x; } $x = new Cliente(); }',
    'while' => '$x = null; while (true) { $c: Cliente = $x; $x = new Cliente(); }',
    'por referência' => '$x = null; porRef($x); $c: Cliente = $x;',
    'por referência em função do PHP' => '$m = null; preg_match("/a/", "a", $m); $l: string[] = $m;',
    'por referência em função desconhecida' => '$x = null; outra($x); $c: Cliente = $x;',
    'closure por referência' => '$x = null; $f = function () use (&$x) { $x = new Cliente(); }; $f(); $c: Cliente = $x;',
    'desmontar lista' => '$a = 1; [$a, $b] = pegar(); $c: Cliente = $a; foreach ($z as [$b, $a]) { $c = $a; }',
    'desmontar com chaves' => '$a = 1; [\'k\' => $a] = pegar(); $c: Cliente = $a;',
    'item trocado depois' => '$l = [new Pedido()]; $l[0] = new Cliente(); $c: Cliente = $l[0];',
    'operador composto' => '$x = 1; $x .= "a"; $s: string = $x; $y = null; $y ??= new Cliente(); $c: Cliente = $y;',
    'instanceof' => 'function f(TemNome $x) { if ($x instanceof Outra) { $o: Outra = $x; } }',
    'is_string' => 'function f(int $x) { if (is_string($x)) { $s: string = $x; } }',
    'filha confirmada' => 'function f(Pessoa $p) { $c: Cliente = $p; }',
    'parâmetro reaproveitado' => 'function f(int $x) { $x = (string) $x; return $x; }',
    'parâmetro = null' => 'function f(Cliente $x = null, int $y = null) {} f(null, null);',
    'variável de mesmo nome em outra função' => '$x: int = 1; function f() { $x = "a"; } $g = function () { $x = "a"; };',
    'gerador' => 'function f(): iterable { yield 1; return 5; }',
    'return de closure dentro da função' => 'function f(): int { $g = function () { return "a"; }; usort($l, fn ($a, $b) => "x"); return 1; }',
    'return $this e self' => 'class Z { function a(): static { return $this; } function b(): self { return new self(); } function c(): static { return new static(); } }',
    'trait' => 'trait Tr { function a(): TemNome { return $this; } }',
    'casts e contas' => '$i: int = (int) "5"; $i = (int) $a + 1; $i = 10 / 2; $i = -5; $i = 5 % 2; $i = $a + 1; $f: float = 2 ** 3; $b: bool = !$a; $i = 1 <=> 2;',
    'função do PHP que devolve união' => '$p: int = strpos("a", "b"); $s: string = json_encode([]);',
    'objeto que vira texto' => '$s: string = new Pedido();',
    'PHPDoc com tipos do PHPStan' => '/** @param positive-int $a @return class-string<Cliente> */ function f($a) { return "x"; } f(5); f("a");',
    'template' => '/** @template T @param T $x @return T */ function f($x) { return $x; } $c: Cliente = f(new Pedido());',
    'argumentos espalhados e f(...)' => 'buscar(...["1"]); $f = buscar(...); $a: string = $f(1);',
    'propriedade dinâmica' => '$c = new \stdClass(); $i: int = $c->naoExiste; $c->a = 1; $d = (object) []; $d->a = 1; $x = json_decode("{}"); $x->a = 1;',
    'membros que existem' => '$c = new Cliente(); $c->nome = "a"; $c->ADD(new Pedido())->add(new Pedido())->pedidos[0]->__toString(); Cliente::$total; Cor::Azul->value; Cor::Azul->name; Cor::cases(); Cor::from("a"); Cliente::class;',
    'métodos mágicos' => 'class G { function __get($n) {} function __call($n, $a) {} static function __callStatic($n, $a) {} } $g = new G(); $g->a; $g->b(); G::c();',
    'propriedades dinâmicas permitidas' => '#[\AllowDynamicProperties] class G {} (new G())->a = 1; /** @property int $z */ final class H {} (new H())->z = 1;',
    'membros de pai nativo ou do vendor' => 'class E extends \Exception {} (new E())->getMessage(); (new E())->getPrevious(); class V extends \Vendor\Base {} (new V())->algo()->x; (new \DateTime())->format("Y");',
    'trait conhecido e desconhecido' => 'trait Tr { public $p; function m() { $this->n(); } } class A1 { use Tr; function n() { $this->p = 1; $this->m(); } } class A2 { use \Vendor\T; function n() { $this->x(); } }',
    'membro opcional' => '$c = new Cliente(); isset($c->zz); empty($c->zz); $c->zz ?? 1; if (isset($a, $c->zz)) {}',
    'membro confirmado' => 'function f(Pessoa $p, TemNome $t) { if ($p instanceof Cliente) { $p->pedidos; } if (method_exists($t, "x")) { $t->x(); } }',
    'nome do membro em variável' => '$c = new Cliente(); $n = "x"; $c->$n; $c->{$n}(); Cliente::$n();',
    'classe anônima' => '$o = new class { public $a = 1; function m() { return $this->a; } }; $o->m();',
    'união em que um lado tem' => 'function f(Cliente|Pedido $x) { $x->nome; }',
    'constante herdada e nativa' => 'class P1 { const K = 1; } class P2 extends P1 { function f() { return [self::K, static::K, parent::K, \DateTime::ATOM]; } }',
    'classes do PHP' => '$d = new \DateTime("now"); $d->setTimezone(new \DateTimeZone("UTC"))->format("Y"); $i = $d->diff(new \DateTimeImmutable()); $i->days; $i->y; $e = new \Exception("a", 1, null); $e->getTrace(); $a = new \ArrayObject([1]); $a->append(1); count($a); $o = new \SplObjectStorage(); $o->attach($d);',
    'PDO' => '$p = new \PDO("sqlite::memory:"); $s = $p->prepare("x"); $s->execute(["a"]); $s->fetchAll(\PDO::FETCH_ASSOC); $s->bindValue(1, 5); $l: Cliente[] = $s->fetchAll();',
    'XML e DOM' => '$x = simplexml_load_string("<a/>"); $x->b->c = 1; $x->b[0]["d"]; $d = new \DOMDocument(); $d->formatOutput = true; $d->documentElement->firstChild; $d->createElement("a", 5);',
    'conversão que o PHP faz sozinho' => '$d = new \DateTime(); $d->setTime("10", "30"); $d->format(5);',
    'callable e iteradores' => 'usort($l, [new Cliente(), "add"]); $g = new \ArrayIterator([1]); $t: \Traversable = $g; $it: iterable = $g; $c: \Closure = fn () => 1; $c->call(new Cliente()); $c->bindTo(null); \Closure::fromCallable("strlen"); $c->__invoke();',
    'estender classe do PHP' => 'class MeuErro extends \RuntimeException { public function __construct(string $m, private int $extra = 0) { parent::__construct($m, 0); $this->message = $m; $this->code = 5; } } $e: \Throwable = new MeuErro("x"); class Col implements \IteratorAggregate, \Countable { function getIterator(): \Iterator { return new \ArrayIterator([]); } function count(): int { return 0; } }',
    'interfaces do PHP' => 'function f(\DateTimeInterface $d): string { return $d->format("Y"); } f(new \DateTimeImmutable()); $j: \JsonSerializable = new class implements \JsonSerializable { function jsonSerialize(): mixed { return 1; } }; $s: \Stringable = new Pedido();',
    'reflexão e anônima que estende' => '$r = new \ReflectionClass("X"); $r->name; $r->getMethods()[0]; $o = new class("a") extends \Exception { public $z; }; $o->z; $o->getMessage();',
    'função curta em listas do PHP' => '$l: Cliente[] = []; $n: string[] = array_map($c => $c->nome, $l); $x = array_reduce($l, ($t, $c) => $t + $c->idade, 0); $i: int = $x; array_filter($l, $k => $k->x, ARRAY_FILTER_USE_KEY); outra($l, $c => $c->qualquer); array_map(($a, $b) => $a->nome . $b, $l, [1]);',
    '=> que já era do PHP' => '$c = new Cliente(); $k = "a"; $v = 1; $a = [$k => $v, ($k) => 2]; foreach ($a as $k => $v) {} $m = match ($v) { $v => $c->nome, default => 1 }; function g() { $a = 1; yield $a => 2; }',
    'variádico é lista' => 'function f(Cliente ...$c) { $l: Cliente[] = $c; $l = [...$l, ...$c]; foreach ($c as $x) { $x->nome; } } /** @param Cliente ...$c */ function g(...$c) { $l: Cliente[] = $c; } $h = (int ...$n) => array_sum($n);',
    'match' => '$i: int = match (true) { default => "a" };',
    'texto com parênteses' => '$n = 1; $s: string = "$n($n)"; $s = <<<X
        a $n (
        X; $i: int = 1;',
    'array nativo' => '$a: array = [new Cliente(), 1]; $l: Cliente[] = $a; $a = $l;',
    'mixed e callable' => '$m: mixed = 1; $c: callable = "strlen"; $c = [$x, "y"]; $o: object = new Cliente();',
    'constante' => 'class K { const A = 1; } $s: string = K::A; $s = PHP_EOL; $s = Cliente::class;',
    'enum' => '$c: Cor = Cor::from("a"); $c = Cor::cases()[0]; $u: \UnitEnum = Cor::Azul;',
];

$falhas = 0;
$conferir = function (string $caso, array $esperado, array $obtido) use (&$falhas): void {
    if ($esperado !== $obtido) {
        $falhas++;
        echo "FALHOU $caso\n  esperado: ", implode("\n            ", $esperado) ?: '(nada)',
            "\n  obtido:   ", implode("\n            ", $obtido) ?: '(nada)', PHP_EOL;
    }
};
$conferir('a base do teste', [], erros(''));
foreach ($acusa as $codigo => $esperado) {
    $conferir("acusa: $codigo", explode("\n", $esperado), erros($codigo));
}
foreach ($aceita as $caso => $codigo) {
    $conferir("aceita: $caso", [], erros($codigo));
}

$total = count($acusa) + count($aceita) + 1;
echo $falhas === 0 ? "Tudo certo: $total casos.\n" : "$falhas de $total falharam.\n";
exit($falhas === 0 ? 0 : 1);
