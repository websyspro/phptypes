<?php

declare(strict_types=1);

/**
 * O que dá para escrever em um ponto do arquivo, fora variáveis e membros: palavras do PHP,
 * funções, classes, constantes, tipos, blocos prontos e os arquivos de um require.
 *
 * Cada item segue o LSP, mas com "de" e "ate" em bytes no lugar de "range"; quem chama converte.
 */
final class Sugestoes
{
    private const FUNCAO = 3;
    private const CLASSE = 7;
    private const INTERFACE = 8;
    private const ENUM = 13;
    private const PALAVRA = 14;
    private const BLOCO = 15;
    private const ARQUIVO = 17;
    private const PASTA = 19;
    private const CONSTANTE = 21;
    private const COM_CURSOR = 2;

    private const NOMES = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];
    private const MODIFICADORES = [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_FINAL, T_ABSTRACT, T_READONLY, T_VAR];
    /** O que vem antes de "$x: Tipo"; em "a ? $x : b" e "case $x:" vem outra coisa. */
    private const ANTES_DE_DECLARACAO = [
        ';', '{', '}', '(', ')', ',', ':', T_ELSE, T_DO, T_CLOSE_TAG, T_INLINE_HTML, T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG,
        T_ELLIPSIS, ...self::MODIFICADORES,
    ];

    private const TIPOS = [
        'int', 'float', 'string', 'bool', 'array', 'mixed', 'object', 'iterable', 'callable', 'null', 'void', 'never',
        'true', 'false', 'static', 'self',
    ];
    /** Palavras que só começam uma instrução. */
    private const INSTRUCOES = [
        'if', 'else', 'elseif', 'for', 'foreach', 'while', 'do', 'switch', 'case', 'default', 'break', 'continue', 'return',
        'try', 'catch', 'finally', 'class', 'abstract', 'final', 'readonly', 'interface', 'trait', 'enum', 'namespace', 'use',
        'const', 'echo', 'global', 'goto', 'declare', 'endif', 'endfor', 'endforeach', 'endwhile', 'endswitch', 'unset()',
    ];
    /** Palavras que valem no meio de uma conta. Com "()", entram já com os parênteses. */
    private const EXPRESSOES = [
        'require', 'require_once', 'include', 'include_once', 'new', 'clone', 'fn', 'function', 'static', 'match', 'print',
        'yield', 'yield from', 'throw', 'true', 'false', 'null', 'self', 'parent', 'isset()', 'empty()', 'exit()', 'die()',
        'array()', 'list()', 'eval()', '__DIR__', '__FILE__', '__LINE__', '__CLASS__', '__FUNCTION__', '__METHOD__',
        '__NAMESPACE__', '__TRAIT__',
    ];
    private const DEPOIS_DE_VALOR = ['instanceof', 'as', 'and', 'or', 'xor', 'use'];
    private const NO_CORPO = [
        'public', 'protected', 'private', 'static', 'readonly', 'abstract', 'final', 'function', 'const', 'use', 'case', 'var',
    ];

    /** nome => [o que mostrar, o que inserir]; $0 é onde o cursor para */
    private const BLOCOS = [
        'if' => ['if (…) {…}', "if (\$1) {\n\t\$0\n}"],
        'foreach' => ['foreach (… as …) {…}', "foreach (\${1:\\\$itens} as \${2:\\\$item}) {\n\t\$0\n}"],
        'for' => ['for (…) {…}', "for (\\\$i = 0; \\\$i < \$1; \\\$i++) {\n\t\$0\n}"],
        'while' => ['while (…) {…}', "while (\$1) {\n\t\$0\n}"],
        'switch' => ['switch (…) {…}', "switch (\$1) {\n\tcase \$2:\n\t\t\$0\n\t\tbreak;\n}"],
        'try' => ['try {…} catch {…}', "try {\n\t\$0\n} catch (\${1:Exception} \\\$e) {\n\t\n}"],
        'function' => ['function nome() {…}', "function \${1:nome}(\$2)\n{\n\t\$0\n}"],
        'class' => ['class Nome {…}', "class \${1:Nome}\n{\n\t\$0\n}"],
        'interface' => ['interface Nome {…}', "interface \${1:Nome}\n{\n\t\$0\n}"],
        'trait' => ['trait Nome {…}', "trait \${1:Nome}\n{\n\t\$0\n}"],
        'enum' => ['enum Nome {…}', "enum \${1:Nome}\n{\n\tcase \$0;\n}"],
        'declare' => ['declare(strict_types=1);', 'declare(strict_types=1);$0'],
        'require_once' => ["require_once __DIR__ . '/…'", "require_once __DIR__ . '\$0';"],
        'require' => ["require __DIR__ . '/…'", "require __DIR__ . '\$0';"],
    ];
    private const BLOCOS_DE_EXPRESSAO = [
        'match' => ['match (…) {…}', "match (\$1) {\n\t\$0,\n\tdefault => null,\n}"],
        'function' => ['function () {…}', "function (\$1) {\n\t\$0\n}"],
    ];
    private const BLOCOS_NO_CORPO = [
        'function' => ['public function nome() {…}', "public function \${1:nome}(\$2)\n{\n\t\$0\n}"],
        '__construct' => ['public function __construct() {…}', "public function __construct(\$1)\n{\n\t\$0\n}"],
    ];
    private const MAGICOS = [
        '__construct' => '$1', '__destruct' => '', '__get' => 'string \$nome', '__set' => 'string \$nome, mixed \$valor',
        '__isset' => 'string \$nome', '__unset' => 'string \$nome', '__call' => 'string \$nome, array \$argumentos',
        '__toString' => '', '__invoke' => '$1', '__clone' => '', '__serialize' => '', '__unserialize' => 'array \$dados',
        '__sleep' => '', '__wakeup' => '', '__debugInfo' => '',
    ];

    /** @var PhpToken[] */
    private readonly array $tokens;
    private readonly string $palavra;
    private readonly int $inicio;
    private readonly string $filtro;
    private readonly bool $temParenteses;
    private array $itens = [];

    /** @param ?string $caminho do arquivo, se ele já tem um */
    public function __construct(
        private readonly string $texto,
        private readonly int $cursor,
        private readonly ?string $caminho,
        private readonly Escopo $escopo,
        private readonly Declaracoes $aqui,
        private readonly Projeto $projeto,
    ) {
        $this->tokens = $escopo->tokens;
        preg_match('/[\w\x80-\xff\\\\]*$/D', substr($texto, 0, $cursor), $m);
        $this->palavra = $m[0];
        $this->inicio = $cursor - strlen($m[0]);
        $curto = substr($m[0], (int) strrpos("\\$m[0]", '\\'));
        // A primeira letra começa uma parte do nome, e as outras vêm depois dela: "srep" acha str_replace.
        $letras = array_map(fn (string $c) => preg_quote($c, '/'), $curto === '' ? [] : str_split($curto));
        $this->filtro = '/(?:^|_|(?-i:(?<=[a-z0-9])(?=[A-Z])))' . implode('.*?', $letras) . '/is';
        $this->temParenteses = preg_match('/\G\s*\(/', $texto, $_, 0, $cursor) === 1;
    }

    /** @return array{itens: list<array>, variaveis: bool} variaveis: também cabe uma variável aqui? */
    public function listar(): array
    {
        $nada = ['itens' => [], 'variaveis' => false];
        if (preg_match('/^\d/', $this->palavra) || $this->foraDoCodigo()) {
            return $nada;
        }

        $ultimo = -1; // último token antes da palavra
        foreach ($this->tokens as $i => $t) {
            if ($t->pos >= $this->inicio) {
                break;
            }
            $ultimo = $i;
        }
        $contexto = $this->contexto($ultimo);
        if (str_contains($this->palavra, '\\')) {
            $this->nomesCom($contexto);

            return ['itens' => $this->itens, 'variaveis' => false];
        }

        switch ($contexto) {
            case 'nada':
                return $nada;
            case 'instrucao':
                $this->palavras([...self::INSTRUCOES, ...self::EXPRESSOES]);
                $this->blocos(self::BLOCOS + ['match' => self::BLOCOS_DE_EXPRESSAO['match']]);
                $this->tudo();
                break;
            case 'expressao':
                $this->palavras(self::EXPRESSOES);
                $this->blocos(self::BLOCOS_DE_EXPRESSAO);
                $this->tudo();
                break;
            case 'depois':
                $this->palavras(self::DEPOIS_DE_VALOR);

                return ['itens' => $this->itens, 'variaveis' => false];
            case 'tipo':
                $this->palavras(self::TIPOS);
                $this->classes($contexto);
                break;
            case 'tipo de enum':
                $this->palavras(['string', 'int']);
                break;
            case 'parametro':
                $this->palavras([...self::TIPOS, 'public', 'protected', 'private', 'readonly']);
                $this->classes('tipo');
                break;
            case 'membro':
                $this->palavras([...self::TIPOS, ...self::NO_CORPO]);
                $this->classes('tipo');
                break;
            case 'corpo':
                $this->palavras(self::NO_CORPO);
                $this->blocos(self::BLOCOS_NO_CORPO);
                break;
            case 'magico':
                foreach (self::MAGICOS as $nome => $parametros) {
                    $this->item($nome, self::FUNCAO, '3', $this->temParenteses ? $nome : "$nome($parametros)\n{\n\t\$0\n}", !$this->temParenteses);
                }
                break;
            case 'extends':
            case 'implements':
            case 'extends implements':
                $this->palavras(explode(' ', $contexto));
                break;
            case 'uso':
                $this->palavras(['function', 'const']);
                $this->classes($contexto);
                break;
            case 'novo':
                $this->palavras(['class', 'static', 'self', 'parent']);
                $this->classes($contexto);
                break;
            default:
                $this->classes($contexto);
        }

        return ['itens' => $this->itens, 'variaveis' => in_array($contexto, ['instrucao', 'expressao', 'novo', 'instancia'], true)];
    }

    // -------------------------------------------------------- onde está o cursor

    private function foraDoCodigo(): bool
    {
        foreach (PhpToken::tokenize($this->texto) as $t) {
            $fim = $t->pos + strlen($t->text);
            if ($t->pos >= $this->cursor) {
                break;
            }
            if ($this->cursor <= $fim) {
                $dentro = $this->cursor < $fim;

                return $t->is([T_INLINE_HTML, T_ENCAPSED_AND_WHITESPACE])
                    || ($t->is(T_CONSTANT_ENCAPSED_STRING) && $dentro)
                    || ($t->is([T_COMMENT, T_DOC_COMMENT]) && ($dentro || !str_ends_with($t->text, '*/')));
            }
        }

        return false;
    }

    /** O "(", "[" ou "{" mais próximo ainda aberto antes do token, ou -1. */
    private function abertoEm(int $i): int
    {
        for (; $i >= 0; $i--) {
            if (isset($this->escopo->abertura[$i])) {
                $i = $this->escopo->abertura[$i];
            } elseif (isset($this->escopo->par[$i])) {
                return $i;
            }
        }

        return -1;
    }

    private function contexto(int $i): string
    {
        $t = $this->tokens[$i] ?? null;
        if ($t === null) {
            return 'instrucao';
        }
        $antes = $this->tokens[$i - 1] ?? null;
        $abre = $this->abertoEm($i);
        $escopo = $this->escopo->escopos[$this->escopo->escopoEm($this->inicio)];
        $noCorpo = $escopo['tipo'] === 'classe' && $abre >= 0 && $this->tokens[$abre]->pos === $escopo['de'];

        if ($abre >= 0 && $this->tokens[$abre]->is(['"', T_START_HEREDOC])) {
            return 'nada';
        }
        if ($t->is(T_NEW)) {
            return 'novo';
        }
        if ($t->is(T_INSTANCEOF)) {
            return 'instancia';
        }
        if ($t->is(T_FUNCTION)) {
            return $noCorpo ? 'magico' : 'nada';
        }
        if ($t->is(T_USE)) {
            return $noCorpo ? 'traits' : ($escopo['tipo'] === 'arquivo' && $abre < 0 ? 'uso' : 'nada');
        }
        if ($t->is(T_ATTRIBUTE) || ($t->is(',') && $abre >= 0 && $this->tokens[$abre]->is(T_ATTRIBUTE))) {
            return 'atributo';
        }
        if ($abre > 0 && $this->tokens[$abre - 1]->is(T_CATCH)) {
            return $t->is(['(', '|']) ? 'captura' : 'nada';
        }
        if ($t->is([
            T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_NAMESPACE, T_AS, T_GOTO, T_FN, T_CONST, T_OBJECT_OPERATOR,
            T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_ELLIPSIS,
        ]) || ($t->is(T_CASE) && $noCorpo)) {
            return $t->is(T_ELLIPSIS) ? 'expressao' : 'nada';
        }
        $cabecalho = $this->cabecalho($i);
        if ($cabecalho !== null) {
            return $cabecalho;
        }
        if ($this->ehTipoDepoisDeDoisPontos($i)) {
            return 'tipo';
        }
        if ($abre >= 0 && $this->temParametros($abre)) {
            $k = $this->antesDoTipo($i);
            if ($t->is(']') && $this->tokens[$this->escopo->abertura[$i] ?? 0]->is(T_ATTRIBUTE)) {
                return 'parametro';
            }
            if ($k !== null && ($k <= $abre || $this->tokens[$k]->is([',', ...self::MODIFICADORES]))) {
                return $k === $i || $k < $abre ? 'parametro' : 'tipo';
            }
            if ($t->is([T_VARIABLE, ...self::NOMES])) {
                return 'nada';
            }
        }
        if ($noCorpo) {
            if ($t->is(['{', ';', '}', ']'])) {
                return 'corpo';
            }
            if ($t->is(self::MODIFICADORES)) {
                return 'membro';
            }
            $k = $this->antesDoTipo($i);
            if ($k !== null && $this->tokens[$k]->is(self::MODIFICADORES)) {
                return 'tipo';
            }
            if ($t->is([T_VARIABLE, ...self::NOMES])) {
                return 'nada';
            }
        }
        if ($t->is([T_VARIABLE, T_LNUMBER, T_DNUMBER, T_CONSTANT_ENCAPSED_STRING, '"', ']', T_END_HEREDOC, ...self::NOMES])) {
            // Em outra linha, é mais provável que só falte o ";" na de cima.
            $entre = substr($this->texto, $t->pos + strlen($t->text), $this->inicio - $t->pos - strlen($t->text));

            return str_contains($entre, "\n") ? 'instrucao' : 'depois';
        }
        if ($t->is(')')) {
            $dono = $this->tokens[($this->escopo->abertura[$i] ?? 0) - 1] ?? null;
            if ($dono?->is([T_FUNCTION, T_STRING, T_VARIABLE, T_ISSET, T_EMPTY, T_ARRAY])) {
                return 'depois';
            }
        }

        return $t->is([';', '{', '}', ')', ':', T_ELSE, T_DO, T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML]) ? 'instrucao' : 'expressao';
    }

    /** class A extends B implements C, … */
    private function cabecalho(int $i): ?string
    {
        $visto = [];
        for ($k = $i; $k > 0; $k--) {
            $t = $this->tokens[$k];
            if ($t->is([T_EXTENDS, T_IMPLEMENTS])) {
                $visto[] = strtolower($t->text);
            } elseif ($t->is([T_CLASS, T_INTERFACE, T_ENUM, T_TRAIT])) {
                break;
            } elseif (isset($this->escopo->abertura[$k]) && $t->is(')')) {
                $k = $this->escopo->abertura[$k];
            } elseif (!$t->is([',', ':', ...self::NOMES])) {
                return null;
            }
        }
        if ($k <= 0 && !$this->tokens[0]->is([T_CLASS, T_INTERFACE, T_ENUM, T_TRAIT]) || ($this->tokens[$k - 1] ?? null)?->is(T_DOUBLE_COLON)) {
            return null;
        }
        $t = $this->tokens[$i];
        if ($t->is(':')) {
            return 'tipo de enum';
        }
        if ($t->is([',', T_EXTENDS, T_IMPLEMENTS])) {
            return ($visto[0] ?? '') === 'implements' || $this->tokens[$k]->is(T_INTERFACE) ? 'interfaces' : 'pai';
        }
        $podem = match (true) {
            $this->tokens[$k]->is(T_CLASS) => ['extends', 'implements'],
            $this->tokens[$k]->is(T_INTERFACE) => ['extends'],
            $this->tokens[$k]->is(T_ENUM) => ['implements'],
            default => [],
        };
        $podem = in_array('implements', $visto, true) ? [] : array_diff($podem, $visto);

        return $podem === [] ? 'nada' : implode(' ', $podem);
    }

    private function temParametros(int $abre): bool
    {
        if (!$this->escopo->eh($abre, '(') || $abre === 0) {
            return false;
        }
        [$um, $dois, $tres] = [$this->tokens[$abre - 1], $this->tokens[$abre - 2] ?? null, $this->tokens[$abre - 3] ?? null];

        return $um->is([T_FUNCTION, T_FN]) || $dois?->is(T_FUNCTION)
            || ($um->text === '&' && $dois?->is(T_FN)) || ($dois?->text === '&' && $tres?->is(T_FUNCTION));
    }

    /** Onde começaria um tipo que continua no token $i ("A|", "?"); null se ali não continua um tipo. */
    private function antesDoTipo(int $i): ?int
    {
        if ($this->tokens[$i]->is(self::NOMES) || $this->tokens[$i]->is([T_ARRAY, T_CALLABLE, ']'])) {
            return null;
        }
        while ($i > 0 && ($this->tokens[$i]->is([T_ARRAY, T_CALLABLE, '|', '?', '(', '[', ']', ...self::NOMES])
            || $this->tokens[$i]->is(T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG))) {
            $i--;
        }

        return $i;
    }

    private function ehTipoDepoisDeDoisPontos(int $i): bool
    {
        $i = $this->antesDoTipo($i) ?? 0;
        if ($i === 0 || !$this->escopo->eh($i, ':')) {
            return false;
        }
        if ($this->tokens[$i - 1]->is(T_VARIABLE)) {
            return $i === 1 || $this->tokens[$i - 2]->is(self::ANTES_DE_DECLARACAO);
        }
        $abre = $this->escopo->abertura[$i - 1] ?? 0;

        return $abre > 0 && ($this->temParametros($abre) || $this->tokens[$abre - 1]->is(T_USE));
    }

    // -------------------------------------------------------------------- listas

    /** @param array<string, mixed> $mais outros campos do item */
    private function item(string $nome, int $especie, string $ordem, string $texto, bool $comCursor = false, array $mais = []): void
    {
        if (preg_match($this->filtro, $nome) !== 1) {
            return;
        }
        $this->itens[] = $mais + [
            'label' => $nome, 'kind' => $especie, 'filterText' => $nome, 'sortText' => $ordem . $nome,
            'de' => $this->inicio, 'ate' => $this->cursor, 'newText' => $texto,
        ] + ($comCursor ? ['insertTextFormat' => self::COM_CURSOR] : []);
    }

    /** @param string[] $palavras */
    private function palavras(array $palavras): void
    {
        foreach (array_unique($palavras) as $p) {
            $nome = rtrim($p, '()');
            $chama = $nome !== $p && !$this->temParenteses;
            $this->item($nome, self::PALAVRA, '2', $chama ? "$nome(\$0)" : $nome, $chama);
        }
    }

    private function blocos(array $blocos): void
    {
        foreach ($blocos as $nome => [$rotulo, $texto]) {
            if (!$this->temParenteses) {
                $this->item($nome, self::BLOCO, '3', $texto, true, ['label' => $rotulo]
                    + (str_starts_with($nome, 'require') ? ['command' => ['title' => 'Mostrar arquivos', 'command' => 'editor.action.triggerSuggest']] : []));
            }
        }
    }

    private function tudo(): void
    {
        $this->classes('expressao');
        $this->funcoes();
        $this->constantes();
    }

    private function funcoes(): void
    {
        $ns = $this->aqui->namespaceEm($this->inicio);
        foreach ($this->projeto->nomes('funcao', $this->filtro) as ['nome' => $nome]) {
            $f = $this->projeto->funcao($nome);
            if ($f !== null) {
                $curto = Referencias::curto($nome);
                $espaco = substr($nome, 0, -strlen($curto) - 1);
                $this->funcao($curto, $espaco === $ns || $espaco === '' ? $curto : $nome, '4', array_column($f['parametros'], 'nome'), Tipos::curto($f['tipo']));
            }
        }
        foreach (get_defined_functions()['internal'] as $nome) {
            if (preg_match($this->filtro, $nome) === 1 && !in_array("$nome()", self::EXPRESSOES, true)) {
                $this->funcaoDoPhp($nome, $nome);
            }
        }
    }

    private function funcaoDoPhp(string $nome, string $inserir): void
    {
        $r = new ReflectionFunction($nome);
        $tipo = (string) ($r->getReturnType() ?? $r->getTentativeReturnType());
        $parametros = array_map(self::parametro(...), $r->getParameters());
        $this->funcao($nome, $inserir, '5', array_map(fn (ReflectionParameter $p) => '$' . $p->getName(), $r->getParameters()), $tipo, [
            'documentation' => "$nome(" . implode(', ', $parametros) . ')' . ($tipo === '' ? '' : ": $tipo"),
        ] + ($r->isDeprecated() ? ['tags' => [1]] : []));
    }

    private function funcao(string $nome, string $inserir, string $ordem, array $parametros, string $tipo, array $mais = []): void
    {
        $this->item(
            $nome,
            self::FUNCAO,
            $ordem,
            $this->temParenteses ? $inserir : ($parametros === [] ? "$inserir()" : self::semCursor($inserir) . '($0)'),
            !$this->temParenteses && $parametros !== [],
            $mais + ['labelDetails' => ['detail' => '(' . implode(', ', $parametros) . ')'], 'detail' => $tipo],
        );
    }

    private static function parametro(ReflectionParameter $p): string
    {
        $padrao = '';
        if ($p->isDefaultValueAvailable()) {
            $valor = $p->isDefaultValueConstant() ? $p->getDefaultValueConstantName() : $p->getDefaultValue();
            $padrao = ' = ' . match (true) {
                $p->isDefaultValueConstant() => $valor,
                $valor === [] => '[]',
                $valor === null, is_bool($valor) => strtolower(var_export($valor, true)),
                default => json_encode($valor, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
            };
        }

        return ltrim($p->getType() . ' ') . ($p->isPassedByReference() ? '&' : '') . ($p->isVariadic() ? '...' : '') . '$' . $p->getName() . $padrao;
    }

    private function constantes(): void
    {
        foreach (get_defined_constants(true) as $extensao => $lista) {
            if ($extensao === 'user') {
                continue; // deste servidor, não do PHP
            }
            foreach ($lista as $nome => $valor) {
                if (preg_match($this->filtro, $nome) === 1 && !in_array(strtolower($nome), ['true', 'false', 'null'], true)) {
                    $mostra = is_scalar($valor) ? (string) json_encode($valor, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) : '';
                    $this->item($nome, self::CONSTANTE, '8', $nome, false, ['detail' => strlen($mostra) > 40 ? '' : $mostra]);
                }
            }
        }
    }

    /**
     * Do projeto, do PHP e do vendor, sem repetir.
     * @return Generator<array{nome: string, especie: string, abstrata: bool, ordem: string}> especie: classe, interface, trait, enum ou '' se não se sabe
     */
    private function todasAsClasses(string $filtro): Generator
    {
        $vistas = [];
        foreach ($this->projeto->nomes('classe', $filtro) as $c) {
            $vistas[strtolower($c['nome'])] = true;
            yield $c + ['ordem' => $c['externa'] ? '7' : '4'];
        }
        foreach (array_merge(get_declared_classes(), get_declared_interfaces(), get_declared_traits()) as $nome) {
            if (preg_match($filtro, Referencias::curto("\\$nome")) !== 1) {
                continue;
            }
            $r = new ReflectionClass($nome);
            if ($r->isInternal() && !isset($vistas[strtolower("\\$nome")])) {
                yield [
                    'nome' => "\\$nome", 'ordem' => '6', 'abstrata' => $r->isAbstract(),
                    'especie' => match (true) {
                        $r->isInterface() => 'interface', $r->isTrait() => 'trait', $r->isEnum() => 'enum', default => 'classe',
                    },
                ];
            }
        }
        foreach ($this->projeto->nomesDoVendor() as $nome) {
            if (!isset($vistas[strtolower($nome)]) && preg_match($filtro, Referencias::curto($nome)) === 1) {
                yield ['nome' => $nome, 'ordem' => '7', 'abstrata' => false, 'especie' => ''];
            }
        }
    }

    private static function serve(array $c, string $contexto): bool
    {
        return $c['especie'] === '' || match ($contexto) {
            'novo', 'atributo' => $c['especie'] === 'classe' && !$c['abstrata'],
            'pai' => $c['especie'] === 'classe',
            'interfaces' => $c['especie'] === 'interface',
            'traits' => $c['especie'] === 'trait',
            'captura' => $c['ordem'] !== '6' || is_a(substr($c['nome'], 1), Throwable::class, true),
            'uso' => true,
            default => $c['especie'] !== 'trait',
        };
    }

    private function classes(string $contexto): void
    {
        $ns = $this->aqui->namespaceEm($this->inicio);
        $usos = $this->aqui->usosEm($this->inicio);
        $lugar = $this->lugarDoUse();
        foreach ($this->todasAsClasses($this->filtro) as $c) {
            $nome = $c['nome'];
            $curto = Referencias::curto($nome);
            $espaco = substr($nome, 0, -strlen($curto) - 1);
            if (!self::serve($c, $contexto) || ($contexto === 'uso' && $espaco === $ns)) {
                continue; // do mesmo namespace não precisa de "use"
            }

            $mais = $espaco === '' ? [] : ['detail' => substr($espaco, 1)];
            $apelido = array_search(strtolower($nome), array_map(strtolower(...), $usos), true);
            if ($contexto === 'uso') {
                $inserir = substr($nome, 1);
            } elseif ($apelido !== false) {
                $inserir = strcasecmp((string) $apelido, $curto) === 0 ? $curto : $this->apelidoComoEscrito((string) $apelido);
            } elseif (isset($usos[strtolower($curto)])) {
                $inserir = $nome; // o nome curto já é de outra
            } elseif ($espaco === $ns) {
                $inserir = $curto;
            } elseif ($espaco === '' || $lugar === null || $this->projeto->classe("$ns\\$curto", $this->aqui) !== null) {
                $inserir = $nome;
            } else {
                $inserir = $curto;
                $mais['edicoes'] = [['de' => $lugar[0], 'ate' => $lugar[0], 'newText' => sprintf($lugar[1], substr($nome, 1))]];
            }
            $chama = $contexto === 'novo' && !$this->temParenteses;
            $this->item(
                $curto,
                ['interface' => self::INTERFACE, 'enum' => self::ENUM][$c['especie']] ?? self::CLASSE,
                $c['ordem'],
                $chama ? self::semCursor($inserir) . '($0)' : $inserir,
                $chama,
                $mais,
            );
        }
    }

    /** Em um texto com cursor, "\" e "$" são especiais. */
    private static function semCursor(string $texto): string
    {
        return addcslashes($texto, '\\$}');
    }

    private function apelidoComoEscrito(string $apelido): string
    {
        return preg_match('/\bas\s+(' . preg_quote($apelido, '/') . ')\b/i', $this->texto, $m) ? $m[1] : $apelido;
    }

    /** Onde entra um "use" novo e o que escrever; null se não houver um lugar claro. @return ?array{int, string} */
    private function lugarDoUse(): ?array
    {
        $linha = str_contains($this->texto, "\r\n") ? "\r\n" : "\n";
        $fim = null;
        $modelo = '';
        foreach ($this->tokens as $i => $t) {
            if ($t->pos >= $this->inicio) {
                break;
            }
            $ehUse = $t->is(T_USE) && $this->escopo->escopoEm($t->pos) === 0 && $this->abertoEm($i - 1) < 0;
            $ehNamespace = $t->is(T_NAMESPACE) && ($this->tokens[$i + 1] ?? null)?->is([T_STRING, T_NAME_QUALIFIED]);
            if (!$ehUse && !$ehNamespace) {
                continue;
            }
            for ($k = $i + 1; isset($this->tokens[$k]) && !$this->tokens[$k]->is([';', '{']); $k++);
            if ($ehUse && $this->escopo->eh($k, '{')) {
                $k = $this->escopo->par[$k] + 1;
            }
            if (!$this->escopo->eh($k, ';')) {
                return null; // namespace com chaves, ou um "use" pela metade
            }
            $fim = $this->tokens[$k]->pos + 1;
            $modelo = ($ehUse ? $linha : $linha . $linha) . 'use %s;';
        }
        if ($fim === null) {
            if (!preg_match('/<\?php(?=\s*\R)(?:\s*declare\s*\([^)]*\)\s*;)?/i', $this->texto, $m, PREG_OFFSET_CAPTURE)) {
                return null;
            }
            $fim = $m[0][1] + strlen($m[0][0]);
            $modelo = $linha . $linha . 'use %s;';
        }

        return $fim < $this->inicio ? [$fim, $modelo] : null;
    }

    /** Continua um nome com barra: "App\Mod" mostra o que existe dentro de App. */
    private function nomesCom(string $contexto): void
    {
        if (in_array($contexto, ['nada', 'depois', 'corpo', 'magico', 'tipo de enum'], true)) {
            return;
        }
        $barra = strrpos($this->palavra, '\\');
        $dentro = substr($this->palavra, 0, $barra);
        if ($dentro !== '') {
            $dentro = $contexto === 'uso' ? '\\' . ltrim($dentro, '\\') : $this->aqui->nomeCompleto($dentro, $this->inicio);
        }
        $contexto = $contexto === 'parametro' || $contexto === 'membro' ? 'tipo' : $contexto;
        foreach ($this->todasAsClasses('//') as $c) {
            if (strncasecmp($c['nome'], "$dentro\\", strlen($dentro) + 1) !== 0 || !self::serve($c, $contexto)) {
                continue;
            }
            $resto = substr($c['nome'], strlen($dentro) + 1);
            $chama = $contexto === 'novo' && !$this->temParenteses;
            $this->item($resto, self::CLASSE, $c['ordem'], $chama ? self::semCursor($resto) . '($0)' : $resto, $chama, ['de' => $this->inicio + $barra + 1]);
        }
        if ($dentro === '' && in_array($contexto, ['instrucao', 'expressao'], true)) {
            foreach (get_defined_functions()['internal'] as $nome) {
                if (preg_match($this->filtro, $nome) === 1) {
                    $antes = count($this->itens);
                    $this->funcaoDoPhp($nome, $nome);
                    foreach (array_keys(array_slice($this->itens, $antes, null, true)) as $i) {
                        $this->itens[$i]['de'] = $this->inicio + 1;
                    }
                }
            }
        }
    }

    // ------------------------------------------------------- arquivos do require

    /** Os arquivos e pastas que cabem no texto de um require, ou null se o cursor não está em um. */
    public function arquivos(): ?array
    {
        $antes = substr($this->texto, 0, $this->cursor);
        $antes = substr($antes, (int) strrpos("\n$antes", "\n"));
        if (!preg_match(
            '/^(?!\s*(?:\/\/|#|\*)).*\b(?:require|include)(?:_once)?\b\s*\(?\s*(?:(__DIR__)|dirname\s*\(\s*__DIR__\s*(?:,\s*(\d+)\s*)?\))?\s*(\.)?\s*([\'"])([^\'"$]*)$/i',
            $antes,
            $m,
        )) {
            return null;
        }
        [, $dir, $niveis, $ponto, , $escrito] = $m;
        $comPasta = $ponto === '.';
        if ($this->caminho === null || (!$comPasta && preg_match('/^(?:[\/\\\\]|\w+:)/', $escrito))) {
            return [];
        }
        $base = dirname($this->caminho);
        if ($comPasta && $dir === '') {
            $base = dirname($base, max(1, (int) $niveis));
        }
        $barra = strrpos(str_replace('\\', '/', $escrito), '/');
        if ($comPasta && $escrito !== '' && !preg_match('/^[\/\\\\]/', $escrito)) {
            return []; // __DIR__ . 'x' viraria "pastax"
        }
        $pasta = $base . '/' . trim(substr($escrito, 0, $barra === false ? 0 : $barra), '/\\');
        $de = $this->cursor - strlen($escrito) + ($barra === false ? 0 : $barra + 1);
        $comeco = $comPasta && $escrito === '' ? '/' : ''; // __DIR__ não termina em barra

        $itens = [];
        foreach (@scandir($pasta) ?: [] as $f) {
            $ehPasta = is_dir("$pasta/$f");
            if ($f === '.' || ($f[0] === '.' && $f !== '..') || $f === 'node_modules'
                || (!$ehPasta && !preg_match('/\.(tphp|php|phtml|html?|inc)$/i', $f))
            ) {
                continue;
            }
            // Quem roda é o .php gerado, mesmo que ele ainda não exista.
            $nome = preg_replace('/\.tphp$/i', '.php', $f);
            $texto = $comeco . $nome . ($ehPasta ? '/' : '');
            $itens[$nome] = [
                'label' => $nome . ($ehPasta ? '/' : ''), 'kind' => $ehPasta ? self::PASTA : self::ARQUIVO,
                'filterText' => $texto, 'sortText' => ($f === '..' ? '9' : ($ehPasta ? '1' : '2')) . $nome,
                'de' => $de, 'ate' => $this->cursor, 'newText' => $texto,
            ] + ($nome === $f ? [] : ['detail' => $f])
              + ($ehPasta ? ['command' => ['title' => 'Mostrar arquivos', 'command' => 'editor.action.triggerSuggest']] : []);
        }

        return array_values($itens);
    }
}
