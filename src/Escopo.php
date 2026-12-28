<?php

declare(strict_types=1);

/**
 * Descobre as variáveis visíveis em um ponto do arquivo.
 *
 * Trabalha só com tokens e não usa o Compilador, porque durante a digitação o
 * código quase sempre está incompleto.
 */
final class Escopo
{
    private const SUPERGLOBAIS = [
        '$_GET', '$_POST', '$_SERVER', '$_SESSION', '$_COOKIE', '$_FILES', '$_ENV', '$_REQUEST', '$GLOBALS',
    ];
    private const PARTES_DE_TIPO = [
        T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_ARRAY, T_CALLABLE, T_STATIC,
        T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG, '|', '?',
    ];

    /** Em "$x: Tipo", o que pode vir antes de $x. Evita confundir com "? $x : y" e "case $x:". */
    private const ANTES_DE_DECLARACAO = [
        ';', '{', '}', '(', ')', ',', ':', T_ELSE, T_DO, T_CLOSE_TAG, T_INLINE_HTML,
        T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_READONLY, T_VAR, T_FINAL,
        T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_ELLIPSIS,
    ];

    // Só leitura para quem está de fora.
    /** @var PhpToken[] sem espaços nem comentários */
    public array $tokens = [];
    /** @var array<int, string> PHPDoc que vem logo antes de cada token */
    public array $docs = [];
    /** @var array<int, int> abre => fecha (ou o fim do arquivo) */
    public array $par = [];
    /** @var array<int, int> fecha => abre */
    public array $abertura = [];
    /** @var array<int, int> token => "{" mais próximo em volta, ou -1 */
    public array $bloco = [];
    /** @var array<string, int[]> nome da variável => tokens em que aparece */
    public array $ocorrencias = [];
    /**
     * "inicio" é o token do class/function/fn; "de" e "ate" são bytes.
     * @var list<array{tipo: string, de: int, ate: int, pai: int, estatico: bool, use: ?array{int, int}, inicio: int}>
     */
    public array $escopos = [];
    /** @var array<int, int> byte => escopo, preenchido conforme o uso */
    private array $porPosicao = [];

    public function __construct(private readonly string $fonte)
    {
        $doc = null;
        foreach (Setas::inserir(PhpToken::tokenize($fonte)) as $t) {
            if ($t->is(T_DOC_COMMENT)) {
                $doc = $t->text;
            } elseif (!$t->isIgnorable()) {
                if ($t->is(T_ENCAPSED_AND_WHITESPACE)) {
                    $t->text = str_repeat(' ', strlen($t->text)); // o "(" de "$a($b" não é código
                }
                if ($doc !== null) {
                    $this->docs[count($this->tokens)] = $doc;
                    $doc = null;
                }
                if ($t->is(T_VARIABLE)) {
                    $this->ocorrencias[$t->text][] = count($this->tokens);
                }
                $this->tokens[] = $t;
            }
        }
        $this->casarBlocos();
        $this->mapearChaves();
        $this->mapearEscopos();
    }

    /** @return array<string, string> nome da variável => tipo declarado, ou '' */
    public function variaveisEm(int $posicao): array
    {
        if (!$this->aceitaVariavel($posicao)) {
            return [];
        }

        $visiveis = [];
        $e = $this->escopoEm($posicao);
        while ($this->escopos[$e]['tipo'] !== 'classe') {
            $visiveis += $this->variaveisDo($e, $posicao);
            if ($this->escopos[$e]['tipo'] !== 'fn') {
                break; // só a arrow function enxerga o escopo de fora
            }
            $e = $this->escopos[$e]['pai'];
        }
        if ($this->escopos[$e]['tipo'] === 'classe') {
            return [];
        }

        unset($visiveis['$this']);
        if ($this->temThis($posicao)) {
            $visiveis['$this'] = '';
        }

        return $visiveis + array_fill_keys(self::SUPERGLOBAIS, '');
    }

    private function aceitaVariavel(int $posicao): bool
    {
        if ($this->emTexto($posicao)) {
            return false;
        }

        // Depois de "->" e "::" vêm membros; depois de "new" e "function", nomes.
        $antes = substr($this->fonte, max(0, $posicao - 200), min(200, $posicao));

        return !preg_match('/(?:->|::)\s*\$?\w*$|\b(?:new|function|class|use|namespace)\s+\w*$/', $antes);
    }

    /** Comentário, aspas simples ou HTML: lugares sem código. */
    public function emTexto(int $posicao): bool
    {
        foreach (PhpToken::tokenize($this->fonte) as $t) {
            $fim = $t->pos + strlen($t->text);
            if ($t->pos >= $posicao) {
                break;
            }
            $dentro = $posicao < $fim;
            $comentarioDeLinha = $t->is(T_COMMENT) && !str_starts_with($t->text, '/*') && $posicao <= $fim;
            if ($comentarioDeLinha
                || ($dentro && $t->is([T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML]))
                || ($dentro && $t->is(T_CONSTANT_ENCAPSED_STRING) && $t->text[0] === "'")
            ) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> */
    private function variaveisDo(int $escopo, int $posicao): array
    {
        $achadas = [];
        foreach ($this->tokens as $i => $t) {
            if ($t->pos + strlen($t->text) >= $posicao) {
                break; // inclui a variável que está sendo digitada
            }
            if (!$t->is(T_VARIABLE)
                || ($i > 0 && $this->tokens[$i - 1]->is(T_DOUBLE_COLON))
                || !$this->pertence($i, $escopo)
            ) {
                continue;
            }
            $tipo = $this->tipoDeclarado($i);
            $tipo = $tipo !== '' && $this->ehVariadico($i) ? Tipos::lista($tipo) : $tipo;
            if ($tipo !== '' || !isset($achadas[$t->text])) {
                $achadas[$t->text] = $tipo;
            }
        }

        return $achadas;
    }

    /** As variáveis de "use ($x)" existem dentro e fora da closure. */
    public function pertence(int $i, int $escopo): bool
    {
        $pos = $this->tokens[$i]->pos;
        $e = $this->escopoEm($pos);
        if ($e === $escopo) {
            return true;
        }
        $use = $this->escopos[$escopo]['use'];

        return $use !== null && $pos > $use[0] && $pos < $use[1];
    }

    private function temThis(int $posicao): bool
    {
        for ($e = $this->escopoEm($posicao); $e !== 0; $e = $this->escopos[$e]['pai']) {
            if ($this->escopos[$e]['tipo'] === 'classe') {
                return true;
            }
            if ($this->escopos[$e]['estatico']) {
                return false;
            }
        }

        return false;
    }

    /** Lê o tipo em "$x: Tipo" ou, nos parâmetros, em "Tipo $x". */
    public function tipoDeclarado(int $var): string
    {
        $anterior = $this->tokens[$var - 1] ?? null;

        if ($this->eh($var + 1, ':') && ($anterior === null || $anterior->is(self::ANTES_DE_DECLARACAO))) {
            return $this->tipoApos($var + 2);
        }

        if (!$this->ehParametro($var) && !$this->ehCatch($var)) {
            return '';
        }

        return $this->tipoAntes($var);
    }

    private function ehCatch(int $var): bool
    {
        for ($i = $var - 1; $i > 0 && $this->tokens[$i]->is(self::PARTES_DE_TIPO); $i--);

        return $i > 0 && $this->eh($i, '(') && $this->tokens[$i - 1]->is(T_CATCH);
    }

    /** Tipo que começa no token $de. */
    public function tipoApos(int $de): string
    {
        $tipo = '';
        for ($i = $de; isset($this->tokens[$i]); $i++) {
            if ($this->eh($i, '[') && $this->eh($i + 1, ']')) {
                $tipo .= '[]';
                $i++;
            } elseif ($this->eh($i, '(') || ($this->eh($i, ')') && substr_count($tipo, '(') > substr_count($tipo, ')'))
                || $this->tokens[$i]->is(self::PARTES_DE_TIPO)
            ) {
                $tipo .= $this->tokens[$i]->text;
            } else {
                break;
            }
        }

        return $tipo;
    }

    /** Tipo que termina logo antes da variável. */
    private function tipoAntes(int $var): string
    {
        $i = $var - 1;
        while ($i > 0 && $this->tokens[$i]->is([T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_ELLIPSIS])) {
            $i--;
        }
        $tipo = '';
        for (; $i > 0; $i--) {
            if ($this->eh($i, ']') && $this->eh($i - 1, '[')) {
                $tipo = '[]' . $tipo;
                $i--;
            } elseif ($this->eh($i, ')') || ($this->eh($i, '(') && substr_count($tipo, ')') > substr_count($tipo, '('))
                || ($this->tokens[$i]->is(self::PARTES_DE_TIPO) && !$this->tokens[$i]->is(T_STATIC))
            ) {
                $tipo = $this->tokens[$i]->text . $tipo;
            } else {
                break;
            }
        }

        return $tipo;
    }

    public function ehVariadico(int $var): bool
    {
        return $var > 0 && $this->tokens[$var - 1]->is(T_ELLIPSIS) && $this->ehParametro($var);
    }

    public function ehParametro(int $var): bool
    {
        $escopo = $this->escopos[$this->escopoEm($this->tokens[$var]->pos)];
        if ($escopo['tipo'] !== 'funcao' && $escopo['tipo'] !== 'fn') {
            return false;
        }
        for ($abre = $escopo['inicio']; !$this->eh($abre, '('); $abre++);

        return $var < $this->par[$abre];
    }

    // --------------------------------------------------------------- escopos

    public function escopoEm(int $posicao): int
    {
        return $this->porPosicao[$posicao] ??= $this->procurarEscopo($posicao);
    }

    private function procurarEscopo(int $posicao): int
    {
        // Os escopos estão na ordem do arquivo: o último que contém é o mais interno.
        for ($e = count($this->escopos) - 1; $e > 0; $e--) {
            $s = $this->escopos[$e];
            $noUse = $s['use'] !== null && $posicao > $s['use'][0] && $posicao <= $s['use'][1];
            if ($posicao > $s['de'] && $posicao <= $s['ate'] && !$noUse) {
                return $e;
            }
        }

        return 0;
    }

    private function mapearEscopos(): void
    {
        $this->criarEscopo('arquivo', -1, strlen($this->fonte), false, 0);

        foreach ($this->tokens as $i => $t) {
            $anterior = $this->tokens[$i - 1] ?? null;
            if ($anterior?->is([T_FUNCTION, T_DOUBLE_COLON, T_USE])) {
                continue; // method chamado "fn" ou "class", Foo::class e "use function count"
            }
            if ($t->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
                $this->mapearClasse($i);
            } elseif ($t->is([T_FUNCTION, T_FN])) {
                $this->mapearFuncao($i);
            }
        }
    }

    private function mapearClasse(int $inicio): void
    {
        for ($i = $inicio + 1; isset($this->tokens[$i]) && !$this->tokens[$i]->is([';', ')', '}']); $i++) {
            if ($this->eh($i, '(')) {
                $i = $this->par[$i];
            } elseif ($this->eh($i, '{')) {
                $this->criarEscopo('classe', $this->tokens[$i]->pos, $this->posicaoDe($this->par[$i]), false, $inicio);

                return;
            }
        }
    }

    private function mapearFuncao(int $inicio): void
    {
        $abre = $inicio + 1;
        while ($abre <= $inicio + 3 && !$this->eh($abre, '(')) {
            $abre++;
        }
        if (!$this->eh($abre, '(')) {
            return;
        }

        $estatico = false;
        for ($k = $inicio - 1; $k >= 0 && $this->tokens[$k]->is([
            T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_FINAL, T_ABSTRACT,
        ]); $k--) {
            $estatico = $estatico || $this->tokens[$k]->is(T_STATIC);
        }

        $de = $this->tokens[$abre]->pos;
        $i = $this->par[$abre] + 1;
        $use = null;
        if (isset($this->tokens[$i]) && $this->tokens[$i]->is(T_USE) && $this->eh($i + 1, '(')) {
            $use = [$this->tokens[$i + 1]->pos, $this->posicaoDe($this->par[$i + 1])];
            $i = $this->par[$i + 1] + 1;
        }

        if ($this->tokens[$inicio]->is(T_FN)) {
            // O corpo vai até a vírgula, o ";" ou o fechamento que não são dele.
            while (isset($this->tokens[$i]) && !$this->tokens[$i]->is([',', ';', ')', ']', '}'])) {
                $i = ($this->par[$i] ?? $i) + 1;
            }
            $this->criarEscopo('fn', $de, $this->posicaoDe($i), $estatico, $inicio);

            return;
        }

        while (isset($this->tokens[$i]) && !$this->tokens[$i]->is(['{', ';', '}'])) {
            $i++;
        }
        $fim = $this->eh($i, '{') ? $this->par[$i] : $i;
        $this->criarEscopo('funcao', $de, $this->posicaoDe($fim), $estatico, $inicio, $use);
    }

    private function criarEscopo(string $tipo, int $de, int $ate, bool $estatico, int $inicio, ?array $use = null): void
    {
        $pai = $this->escopos === [] ? 0 : $this->procurarEscopo($de); // a lista ainda está crescendo
        $this->escopos[] = compact('tipo', 'de', 'ate', 'pai', 'estatico', 'use', 'inicio');
    }

    /** Tolera blocos abertos: um "}" fecha também os "(" e "[" esquecidos dentro dele. */
    private function casarBlocos(): void
    {
        $fecha = ['(' => ')', '[' => ']', '#[' => ']', '{' => '}', '${' => '}'];
        $pilha = [];
        foreach ($this->tokens as $i => $t) {
            // Texto com variáveis dentro também conta como um bloco só.
            $topo = $pilha === [] ? null : $this->tokens[end($pilha)];
            if (($t->is('"') && $topo?->is('"')) || ($t->is(T_END_HEREDOC) && $topo?->is(T_START_HEREDOC))) {
                $aberto = array_pop($pilha);
                $this->par[$aberto] = $i;
                $this->abertura[$i] = $aberto;
                continue;
            }
            if ($t->is(['"', T_START_HEREDOC])) {
                $pilha[] = $i;
                $this->par[$i] = count($this->tokens);
                continue;
            }
            if ($t->is(['(', '[', '{', T_ATTRIBUTE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $pilha[] = $i;
                $this->par[$i] = count($this->tokens);
            } elseif ($t->is([')', ']', '}'])) {
                for ($k = count($pilha) - 1; $k >= 0; $k--) {
                    $esperado = $fecha[$this->tokens[$pilha[$k]]->text] ?? '';
                    if ($esperado === $t->text) {
                        $this->abertura[$i] = $pilha[$k];
                        foreach (array_splice($pilha, $k) as $aberto) {
                            $this->par[$aberto] = $i;
                        }
                        break;
                    }
                    if ($esperado === '}') {
                        break; // ")" sobrando não atravessa um bloco
                    }
                }
            }
        }
    }

    private function mapearChaves(): void
    {
        $pilha = [];
        foreach ($this->tokens as $i => $t) {
            while ($pilha !== [] && $this->par[end($pilha)] <= $i) {
                array_pop($pilha);
            }
            $this->bloco[$i] = $pilha === [] ? -1 : end($pilha);
            if ($t->is('{')) {
                $pilha[] = $i;
            }
        }
    }

    private function posicaoDe(int $i): int
    {
        return isset($this->tokens[$i]) ? $this->tokens[$i]->pos : strlen($this->fonte);
    }

    public function eh(int $i, string $char): bool
    {
        return isset($this->tokens[$i]) && $this->tokens[$i]->id === ord($char);
    }
}
