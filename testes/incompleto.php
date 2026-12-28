<?php

/**
 * Simula alguém digitando: corta o código em cada ponto e pede sugestões.
 * Nenhum corte pode dar erro no servidor. Uso: php testes/incompleto.php
 */

declare(strict_types=1);

const PARTES = 4;

// Sem argumentos, divide os cortes entre alguns processos.
if (!isset($argv[1])) {
    $processos = [];
    for ($p = 0; $p < PARTES; $p++) {
        $processos[] = proc_open([PHP_BINARY, '-d', 'display_startup_errors=0', '-d', 'memory_limit=1G', __FILE__, (string) $p], [1 => STDOUT, 2 => STDERR], $_);
    }
    $codigos = array_map(proc_close(...), $processos);
    echo max($codigos) === 0 ? "Tudo certo.\n" : "Alguma parte falhou.\n";
    exit(max($codigos));
}

foreach (['Fonte', 'Setas', 'Compilador', 'Sintaxe', 'Tipos', 'Escopo', 'Declaracoes', 'Nativas', 'Vendor', 'Projeto', 'Inferencia', 'Checagem', 'Referencias', 'Sugestoes', 'Servidor'] as $classe) {
    require dirname(__DIR__) . "/src/$classe.php";
}
set_error_handler(function (int $_, string $mensagem, string $arquivo, int $linha): never {
    throw new ErrorException($mensagem, 0, 1, $arquivo, $linha); // aviso do PHP também conta como falha
});
set_time_limit(100);

$fonte = <<<'T'
    <?php
    namespace App;
    use App\Modelos\{Pedido, Item as I};
    #[Attr(1)]
    final class Cliente extends Base implements \Countable {
        use Datas, Logs { Datas::x as y; }
        public const LIMITE = 10, OUTRA = [1, 2];
        private Pedido[] $pedidos = [];
        public static $total: ?int = 0;
        /** @param array<int, I> $itens @return static */
        public function __construct(protected readonly string $nome, array $itens = [], I[] &...$z) {}
        abstract protected function f($a: int|string[], (A|B)[] $b): ?Cliente[];
        public string $h { get => $this->nome; set(string $v) { $this->nome = $v; } }
    }
    enum S: string { case A = 'a'; public static function um(): self { return self::A; } }
    $teste: Cliente[] = [new Cliente('Ana'), ...$outros];
    foreach ($teste as $k => $c) { $c->f(1, [])[0]?->pedidos[$k]->x(); echo "oi {$c->nome} $c->nome"; }
    $f = static fn (int $a): int => $a + ($k ? $c : 2);
    $g = function ($x) use ($f, &$teste) { return match (true) { $x instanceof I => $x, default => null }; };
    switch ($k) { case $teste: Cliente::f(); default: $n: int = 1; }
    $z = array_filter($teste, $c => $c->nome); $w = [($a, $b): int => $a, "k" => $q => $q[0]]; usort($teste, (Cliente $a, $b) => 1);
    try { $o = new class(1) extends Base { public $p; }; } catch (A|B $e) { $e->x ?? S::um()->name; }
    T;

$mensagem = function (array $m): string {
    $json = json_encode(['jsonrpc' => '2.0'] + $m);

    return 'Content-Length: ' . strlen($json) . "\r\n\r\n$json";
};

$cortes = [];
$falhas = [];
$respostas = $diagnosticos = 0;
for ($n = (int) $argv[1]; $n <= strlen($fonte); $n += PARTES) {
    $entrada = fopen('php://memory', 'w+');
    foreach (['', '->', '::', '$', '('] as $resto) {
        $texto = substr($fonte, 0, $n) . $resto;
        $cortes[] = $texto;
        new Referencias($texto);
        $documento = ['uri' => 'untitled:a', 'text' => $texto];
        $linha = substr($texto, (int) strrpos("\n$texto", "\n"));
        fwrite($entrada, $mensagem(['method' => 'textDocument/didOpen', 'params' => ['textDocument' => $documento]]));
        fwrite($entrada, $mensagem(['id' => count($cortes), 'method' => 'textDocument/completion', 'params' => [
            'textDocument' => $documento,
            'position' => ['line' => substr_count($texto, "\n"), 'character' => strlen($linha)],
        ]]));
    }
    rewind($entrada);
    $saida = fopen('php://memory', 'w+');
    (new Servidor($entrada, $saida))->rodar();
    rewind($saida);
    while (($cabecalho = fgets($saida)) !== false) {
        fgets($saida);
        $m = json_decode(stream_get_contents($saida, (int) substr($cabecalho, 15)), true);
        if (isset($m['error'])) {
            $falhas[$m['error']['message']] ??= substr($cortes[$m['id'] - 1], -80);
        }
        isset($m['id']) ? $respostas++ : $diagnosticos++;
    }
    fclose($entrada);
    fclose($saida);
}
if ($respostas !== count($cortes) || $diagnosticos !== count($cortes)) {
    $falhas['faltaram respostas'] = "$respostas sugestões e $diagnosticos diagnósticos para " . count($cortes);
}

foreach ($falhas as $erro => $onde) {
    echo "FALHOU $erro\n  em: ", json_encode($onde), PHP_EOL;
}
echo $falhas === [] ? 'Tudo certo: ' . count($cortes) . " cortes.\n" : count($falhas) . " tipo(s) de falha.\n";
exit($falhas === [] ? 0 : 1);
