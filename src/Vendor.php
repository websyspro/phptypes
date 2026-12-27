<?php

declare(strict_types=1);

/**
 * Acha arquivos de uma pasta vendor pelos mapas que o Composer gera.
 *
 * Os mapas são lidos como texto: abrir um projeto não pode executar o código dele.
 */
final class Vendor
{
    private const MAXIMO_DE_NOMES = 30_000;

    /** @var array<string, string> classe em minúsculas => arquivo */
    private array $classes = [];
    /** @var string[] nomes completos das classes do mapa */
    private array $doMapa = [];
    /** @var ?string[] */
    private ?array $nomes = null;
    /** @var array<string, string[]> "App\" => pastas, do prefixo mais longo ao mais curto */
    private array $prefixos = [];
    /** @var string[] arquivos sempre carregados: é onde ficam as funções */
    public readonly array $arquivos;

    public function __construct(public readonly string $pasta)
    {
        foreach ($this->entradas('autoload_classmap.php') as [$classe, $caminhos]) {
            $this->doMapa[] = "\\$classe";
            $this->classes[strtolower($classe)] = $caminhos[0];
        }
        foreach ($this->entradas('autoload_psr4.php') as [$prefixo, $caminhos]) {
            $this->prefixos[$prefixo] = $caminhos;
        }
        uksort($this->prefixos, fn (string $a, string $b) => strlen($b) <=> strlen($a));
        $this->arquivos = array_map(fn (array $e) => $e[1][0], $this->entradas('autoload_files.php'));
    }

    public static function existeEm(string $pasta): bool
    {
        return is_file("$pasta/composer/autoload_psr4.php");
    }

    /** @param string $nome completo, como "\Vendor\Classe" */
    public function arquivoDa(string $nome): ?string
    {
        $nome = substr($nome, 1);
        $doMapa = $this->classes[strtolower($nome)] ?? null;
        if ($doMapa !== null && is_file($doMapa)) {
            return $doMapa;
        }
        foreach ($this->prefixos as $prefixo => $pastas) {
            if (strncasecmp($nome, $prefixo, strlen($prefixo)) === 0) {
                foreach ($pastas as $pasta) {
                    $arquivo = $pasta . '/' . str_replace('\\', '/', substr($nome, strlen($prefixo))) . '.php';
                    if (is_file($arquivo)) {
                        return $arquivo;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Nomes completos das classes dos pacotes. No psr-4, o caminho do arquivo diz o nome da classe.
     * @return string[]
     */
    public function nomes(): array
    {
        if ($this->nomes !== null) {
            return $this->nomes;
        }
        $nomes = array_fill_keys($this->doMapa, true);
        foreach ($this->prefixos as $prefixo => $pastas) {
            foreach ($pastas as $pasta) {
                // As pastas do próprio projeto já são lidas por inteiro.
                if (str_starts_with($pasta, "$this->pasta/") && is_dir($pasta)) {
                    $this->lerNomes($pasta, "\\$prefixo", $nomes);
                }
            }
        }

        return $this->nomes = array_keys($nomes);
    }

    /** @param array<string, true> $nomes */
    private function lerNomes(string $pasta, string $espaco, array &$nomes): void
    {
        foreach (@scandir($pasta) ?: [] as $f) {
            if (count($nomes) >= self::MAXIMO_DE_NOMES) {
                return;
            }
            if (preg_match('/^([A-Za-z_]\w*)\.php$/', $f, $m)) {
                $nomes[$espaco . $m[1]] = true;
            } elseif (preg_match('/^[A-Za-z_]\w*$/', $f) && !in_array(strtolower($f), ['tests', 'test', 'vendor'], true)
                && is_dir("$pasta/$f") && !is_link("$pasta/$f")
            ) {
                $this->lerNomes("$pasta/$f", "$espaco$f\\", $nomes);
            }
        }
    }

    /** @return list<array{string, string[]}> 'chave' => $vendorDir . '/a' ou array($baseDir . '/b', ...) */
    private function entradas(string $mapa): array
    {
        $caminho = "$this->pasta/composer/$mapa";
        $texto = is_file($caminho) ? (string) file_get_contents($caminho) : '';
        preg_match_all("/^\s*'((?:[^'\\\\]|\\\\.)*)'\s*=>\s*(.+)$/m", $texto, $linhas, PREG_SET_ORDER);

        $entradas = [];
        foreach ($linhas as [, $chave, $valor]) {
            preg_match_all("/\\$(vendorDir|baseDir)(?:\s*\.\s*'((?:[^'\\\\]|\\\\.)*)')?/", $valor, $caminhos, PREG_SET_ORDER);
            $lista = array_map(
                fn (array $c) => ($c[1] === 'vendorDir' ? $this->pasta : dirname($this->pasta))
                    . rtrim(stripslashes($c[2] ?? ''), '/'),
                $caminhos,
            );
            if ($lista !== []) {
                $entradas[] = [stripslashes($chave), $lista];
            }
        }

        return $entradas;
    }
}
