<?php

declare(strict_types=1);

final class ErroDeCompilacao extends Exception
{
    /** $posicao é o byte no fonte; null quando só a linha é conhecida. */
    public function __construct(
        string $mensagem,
        public readonly int $linha,
        public readonly ?int $posicao = null,
        public readonly int $tamanho = 0,
    ) {
        parent::__construct($mensagem);
    }

    public static function em(string $mensagem, PhpToken $token): self
    {
        return new self($mensagem, $token->line, $token->pos, strlen($token->text));
    }
}

/** Um tipo já lido: como sai no PHP, como sai no PHPDoc e em qual token termina. */
final class Tipo
{
    public function __construct(
        public readonly string $nativo,
        public readonly string $doc,
        public readonly bool $temLista,
        public readonly int $fim,
        public readonly bool $composto = false,
    ) {
    }
}

final class Compilador
{
    private const MODIFICADORES = [
        T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL, T_VAR, T_READONLY,
    ];
    private const NOMES = [
        T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_ARRAY, T_CALLABLE, T_STATIC,
    ];
    private const CONTROLE = [T_IF, T_ELSEIF, T_FOR, T_FOREACH, T_WHILE, T_SWITCH, T_DECLARE];

    /** @var PhpToken[] */
    private array $tokens;
    /** @var array<int, string> texto a inserir antes de cada token */
    private array $antes = [];
    /** @var array<int, int> abre <-> fecha */
    private array $par = [];
    /** @var array<int, bool> tokens diretamente no corpo de uma classe */
    private array $emClasse = [];
    /** @var array<int, bool> os ":" que terminam um "case X:" */
    private array $rotulos = [];
    private string $eol;

    public function __construct(string $fonte)
    {
        $this->tokens = Setas::inserir(PhpToken::tokenize($fonte));
        $this->eol = str_contains($fonte, "\r\n") ? "\r\n" : "\n";
        $this->mapearBlocos();
        $this->mapearRotulos();
    }

    public function compilar(): string
    {
        for ($i = 0, $n = count($this->tokens); $i < $n; $i++) {
            $token = $this->tokens[$i];

            if ($token->is([T_FUNCTION, T_FN])) {
                $i = $this->funcao($i);
            } elseif ($token->is(self::MODIFICADORES)) {
                $i = $this->propriedade($i);
            } elseif ($token->is(T_VARIABLE)
                && $this->ehChar($this->proximo($i), ':')
                && $this->inicioDeInstrucao($i)
            ) {
                $i = $this->variavel($i, $i);
            }
        }

        $saida = '';
        $linhas = [1 => 1]; // linha no PHP gerado => linha no fonte
        $atual = 1;
        foreach ($this->tokens as $i => $token) {
            $antes = $this->antes[$i] ?? '';
            for ($k = substr_count($antes, "\n"); $k > 0; $k--) {
                $linhas[++$atual] = $token->line;
            }
            for ($k = 1, $q = substr_count($token->text, "\n"); $k <= $q; $k++) {
                $linhas[++$atual] = $token->line + $k;
            }
            $saida .= $antes . $token->text;
        }

        $this->validar($saida, $linhas);

        return $saida;
    }

    /** Garante que o resultado é PHP válido, apontando o erro na linha do fonte. */
    private function validar(string $php, array $linhas): void
    {
        try {
            PhpToken::tokenize($php, TOKEN_PARSE);
        } catch (CompileError $e) {
            throw new ErroDeCompilacao($e->getMessage(), $linhas[$e->getLine()] ?? end($linhas));
        }
    }

    // ---------------------------------------------------------------- regras

    /** $x: Tipo = valor;  (também "static $x: Tipo = valor;", com $inicio no static) */
    private function variavel(int $var, int $inicio): int
    {
        $tipo = $this->tipoObrigatorio($this->proximo($var));
        $nome = $this->tokens[$var]->text;

        if (!$this->ehChar($this->proximo($tipo->fim), '=')) {
            throw ErroDeCompilacao::em(
                "esperado '=' depois de '$nome: $tipo->doc'",
                $this->tokens[$tipo->fim],
            );
        }

        $this->antes[$inicio] = "/** @var $tipo->doc $nome */ ";
        $this->apagar($var + 1, $tipo->fim);

        return $tipo->fim;
    }

    /** public Tipo[] $x  ou  public $x: Tipo[] */
    private function propriedade(int $inicio): int
    {
        $i = $inicio;
        while ($i !== null && $this->tokens[$i]->is(self::MODIFICADORES)) {
            $ultimo = $i;
            $i = $this->proximo($i);
        }
        if ($i === null) {
            return $ultimo;
        }

        if (!$this->emClasse[$inicio]) {
            $local = $this->tokens[$i]->is(T_VARIABLE) && $this->ehChar($this->proximo($i), ':')
                && $this->inicioDeInstrucao($inicio);

            return $local ? $this->variavel($i, $inicio) : $ultimo;
        }

        $tipo = $this->declaracao($i);
        if ($tipo === null) {
            return $ultimo;
        }
        if ($tipo->temLista) {
            $this->documentar($inicio, ["@var $tipo->doc"]);
        }

        return $tipo->fim;
    }

    /** Parâmetros e retorno de function, método, closure e fn. */
    private function funcao(int $inicio): int
    {
        $abre = $this->proximo($inicio);
        for ($k = 0; $k < 2 && $abre !== null && !$this->ehChar($abre, '('); $k++) {
            $abre = $this->proximo($abre);
        }
        if (!$this->ehChar($abre, '(') || !isset($this->par[$abre])) {
            return $inicio; // "use function foo;"
        }

        $fecha = $this->par[$abre];
        $tags = [];

        $i = $this->proximo($abre);
        while ($i < $fecha) {
            while ($this->tokens[$i]->is(T_ATTRIBUTE)) {
                $i = $this->proximo($this->par[$i]);
            }
            while ($this->tokens[$i]->is(self::MODIFICADORES)) {
                $i = $this->proximo($i);
            }

            $nome = '';
            $tipo = $this->declaracao($i, $nome);
            if ($tipo?->temLista) {
                $tags[] = "@param $tipo->doc $nome";
            }

            // Avança até a vírgula deste parâmetro, pulando blocos aninhados.
            while ($i < $fecha && !$this->ehChar($i, ',')) {
                $i = $this->proximo($this->abre($i) ? $this->par[$i] : $i);
            }
            if ($i < $fecha) {
                $i = $this->proximo($i);
            }
        }

        $fim = $fecha;
        $i = $this->proximo($fecha);
        if ($i !== null && $this->tokens[$i]->is(T_USE)) {
            $fim = $this->par[$this->proximo($i)] ?? $i;
            $i = $this->proximo($fim);
        }
        if ($this->ehChar($i, ':')) {
            $de = $this->proximo($i);
            $tipo = $this->tipoObrigatorio($i);
            if ($tipo->temLista) {
                $this->trocar($de, $tipo->fim, $tipo->nativo);
                $tags[] = "@return $tipo->doc";
            }
            $fim = $tipo->fim;
        }

        if ($tags !== []) {
            $this->documentar($this->inicioDaFuncao($inicio), $tags);
        }

        return $fim;
    }

    /**
     * Lê e reescreve "Tipo $x" ou "$x: Tipo" a partir de $i.
     * Devolve null quando não há tipo a tratar.
     */
    private function declaracao(int $i, string &$nome = ''): ?Tipo
    {
        $tipo = $this->tipo($i);
        $var = $this->pularPrefixo($tipo === null ? $i : $this->proximo($tipo->fim));
        if ($var === null || !$this->tokens[$var]->is(T_VARIABLE)) {
            return null;
        }

        $nome = $this->tokens[$var]->text;
        $doisPontos = $this->proximo($var);

        if ($tipo !== null) {
            if ($this->ehChar($doisPontos, ':')) {
                throw ErroDeCompilacao::em("'$nome' tem dois tipos", $this->tokens[$var]);
            }
            if ($tipo->temLista) {
                $this->trocar($i, $tipo->fim, $tipo->nativo);
            }

            return $tipo;
        }

        if (!$this->ehChar($doisPontos, ':')) {
            return null;
        }

        $tipo = $this->tipoObrigatorio($doisPontos);
        $this->antes[$i] = $tipo->nativo . ' ';
        $this->apagar($var + 1, $tipo->fim);

        return $tipo;
    }

    // ----------------------------------------------------------------- tipos

    private function tipoObrigatorio(int $doisPontos): Tipo
    {
        return $this->tipo($this->proximo($doisPontos))
            ?? throw ErroDeCompilacao::em("tipo inválido depois de ':'", $this->tokens[$doisPontos]);
    }

    /** uniao := intersecao ('|' intersecao)* */
    private function tipo(?int $i): ?Tipo
    {
        return $this->sequencia($i, '|', fn (?int $j) => $this->sequencia($j, '&', $this->tipoSimples(...)));
    }

    private function sequencia(?int $i, string $separador, callable $lerParte): ?Tipo
    {
        $parte = $lerParte($i);
        if ($parte === null) {
            return null;
        }

        $partes = [$parte];
        while (($s = $this->proximo($parte->fim)) !== null
            && $this->tokens[$s]->text === $separador
            && !$this->tokens[$s]->is(T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG)
        ) {
            $parte = $lerParte($this->proximo($s));
            if ($parte === null) {
                return null;
            }
            $partes[] = $parte;
        }
        if (count($partes) === 1) {
            return $parte;
        }

        // Cliente[]|Pedido[] vira só "array": o PHP proíbe tipos repetidos.
        $nativos = [];
        foreach ($partes as $p) {
            $nativos[strtolower($p->nativo)] ??= $p->nativo;
        }

        return new Tipo(
            implode($separador, $nativos),
            implode($separador, array_map(fn (Tipo $p) => $p->doc, $partes)),
            array_filter($partes, fn (Tipo $p) => $p->temLista) !== [],
            $parte->fim,
            true,
        );
    }

    /** simples := '?' simples | (nome | '(' uniao ')') '[]'* */
    private function tipoSimples(?int $i): ?Tipo
    {
        if ($i === null) {
            return null;
        }

        if ($this->ehChar($i, '?')) {
            $t = $this->tipoSimples($this->proximo($i));

            return $t === null ? null : new Tipo("?$t->nativo", "$t->doc|null", $t->temLista, $t->fim, true);
        }

        if ($this->ehChar($i, '(')) {
            $t = $this->tipo($this->proximo($i));
            $fim = $t === null ? null : $this->proximo($t->fim);
            if (!$this->ehChar($fim, ')')) {
                return null;
            }
            [$nativo, $doc, $temLista] = ["($t->nativo)", "($t->doc)", $t->temLista];
        } elseif ($this->tokens[$i]->is(self::NOMES)) {
            $nativo = $doc = $this->tokens[$i]->text;
            [$fim, $temLista] = [$i, false];
        } else {
            return null;
        }

        while ($this->ehChar($a = $this->proximo($fim), '[') && $this->ehChar($b = $this->proximo($a), ']')) {
            $nativo = 'array';
            $doc .= '[]';
            $temLista = true;
            $fim = $b;
        }

        return new Tipo($nativo, $doc, $temLista, $fim);
    }

    // ---------------------------------------------------------------- PHPDoc

    /** Coloca as tags antes de $i, juntando com o docblock que já existir ali. */
    private function documentar(int $i, array $tags): void
    {
        $recuo = $this->recuo($i);
        $anterior = $this->anterior($i, false);

        if ($anterior !== null && $this->tokens[$anterior]->is(T_DOC_COMMENT)) {
            $texto = rtrim(substr($this->tokens[$anterior]->text, 0, -2));
            if (!str_contains($texto, "\n")) {
                $conteudo = trim(substr($texto, 3));
                $texto = '/**' . ($conteudo === '' ? '' : "$this->eol$recuo * $conteudo");
            }
            foreach ($tags as $tag) {
                $texto .= "$this->eol$recuo * $tag";
            }
            $this->tokens[$anterior]->text = "$texto$this->eol$recuo */";

            return;
        }

        if (count($tags) === 1) {
            $doc = "/** $tags[0] */ "; // na mesma linha: não desloca a numeração
        } else {
            $doc = '/**';
            foreach ($tags as $tag) {
                $doc .= "$this->eol$recuo * $tag";
            }
            $doc .= "$this->eol$recuo */ ";
        }
        $this->antes[$i] = $doc . ($this->antes[$i] ?? '');
    }

    private function recuo(int $i): string
    {
        $linha = '';
        while (--$i >= 0) {
            $linha = $this->tokens[$i]->text . $linha;
            if (str_contains($this->tokens[$i]->text, "\n")) {
                $linha = substr($linha, strrpos($linha, "\n") + 1);
                break;
            }
        }
        preg_match('/^[ \t]*/', $linha, $m);

        return $m[0];
    }

    /** Volta do "function" até o primeiro modificador ou atributo. */
    private function inicioDaFuncao(int $i): int
    {
        while (($p = $this->anterior($i)) !== null) {
            if ($this->tokens[$p]->is(self::MODIFICADORES)) {
                $i = $p;
            } elseif ($this->ehChar($p, ']') && isset($this->par[$p])
                && $this->tokens[$this->par[$p]]->is(T_ATTRIBUTE)
            ) {
                $i = $this->par[$p];
            } else {
                break;
            }
        }

        return $i;
    }

    // -------------------------------------------------------------- contexto

    private function inicioDeInstrucao(int $i): bool
    {
        $p = $this->anterior($i);
        if ($p === null || $this->tokens[$p]->is([T_OPEN_TAG, T_ELSE, T_DO, ';', '{', '}'])) {
            return true;
        }
        if ($this->ehChar($p, ':')) {
            if (isset($this->rotulos[$p])) {
                return true;
            }
            $p = $this->anterior($p);
            if ($p !== null && $this->tokens[$p]->is([T_ELSE, T_DEFAULT])) {
                return true;
            }
        }
        if ($this->ehChar($p, ')') && isset($this->par[$p])) {
            $antes = $this->anterior($this->par[$p]);

            return $antes !== null && $this->tokens[$antes]->is(self::CONTROLE);
        }

        return false;
    }

    private function mapearBlocos(): void
    {
        $pilha = [];
        $classePendente = null;
        foreach ($this->tokens as $i => $token) {
            $topo = end($pilha);
            $this->emClasse[$i] = $topo !== false && $topo[1];

            if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
                $p = $this->anterior($i);
                if ($p === null || !$this->tokens[$p]->is([T_DOUBLE_COLON, T_FUNCTION])) {
                    $classePendente = count($pilha);
                }
            } elseif ($this->abre($i)) {
                $ehClasse = $token->is('{') && $classePendente === count($pilha);
                if ($ehClasse) {
                    $classePendente = null;
                }
                $pilha[] = [$i, $ehClasse];
            } elseif ($this->fecha($i) && $pilha !== []) {
                [$abre] = array_pop($pilha);
                $this->par[$abre] = $i;
                $this->par[$i] = $abre;
            }
        }
        if ($pilha !== []) {
            $aberto = $this->tokens[end($pilha)[0]];
            throw ErroDeCompilacao::em("'$aberto->text' não foi fechado", $aberto);
        }
    }

    /** Em "case $a ? 1 : 2:", só o último ":" encerra o case. */
    private function mapearRotulos(): void
    {
        foreach ($this->tokens as $i => $token) {
            if (!$token->is(T_CASE)) {
                continue;
            }
            $ternarios = 0;
            for ($j = $this->proximo($i); $j !== null; $j = $this->proximo($j)) {
                if ($this->abre($j)) {
                    $j = $this->par[$j];
                } elseif ($this->ehChar($j, '?')) {
                    $ternarios++;
                } elseif ($this->ehChar($j, ':') && $ternarios-- === 0) {
                    $this->rotulos[$j] = true;
                    break;
                } elseif ($this->ehChar($j, ';') || $this->ehChar($j, '}')) {
                    break;
                }
            }
        }
    }

    // ---------------------------------------------------------------- tokens

    private function abre(int $i): bool
    {
        return !$this->tokens[$i]->is(T_ENCAPSED_AND_WHITESPACE) // o "(" de "$a($b" é só texto
            && $this->tokens[$i]->is(['(', '[', '{', T_ATTRIBUTE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]);
    }

    private function fecha(int $i): bool
    {
        return $this->ehChar($i, ')') || $this->ehChar($i, ']') || $this->ehChar($i, '}');
    }

    private function ehChar(?int $i, string $char): bool
    {
        return $i !== null && $this->tokens[$i]->id === ord($char);
    }

    private function proximo(int $i): ?int
    {
        while (isset($this->tokens[++$i])) {
            if (!$this->tokens[$i]->isIgnorable()) {
                return $i;
            }
        }

        return null;
    }

    private function anterior(int $i, bool $pularDoc = true): ?int
    {
        while (--$i >= 0) {
            $t = $this->tokens[$i];
            if ($t->is(T_OPEN_TAG) || !$t->isIgnorable() || (!$pularDoc && $t->is(T_DOC_COMMENT))) {
                return $i;
            }
        }

        return null;
    }

    /** Pula o "&" e o "..." que podem vir antes da variável. */
    private function pularPrefixo(?int $i): ?int
    {
        while ($i !== null && $this->tokens[$i]->is([T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_ELLIPSIS])) {
            $i = $this->proximo($i);
        }

        return $i;
    }

    /** Apaga o intervalo, mas mantém comentários e quebras de linha. */
    private function apagar(int $de, int $ate): void
    {
        for ($i = $de; $i <= $ate; $i++) {
            $t = $this->tokens[$i];
            if (!$t->is([T_COMMENT, T_DOC_COMMENT])) {
                $t->text = str_repeat($this->eol, substr_count($t->text, "\n"));
            }
        }
    }

    private function trocar(int $de, int $ate, string $texto): void
    {
        $this->apagar($de, $ate);
        $this->tokens[$de]->text = $texto;
    }
}
