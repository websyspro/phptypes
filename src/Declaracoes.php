<?php

declare(strict_types=1);

/**
 * Lê as classes e funções declaradas em um arquivo, com os tipos já resolvidos.
 *
 * Classe: nome, de/ate (bytes do corpo), pai, interfaces, traits, membros.
 * Membro: nome, especie (propriedade|metodo|constante|caso), tipo, estatico, visibilidade, parametros.
 * Parâmetro: nome, tipo (com o PHPDoc), nativo (sem ele), ref (recebe por referência), variadico e, se tiver, padrao.
 */
final class Declaracoes
{
    private const MAIOR_VALOR = 40;
    private const VISIBILIDADE = [T_PUBLIC => 'public', T_PROTECTED => 'protected', T_PRIVATE => 'private'];

    /** @var array<string, array> nome completo => classe */
    public array $classes = [];
    /** @var array<string, array{tipo: string, parametros: list<array>}> nome completo => função */
    public array $funcoes = [];
    /** @var list<array{pos: int, ns: string, usos: array<string, string>}> */
    private array $contextos = [['pos' => -1, 'ns' => '', 'usos' => []]];
    /** @var PhpToken[] */
    private array $tokens;

    public function __construct(private readonly Escopo $escopo)
    {
        $this->tokens = $escopo->tokens;
        $this->lerContextos();

        // Os nomes das classes primeiro: "self" pode aparecer em qualquer uma.
        foreach ($escopo->escopos as $s) {
            if ($s['tipo'] === 'classe') {
                $classe = $this->lerCabecalho($s);
                $this->classes[$classe['nome']] = $classe;
            }
        }
        foreach ($this->classes as $nome => $classe) {
            $this->classes[$nome]['membros'] = $this->lerMembros($classe);
        }
        foreach ($escopo->escopos as $s) {
            if ($s['tipo'] === 'funcao' && $escopo->escopos[$s['pai']]['tipo'] !== 'classe') {
                $this->lerFuncao($s['inicio']);
            }
        }
    }

    /** Nome completo da classe em volta da posição, ou null. */
    public function classeEm(int $posicao): ?string
    {
        $achada = null;
        foreach ($this->classes as $nome => $c) {
            if ($posicao > $c['de'] && $posicao <= $c['ate']
                && ($achada === null || $c['de'] > $this->classes[$achada]['de'])
            ) {
                $achada = $nome;
            }
        }

        return $achada;
    }

    public function resolver(string $tipo, int $posicao): string
    {
        return Tipos::resolver($tipo, fn (string $nome) => $this->nomeCompleto($nome, $posicao));
    }

    public function nomeCompleto(string $nome, int $posicao): string
    {
        switch (strtolower($nome)) {
            case 'self':
                return $this->classeEm($posicao) ?? '';
            case 'parent':
                $classe = $this->classeEm($posicao);

                return $classe === null ? '' : ($this->classes[$classe]['pais'][0] ?? '');
        }
        if ($nome[0] === '\\') {
            return $nome;
        }

        $contexto = $this->contextoEm($posicao);
        [$primeiro, $resto] = explode('\\', $nome, 2) + [1 => null];
        if (strtolower($primeiro) === 'namespace' && $resto !== null) {
            return $contexto['ns'] . '\\' . $resto;
        }
        $uso = $contexto['usos'][strtolower($primeiro)] ?? null;
        if ($uso !== null) {
            return $uso . ($resto === null ? '' : "\\$resto");
        }

        return $contexto['ns'] . '\\' . $nome;
    }

    /** Primeiro token da declaração, contando modificadores e atributos: é onde fica o PHPDoc. */
    public function docDaFuncao(int $inicio): ?string
    {
        $i = $inicio;
        while ($i > 0) {
            if ($this->tokens[$i - 1]->is([
                T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_FINAL, T_ABSTRACT, T_READONLY,
            ])) { // o mesmo vale para "final class"
                $i--;
            } elseif ($this->escopo->eh($i - 1, ']') && isset($this->escopo->abertura[$i - 1])
                && $this->tokens[$this->escopo->abertura[$i - 1]]->is(T_ATTRIBUTE)
            ) {
                $i = $this->escopo->abertura[$i - 1];
            } else {
                break;
            }
        }

        return $this->escopo->docs[$i] ?? null;
    }

    // -------------------------------------------------------- namespace e use

    /** Como "\App", ou '' fora de um namespace. */
    public function namespaceEm(int $posicao): string
    {
        return $this->contextoEm($posicao)['ns'];
    }

    /** @return array<string, string> nome curto em minúsculas => nome completo */
    public function usosEm(int $posicao): array
    {
        return $this->contextoEm($posicao)['usos'];
    }

    private function contextoEm(int $posicao): array
    {
        for ($i = count($this->contextos) - 1; $i > 0 && $this->contextos[$i]['pos'] > $posicao; $i--);

        return $this->contextos[$i];
    }

    private function lerContextos(): void
    {
        foreach ($this->tokens as $i => $t) {
            $proximo = $this->tokens[$i + 1] ?? null;
            if ($t->is(T_NAMESPACE) && $proximo?->is([T_STRING, T_NAME_QUALIFIED, '{'])) {
                $ns = $proximo->is('{') ? '' : '\\' . $proximo->text;
                $this->contextos[] = ['pos' => $t->pos, 'ns' => $ns, 'usos' => []];
            } elseif ($t->is(T_USE) && $proximo?->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
                && $this->escopo->escopoEm($t->pos) === 0
            ) {
                $this->lerUse($i + 1);
            }
        }
    }

    /** use A\B, C as D, E\{F, G as H}; */
    private function lerUse(int $i): void
    {
        $usos = &$this->contextos[count($this->contextos) - 1]['usos'];
        $prefixo = '';
        $nome = null;
        $apelido = null;
        $guardar = function () use (&$usos, &$prefixo, &$nome, &$apelido): void {
            if ($nome !== null) {
                $completo = '\\' . ltrim($prefixo . $nome, '\\');
                $apelido ??= substr($completo, strrpos($completo, '\\') + 1);
                $usos[strtolower($apelido)] = $completo;
            }
            $nome = $apelido = null;
        };

        for (; isset($this->tokens[$i]) && !$this->escopo->eh($i, ';'); $i++) {
            $t = $this->tokens[$i];
            if ($t->is(T_AS)) {
                $apelido = $this->tokens[++$i]->text ?? null;
            } elseif ($t->is('{')) {
                $prefixo = $nome . '\\';
                $nome = null;
            } elseif ($t->is([',', '}'])) {
                $guardar();
            } elseif ($t->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $nome = $t->text;
            } elseif (!$t->is(T_NS_SEPARATOR)) {
                break; // código incompleto
            }
        }
        $guardar();
    }

    // --------------------------------------------------------------- classes

    private function lerCabecalho(array $s): array
    {
        $pos = $this->tokens[$s['inicio']]->pos;
        $i = $s['inicio'] + 1;
        $nome = "\\class@$pos";
        if ($this->tokens[$i]->is(T_STRING)) {
            $nome = $this->contextoEm($pos)['ns'] . '\\' . $this->tokens[$i]->text;
        }

        $classe = [
            'nome' => $nome, 'de' => $s['de'], 'ate' => $s['ate'], 'enum' => $this->tokens[$s['inicio']]->is(T_ENUM),
            'trait' => $this->tokens[$s['inicio']]->is(T_TRAIT),
            'interface' => $this->tokens[$s['inicio']]->is(T_INTERFACE),
            'abstrata' => ($this->tokens[$s['inicio'] - 1] ?? null)?->is(T_ABSTRACT)
                || ($this->tokens[$s['inicio'] - 2] ?? null)?->is(T_ABSTRACT),
            'modificadores' => $this->modificadoresDe($s['inicio']),
            'dinamica' => $this->ehDinamica($s['inicio']), 'mixins' => [], 'inicio' => $s['inicio'],
            'externa' => false, 'nativa' => false,
            'pais' => [], 'interfaces' => [], 'traits' => [], 'membros' => [],
        ];
        $onde = null;
        for (; $this->tokens[$i]->pos < $s['de']; $i++) {
            $t = $this->tokens[$i];
            if ($t->is('(')) {
                $i = $this->escopo->par[$i];
            } elseif ($t->is(T_EXTENDS)) {
                $onde = 'pais';
            } elseif ($t->is(T_IMPLEMENTS)) {
                $onde = 'interfaces';
            } elseif ($onde !== null && $this->ehNome($i)) {
                $classe[$onde][] = $this->nomeCompleto($t->text, $pos);
            }
        }
        $classe['corpo'] = $i;

        return $classe;
    }

    /** Como "final readonly". */
    private function modificadoresDe(int $inicio): string
    {
        $achados = [];
        for ($i = $inicio - 1; $i >= 0 && $this->tokens[$i]->is([T_FINAL, T_ABSTRACT, T_READONLY]); $i--) {
            array_unshift($achados, strtolower($this->tokens[$i]->text));
        }

        return implode(' ', $achados);
    }

    /** A classe avisa que tem membros além dos declarados? */
    private function ehDinamica(int $inicio): bool
    {
        $i = $inicio;
        while ($i > 0 && !$this->tokens[$i - 1]->is([';', '{', '}'])) {
            $i--;
            if ($this->tokens[$i]->is([T_STRING, T_NAME_FULLY_QUALIFIED])
                && str_ends_with($this->tokens[$i]->text, 'AllowDynamicProperties')
            ) {
                return true;
            }
        }
        for (; $i <= $inicio; $i++) {
            if (preg_match('/@(property|method|mixin)\b/', $this->escopo->docs[$i] ?? '')) {
                return true;
            }
        }

        return false;
    }

    private function lerMembros(array $classe): array
    {
        $membros = [];
        $fim = min($this->escopo->par[$classe['corpo']], count($this->tokens));
        $padrao = ['estatico' => false, 'visibilidade' => 'public', 'parametros' => []];
        $atual = $padrao;
        $doc = null;

        for ($i = $classe['corpo'] + 1; $i < $fim; $i++) {
            $t = $this->tokens[$i];
            $doc = $this->escopo->docs[$i] ?? $doc;

            if ($t->is(T_ATTRIBUTE)) {
                $i = $this->escopo->par[$i];
                continue;
            }
            if (isset(self::VISIBILIDADE[$t->id])) {
                $atual['visibilidade'] = self::VISIBILIDADE[$t->id];
                continue;
            }
            if ($t->is(T_STATIC)) {
                $atual['estatico'] = true;
                continue;
            }
            if ($t->is([T_FINAL, T_ABSTRACT, T_READONLY, T_VAR]) || preg_match('/^\w+\(set\)$/i', $t->text)) {
                continue;
            }

            if ($t->is(T_USE)) {
                for ($i++; $i < $fim && !$this->tokens[$i]->is([';', '{']); $i++) {
                    if ($this->ehNome($i)) {
                        $this->classes[$classe['nome']]['traits'][] = $this->nomeCompleto($this->tokens[$i]->text, $t->pos);
                    }
                }
                $i = $this->escopo->eh($i, '{') ? $this->escopo->par[$i] : $i;
            } elseif ($t->is(T_CASE) && $i + 1 < $fim) {
                $membros[] = ['nome' => $this->tokens[++$i]->text, 'especie' => 'caso', 'tipo' => $classe['nome']] + $atual;
                $i = $this->fimDaInstrucao($i, $fim);
            } elseif ($t->is(T_CONST)) {
                $ate = $this->fimDaInstrucao($i, $fim);
                for ($k = $i + 1; $k < $ate; $k++) {
                    if ($this->escopo->eh($k + 1, '=')) {
                        $membros[] = ['nome' => $this->tokens[$k]->text, 'especie' => 'constante', 'tipo' => ''] + $atual;
                        while ($k < $ate && !$this->escopo->eh($k, ',')) {
                            $k = ($this->escopo->par[$k] ?? $k) + 1;
                        }
                    }
                }
                $i = $ate;
            } elseif ($t->is(T_FUNCTION)) {
                $i = $this->lerMetodo($i, $fim, $atual, $doc, $membros);
            } else {
                // [tipo] $a [: tipo] [= valor], $b;
                $tipo = $this->escopo->tipoApos($i);
                while ($i < $fim && !$this->tokens[$i]->is([T_VARIABLE, ';', T_FUNCTION, T_PUBLIC, T_PRIVATE, T_PROTECTED])) {
                    $i++;
                }
                if ($i < $fim && $this->tokens[$i]->is(T_VARIABLE)) {
                    $pos = $this->tokens[$i]->pos;
                    $tipo = Tipos::docOuNativo(Tipos::doDoc($doc, 'var'), $this->escopo->tipoDeclarado($i) ?: $tipo);
                    $membros[] = [
                        'nome' => substr($this->tokens[$i]->text, 1),
                        'especie' => 'propriedade',
                        'tipo' => $this->resolver($tipo, $pos),
                    ] + $atual;
                    $ate = $this->fimDaInstrucao($i, $fim);
                    for ($k = $i; $k < $ate; $k = ($this->escopo->par[$k] ?? $k) + 1) {
                        if ($this->escopo->eh($k, ',') && ($this->tokens[$k + 1] ?? null)?->is(T_VARIABLE)) { // $a, $b
                            $tipo = $this->resolver($this->escopo->tipoDeclarado($k + 1), $pos);
                            $membros[] = ['nome' => substr($this->tokens[$k + 1]->text, 1), 'tipo' => $tipo ?: end($membros)['tipo']] + end($membros);
                        }
                    }
                    $i = $ate;
                } elseif ($i < $fim && !$this->escopo->eh($i, ';')) {
                    $i--; // propriedade incompleta: o próximo membro começa aqui
                }
            }

            $atual = $padrao;
            $doc = null;
        }

        array_push($membros, ...$this->membrosDoDoc($classe));

        return $classe['enum'] ? array_merge($membros, $this->membrosDeEnum()) : $membros;
    }

    /** Membros que só existem no PHPDoc da classe: @property, @method e @mixin. */
    private function membrosDoDoc(array $classe): array
    {
        $doc = $this->docDaFuncao($classe['inicio']) ?? '';
        $resolver = fn (string $tipo) => $this->resolver($tipo, $classe['de']);
        $padrao = ['visibilidade' => 'public', 'parametros' => []];
        $membros = [];

        preg_match_all('/@(property(?:-read|-write)?)\s[^\n]*?\$(\w+)/', $doc, $achados, PREG_SET_ORDER);
        foreach ($achados as [, $tag, $nome]) {
            $membros[] = [
                'nome' => $nome, 'especie' => 'propriedade', 'estatico' => false,
                'tipo' => $resolver(Tipos::doDoc($doc, $tag, "$$nome")),
            ] + $padrao;
        }

        preg_match_all('/@method\s+(static\s+)?(?:([^\n]*?)\s+)??(\w+)\s*\(([^\n]*)/', $doc, $achados, PREG_SET_ORDER);
        foreach ($achados as [, $estatico, $tipo, $nome, $resto]) {
            preg_match_all('/\$\w+/', $resto, $nomes);
            $membros[] = [
                'nome' => $nome, 'especie' => 'metodo', 'estatico' => $estatico !== '',
                'tipo' => $resolver(Tipos::doDoc("@return $tipo", 'return')),
                'parametros' => array_map(
                    fn (string $n) => ['nome' => $n, 'tipo' => '', 'nativo' => '', 'ref' => false, 'variadico' => false],
                    $nomes[0],
                ),
            ] + $padrao;
        }

        preg_match_all('/@mixin\s+([\w\\\\]+)/', $doc, $achados);
        foreach ($achados[1] as $nome) {
            $this->classes[$classe['nome']]['mixins'][] = $this->nomeCompleto($nome, $classe['de']);
        }

        return $membros;
    }

    private function lerMetodo(int $i, int $fim, array $atual, ?string $doc, array &$membros): int
    {
        $abre = $i + 1;
        while ($abre < $fim && !$this->escopo->eh($abre, '(')) {
            if ($this->tokens[$abre]->is(['{', '}', ';'])) {
                return $abre;
            }
            $abre++;
        }
        if ($abre >= $fim) {
            return $fim;
        }

        $fecha = min($this->escopo->par[$abre], $fim);
        $pos = $this->tokens[$i]->pos;
        $membros[] = [
            'nome' => $this->tokens[$abre - 1]->text,
            'especie' => 'metodo',
            'tipo' => $this->resolver(Tipos::docOuNativo(Tipos::doDoc($doc, 'return'), $this->retorno($fecha)), $pos),
            'parametros' => $this->parametros($abre, $fecha, $doc),
        ] + $atual;

        // Parâmetros com visibilidade no construtor também são propriedades.
        $visibilidade = null;
        for ($k = $abre + 1; $k < $fecha; $k++) {
            $t = $this->tokens[$k];
            if (isset(self::VISIBILIDADE[$t->id])) {
                $visibilidade = self::VISIBILIDADE[$t->id];
            } elseif ($t->is(T_READONLY)) {
                $visibilidade ??= 'public';
            } elseif ($t->is(',')) {
                $visibilidade = null;
            } elseif ($t->is(T_VARIABLE) && $visibilidade !== null) {
                $tipo = Tipos::docOuNativo(Tipos::doDoc($doc, 'param', $t->text), $this->escopo->tipoDeclarado($k));
                $membros[] = [
                    'nome' => substr($t->text, 1),
                    'especie' => 'propriedade',
                    'tipo' => $this->resolver($tipo, $pos),
                    'estatico' => false,
                    'visibilidade' => $visibilidade,
                    'parametros' => [],
                ];
                $visibilidade = null;
            } elseif (isset($this->escopo->par[$k]) && !$this->escopo->eh($k, '(')) {
                $k = $this->escopo->par[$k];
            }
        }

        for ($i = $fecha + 1; $i < $fim && !$this->tokens[$i]->is(['{', ';']); $i++);

        return $this->escopo->eh($i, '{') ? $this->escopo->par[$i] : $i;
    }

    private function lerFuncao(int $inicio): void
    {
        $i = $inicio + 1;
        if (isset($this->tokens[$i]) && $this->tokens[$i]->text === '&') {
            $i++;
        }
        if (!isset($this->tokens[$i]) || !$this->tokens[$i]->is(T_STRING) || !$this->escopo->eh($i + 1, '(')) {
            return; // closure ou código incompleto
        }
        $this->funcoes[$this->contextoEm($this->tokens[$inicio]->pos)['ns'] . '\\' . $this->tokens[$i]->text] = [
            'tipo' => $this->retornoDe($inicio),
            'parametros' => $this->parametros($i + 1, $this->escopo->par[$i + 1], $this->docDaFuncao($inicio)),
        ];
    }

    /** Tipo de retorno do function que está no token $inicio. */
    public function retornoDe(int $inicio): string
    {
        for ($abre = $inicio + 1; isset($this->tokens[$abre]) && !$this->escopo->eh($abre, '('); $abre++);
        $fecha = $this->escopo->par[$abre] ?? $abre;
        $tipo = Tipos::docOuNativo(Tipos::doDoc($this->docDaFuncao($inicio), 'return'), $this->retorno($fecha));

        return $this->resolver($tipo, $this->tokens[$inicio]->pos);
    }

    private function retorno(int $fecha): string
    {
        return $this->escopo->eh($fecha + 1, ':') ? $this->escopo->tipoApos($fecha + 2) : '';
    }

    private function parametros(int $abre, int $fecha, ?string $doc): array
    {
        $parametros = [];
        $fecha = min($fecha, count($this->tokens));
        for ($k = $abre + 1; $k < $fecha; $k++) {
            $t = $this->tokens[$k];
            if ($t->is(T_VARIABLE)) {
                $tipo = Tipos::docOuNativo(Tipos::doDoc($doc, 'param', $t->text), $this->escopo->tipoDeclarado($k));
                $variadico = $this->tokens[$k - 1]->is(T_ELLIPSIS);
                $parametro = [
                    'nome' => $t->text,
                    'tipo' => $this->resolver($tipo, $t->pos),
                    'nativo' => $this->resolver($this->escopo->tipoDeclarado($k), $t->pos),
                    'ref' => $this->tokens[$k - ($variadico ? 2 : 1)]->is(T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG),
                    'variadico' => $variadico,
                ];
                // Até a vírgula: só o valor padrão, se houver.
                $padrao = null;
                for (; $k < $fecha && !$this->escopo->eh($k, ','); $k = ($this->escopo->par[$k] ?? $k) + 1) {
                    $padrao ??= $this->escopo->eh($k, '=') ? $k + 1 : null;
                    if ($this->escopo->eh($k, '=') && strtolower($this->tokens[$k + 1]->text ?? '') === 'null') {
                        $parametro['tipo'] .= $parametro['tipo'] === '' ? '' : '|null';
                        $parametro['nativo'] .= $parametro['nativo'] === '' ? '' : '|null';
                    }
                }
                if ($padrao !== null) {
                    $parametro['padrao'] = $this->valorCurto($padrao, min($k, $fecha));
                }
                $parametros[] = $parametro;
            } elseif ($t->is(['[', '{', T_ATTRIBUTE])) {
                $k = $this->escopo->par[$k];
            }
        }

        return $parametros;
    }

    /** O texto de um valor padrão; os compridos viram reticências. */
    private function valorCurto(int $de, int $ate): string
    {
        $tokens = array_slice($this->tokens, $de, $ate - $de);
        $texto = implode('', array_column($tokens, 'text'));
        $complicado = array_filter($tokens, fn (PhpToken $t) => $t->is([T_NEW, T_FN, T_FUNCTION])) !== [];

        return $complicado || strlen($texto) > self::MAIOR_VALOR ? '…' : $texto;
    }

    private function membrosDeEnum(): array
    {
        $m = fn (string $nome, string $especie, string $tipo, array $parametros = []) => [
            'nome' => $nome, 'especie' => $especie, 'tipo' => $tipo, 'estatico' => $especie === 'metodo',
            'visibilidade' => 'public', 'parametros' => $parametros,
        ];

        $valor = [['nome' => '$value', 'tipo' => 'int|string', 'nativo' => 'int|string', 'ref' => false, 'variadico' => false]];

        return [
            $m('name', 'propriedade', 'string'),
            $m('value', 'propriedade', 'int|string'),
            $m('cases', 'metodo', 'static[]'),
            $m('from', 'metodo', 'static', $valor),
            $m('tryFrom', 'metodo', 'static|null', $valor),
        ];
    }

    private function fimDaInstrucao(int $i, int $fim): int
    {
        while ($i < $fim && !$this->escopo->eh($i, ';')) {
            $bloco = $this->escopo->eh($i, '{'); // property hooks terminam sem ";"
            $i = $this->escopo->par[$i] ?? $i;
            if ($bloco) {
                return $i;
            }
            $i++;
        }

        return $i;
    }

    private function ehNome(int $i): bool
    {
        return $this->tokens[$i]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE]);
    }
}
