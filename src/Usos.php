<?php

declare(strict_types=1);

/**
 * Quantas vezes, e onde, o projeto usa cada classe, membro e função.
 *
 * Guarda os usos de cada arquivo já analisado. Só refaz os que mudaram, e só os que citam o nome procurado.
 */
final class Usos
{
    /** @var array<string, array{uri: string, palavras: string, usos: ?list<array>, versao: int}> por chave do caminho */
    private array $arquivos = [];
    /** Muda quando alguma declaração muda: os tipos de todos os arquivos podem ser outros. */
    private int $versao = 0;

    /** @param Closure(string): ?string $textoDe o texto atual de um endereço */
    public function __construct(private readonly Projeto $projeto, private readonly Closure $textoDe)
    {
    }

    public function mudou(string $chave, string $uri, string $texto): void
    {
        preg_match_all('/[A-Za-z_\x80-\xff][\w\x80-\xff]*/', $texto, $m);
        $this->arquivos[$chave] = [
            'uri' => $uri, 'palavras' => "\n" . implode("\n", array_unique(array_map(strtolower(...), $m[0]))) . "\n", 'usos' => null, 'versao' => -1,
        ];
    }

    public function remover(string $chave): void
    {
        unset($this->arquivos[$chave]);
    }

    public function mudaramAsDeclaracoes(): void
    {
        $this->versao++;
    }

    /**
     * Analisa os arquivos que citam estes alvos, até acabar o tempo.
     * @param list<array{tipo: string, nome: string}> $alvos
     * @return bool se deu tempo de ver todos
     */
    public function preparar(array $alvos, float $ate): bool
    {
        foreach ($this->queCitam($alvos) as $chave) {
            if ($this->arquivos[$chave]['versao'] !== $this->versao) {
                if (microtime(true) > $ate) {
                    return false;
                }
                $this->analisar($chave);
            }
        }

        return true;
    }

    /**
     * Onde o alvo é usado. "possivel": o membro tem o mesmo nome, mas não dá para saber de qual classe é.
     * @return list<array{uri: string, de: int, ate: int, possivel: bool}>
     */
    public function de(array $alvo): array
    {
        $classes = [];
        $deClasse = isset($alvo['classe']);
        if ($deClasse) {
            // Um uso pela interface ou pela classe mãe também pode chegar aqui.
            $classes = $this->projeto->ancestrais($alvo['classe'], new Declaracoes(new Escopo('')))['nomes'];
        }
        $achados = [];
        foreach ($this->queCitam([$alvo]) as $chave) {
            foreach ($this->arquivos[$chave]['usos'] ?? [] as $u) {
                if ($u['tipo'] !== $alvo['tipo'] || $u['nome'] !== $alvo['nome']) {
                    continue;
                }
                $possivel = $deClasse && $u['donas'] === null;
                if (!$deClasse || $possivel || array_intersect_key(array_flip($u['donas']), $classes) !== []) {
                    $achados[] = ['uri' => $this->arquivos[$chave]['uri'], 'de' => $u['de'], 'ate' => $u['ate'], 'possivel' => $possivel];
                }
            }
        }

        return $achados;
    }

    /** @return list<string> */
    private function queCitam(array $alvos): array
    {
        $palavras = array_map(fn (array $a) => "\n" . match (true) {
            $a['nome'] === '__construct' => 'new',
            isset($a['classe']) => strtolower($a['nome']),
            default => Referencias::curto($a['nome']),
        } . "\n", $alvos);

        return array_values(array_filter(array_map(strval(...), array_keys($this->arquivos)), function (string $chave) use ($palavras, $alvos): bool {
            foreach ($palavras as $p) {
                if (str_contains($this->arquivos[$chave]['palavras'], $p)) {
                    return true;
                }
            }

            // parent::__construct() não tem "new".
            return in_array('__construct', array_column($alvos, 'nome'), true) && str_contains($this->arquivos[$chave]['palavras'], "\n__construct\n");
        }));
    }

    private function analisar(string $chave): void
    {
        $usos = [];
        try {
            $texto = ($this->textoDe)($this->arquivos[$chave]['uri']);
            $usos = $texto === null ? [] : (new Simbolos($texto, $this->projeto))->usados();
        } catch (Throwable $e) {
            fwrite(STDERR, "$e\n"); // um arquivo problemático não esconde os outros
        }
        $this->arquivos[$chave]['usos'] = $usos;
        $this->arquivos[$chave]['versao'] = $this->versao;
    }
}
