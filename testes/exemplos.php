<?php

/** Compila e roda cada exemplo da pasta exemplos. Uso: php testes/exemplos.php */

declare(strict_types=1);

$esperado = [
    'basico' => "Produto A\nDobro: 20, 40, 60\nTotal: 60\nMetade: 30\n",
    'classes' => "Item A 2020\nItem C sem data\nMais barato: Item B\n",
];
$php = escapeshellarg(PHP_BINARY) . ' -d display_startup_errors=0 ';
$falhas = 0;
foreach ($esperado as $nome => $saida) {
    $gerado = tempnam(sys_get_temp_dir(), 'tphp');
    $comando = $php . implode(' ', array_map(escapeshellarg(...), [dirname(__DIR__) . '/php-type', __DIR__ . "/exemplos/$nome.tphp", $gerado]));
    exec("$comando 2>&1", $linhas, $codigo);
    $obtido = $codigo === 0
        ? str_replace("\r\n", "\n", (string) shell_exec($php . escapeshellarg($gerado)))
        : implode("\n", $linhas);
    unlink($gerado);
    $certo = $obtido === $saida;
    $falhas += $certo ? 0 : 1;
    echo $certo ? 'ok     ' : 'FALHOU ', $nome, $certo ? '' : "\n$obtido", PHP_EOL;
}
echo $falhas === 0 ? "\nTudo certo.\n" : "\n$falhas falha(s).\n";
exit($falhas === 0 ? 0 : 1);
