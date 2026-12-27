<?php

declare(strict_types=1);

/**
 * A pasta dist: só o que roda, com os .php gerados, os composer.* e o que mais o projeto usa.
 * O vendor fica de fora: o composer install o monta no servidor ou em quem instala o pacote.
 */
final class Dist
{
    /** O que foi posto na dist. O resto é da pessoa e nunca é apagado. Também diz que a pasta é nossa. */
    private const REGISTRO = '.registro.json';
    private const FORA = ['vendor', 'node_modules'];
    /** Os outros que começam com ponto são de ferramentas, como .github e .editorconfig. */
    private const OCULTOS_QUE_VAO = ['.htaccess', '.user.ini', '.well-known', '.gitattributes'];
    /** Arquivos que costumam guardar senhas. */
    private const SEGREDO = '/^(auth\.json|id_(rsa|dsa|ecdsa|ed25519)|.+\.(pem|key|pfx|p12))$/i';

    public readonly string $pasta;

    public function __construct(private readonly string $projeto)
    {
        $this->pasta = $projeto . DIRECTORY_SEPARATOR . 'dist';
    }

    /** Uma dist de outra ferramenta fica como está. */
    public function conferir(): void
    {
        $existe = file_exists($this->pasta) || is_link($this->pasta);
        $serve = is_dir($this->pasta) && !is_link($this->pasta)
            && (is_file("$this->pasta/" . self::REGISTRO) || count(scandir($this->pasta)) === 2);
        if ($existe && !$serve) {
            throw new RuntimeException('Já existe uma pasta dist que não foi feita pelo php-type. Nada foi mudado. Troque o nome dela e tente de novo.');
        }
    }

    /**
     * @param array<string, string> $gerados caminho na dist => o PHP gerado
     * @return int quantos arquivos ela tem
     */
    public function gravar(array $gerados): int
    {
        $antes = $this->registro();
        [$pastas, $arquivos] = $this->percorrer();
        $nomes = array_map(fn (string $c) => self::relativo($this->pasta, $c), array_keys($gerados));
        $agora = [...$arquivos, ...$nomes];

        self::criarPasta($this->pasta);
        // O registro vem primeiro: se algo falhar no meio, a pasta continua sendo nossa.
        self::escrever("$this->pasta/" . self::REGISTRO, json_encode(array_fill_keys([...$antes, ...$agora], 1), JSON_THROW_ON_ERROR));
        self::escrever("$this->pasta/.gitignore", "*\n");
        $this->tirar(array_diff(array_map(self::chave(...), $antes), array_map(self::chave(...), $agora)));

        foreach ($pastas as $nome) { // também as vazias, onde o site pode gravar
            self::criarPasta("$this->pasta/$nome");
        }
        foreach ($arquivos as $nome) {
            if (!copy("$this->projeto/$nome", "$this->pasta/$nome")) {
                throw new RuntimeException("Não foi possível copiar: $nome");
            }
        }
        foreach ($gerados as $caminho => $php) {
            self::escrever($caminho, $php);
        }
        self::escrever("$this->pasta/" . self::REGISTRO, json_encode(array_fill_keys($agora, 1), JSON_THROW_ON_ERROR));

        return count($agora);
    }

    /** @return array{string[], string[]} as pastas e os arquivos que vão como estão, sem os .tphp */
    private function percorrer(): array
    {
        $itens = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($this->projeto, FilesystemIterator::SKIP_DOTS),
                fn (SplFileInfo $f): bool => $this->vai($f),
            ),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        $pastas = $arquivos = [];
        foreach ($itens as $f) {
            $nome = self::relativo($this->projeto, $f->getPathname());
            if ($f->isDir()) {
                $pastas[] = $nome;
            } elseif (!preg_match('/\.tphp$/i', $nome) && !self::ehGerado($f->getPathname())) {
                $arquivos[] = $nome;
            }
        }

        return [$pastas, $arquivos];
    }

    private function vai(SplFileInfo $f): bool
    {
        $nome = $f->getFilename();
        if (in_array($f->getPathname(), [$this->pasta, $this->projeto . DIRECTORY_SEPARATOR . 'tphp.json'], true) || ($f->isLink() && $f->isDir())) {
            return false;
        }

        return !in_array($nome, self::FORA, true) && !preg_match(self::SEGREDO, $nome)
            && ($nome[0] !== '.' || in_array($nome, self::OCULTOS_QUE_VAO, true));
    }

    /** Um .php que saiu do .tphp ao lado. */
    private static function ehGerado(string $caminho): bool
    {
        return preg_match('/\.php$/i', $caminho) && is_file(substr($caminho, 0, -3) . 'tphp');
    }

    /** @return string[] */
    private function registro(): array
    {
        $texto = @file_get_contents("$this->pasta/" . self::REGISTRO);
        $nomes = array_keys((array) json_decode($texto === false ? '' : $texto, true));

        return array_map(fn (string|int $n) => str_replace('\\', '/', (string) $n), $nomes);
    }

    /** @param string[] $nomes */
    private function tirar(array $nomes): void
    {
        foreach ($nomes as $nome) {
            if (preg_match('~(^|/)\.\.(/|$)|^/|:~', $nome)) {
                continue; // o registro pode ter vindo de fora, com o projeto
            }
            if (is_file("$this->pasta/$nome")) {
                unlink("$this->pasta/$nome");
            }
            for ($p = dirname($nome); $p !== '.' && is_dir("$this->pasta/$p") && count(scandir("$this->pasta/$p")) === 2; $p = dirname($p)) {
                rmdir("$this->pasta/$p");
            }
        }
    }

    private static function relativo(string $base, string $caminho): string
    {
        return str_replace('\\', '/', substr($caminho, strlen($base) + 1));
    }

    /** No Windows, trocar só maiúsculas não faz outro arquivo. */
    private static function chave(string $nome): string
    {
        return PHP_OS_FAMILY === 'Windows' ? strtolower($nome) : $nome;
    }

    private static function escrever(string $caminho, string $texto): void
    {
        self::criarPasta(dirname($caminho));
        if (file_put_contents($caminho, $texto) === false) {
            throw new RuntimeException("Não foi possível gravar: $caminho");
        }
    }

    private static function criarPasta(string $pasta): void
    {
        if (!is_dir($pasta) && !mkdir($pasta, recursive: true)) {
            throw new RuntimeException("Não foi possível criar a pasta: $pasta");
        }
    }
}
