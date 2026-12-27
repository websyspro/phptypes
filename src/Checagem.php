<?php

declare(strict_types=1);

/**
 * Confere se os valores combinam com os tipos declarados.
 *
 * Só acusa quando tem certeza: tipo desconhecido, classe fora do projeto ou união em
 * que alguma alternativa serve passam em silêncio.
 */
final class Checagem
{
    private const PRIMITIVOS = [
        'int', 'float', 'string', 'bool', 'array', 'object', 'iterable', 'callable', 'null', 'void', 'true', 'false',
    ];

    private readonly Inferencia $inferencia;
    /** @var PhpToken[] */
    private readonly array $tokens;
    /** @var array<int, array{de: int, ate: int, mensagem: string}> */
    private array $erros = [];
    /** @var array<string, array> */
    private array $ancestrais = [];
    /** O arquivo tem declare(strict_types=1)? */
    private readonly bool $estrito;
    /** Aceita as conversões que o PHP faz sozinho, como int em string. */
    private bool $tolerante = false;

    public function __construct(
        private readonly Escopo $escopo,
        private readonly Declaracoes $aqui,
        private readonly Projeto $projeto,
    ) {
        $this->inferencia = new Inferencia($escopo, $aqui, $projeto);
        $this->tokens = $escopo->tokens;
        $inicio = implode('', array_map(fn (PhpToken $t) => $t->text, array_slice($this->tokens, 0, 7)));
        $this->estrito = stripos($inicio, 'declare(strict_types=1)') === 0;
    }

    /** @return list<array{de: int, ate: int, mensagem: string}> posições em bytes */
    public function erros(): array
    {
        foreach ($this->tokens as $i => $t) {
            if ($t->is('=')) {
                $this->atribuicao($i);
            } elseif ($t->is('(')) {
                $this->chamada($i);
            } elseif ($t->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])) {
                $this->acesso($i);
            } elseif ($t->is(T_RETURN)) {
                $this->retorno($i);
            }
        }
        ksort($this->erros);

        return array_values($this->erros);
    }

    // ------------------------------------------------------- o que é conferido

    private function atribuicao(int $igual): void
    {
        $valor = $igual + 1;
        $fim = $this->fim($valor);

        // "$x: Tipo =": volta por cima do tipo até a variável.
        for ($v = $igual - 1; $v > 0 && !$this->tokens[$v]->is([T_VARIABLE, ';', '{', '}', T_CONST]); $v--);
        if ($this->tokens[$v]->is(T_VARIABLE) && $this->escopo->eh($v + 1, ':')
            && $this->escopo->tipoDeclarado($v) !== ''
        ) {
            $this->declaracao($v, $valor, $fim);

            return;
        }

        $alvo = $igual - 1;
        $t = $this->tokens[$alvo];
        if ($t->is(T_VARIABLE)) {
            $escopo = $this->escopo->escopos[$this->escopo->escopoEm($t->pos + 1)];
            if ($escopo['tipo'] === 'classe' || $this->escopo->ehParametro($alvo)) {
                $this->declaracao($alvo, $valor, $fim);
            } elseif (($this->tokens[$alvo - 1] ?? null)?->is(T_DOUBLE_COLON)) {
                $this->conferir($this->inferencia->ate($alvo), $valor, $fim, $t->text);
            } else {
                $this->conferir($this->tipoFixo($alvo), $valor, $fim, $t->text);
            }
        } elseif ($t->is(']') && isset($this->escopo->abertura[$alvo])) {
            // $lista[] = valor
            $antes = $this->escopo->abertura[$alvo] - 1;
            $lista = $this->tokens[$antes] ?? null;
            if ($lista?->is(T_VARIABLE) && !($this->tokens[$antes - 1] ?? null)?->is(T_DOUBLE_COLON)) {
                $tipo = $this->tipoFixo($antes);
            } elseif ($lista !== null && $this->ehPropriedade($antes)) {
                $tipo = $this->inferencia->ate($antes);
            } else {
                return;
            }
            $this->conferir(Tipos::elemento($tipo), $valor, $fim, "item de $lista->text");
        } elseif ($this->ehPropriedade($alvo)) {
            $this->conferir($this->inferencia->ate($alvo), $valor, $fim, "propriedade $t->text");
        }
    }

    /** Variável, propriedade ou parâmetro que declara o tipo e já recebe um valor. */
    private function declaracao(int $var, int $valor, int $fim): void
    {
        $t = $this->tokens[$var];
        $tipo = $this->escopo->tipoDeclarado($var);
        $escopo = $this->escopo->escopos[$this->escopo->escopoEm($t->pos + 1)];
        if ($escopo['tipo'] === 'classe') {
            $classe = $this->aqui->classeEm($t->pos);
            foreach ($classe === null ? [] : $this->aqui->classes[$classe]['membros'] as $m) {
                if ($m['especie'] === 'propriedade' && '$' . $m['nome'] === $t->text) {
                    $this->conferir($m['tipo'], $valor, $fim, $t->text);
                }
            }

            return;
        }
        if ($this->escopo->ehParametro($var) && strtolower($this->tokens[$valor]->text ?? '') === 'null') {
            return; // "Tipo $x = null" aceita null
        }
        $this->conferir($this->aqui->resolver($tipo, $t->pos), $valor, $fim, $t->text);
    }

    private function chamada(int $abre): void
    {
        $parametros = $this->inferencia->parametrosDe($abre);
        if ($parametros === null || $parametros === []) {
            return;
        }

        $fecha = min($this->escopo->par[$abre], count($this->tokens));
        for ($i = $abre + 1, $n = 0; $i < $fecha; $i = $fim + 1, $n++) {
            $fim = min($this->fim($i), $fecha);
            if ($this->tokens[$i]->is(T_ELLIPSIS)) {
                return; // f(...$lista) e f(...)
            }
            $ultimo = $parametros[count($parametros) - 1];
            $p = $parametros[$n] ?? ($ultimo['variadico'] ? $ultimo : null);
            $valor = $i;
            if ($this->escopo->eh($i + 1, ':')) { // f(nome: valor)
                $porNome = array_column($parametros, null, 'nome');
                $p = $porNome['$' . $this->tokens[$i]->text] ?? null;
                $valor = $i + 2;
            }
            if ($p !== null && !$p['ref']) {
                // Em código de fora, o PHPDoc costuma ser impreciso: vale só o que o PHP exige.
                $this->tolerante = $p['externo'] && !$this->estrito;
                $this->conferir($p['externo'] ? $p['nativo'] : $p['tipo'], $valor, $fim, "parâmetro $p[nome]");
                $this->tolerante = false;
            }
        }
    }

    private function retorno(int $i): void
    {
        $e = $this->escopo->escopoEm($this->tokens[$i]->pos);
        $escopo = $this->escopo->escopos[$e];
        if ($escopo['tipo'] !== 'funcao') {
            return;
        }
        $tipo = $this->aqui->retornoDe($escopo['inicio']);
        if ($tipo === '' || $tipo === 'void' || $tipo === 'never') {
            return;
        }
        foreach ($this->tokens as $t) {
            if ($t->is([T_YIELD, T_YIELD_FROM]) && $this->escopo->escopoEm($t->pos) === $e) {
                return; // o return de um gerador não é o valor da função
            }
        }
        $classe = $this->aqui->classeEm($this->tokens[$i]->pos) ?? 'static';
        $tipo = preg_replace_callback('/(?<![\\\\\w])static(?![\\\\\w])/', fn () => $classe, $tipo);
        $this->conferir($tipo, $i + 1, $this->fim($i + 1), 'retorno');
    }

    /** "$x->nome", "$x->metodo()", "X::CONSTANTE"...: o membro existe? */
    private function acesso(int $i): void
    {
        $membro = $this->tokens[$i + 1] ?? null;
        $chama = $this->escopo->eh($i + 2, '(');
        $porClasse = $this->tokens[$i]->is(T_DOUBLE_COLON);
        if ($membro === null || str_starts_with($membro->text, '__')
            || !($membro->is(T_STRING) || ($porClasse && $membro->is(T_VARIABLE) && !$chama))
            || $this->ehOpcional($i)
        ) {
            return;
        }

        $tipo = $porClasse ? $this->inferencia->classeAntesDe($i) : $this->inferencia->ate($i - 1);
        $partes = array_diff(Tipos::partes($tipo), ['null']);
        $classes = Tipos::classes($tipo);
        if ($classes === [] || count($classes) !== count($partes)) {
            return;
        }

        $especie = $chama ? 'metodo' : ($porClasse && !$membro->is(T_VARIABLE) ? 'constante' : 'propriedade');
        $nome = ltrim($membro->text, '$');
        foreach ($classes as $classe) {
            if ($this->podeTer($classe, $especie, $nome)) {
                return;
            }
        }
        if ($this->foiVerificada($this->inicioDoOperando($i - 1), $i)) {
            return;
        }

        $parecido = $this->parecido($classes, $especie, $nome);
        $this->erros[$membro->pos] = [
            'de' => $membro->pos,
            'ate' => $membro->pos + strlen($membro->text),
            'mensagem' => "'$membro->text' não existe em " . Tipos::curto(implode('|', $classes))
                . ($parecido === null ? '' : ". Seria '$parecido'?"),
        ];
    }

    /** Dentro de isset() e empty(), ou antes de "??", o membro pode faltar. */
    private function ehOpcional(int $i): bool
    {
        if (($this->tokens[$i + 2] ?? null)?->is([T_COALESCE, T_COALESCE_EQUAL])) {
            return true;
        }
        for ($k = $i; $k > 0 && !$this->tokens[$k]->is([';', '{', '}']); $k--) {
            if ($this->escopo->eh($k, '(') && $this->tokens[$k - 1]->is([T_ISSET, T_EMPTY])
                && $this->escopo->par[$k] > $i
            ) {
                return true;
            }
        }

        return false;
    }

    private function podeTer(string $classe, string $especie, string $nome): bool
    {
        $membros = $this->inferencia->membros($classe);
        $ancestrais = $this->ancestrais($classe);
        if (!$ancestrais['completo'] || isset($membros[$especie . ' ' . ($especie === 'metodo' ? strtolower($nome) : $nome)])) {
            return true;
        }
        $magicos = ['metodo' => ['__call', '__callstatic'], 'propriedade' => ['__get', '__set'], 'constante' => []];
        foreach ($magicos[$especie] as $magico) {
            if (isset($membros["metodo $magico"])) {
                return true;
            }
        }
        foreach (array_keys($ancestrais['nomes']) as $acima) {
            $doProjeto = $this->projeto->classe($acima, $this->aqui);
            if ($doProjeto === null) {
                continue; // classe anônima, já vista em $membros
            }
            if ($doProjeto['dinamica'] && ($especie === 'propriedade' || !$doProjeto['nativa'])) {
                return true;
            }
            foreach ($doProjeto['traits'] as $trait) {
                if ($this->projeto->classe($trait, $this->aqui) === null) {
                    return true; // trait que não conhecemos
                }
            }
        }

        return false;
    }

    /** O membro de nome mais próximo, se for provável erro de digitação. */
    private function parecido(array $classes, string $especie, string $nome): ?string
    {
        $melhor = null;
        $menor = max(1, intdiv(strlen($nome) + 1, 3)) + 1;
        foreach ($classes as $classe) {
            foreach ($this->inferencia->membros($classe) as $chave => $m) {
                $distancia = levenshtein(strtolower($nome), strtolower($m['nome']));
                if (str_starts_with($chave, "$especie ") && $distancia < $menor) {
                    $menor = $distancia;
                    $melhor = $m['nome'];
                }
            }
        }

        return $melhor;
    }

    private function inicioDoOperando(int $i): int
    {
        while ($i > 0) {
            $i = $this->escopo->abertura[$i] ?? $i;
            if ($i > 0 && $this->tokens[$i - 1]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])) {
                $i -= 2;
            } elseif ($i > 0 && $this->tokens[$i]->is(['(', '[']) && $this->tokens[$i - 1]->is([T_VARIABLE, T_STRING, ')', ']'])) {
                $i--;
            } else {
                break;
            }
        }

        return max(0, $i);
    }

    // ---------------------------------------------------------- compatibilidade

    /** Confere a expressão dos tokens $de até $ate; em listas literais, item por item. */
    private function conferir(string $alvo, int $de, int $ate, string $onde): void
    {
        $ate = min($ate, count($this->tokens));
        if ($alvo === '' || $de >= $ate) {
            return;
        }

        $item = Tipos::elemento($alvo);
        if ($item !== '' && $this->escopo->eh($de, '[') && $this->escopo->par[$de] === $ate - 1
            && array_intersect(Tipos::partes($alvo), ['array', 'iterable', 'mixed', 'callable']) === []
        ) {
            for ($i = $de + 1; $i < $ate - 1; $i = $fim + 1) {
                $fim = min($this->fim($i), $ate - 1);
                for ($k = $i; $k < $fim && !$this->tokens[$k]->is(T_DOUBLE_ARROW); $k = ($this->escopo->par[$k] ?? $k) + 1);
                $inicio = $k < $fim ? $k + 1 : $i;
                if ($this->tokens[$inicio]->is(T_ELLIPSIS)) {
                    $this->conferir($alvo, $inicio + 1, $fim, $onde);
                } else {
                    $prefixo = str_starts_with($onde, 'item de ') ? '' : 'item de ';
                    $this->conferir($item, $inicio, $fim, $prefixo . $onde);
                }
            }

            return;
        }

        $valor = $this->inferencia->expressao($de, $ate);
        if ($this->aceita($alvo, $valor) || $this->foiVerificada($de, $ate)) {
            return;
        }
        [$a, $v] = [Tipos::curto($alvo), Tipos::curto($valor)];
        if ($a === $v) {
            [$a, $v] = [$alvo, $valor];
        }
        $ultimo = $this->tokens[$ate - 1];
        $this->erros[$this->tokens[$de]->pos] = [
            'de' => $this->tokens[$de]->pos,
            'ate' => $ultimo->pos + strlen($ultimo->text),
            'mensagem' => "$onde: esperado $a, recebido $v",
        ];
    }

    /** Falso só quando nenhuma alternativa de $valor cabe em nenhuma de $alvo. */
    private function aceita(string $alvo, string $valor): bool
    {
        $alvos = Tipos::partes($alvo);
        $valores = Tipos::partes($valor);
        if ($alvos === [] || $valores === []) {
            return true;
        }
        foreach ($valores as $v) {
            foreach ($alvos as $a) {
                if ($this->cabe($a, $v)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function cabe(string $alvo, string $valor): bool
    {
        if ($alvo === $valor || !$this->conhecido($alvo) || !$this->conhecido($valor)) {
            return true;
        }
        $listaA = str_ends_with($alvo, '[]');
        $listaV = str_ends_with($valor, '[]');
        if ($listaA && $listaV) {
            return $this->aceita(Tipos::elemento($alvo), Tipos::elemento($valor));
        }
        if ($listaA || $listaV) {
            return in_array($listaA ? $valor : $alvo, ['array', 'iterable', 'callable'], true);
        }

        $classeA = $alvo[0] === '\\';
        $classeV = $valor[0] === '\\';
        if ($classeA && $classeV) {
            // Também aceita o caminho inverso: um "instanceof" pode ter confirmado a filha.
            $a = strtolower($alvo);
            $v = strtolower($valor);

            return isset($this->ancestrais($valor)['nomes'][$a])
                || isset($this->ancestrais($alvo)['nomes'][$v]);
        }
        if ($classeV) {
            return in_array($alvo, ['object', 'iterable', 'callable'], true)
                || ($alvo === 'string' && $this->viraTexto($valor));
        }
        if ($classeA) {
            return $valor === 'object' || $valor === 'iterable' || $valor === 'callable';
        }

        $escalares = ['int', 'float', 'string', 'bool', 'true', 'false'];
        if ($this->tolerante && in_array($alvo, $escalares, true) && in_array($valor, $escalares, true)) {
            return true;
        }

        return match ($alvo) {
            'float' => $valor === 'int',
            'bool' => $valor === 'true' || $valor === 'false',
            'true', 'false' => $valor === 'bool',
            'iterable' => $valor === 'array',
            'callable' => in_array($valor, ['string', 'array', 'object'], true),
            'array' => $valor === 'iterable' || $valor === 'callable',
            'string', 'object' => $valor === 'callable',
            'null' => $valor === 'void',
            'void' => $valor === 'null',
            default => false,
        };
    }

    private function conhecido(string $tipo): bool
    {
        while (str_ends_with($tipo, '[]')) {
            $tipo = substr($tipo, 0, -2);
        }
        if (str_starts_with($tipo, '(')) {
            return true; // cada parte é vista ao comparar os itens
        }

        return in_array($tipo, self::PRIMITIVOS, true)
            || (str_starts_with($tipo, '\\') && $this->ancestrais($tipo)['completo']);
    }

    private function ancestrais(string $classe): array
    {
        return $this->ancestrais[$classe] ??= $this->projeto->ancestrais($classe, $this->aqui);
    }

    private function viraTexto(string $classe): bool
    {
        return isset($this->inferencia->membros($classe)['metodo __tostring'])
            || isset($this->ancestrais($classe)['nomes']['\stringable']);
    }

    /** O código testou antes o tipo desta expressão, com instanceof ou is_...()? */
    private function foiVerificada(int $de, int $ate): bool
    {
        $nomes = [];
        for ($i = $de; $i < $ate; $i++) {
            if ($this->tokens[$i]->is(T_VARIABLE) || $this->ehPropriedade($i)) {
                $nomes[$this->tokens[$i]->text] = true;
            }
        }
        for ($i = 1; $i < $de && $nomes !== []; $i++) {
            if (isset($nomes[$this->tokens[$i]->text])
                && (($this->tokens[$i + 1]->is(T_INSTANCEOF)) || $this->dentroDeTeste($i))
            ) {
                return true;
            }
        }

        return false;
    }

    private function dentroDeTeste(int $i): bool
    {
        if ($this->escopo->eh($i + 1, ',') && $this->escopo->eh($i - 1, '(')) {
            return $i > 1 && preg_match('/^\\\\?(method_exists|property_exists|is_a|is_subclass_of)$/i', $this->tokens[$i - 2]->text) === 1;
        }
        if (!$this->escopo->eh($i + 1, ')')) {
            return false;
        }
        $abre = $this->escopo->abertura[$i + 1] ?? 0;

        return $abre > 0 && preg_match('/^\\\\?(is_\w+|get_class|get_debug_type|gettype)$/i', $this->tokens[$abre - 1]->text) === 1;
    }

    // ----------------------------------------------------------------- tokens

    /** Tipo de "$x" declarado com "$x: Tipo" no mesmo escopo. Parâmetros "Tipo $x" podem ser reaproveitados. */
    private function tipoFixo(int $var): string
    {
        $nome = $this->tokens[$var]->text;
        $e = $this->escopo->escopoEm($this->tokens[$var]->pos + 1);
        foreach (array_reverse($this->escopo->ocorrencias[$nome] ?? []) as $i) {
            if ($i < $var && $this->escopo->eh($i + 1, ':')
                && $this->escopo->pertence($i, $e)
                && ($tipo = $this->escopo->tipoDeclarado($i)) !== ''
            ) {
                return $this->aqui->resolver($tipo, $this->tokens[$i]->pos);
            }
        }

        return '';
    }

    private function ehPropriedade(int $i): bool
    {
        return $i > 0 && $this->tokens[$i]->is([T_STRING, T_VARIABLE])
            && $this->tokens[$i - 1]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])
            && !$this->escopo->eh($i + 1, '(');
    }

    private function fim(int $i): int
    {
        while (isset($this->tokens[$i]) && !$this->tokens[$i]->is([';', ',', ')', ']', '}', T_CLOSE_TAG])) {
            $i = ($this->escopo->par[$i] ?? $i) + 1;
        }

        return $i;
    }
}
