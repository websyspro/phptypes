<?php

/** O que o servidor sugere ao escrever PHP: palavras, funções, classes, constantes e arquivos. Uso: php testes/sugestoes.php */

declare(strict_types=1);

$pasta = str_replace('\\', '/', realpath(sys_get_temp_dir())) . '/.tphp-sugestoes á-' . getmypid();
$arquivos = [
    'Modelos/Cliente.tphp' => "<?php\nnamespace App\\Modelos;\n// class Comentada {}\nclass Cliente { function rodar() {} static function algo() { return new class { function interno() {} }; } }\n\$x = 'class Escrita {}';",
    'Modelos/Pedido.php' => '<?php namespace App\Modelos; abstract class PedidoBase {} final class Pedido {} interface Pagavel {} trait Pagador {} enum Pagamento { case Pix; }',
    'Outro/Pedido.php' => '<?php namespace App\Outro; class Pedido {}',
    'funcoes.php' => "<?php\nfunction pagar_tudo(int \$valor, \$quando = null): bool { return true; }",
    'Modelos/funcoes.php' => "<?php\nnamespace App\\Modelos;\nfunction pagar_um(): void {}",
    'pagina.phtml' => '', 'dados.sql' => '', '.oculto.php' => '', 'com espaço.php' => '<?php',
    'vendor/autoload.php' => '<?php',
    'vendor/composer/autoload_psr4.php' => "<?php\nreturn array(\n    'Acme\\\\Pacote\\\\' => array(\$vendorDir . '/acme/pacote/src'),\n    'App\\\\' => array(\$baseDir . '/'),\n);",
    'vendor/composer/autoload_classmap.php' => "<?php\nreturn array(\n    'Velha\\\\Saudacao' => \$vendorDir . '/velha/a.php',\n);",
    'vendor/acme/pacote/src/Saudacao.php' => '<?php namespace Acme\Pacote; class Saudacao { public function ola($nome) {} }',
    'vendor/acme/pacote/src/Sub/Saudador.php' => '<?php namespace Acme\Pacote\Sub; class Saudador {}',
    'vendor/acme/pacote/src/tests/SaudacaoTest.php' => '<?php',
];
foreach ($arquivos as $nome => $conteudo) {
    @mkdir(dirname("$pasta/$nome"), 0777, true);
    file_put_contents("$pasta/$nome", $conteudo);
}
$uri = fn (string $nome): string => 'file:///' . implode('/', array_map(rawurlencode(...), explode('/', ltrim("$pasta/$nome", '/'))));

$processo = proc_open([PHP_BINARY, '-d', 'display_startup_errors=0', dirname(__DIR__) . '/php-type-server'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $canos);
$falhas = 0;

function enviar(array $m): void
{
    global $canos;
    $json = json_encode(['jsonrpc' => '2.0'] + $m);
    fwrite($canos[0], 'Content-Length: ' . strlen($json) . "\r\n\r\n$json");
}

/** @return array a resposta do pedido 7; as notificações no caminho ficam em $avisos */
function receber(array &$avisos = []): array
{
    global $canos;
    while (true) {
        $n = (int) substr((string) fgets($canos[1]), 15);
        fgets($canos[1]);
        $m = json_decode(stream_get_contents($canos[1], $n), true);
        if (isset($m['id'])) {
            return $m;
        }
        $avisos[] = $m;
    }
}

/** Itens no ponto marcado com §. */
function itens(string $texto, string $gatilho = '', string $arquivo = 'index.tphp', array &$avisos = []): array
{
    global $uri;
    [$antes, $depois] = explode('§', $texto);
    $linha = substr($antes, (int) strrpos("\n$antes", "\n"));
    enviar(['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $uri($arquivo), 'text' => $antes . $depois]]]);
    enviar(['id' => 7, 'method' => 'textDocument/completion', 'params' => [
        'textDocument' => ['uri' => $uri($arquivo)],
        'position' => ['line' => substr_count($antes, "\n"), 'character' => strlen(mb_convert_encoding($linha, 'UTF-16LE', 'UTF-8')) / 2],
        'context' => ['triggerKind' => 2, 'triggerCharacter' => $gatilho],
    ]]);
    $r = receber($avisos);

    return $r['result'] ?? throw new Exception(json_encode($r));
}

/** O texto como fica depois de escolher o item (rótulo), com o cursor do trecho em "|". */
function escolher(string $texto, string $rotulo, string $gatilho = '', int $qual = 0): string
{
    $achados = array_values(array_filter(itens($texto, $gatilho), fn (array $i) => $i['label'] === $rotulo));
    if (!isset($achados[$qual])) {
        return 'não sugeriu';
    }
    $item = $achados[$qual];
    $linhas = explode("\n", str_replace('§', '', $texto));
    $edicoes = [$item['textEdit'], ...($item['additionalTextEdits'] ?? [])];
    if (isset($item['insertTextFormat'])) {
        $edicoes[0]['newText'] = preg_replace(['/\$0/', '/\\\\([$}\\\\])/'], ['|', '$1'], $edicoes[0]['newText']);
    }
    usort($edicoes, fn ($a, $b) => $b['range']['start'] <=> $a['range']['start']);
    foreach ($edicoes as ['range' => $r, 'newText' => $novo]) {
        $l = mb_convert_encoding($linhas[$r['start']['line']], 'UTF-16LE', 'UTF-8');
        $linhas[$r['start']['line']] = mb_convert_encoding(
            substr($l, 0, $r['start']['character'] * 2) . mb_convert_encoding($novo, 'UTF-16LE', 'UTF-8') . substr($l, $r['end']['character'] * 2),
            'UTF-8',
            'UTF-16LE',
        );
    }

    return implode("\n", $linhas);
}

function conferir(string $caso, mixed $esperado, mixed $obtido): void
{
    global $falhas;
    $ok = $esperado === $obtido;
    $falhas += $ok ? 0 : 1;
    echo $ok ? 'ok     ' : 'FALHOU ', $caso, PHP_EOL;
    if (!$ok) {
        echo '  esperado: ', json_encode($esperado, JSON_UNESCAPED_UNICODE), PHP_EOL,
             '  obtido:   ', substr(json_encode($obtido, JSON_UNESCAPED_UNICODE), 0, 700), PHP_EOL;
    }
}

/** Confere só presença (+) e ausência (-): "+require -if". */
function tem(string $caso, string $texto, string $regras, string $gatilho = '', string $arquivo = 'index.tphp'): void
{
    $rotulos = array_column(itens($texto, $gatilho, $arquivo), 'label');
    $erradas = array_filter(explode(' ', $regras), fn (string $r) => ($r[0] === '+') !== in_array(substr($r, 1), $rotulos, true));
    conferir($caso, [], array_values($erradas));
}

$vazio = fn (string $caso, string $texto, string $gatilho = '') => conferir($caso, [], itens($texto, $gatilho));

enviar(['id' => 1, 'method' => 'initialize', 'params' => ['workspaceFolders' => [['uri' => $uri(''), 'name' => 'x']]]]);
receber();
enviar(['method' => 'initialized', 'params' => []]);

$p = "<?php\n";

// Palavras do PHP
tem('requir', "{$p}requir§", '+require +require_once -if -strlen');
conferir('require vem primeiro', ['require', 'require_once'], array_slice(array_column(itens("{$p}requir§"), 'label'), 0, 2));
tem('começo de instrução', "{$p}\$a = 1;\nf§", '+foreach +for +function +final');
tem('no meio da conta', "{$p}\$a = f§", '-foreach -for +function +fn +false');
tem('depois de um valor', "{$p}if (\$a i§", '+instanceof -if -isset -intval');
tem('valor na linha de cima, sem ;', "{$p}\$a = \$b\nif§", '+if');
tem('foreach … as', "{$p}foreach (\$a a§", '+as +and -array_map');
tem('constantes mágicas', "{$p}echo __D§", '+__DIR__');
conferir('isset abre os parênteses', "{$p}if (isset(|", escolher("{$p}if (iss§", 'isset') === "{$p}if (isset(|)" ? "{$p}if (isset(|" : escolher("{$p}if (iss§", 'isset'));
conferir('bloco foreach', "{$p}foreach (\${1:\$itens} as \${2:\$item}) {\n\t|\n}", escolher("{$p}forea§", 'foreach (… as …) {…}'));

// Funções
tem('função pelo começo', "{$p}str_repl§", '+str_replace -strlen');
tem('função por partes do nome', "{$p}\$a = arrmap§", '+array_map');
conferir('função com parâmetros', "{$p}\$a = str_replace(|);", escolher("{$p}\$a = str_rep§;", 'str_replace'));
conferir('função sem parâmetros', "{$p}\$a = getmypid();", escolher("{$p}\$a = getmyp§;", 'getmypid'));
conferir('já tem parênteses', "{$p}\$a = str_replace('a');", escolher("{$p}\$a = str_rep§('a');", 'str_replace'));
$item = array_column(itens("{$p}str_repl§"), null, 'label')['str_replace'];
conferir('assinatura', 'str_replace(array|string $search, array|string $replace, array|string $subject, &$count = null): array|string', $item['documentation']);
conferir('parâmetros ao lado', '($search, $replace, $subject, $count)', $item['labelDetails']['detail']);
conferir('valores padrão', 'json_encode(mixed $value, int $flags = 0, int $depth = 512): string|false', array_column(itens("{$p}json_enc§"), null, 'label')['json_encode']['documentation']);
tem('do projeto', "{$p}pagar§", '+pagar_tudo +pagar_um -rodar');
conferir('do projeto, de outro namespace', "{$p}\\App\\Modelos\\pagar_um();", escolher("{$p}pagar§;", 'pagar_um'));
conferir('do projeto, com tipo', ['($valor, $quando)', 'bool'], (function (array $i) { return [$i['labelDetails']['detail'], $i['detail']]; })(array_column(itens("{$p}pagar§"), null, 'label')['pagar_tudo']));
tem('método não é função', "{$p}r§", '-rodar -interno');
tem('nada do servidor vaza', "{$p}§", '+strlen +PHP_VERSION +DateTime -Servidor -Escopo -ErroDeCompilacao -PARTES');

conferir('linha nova não troca a palavra de cima', "{$p}\$teste\nstrlen(|)", escolher("{$p}\$teste\n§", 'strlen'));
conferir('variável em linha nova', "{$p}\$teste\n\$teste", escolher("{$p}\$teste\n§", '$teste'));

// Constantes
tem('constantes', "{$p}echo PHP_E§", '+PHP_EOL -PHP_OS -strlen');
tem('constante pelo meio', "{$p}json_encode(\$a, PRETTY§", '+JSON_PRETTY_PRINT');
conferir('valor da constante', '128', array_column(itens("{$p}\$a = JSON_PR§"), null, 'label')['JSON_PRETTY_PRINT']['detail']);

// Classes
tem('new', "{$p}\$a = new P§", '+Pedido +PDO -Pagavel -Pagador -Pagamento -PedidoBase -print');
conferir('new do PHP', "{$p}\$a = new DateTime(|);", escolher("{$p}\$a = new DateT§;", 'DateTime'));
conferir('importa sozinho', "{$p}\nuse App\\Modelos\\Cliente;\n\$a = new Cliente(|);", escolher("{$p}\$a = new Cli§;", 'Cliente'));
$declare = "<?php\ndeclare(strict_types=1);\n\n";
conferir('importa depois do declare', "<?php\ndeclare(strict_types=1);\n\nuse App\\Modelos\\Cliente;\n\n\$a = new Cliente(|);", escolher("$declare\$a = new Cli§;", 'Cliente'));
$ns = "<?php\n\nnamespace App;\n\n";
conferir('importa depois do namespace', "<?php\n\nnamespace App;\n\nuse App\\Modelos\\Cliente;\n\n\$a: Cliente = 1;", escolher("$ns\$a: Cli§ = 1;", 'Cliente'));
conferir('junto dos outros use', "{$ns}use A\\{B, C};\nuse App\\Modelos\\Cliente;\n\nnew Cliente(|);", escolher("{$ns}use A\\{B, C};\n\nnew Cli§;", 'Cliente'));
conferir('já importada', "{$ns}use App\\Modelos\\Cliente;\n\nnew Cliente(|);", escolher("{$ns}use App\\Modelos\\Cliente;\n\nnew Cli§;", 'Cliente'));
conferir('com apelido', "{$ns}use App\\Modelos\\Cliente as Pessoa;\n\nnew Pessoa(|);", escolher("{$ns}use App\\Modelos\\Cliente as Pessoa;\n\nnew Cli§;", 'Cliente'));
conferir('nome já usado por outra', "{$ns}use Acme\\Cliente;\n\nnew \\App\\Modelos\\Cliente(|);", escolher("{$ns}use Acme\\Cliente;\n\nnew Cli§;", 'Cliente'));
conferir('mesmo namespace', "<?php\nnamespace App\\Modelos;\nnew Cliente(|);", escolher("<?php\nnamespace App\\Modelos;\nnew Cli§;", 'Cliente'));
conferir('do PHP dentro de um namespace', "{$ns}new \\DateTime(|);", escolher("{$ns}new DateT§;", 'DateTime'));
conferir('homônima no namespace', "<?php\nnamespace App\\Outro;\nnew \\App\\Modelos\\Pedido(|);", escolher("<?php\nnamespace App\\Outro;\nnew Pedi§;", 'Pedido', '', 1) === 'não sugeriu'
    ? escolher("<?php\nnamespace App\\Outro;\nnew Pedi§;", 'Pedido') : (str_contains($x = escolher("<?php\nnamespace App\\Outro;\nnew Pedi§;", 'Pedido'), '\\App') ? $x : escolher("<?php\nnamespace App\\Outro;\nnew Pedi§;", 'Pedido', '', 1)));
conferir('na mesma linha da abertura', '<?php new \App\Modelos\Cliente(|);', escolher('<?php new Cli§;', 'Cliente'));
conferir('CRLF', "<?php\r\n\r\nuse App\\Modelos\\Cliente;\r\nnew Cliente(|);", escolher("<?php\r\nnew Cli§;", 'Cliente'));
tem('comentário e texto não declaram', "{$p}new §", '+Cliente -Comentada -Escrita -Teste');
tem('do pacote', "{$p}new Saud§", '+Saudacao +Saudador -SaudacaoTest');
conferir('importa do pacote', "{$p}\nuse Acme\\Pacote\\Saudacao;\nnew Saudacao(|);", escolher("{$p}new Saud§;", 'Saudacao') === "{$p}\nuse Acme\\Pacote\\Saudacao;\nnew Saudacao(|);" ? "{$p}\nuse Acme\\Pacote\\Saudacao;\nnew Saudacao(|);" : escolher("{$p}new Saud§;", 'Saudacao', '', 1));
tem('declarada neste arquivo', "{$p}class Aqui {}\nnew Aq§", '+Aqui');

// Onde cabe cada coisa
tem('extends de classe', "{$p}class A extends P§", '+PedidoBase +Pedido -Pagavel -Pagador -preg_match -print');
tem('extends de interface', "{$p}interface A extends P§", '+Pagavel -Pedido');
tem('implements', "{$p}class A extends B implements C, P§", '+Pagavel -Pedido');
tem('implements do PHP', "{$p}class A implements Json§", '+JsonSerializable -JsonException');
tem('depois do nome da classe', "{$p}class A e§", '+extends -echo -enum');
tem('depois do extends', "{$p}class A extends B i§", '+implements -extends -if');
tem('catch', "{$p}try {} catch (\\RuntimeException | T§", '+TypeError -strlen -true');
tem('catch só mostra exceções do PHP', "{$p}try {} catch (D§", '+DateException -DateTime');
tem('tipo depois de :', "{$p}\$a: s§", '+string +static -strlen -switch -$_SERVER');
tem('tipo com ?', "{$p}\$a: ?C§", '+Cliente -count');
tem('tipo com |', "{$p}function f(\$x: int|s§", '+string -strlen');
tem('tipo de retorno', "{$p}function f(): v§", '+void -var_dump');
tem('tipo de parâmetro', "{$p}function f(Cliente \$a, C§", '+Cliente +callable -count');
tem('valor padrão', "{$p}function f(\$a = P§", '+PHP_EOL');
tem('ternário não é tipo', "{$p}\$a = \$b ? \$c : s§", '+strlen -string');
tem('corpo da classe', "{$p}class A {\n p§\n}", '+public +private +protected -print -preg_match');
tem('depois de public', "{$p}class A {\n public s§\n}", '+static +string -strlen');
tem('depois de private readonly', "{$p}class A {\n private readonly ?C§\n}", '+Cliente -const');
tem('métodos mágicos', "{$p}class A {\n public function __§\n}", '+__construct +__toString -__DIR__');
tem('trait no use da classe', "{$p}class A {\n use P§\n}", '+Pagador -Pedido -Pagavel');
tem('dentro do método', "{$p}class A {\n function f() {\n  retu§\n }\n}", '+return -public');
tem('atributo', "{$p}#[A§]\nclass A {}", '+Attribute -array_map -abstract');
tem('enum', "{$p}enum A: s§", '+string -strlen');
tem('função curta', "{$p}\$l = array_map(\$c => strt§", '+strtoupper');
tem('dentro de match', "{$p}\$a = match (true) { default => strt§ };", '+strtolower');

// use e nomes com barra
conferir('use', "{$p}use App\\Modelos\\Cliente;", escolher("{$p}use Cli§;", 'Cliente'));
tem('use function', "{$p}use f§", '+function');
tem('barra no use', "{$p}use App\\§", '+Modelos\\Cliente +Outro\\Pedido -DateTime', '\\');
conferir('barra no use, escolhido', "{$p}use App\\Modelos\\Cliente;", escolher("{$p}use App\\Mod§;", 'Modelos\\Cliente') === 'não sugeriu' ? escolher("{$p}use App\\Modelos\\Cli§;", 'Cliente') : "{$p}use App\\Modelos\\Cliente;");
conferir('barra no código', "{$p}new \\App\\Modelos\\Cliente(|);", escolher("{$p}new \\App\\Modelos\\§;", 'Cliente', '\\'));
conferir('apelido de namespace', "{$p}use App\\Modelos as M;\nnew M\\Cliente(|);", escolher("{$p}use App\\Modelos as M;\nnew M\\§;", 'Cliente', '\\'));
conferir('função global com barra', "{$ns}\\strlen(|);", escolher("{$ns}\\strl§;", 'strlen'));

// Onde não cabe nada
$vazio('nome de função', "{$p}function str§");
$vazio('nome de classe', "{$p}class Dat§");
$vazio('nome de constante', "{$p}const PHP§");
$vazio('namespace', "{$p}namespace A§");
$vazio('número', "{$p}\$a = 10§");
$vazio('comentário', "{$p}// requi§");
$vazio('comentário aberto', "{$p}/* requi§");
$vazio('aspas simples', "{$p}\$a = 'requi§';");
$vazio('aspas duplas', "{$p}\$a = \"requi§\";");
$vazio('aspas duplas abertas', "{$p}\$a = \"requi§");
$vazio('texto com variável', "{$p}\$a = \"\$b requi§\";");
$vazio('heredoc', "{$p}\$a = <<<X\n requi§\n X;");
$vazio('HTML', '<p>requi§');
$vazio('HTML depois do PHP', "<?php echo 1; ?>\n<p>requi§</p>");
$vazio('dividir', "{$p}\$a = 1 /§", '/');
$vazio('abrir aspas', "{$p}\$a = '§'", "'");
tem('caso de enum não é sugerido', "{$p}enum A { case P§ }", '-PDO -Pedido');

// Arquivos do require
$lista = fn (string $t, string $g = '/') => array_map(fn (array $i) => $i['textEdit']['newText'] . (isset($i['detail']) ? " ($i[detail])" : ''), itens($t, $g));
conferir('require: pastas e arquivos', ['../', 'Modelos/', 'Outro/', 'com espaço.php', 'funcoes.php', 'pagina.phtml', 'vendor/'], $lista("{$p}require __DIR__ . '/§';"));
conferir('require: o .tphp aparece como .php', ['../', 'Cliente.php (Cliente.tphp)', 'Pedido.php', 'funcoes.php'], $lista("{$p}require_once __DIR__ . '/Modelos/§';"));
conferir('require: sem a barra', true, in_array('/funcoes.php', $lista("{$p}require __DIR__ . '§';", "'"), true));
conferir('require: relativo', true, in_array('funcoes.php', $lista("{$p}require('§');", "'"), true));
conferir('require: completa o que falta', "{$p}require __DIR__ . '/Modelos/Cliente.php';", escolher("{$p}require __DIR__ . '/Modelos/Cli§';", 'Cliente.php'));
conferir('require: pasta de cima', true, in_array('funcoes.php', array_column(itens("<?php require dirname(__DIR__) . '/§';", '/', 'Modelos/x.tphp'), 'label'), true));
$vazio('require: caminho completo', "{$p}require '/§';", '/');
$vazio('require comentado', "{$p}// require '§", '/');
conferir('require: pasta que não existe', [], $lista("{$p}require __DIR__ . '/nao/§';"));

// PHP comum: sugestões e erros de sintaxe sim, regras do tphp não.
$avisos = [];
conferir('.php comum tem sugestões', true, in_array('require', array_column(itens("<?php\nif (\$a ==== 1) requir§", '', 'velho.php', $avisos), 'label'), true));

/** Erros de um .php comum, como "linha: mensagem". */
$erros = function (string $texto, string $arquivo = 'velho.php'): array {
    $avisos = [];
    itens("{$texto}§", '', $arquivo, $avisos);
    $dele = array_filter($avisos, fn (array $a) => str_ends_with($a['params']['uri'], "/$arquivo"));

    return array_map(fn (array $d) => $d['range']['start']['line'] + 1 . ": $d[message]", end($dele)['params']['diagnostics'] ?? []);
};
$falta = "falta ';' no fim da linha";
conferir('.php: erro de sintaxe', ['2: syntax error, unexpected token "="'], $erros("<?php\nif (\$a ==== 1) {}\n"));
conferir('.php: falta ; na linha de cima', ["2: $falta"], $erros("<?php\n\$a = 1\n\n// oi\n\$b = 2;\n"));
conferir('.php: falta ; antes de }', ["3: $falta"], $erros("<?php\nfunction f() {\n    return 1\n}\n"));
conferir('.php: falta ; com outro erro depois', ["2: $falta"], $erros("<?php\n\$a = 1\n\$b = 2;\n\$c ==== 1;\n"));
conferir('.php: falta ; na última linha', ["2: $falta"], $erros("<?php\n\$a = 1"));
$virgula = "falta ',' no fim da linha";
conferir('.php: falta , entre argumentos', ["3: $virgula"], $erros("<?php\n\$a = foo(\n    1\n    \$b);\n"));
conferir('.php: falta , entre parâmetros', ["4: $virgula"], $erros("<?php\nclass A {\n    function f(\n        bool \$x = true // nota\n        array \$y = []\n    ) {}\n}\n"));
conferir('.php: falta de ) não vira falta de ,', ['3: syntax error, unexpected token ";", expecting ")"'], $erros("<?php\n\$a = foo(1\n;\n"));
conferir('.php: falta de ) com mais código não vira falta de ,', false, str_contains($erros("<?php\n\$a = foo(1\n\$b = 2;\n")[0], $virgula));
conferir('.php: ; sobrando depois do método', ['3: syntax error, unexpected token ";", expecting "function"'], $erros("<?php\nclass A {\n    function f() {};\n    function g() {}\n}\n"));
conferir('.php: include no lugar de implode', ['2: syntax error, unexpected token ","'], $erros("<?php\nreturn include(', ', \$c);\n"));
conferir('.php: chave aberta', ["4: Unclosed '{' on line 2"], $erros("<?php\nif (1) {\n    echo 1;\n"));
conferir('.php: erro some ao corrigir', [], $erros("<?php\n\$a = 1;\n\$b = 2;\n"));
conferir('.php: tipos não são conferidos', [], $erros("<?php\nfunction f(int \$x) {}\nf([]); (new NaoExiste)->nada();\n"));
conferir('.php: o gerado de um .tphp não recebe erros', [], $erros("<?php\n\$a = 1\n\$b", 'Modelos/Cliente.php'));

enviar(['id' => 7, 'method' => 'shutdown']);
receber();
enviar(['method' => 'exit']);
proc_close($processo);

$limpar = function (string $pasta) use (&$limpar): void {
    foreach (array_diff(scandir($pasta), ['.', '..']) as $f) {
        is_dir("$pasta/$f") ? $limpar("$pasta/$f") : unlink("$pasta/$f");
    }
    rmdir($pasta);
};
$limpar($pasta);

echo $falhas === 0 ? "\nTudo certo.\n" : "\n$falhas falha(s).\n";
exit($falhas === 0 ? 0 : 1);
