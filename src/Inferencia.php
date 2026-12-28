<?php

declare(strict_types=1);

/**
 * Descobre o tipo de uma expressão. Quando não dá para saber, devolve ''.
 *
 * Só olha para trás no arquivo e nunca entra no corpo de outras funções: o tipo
 * delas vem da declaração.
 */
final class Inferencia
{
    /** Funções do PHP que devolvem a mesma lista que recebem, ou um item dela. */
    private const MESMA_LISTA = [
        'array_filter', 'array_values', 'array_reverse', 'array_slice', 'array_unique', 'array_merge',
    ];
    private const UM_ITEM = [
        'reset', 'end', 'current', 'next', 'prev', 'array_pop', 'array_shift', 'array_find',
    ];
    /** Funções que recebem (lista, função) => parâmetros da função que são itens da lista. */
    private const COM_FUNCAO = [
        'array_filter' => [0], 'array_walk' => [0], 'array_reduce' => [1], 'usort' => [0, 1], 'uasort' => [0, 1],
        'array_find' => [0], 'array_find_key' => [0], 'array_any' => [0], 'array_all' => [0],
    ];
    private const NOMES = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_STATIC];
    private const SETAS = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];
    private const FIM = [';', ',', ')', ']', '}', T_CLOSE_TAG];

    private const OPERANDOS = [
        ...self::NOMES, ...self::SETAS, T_DOUBLE_COLON, T_VARIABLE, T_NEW, T_CLASS, T_ARRAY, '(', '[', '{',
        T_LNUMBER, T_DNUMBER, T_CONSTANT_ENCAPSED_STRING, '"', T_START_HEREDOC, T_LINE, T_FILE, T_DIR,
    ];
    private const ATRIBUICOES = [
        T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL, T_CONCAT_EQUAL, T_MOD_EQUAL, T_AND_EQUAL, T_OR_EQUAL,
        T_XOR_EQUAL, T_SL_EQUAL, T_SR_EQUAL, T_POW_EQUAL, T_COALESCE_EQUAL,
    ];
    private const COMPARACOES = [
        T_IS_EQUAL, T_IS_NOT_EQUAL, T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_SMALLER_OR_EQUAL,
        T_IS_GREATER_OR_EQUAL, '<', '>',
    ];
    /** Quando são o único operador, decidem o tipo. */
    private const PREFIXOS = [
        T_INT_CAST => 'int', T_DOUBLE_CAST => 'float', T_STRING_CAST => 'string', T_BOOL_CAST => 'bool',
        T_ARRAY_CAST => 'array', T_ISSET => 'bool', T_EMPTY => 'bool',
    ];

    /** @var PhpToken[] */
    private array $tokens;
    /** @var array<string, string> tipos já descobertos */
    private array $calculadas = [];
    /** @var array<string, array> classe => membros, já com os herdados */
    private array $membros = [];

    public function __construct(
        private readonly Escopo $escopo,
        private readonly Declaracoes $aqui,
        private readonly Projeto $projeto,
    ) {
        $this->tokens = $escopo->tokens;
    }

    // ------------------------------------------------------------- sugestões

    /**
     * O que cabe depois do "->" ou "::" que termina no byte $posicao.
     * @return list<array> membros, com o tipo já ajustado; null se não há acesso a membro ali
     */
    public function membrosEm(int $posicao): ?array
    {
        $i = null;
        foreach ($this->tokens as $k => $t) {
            if ($t->pos + strlen($t->text) > $posicao) {
                break;
            }
            $i = $k;
        }
        if ($i === null || $i === 0 || !$this->tokens[$i]->is([...self::SETAS, T_DOUBLE_COLON])) {
            return null;
        }

        $porClasse = $this->tokens[$i]->is(T_DOUBLE_COLON);
        $tipo = $porClasse ? $this->classeAntesDe($i) : $this->ate($i - 1);
        // parent::, self:: e static:: também alcançam os métodos comuns.
        $interno = $porClasse && in_array(strtolower($this->tokens[$i - 1]->text), ['parent', 'self', 'static'], true);

        $achados = [];
        foreach (Tipos::classes($tipo) as $classe) {
            foreach ($this->membros($classe) as $chave => $m) {
                $serve = match ($m['especie']) {
                    'propriedade' => $m['estatico'] === $porClasse,
                    'metodo' => $m['estatico'] === $porClasse || $interno || isset($m['mixin']),
                    default => $porClasse,
                };
                $magico = str_starts_with($m['nome'], '__') && !$interno;
                if ($serve && !$magico && $this->alcanca($m, $posicao)) {
                    $m['tipo'] = Tipos::comStatic($m['tipo'], $classe);
                    $achados[$chave] ??= $m;
                }
            }
        }

        return array_values($achados);
    }

    /** Tipo de uma variável no byte $posicao. */
    public function variavelEm(string $nome, int $posicao): string
    {
        $limite = 0;
        while (isset($this->tokens[$limite]) && $this->tokens[$limite]->pos < $posicao) {
            $limite++;
        }

        $tipo = $this->variavel($nome, $limite, $this->escopo->escopoEm($posicao));

        // Na tela, mostra o que se sabe.
        return implode('|', array_diff(Tipos::partes($tipo), ['mixed'])) ?: $tipo;
    }

    private function alcanca(array $membro, int $posicao): bool
    {
        if ($membro['visibilidade'] === 'public') {
            return true;
        }
        $atual = $this->aqui->classeEm($posicao);
        if ($atual === null) {
            return false;
        }
        if (strcasecmp($atual, $membro['dona']) === 0) {
            return true;
        }

        return $membro['visibilidade'] === 'protected'
            && ($this->projeto->herda($atual, $membro['dona'], $this->aqui)
                || $this->projeto->herda($membro['dona'], $atual, $this->aqui));
    }

    // ------------------------------------------------------------ expressões

    /** Tipo da expressão que ocupa os tokens $de até $ate (sem incluir $ate). */
    public function expressao(int $de, int $ate): string
    {
        // Enquanto calcula, vale "não sei": evita voltas infinitas em laços como "$x = f($x)".
        $chave = "$de $ate";
        if (!isset($this->calculadas[$chave])) {
            $this->calculadas[$chave] = 'mixed';
            $this->calculadas[$chave] = $this->calcular($de, $ate);
        }

        return $this->calculadas[$chave];
    }

    private function calcular(int $de, int $ate): string
    {
        if ($de >= $ate) {
            return '';
        }

        $t = $this->tokens[$de];
        if ($t->is(T_CLONE) || $t->is('@')) {
            return $this->expressao($de + 1, $ate);
        }
        if ($t->is([T_THROW, T_EXIT])) {
            return 'never';
        }
        if ($t->is([T_FN, T_FUNCTION])
            || ($t->is(T_STATIC) && $de + 1 < $ate && $this->tokens[$de + 1]->is([T_FN, T_FUNCTION]))
        ) {
            return '\Closure';
        }

        // Os operadores, sem entrar em parênteses, colchetes e textos.
        $ops = [];
        for ($i = $de; $i < $ate; $i = $this->depois($i)) {
            if (!$this->tokens[$i]->is(self::OPERANDOS)) {
                $ops[$i] = $this->tokens[$i];
            }
        }
        if ($ops === []) {
            return $this->ate($ate - 1);
        }
        $primeiro = array_key_first($ops);
        if ($ops[$primeiro]->is('=')) {
            return $this->expressao($primeiro + 1, $ate);
        }

        // Do que liga por último ao que liga primeiro.
        $tem = fn (array $quais) => array_filter($ops, fn (PhpToken $op) => $op->is($quais)) !== [];
        if ($tem(['=', ...self::ATRIBUICOES])) {
            return '';
        }
        if ($tem(['?'])) {
            return $this->ternario($de, $ate, $ops);
        }
        if ($tem([T_COALESCE])) {
            $i = array_key_first(array_filter($ops, fn (PhpToken $op) => $op->is(T_COALESCE)));

            return $this->alternativas(Tipos::semNull($this->expressao($de, $i)), $this->expressao($i + 1, $ate));
        }
        if ($tem([T_LOGICAL_AND, T_LOGICAL_OR, T_LOGICAL_XOR, T_BOOLEAN_AND, T_BOOLEAN_OR])) {
            return 'bool';
        }
        if ($tem(['|', '^', '~', T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG])) {
            return '';
        }
        if ($tem(self::COMPARACOES)) {
            return 'bool';
        }
        if ($tem([T_SPACESHIP])) {
            return 'int';
        }
        if (count($ops) === 1 && $primeiro === $de && isset(self::PREFIXOS[$t->id])) {
            return self::PREFIXOS[$t->id];
        }
        if ($tem(['!', T_INSTANCEOF])) {
            return $t->is('!') || count($ops) === 1 ? 'bool' : '';
        }
        if ($tem(['.'])) {
            return 'string';
        }

        return $tem(['+', '-', '*', '/', '%', T_POW]) ? $this->conta($de, $ate, $ops) : '';
    }

    /** @param array<int, PhpToken> $ops */
    private function ternario(int $de, int $ate, array $ops): string
    {
        $condicao = $senao = null;
        $abertos = 0;
        foreach ($ops as $i => $op) {
            if ($op->is('?')) {
                $condicao ??= $i;
                $abertos++;
            } elseif ($op->is(':') && $abertos > 0 && --$abertos === 0) {
                $senao ??= $i;
            }
        }
        if ($senao === null) {
            return '';
        }
        $sim = $condicao + 1 === $senao
            ? Tipos::semNull($this->expressao($de, $condicao))
            : $this->expressao($condicao + 1, $senao);

        return $this->alternativas($sim, $this->expressao($senao + 1, $ate));
    }

    /** @param array<int, PhpToken> $ops */
    private function conta(int $de, int $ate, array $ops): string
    {
        $tipos = [];
        $so = fn (string ...$quais) => array_filter($ops, fn (PhpToken $op) => !$op->is($quais)) === [];
        $inicio = $de;
        foreach ([...array_keys($ops), $ate] as $i) {
            if ($i > $inicio && !isset(self::PREFIXOS[$this->tokens[$inicio]->id])) {
                $tipos[] = $this->expressao($inicio, $i);
            }
            if ($i < $ate && isset(self::PREFIXOS[$this->tokens[$i]->id])) {
                return 'int|float'; // (int) $a + 1
            }
            $inicio = $i + 1;
        }
        if ($so('%')) {
            return 'int';
        }
        foreach ($tipos as $tipo) {
            if (array_diff(Tipos::partes($tipo), ['int', 'float']) !== [] || $tipo === '') {
                return ''; // soma de listas, textos numéricos ou tipo desconhecido
            }
        }
        if (in_array('float', $tipos, true) && !array_filter($ops, fn (PhpToken $op) => $op->is('%'))) {
            return 'float';
        }

        return $so('+', '-', '*') && array_unique($tipos) === ['int'] ? 'int' : 'int|float';
    }

    /** Se só um dos lados é conhecido, o outro entra como "mixed". */
    private function alternativas(string $a, string $b): string
    {
        return $a === '' && $b === '' ? '' : Tipos::unir($a ?: 'mixed', $b ?: 'mixed');
    }

    /** Tipo do operando que termina no token $i, como "$a->b()[0]". */
    public function ate(int $i): string
    {
        if ($i < 0) {
            return '';
        }
        $t = $this->tokens[$i];
        $anterior = $this->tokens[$i - 1] ?? null;

        if ($t->is(']')) {
            $abre = $this->escopo->abertura[$i] ?? null;
            if ($abre === null) {
                return '';
            }

            return $this->terminaOperando($abre - 1)
                ? Tipos::elemento($this->ate($abre - 1))
                : $this->literalDeLista($abre + 1, $i);
        }
        if ($t->is(')')) {
            return $this->chamada($i);
        }
        if ($t->is(T_VARIABLE)) {
            if ($anterior?->is(T_DOUBLE_COLON)) {
                return $this->membro($this->classeAntesDe($i - 1), 'propriedade', substr($t->text, 1));
            }

            return $anterior?->is(self::SETAS)
                ? ''
                : $this->variavel($t->text, $i, $this->escopo->escopoEm($t->pos + 1));
        }
        if ($anterior?->is(self::SETAS)) {
            return $this->membro($this->ate($i - 2), 'propriedade', $t->text);
        }
        if ($anterior?->is(T_DOUBLE_COLON)) {
            return $t->is(T_CLASS)
                ? 'string'
                : $this->membro($this->classeAntesDe($i - 1), 'constante', $t->text);
        }
        if ($anterior?->is(T_NEW)) {
            return $this->nomeDeClasse($i);
        }

        return match (true) {
            $t->is(T_LNUMBER) => 'int',
            $t->is(T_DNUMBER) => 'float',
            $t->is(T_LINE) => 'int',
            $t->is([T_CONSTANT_ENCAPSED_STRING, '"', T_END_HEREDOC, T_FILE, T_DIR]) => 'string',
            $t->is(T_STRING) => match (strtolower($t->text)) {
                'true', 'false' => 'bool',
                'null' => 'null',
                default => '',
            },
            default => '',
        };
    }

    /** O que termina em ")": chamada, "new X(...)" ou uma expressão entre parênteses. */
    private function chamada(int $fecha): string
    {
        $abre = $this->escopo->abertura[$fecha] ?? null;
        if ($abre === null) {
            return '';
        }
        $n = $abre - 1;
        if ($n >= 0 && $this->tokens[$n]->is(T_ARRAY)) {
            return $this->literalDeLista($abre + 1, $fecha);
        }
        if ($n < 0 || !$this->terminaOperando($n)) {
            // "if (...)", "foreach (...)" e parecidos não são expressões.
            return $n >= 0 && $this->tokens[$n]->is([T_IF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH, T_MATCH, T_LIST, T_ISSET, T_EMPTY])
                ? ''
                : $this->expressao($abre + 1, $fecha);
        }

        $nome = $this->tokens[$n];
        $anterior = $this->tokens[$n - 1] ?? null;
        if ($anterior?->is(T_NEW)) {
            return $this->nomeDeClasse($n);
        }
        if ($nome->is([T_VARIABLE, ')', ']', '}'])) {
            return ''; // chama uma closure
        }
        if ($anterior?->is(self::SETAS)) {
            return $this->membro($this->ate($n - 2), 'metodo', $nome->text);
        }
        if ($anterior?->is(T_DOUBLE_COLON)) {
            return $this->membro($this->classeAntesDe($n - 1), 'metodo', $nome->text);
        }
        if (!$nome->is(self::NOMES)) {
            return '';
        }

        $funcao = $this->funcaoDoProjeto($nome);
        if ($funcao !== null) {
            return $funcao['tipo'];
        }

        $nativa = strtolower(ltrim($nome->text, '\\'));
        if ($nativa === 'array_map') {
            return Tipos::lista($this->retornoDaFuncao($abre + 1, min($this->fimDaExpressao($abre + 1), $fecha)));
        }
        $primeiro = fn () => $this->expressao($abre + 1, min($this->fimDaExpressao($abre + 1), $fecha));

        return match (true) {
            in_array($nativa, self::MESMA_LISTA, true) => $primeiro(),
            in_array($nativa, self::UM_ITEM, true) => Tipos::elemento($primeiro()),
            default => Tipos::resolver((string) $this->nativa($n)?->getReturnType(), fn (string $c) => "\\$c"),
        };
    }

    /** [new A, new B] => (A|B)[]. Um item desconhecido torna a lista desconhecida. */
    private function literalDeLista(int $de, int $fecha): string
    {
        $tipos = [];
        for ($i = $de; $i < $fecha; $i = $fim + 1) {
            $fim = min($this->fimDaExpressao($i), $fecha);
            for ($k = $i; $k < $fim && !$this->tokens[$k]->is(T_DOUBLE_ARROW); $k = $this->depois($k));
            $inicio = $k < $fim ? $k + 1 : $i;
            $tipo = $inicio < $fim && $this->tokens[$inicio]->is(T_ELLIPSIS)
                ? Tipos::elemento($this->expressao($inicio + 1, $fim))
                : $this->expressao($inicio, $fim);
            if ($tipo === '') {
                return 'array';
            }
            $tipos[] = $tipo;
        }

        return $tipos === [] ? 'array' : Tipos::lista(Tipos::unir(...$tipos));
    }

    // ------------------------------------------------------------- variáveis

    /** Tipo no token $limite, dentro do escopo $e. */
    private function variavel(string $nome, int $limite, int $e): string
    {
        $chave = "$nome $limite $e";
        if (!isset($this->calculadas[$chave])) {
            $this->calculadas[$chave] = 'mixed';
            $tipo = $this->escopo->escopos[$e]['tipo'] === 'classe' && $nome !== '$this' // nos hooks, "get" e "set"
                ? '' : $this->declarada($nome, $limite, $e);
            $this->calculadas[$chave] = $tipo ?: $this->atribuida($nome, $limite, $e);
        }

        return $this->calculadas[$chave];
    }

    /** Tipo declarado: vale em todo o escopo, como no TypeScript. */
    private function declarada(string $nome, int $limite, int $e): string
    {
        $ultimo = min($limite, count($this->tokens) - 1);
        $candidatos = $this->escopo->ocorrencias[$nome] ?? [];
        foreach ($this->escopo->docs as $i => $doc) {
            if (str_contains($doc, $nome)) {
                $candidatos[] = $i;
            }
        }
        $candidatos = array_unique($candidatos);
        rsort($candidatos);
        if ($nome === '$this') {
            return $this->aqui->classeEm($this->tokens[$ultimo]->pos) ?? '';
        }

        $escopo = $this->escopo->escopos[$e];
        foreach ($candidatos as $i) {
            if ($i > $ultimo) {
                continue;
            }
            if ($i < $escopo['inicio']) {
                break;
            }
            $t = $this->tokens[$i];
            $doc = $this->escopo->docs[$i] ?? null;
            if ($doc !== null && str_contains($doc, $nome) && $this->escopo->escopoEm($t->pos + 1) === $e) {
                $tipo = Tipos::doDoc($doc, 'var', $nome);
                if ($tipo !== '') {
                    return $this->aqui->resolver($tipo, $t->pos);
                }
            }
            if ($i >= $limite || !$this->ehVariavel($i, $nome, $e)) {
                continue;
            }
            $tipo = $this->escopo->tipoDeclarado($i);
            if ($tipo === '' || in_array(strtolower($tipo), ['array', 'iterable', 'mixed', 'object'], true)) {
                $doParam = $escopo['tipo'] === 'arquivo' ? '' : Tipos::doDoc(
                    $this->aqui->docDaFuncao($escopo['inicio']),
                    'param',
                    $nome,
                );
                $tipo = $doParam ?: $tipo;
            }
            if ($tipo !== '' && $this->escopo->ehVariadico($i)) {
                $tipo = Tipos::lista($tipo); // "Livro ...$x" chega como Livro[]
            }
            if ($tipo !== '') {
                return $this->aqui->resolver($tipo, $t->pos);
            }
        }

        return '';
    }

    /**
     * Sem declaração: une tudo que pode ter sido atribuído até $limite. Volta até uma
     * atribuição que com certeza aconteceu; as de dentro de um "if" só somam possibilidades.
     */
    private function atribuida(string $nome, int $limite, int $e): string
    {
        $escopo = $this->escopo->escopos[$e];
        $tipos = [];
        $certa = false;
        $candidatos = $this->escopo->ocorrencias[$nome] ?? [];
        foreach (array_reverse($candidatos) as $i) {
            if ($certa || $i < $escopo['inicio']) {
                break;
            }
            if ($i < $limite && $this->ehVariavel($i, $nome, $e) && ($efeito = $this->efeito($i, $limite, $e)) !== null) {
                $tipos[] = $efeito[0] ?: 'mixed';
                $certa = $efeito[1];
            }
        }
        if (!$certa && $escopo['tipo'] === 'fn') {
            $fora = $this->variavel($nome, $escopo['inicio'], $escopo['pai']);
            if ($fora !== '') {
                $tipos[] = $fora;
                $certa = true;
            }
        }
        if ($tipos === []) {
            return '';
        }
        if (!$certa) {
            $tipos[] = 'mixed';
        }

        // Em um laço, o que vem depois pode valer na próxima volta.
        $fim = $this->fimDoLaco($limite, $escopo['inicio']);
        foreach ($candidatos as $i) {
            if ($i >= $limite && $i < $fim && $this->ehVariavel($i, $nome, $e) && ($efeito = $this->efeito($i, $limite, $e)) !== null) {
                $tipos[] = $efeito[0] ?: 'mixed';
            }
        }

        $tipo = Tipos::unir(...$tipos);

        return $tipo === 'mixed' ? '' : $tipo;
    }

    private function ehVariavel(int $i, string $nome, int $e): bool
    {
        return $this->tokens[$i]->text === $nome
            && $this->tokens[$i]->is(T_VARIABLE)
            && !($i > 0 && $this->tokens[$i - 1]->is(T_DOUBLE_COLON))
            && $this->escopo->pertence($i, $e);
    }

    /**
     * O que a ocorrência $i faz com a variável.
     * @return array{string, bool}|null tipo e se com certeza aconteceu antes de $limite; null se só lê
     */
    private function efeito(int $i, int $limite, int $e): ?array
    {
        $naoSei = ['mixed', false];
        $anterior = $this->tokens[$i - 1] ?? null;
        $proximo = $this->tokens[$i + 1] ?? null;
        $use = $this->escopo->escopos[$e]['use'];
        $pos = $this->tokens[$i]->pos;

        if ($use !== null && $pos > $use[0] && $pos < $use[1]) {
            $tipo = $this->variavel($this->tokens[$i]->text, $i, $this->escopo->escopos[$e]['pai']);

            return [$anterior->is(T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG) ? $this->alternativas($tipo, '') : $tipo, true];
        }
        if ($this->escopo->ehParametro($i)) {
            return [$this->peloContexto($i, $e), true];
        }
        if ($anterior?->is([T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_GLOBAL, T_STATIC])) {
            return $naoSei;
        }

        if ($proximo?->is('=')) {
            $fim = $this->fimDaExpressao($i + 2);
            if ($i < $limite && $fim > $limite) {
                return null; // estamos dentro da própria atribuição
            }

            return [$this->expressao($i + 2, $fim), $this->domina($i, $limite)];
        }
        if ($proximo?->is(self::ATRIBUICOES)) {
            return $proximo->is(T_COALESCE_EQUAL)
                ? [$this->expressao($i + 2, $this->fimDaExpressao($i + 2)), false]
                : $naoSei;
        }
        if ($proximo?->is('[')) {
            for ($k = $i + 1; $this->escopo->eh($k, '['); $k = $this->escopo->par[$k] + 1);

            return $this->escopo->eh($k, '=') ? $naoSei : null; // $x[] = ...
        }

        $lista = $this->listaDoForeach($i);
        if ($lista !== null) {
            for ($f = $i; $f < $limite && !$this->escopo->eh($f, ')'); $f = $this->depois($f));
            $corpo = $this->escopo->eh($f + 1, '{') ? $this->escopo->par[$f + 1] : $this->fimDaExpressao($f + 1);

            return [$lista, $limite <= $corpo];
        }

        // Solta entre vírgulas: em "[$a, $b] = ...", ou como argumento por referência.
        if ($anterior?->is(['(', '[', ',', T_DOUBLE_ARROW]) && $proximo?->is([')', ']', ','])) {
            $posicao = 0;
            for ($k = $i - 1; $k >= 0 && !$this->tokens[$k]->is(['(', '[', '{', ';']); $k--) {
                $posicao += $this->tokens[$k]->is(',') ? 1 : 0;
                $k = $this->escopo->abertura[$k] ?? $k;
            }
            if ($this->escopo->eh($k, '[')) {
                while ($this->escopo->eh($k - 1, '[') || $this->escopo->eh($k - 1, ',')) {
                    for ($k--; $k > 0 && !$this->tokens[$k]->is(['[', '(', ';', '{']); $k = ($this->escopo->abertura[$k] ?? $k) - 1);
                    if (!$this->escopo->eh($k, '[')) {
                        return null;
                    }
                }
                $desmonta = $this->tokens[$k - 1]->is([T_AS, T_DOUBLE_ARROW]) || $this->escopo->eh($this->escopo->par[$k] + 1, '=');

                return $desmonta ? $naoSei : null;
            }
            if ($this->escopo->eh($k, '(') && ($this->tokens[$k - 1] ?? null)?->is(T_LIST)) {
                return $naoSei;
            }

            return $this->escopo->eh($k, '(') && $this->recebeReferencia($k, $posicao) ? $naoSei : null;
        }

        return null;
    }

    /**
     * Tipo de um parâmetro sem tipo, em uma função passada para array_filter() e parecidas.
     * Em "array_filter($clientes, $c => ...)", $c é um item de $clientes.
     */
    private function peloContexto(int $param, int $e): string
    {
        $funcao = $this->escopo->escopos[$e]['inicio'];
        if (($this->tokens[$funcao - 1] ?? null)?->is(T_STATIC)) {
            $funcao--;
        }
        $ordem = 0; // qual parâmetro da função é este
        for ($k = $param - 1; $k > $funcao && !$this->escopo->eh($k, '('); $k--) {
            $k = $this->escopo->abertura[$k] ?? $k;
            $ordem += $this->escopo->eh($k, ',') ? 1 : 0;
        }

        for ($abre = $funcao - 1; $abre > 0 && !$this->tokens[$abre]->is(['(', '[', '{', ';']); $abre--) {
            $abre = $this->escopo->abertura[$abre] ?? $abre;
        }
        if ($abre < 1 || !$this->escopo->eh($abre, '(') || $this->nativa($abre - 1) === null
            || $this->funcaoDoProjeto($this->tokens[$abre - 1]) !== null
        ) {
            return 'mixed';
        }

        $argumentos = $this->argumentos($abre);
        $posicao = array_search($funcao, array_column($argumentos, 0), true);
        $nome = strtolower(ltrim($this->tokens[$abre - 1]->text, '\\'));
        if ($nome === 'array_map') {
            $lista = $posicao === 0 ? $ordem + 1 : null;
        } elseif ($posicao !== 1 || !isset(self::COM_FUNCAO[$nome])) {
            return 'mixed';
        } elseif ($nome === 'array_filter' && count($argumentos) > 2) {
            return 'mixed'; // ARRAY_FILTER_USE_KEY e parecidos
        } elseif ($nome === 'array_reduce' && $ordem === 0) {
            return $this->alternativas(isset($argumentos[2]) ? $this->expressao(...$argumentos[2]) : 'null', '');
        } else {
            $lista = in_array($ordem, self::COM_FUNCAO[$nome], true) ? 0 : null;
        }

        return $lista === null || !isset($argumentos[$lista])
            ? 'mixed'
            : (Tipos::elemento($this->expressao(...$argumentos[$lista])) ?: 'mixed');
    }

    /** @return list<array{int, int}> começo e fim de cada argumento */
    private function argumentos(int $abre): array
    {
        $fecha = min($this->escopo->par[$abre], count($this->tokens));
        $argumentos = [];
        for ($i = $abre + 1; $i < $fecha; $i = $fim + 1) {
            $fim = min($this->fimDaExpressao($i), $fecha);
            $argumentos[] = [$i, $fim];
        }

        return $argumentos;
    }

    /** O que devolve a função escrita a partir do token $i; '' se não for uma. */
    private function retornoDaFuncao(int $i, int $fim): string
    {
        if ($i < $fim && $this->tokens[$i]->is(T_STATIC)) {
            $i++;
        }
        if ($i >= $fim || !$this->tokens[$i]->is([T_FN, T_FUNCTION])) {
            return '';
        }
        $declarado = $this->aqui->retornoDe($i);
        if ($declarado !== '' || $this->tokens[$i]->is(T_FUNCTION)) {
            return $declarado;
        }
        for ($k = $i; $k < $fim && !$this->tokens[$k]->is(T_DOUBLE_ARROW); $k = $this->depois($k));

        return $this->expressao($k + 1, $fim);
    }

    /** A atribuição em $i com certeza já aconteceu quando se chega a $limite? */
    private function domina(int $i, int $limite): bool
    {
        $abre = $this->escopo->bloco[$i];
        if ($abre >= 0) {
            $cabeca = $this->escopo->abertura[$abre - 1] ?? 0;
            if ($this->escopo->par[$abre] <= $limite || ($cabeca > 0 && $this->tokens[$cabeca - 1]->is(T_SWITCH))) {
                return false;
            }
        }
        for ($k = $i; $k < $limite && isset($this->tokens[$k]); $k++) {
            if ($this->tokens[$k]->is([T_ENDIF, T_ENDFOR, T_ENDFOREACH, T_ENDWHILE, T_ENDSWITCH, T_ELSE, T_ELSEIF])
                && $this->escopo->bloco[$k] === $abre && !$this->escopo->eh($k - 1, '}')
            ) {
                return false;
            }
        }

        $anterior = $this->tokens[$i - 1] ?? null;
        if ($anterior === null || $anterior->is([';', '{', '}', T_CLOSE_TAG, T_INLINE_HTML])) {
            return true;
        }
        if ($anterior->is('=')) {
            return $this->domina($i - 2, $limite); // $a = $b = 1
        }

        return $anterior->is('(') && $i > 1 && $this->tokens[$i - 2]->is([T_IF, T_WHILE, T_FOR, T_SWITCH]);
    }

    /** Último token do laço mais externo em volta de $i, sem sair da função; ou $i. */
    private function fimDoLaco(int $i, int $inicio): int
    {
        $fim = $i;
        $abre = $this->escopo->bloco[$i] ?? -1;
        while ($abre > $inicio) {
            $cabeca = $this->escopo->abertura[$abre - 1] ?? null;
            $palavra = $this->tokens[$cabeca === null ? $abre - 1 : max(0, $cabeca - 1)];
            if ($palavra->is([T_FOR, T_FOREACH, T_WHILE, T_DO])) {
                $fim = min($this->escopo->par[$abre], count($this->tokens));
            }
            $abre = $this->escopo->bloco[$abre];
        }

        return $fim;
    }

    private function recebeReferencia(int $abre, int $posicao): bool
    {
        if (!$this->terminaOperando($abre - 1)) {
            return false; // "if ($x)", "($x)"
        }
        $parametros = $this->parametrosDe($abre);
        if ($parametros === null) {
            $nativa = $this->nativa($abre - 1);
            if ($nativa === null) {
                return true; // função desconhecida: pode mudar a variável
            }
            $parametros = array_map(
                fn (ReflectionParameter $p) => ['ref' => $p->isPassedByReference(), 'variadico' => $p->isVariadic()],
                $nativa->getParameters(),
            );
        }
        $ultimo = end($parametros);

        return $parametros[$posicao]['ref'] ?? ($ultimo !== false && $ultimo['variadico'] && $ultimo['ref']);
    }

    /** A função do próprio PHP chamada no token $i, se for uma. */
    private function nativa(int $i): ?ReflectionFunction
    {
        $anterior = $this->tokens[$i - 1] ?? null;
        $nome = ltrim($this->tokens[$i]->text, '\\');
        if ($anterior?->is([T_NEW, T_DOUBLE_COLON, ...self::SETAS]) || !$this->tokens[$i]->is(self::NOMES)
            || !function_exists($nome)
        ) {
            return null;
        }
        $funcao = new ReflectionFunction($nome);

        return $funcao->isInternal() ? $funcao : null;
    }

    /**
     * Parâmetros do que é chamado no "(" do token $abre; null se não dá para saber.
     * @return list<array>|null
     */
    public function parametrosDe(int $abre): ?array
    {
        $n = $abre - 1;
        if (!$this->terminaOperando($n)) {
            return null;
        }
        $nome = $this->tokens[$n];
        $anterior = $this->tokens[$n - 1] ?? null;

        if ($anterior?->is(T_NEW)) {
            [$tipo, $metodo] = [$this->nomeDeClasse($n), '__construct'];
        } elseif ($anterior?->is(self::SETAS)) {
            [$tipo, $metodo] = [$this->ate($n - 2), strtolower($nome->text)];
        } elseif ($anterior?->is(T_DOUBLE_COLON)) {
            [$tipo, $metodo] = [$this->classeAntesDe($n - 1), strtolower($nome->text)];
        } elseif ($nome->is(self::NOMES) && !$anterior?->is([T_FUNCTION, T_FN])) {
            $funcao = $this->funcaoDoProjeto($nome);

            return $funcao === null ? null : array_map(
                fn (array $p) => $p + ['externo' => $funcao['externa']],
                $funcao['parametros'],
            );
        } else {
            return null;
        }

        $classes = Tipos::classes($tipo);
        if (count($classes) !== 1 || in_array('mixed', Tipos::partes($tipo), true)) {
            return null;
        }
        $m = $this->membros($classes[0])["metodo $metodo"] ?? null;

        if ($m === null) {
            return null;
        }
        $externo = $this->projeto->classe($m['dona'], $this->aqui)['externa'] ?? false;

        return array_map(
            fn (array $p) => ['tipo' => Tipos::comStatic($p['tipo'], $classes[0]), 'externo' => $externo] + $p,
            $m['parametros'],
        );
    }

    private function funcaoDoProjeto(PhpToken $nome): ?array
    {
        return $this->projeto->funcao($this->aqui->nomeCompleto($nome->text, $nome->pos))
            ?? $this->projeto->funcao('\\' . ltrim($nome->text, '\\'));
    }

    /** Se $i é o valor de um foreach, o tipo de cada item; '' se é a chave; null se não é foreach. */
    private function listaDoForeach(int $i): ?string
    {
        $k = $i - 1;
        while ($k > 0 && !$this->tokens[$k]->is([T_AS, '(', '[', ',', ';', '{', '}'])) {
            $k--;
        }
        if ($k <= 0 || !$this->tokens[$k]->is(T_AS)) {
            return null;
        }
        if (isset($this->tokens[$i + 1]) && $this->tokens[$i + 1]->is(T_DOUBLE_ARROW)) {
            return '';
        }
        for ($f = $k; $f >= 0; $f--) {
            if ($this->tokens[$f]->is(T_FOREACH)) {
                return Tipos::elemento($this->expressao($f + 2, $k));
            }
        }

        return null;
    }

    // --------------------------------------------------------------- membros

    public function membros(string $classe): array
    {
        return $this->membros[$classe] ??= $this->projeto->membros($classe, $this->aqui);
    }

    private function membro(string $tipo, string $especie, string $nome): string
    {
        $chave = $especie . ' ' . ($especie === 'metodo' ? strtolower($nome) : $nome);
        $tipos = in_array('mixed', Tipos::partes($tipo), true) ? ['mixed'] : [];
        foreach (Tipos::classes($tipo) as $classe) {
            $m = $this->membros($classe)[$chave] ?? null;
            $tipos[] = Tipos::comStatic($m['tipo'] ?? '', $classe) ?: 'mixed';
        }
        $unido = $tipos === [] ? '' : Tipos::unir(...$tipos);

        return $unido === 'mixed' ? '' : $unido;
    }

    /** Classe à esquerda do "::" que está no token $i. */
    public function classeAntesDe(int $i): string
    {
        return $i > 0 && $this->tokens[$i - 1]->is(self::NOMES) && !($this->tokens[$i - 2] ?? null)?->is([...self::SETAS, T_DOUBLE_COLON])
            ? $this->nomeDeClasse($i - 1)
            : $this->ate($i - 1);
    }

    private function nomeDeClasse(int $i): string
    {
        $t = $this->tokens[$i];
        if ($t->is(T_STATIC)) {
            return $this->aqui->classeEm($t->pos) ?? '';
        }

        return $t->is(self::NOMES) ? $this->aqui->nomeCompleto($t->text, $t->pos) : '';
    }

    // ---------------------------------------------------------------- tokens

    private function terminaOperando(int $i): bool
    {
        return $i >= 0 && ($this->tokens[$i]->is([T_VARIABLE, ')', ']', ...self::NOMES])
            || ($i > 0 && $this->tokens[$i - 1]->is([...self::SETAS, T_DOUBLE_COLON])));
    }

    private function fimDaExpressao(int $i): int
    {
        while (isset($this->tokens[$i]) && !$this->tokens[$i]->is(self::FIM)) {
            $i = $this->depois($i);
        }

        return $i;
    }

    private function depois(int $i): int
    {
        return ($this->escopo->par[$i] ?? $i) + 1;
    }
}
