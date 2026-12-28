<?php

declare(strict_types=1);

/**
 * O que cada nome de um arquivo é: classe, método, propriedade, constante, função ou variável.
 *
 * Símbolo: tipo, de/ate (bytes do nome) e, conforme o tipo, classe, membro, funcao, nome ou valor.
 */
final class Simbolos
{
    private const SETAS = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];
    private const NOMES = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];
    /** Os métodos que o PHP chama sozinho: não dá para contar. */
    private const MAGICOS = '/^__(?!construct$)/i';
    private const PARAMETROS_NA_LINHA = 1;

    private readonly Escopo $escopo;
    private readonly Declaracoes $declaracoes;
    private readonly Inferencia $inferencia;
    /** @var PhpToken[] */
    private readonly array $tokens;
    /** @var ?array<string, string> */
    private ?array $importadas = null;

    public function __construct(private readonly string $texto, private readonly Projeto $projeto)
    {
        $this->escopo = new Escopo($texto);
        $this->declaracoes = new Declaracoes($this->escopo);
        $this->inferencia = new Inferencia($this->escopo, $this->declaracoes, $projeto);
        $this->tokens = $this->escopo->tokens;
    }

    // --------------------------------------------------------- sob o cursor

    /** O símbolo que está no byte $posicao, ou null. */
    public function em(int $posicao): ?array
    {
        foreach ($this->tokens as $i => $t) {
            $ate = $t->pos + strlen($t->text);
            if ($t->pos <= $posicao && $posicao <= $ate && preg_match('/[\w\x80-\xff]$/', $t->text)) {
                $achado = $this->doToken($i);
                if ($achado !== null) {
                    return $achado + ['de' => $t->pos, 'ate' => $ate];
                }
            }
        }
        $r = (new Referencias($this->texto))->em($posicao);
        $classe = $r === null ? null : $this->projeto->classe($r['classe'], $this->declaracoes);

        return $classe === null ? null : [
            'tipo' => 'classe', 'classe' => $classe, 'de' => $r['de'], 'ate' => $r['ate'],
            'construtor' => $this->ehNovo($r['ate']) ? $this->membro($classe['nome'], 'metodo', '__construct') : null,
        ];
    }

    /**
     * Onde o símbolo é declarado.
     * @return ?array{arquivo: ?string, alvo: array, classe: ?array} arquivo: null é este mesmo;
     *         classe: serve de lugar para o membro que só existe no PHPDoc
     */
    public function declaracaoDe(array $s): ?array
    {
        if ($s['tipo'] === 'variavel') {
            return null;
        }
        if ($s['tipo'] === 'funcao') {
            $alvo = ['tipo' => 'funcao', 'nome' => strtolower($s['nome'])];

            return isset($s['funcao']['arquivo']) ? ['arquivo' => $s['funcao']['arquivo'], 'alvo' => $alvo, 'classe' => null] : null;
        }
        $classe = $s['tipo'] === 'classe' ? $s['classe'] : $this->projeto->classe($s['membro']['origem'], $this->declaracoes);
        if ($classe === null || $classe['nativa']) {
            return null;
        }
        $daClasse = ['tipo' => 'classe', 'nome' => strtolower($classe['nome'])];
        if ($s['tipo'] === 'classe') {
            return ['arquivo' => $classe['arquivo'] ?? null, 'alvo' => $daClasse, 'classe' => null];
        }
        $m = $s['membro'];
        $tipo = $m['especie'] === 'caso' ? 'constante' : $m['especie'];

        return ['arquivo' => $classe['arquivo'] ?? null, 'classe' => $daClasse, 'alvo' => [
            'tipo' => $tipo, 'nome' => $tipo === 'metodo' ? strtolower($m['nome']) : $m['nome'], 'classe' => $classe['nome'],
        ]];
    }

    /** O lugar em que este arquivo declara o alvo. */
    public function lugarDe(array $alvo): ?array
    {
        foreach ($this->declarados(comMagicos: true) as $d) {
            if ($d['alvo']['tipo'] === $alvo['tipo'] && $d['alvo']['nome'] === $alvo['nome']
                && strcasecmp($d['alvo']['classe'] ?? '', $alvo['classe'] ?? '') === 0
            ) {
                return $d;
            }
        }

        return null;
    }

    private function doToken(int $i): ?array
    {
        $t = $this->tokens[$i];
        $antes = $this->tokens[$i - 1] ?? null;
        if ($antes?->is([...self::SETAS, T_DOUBLE_COLON])) {
            $especie = $this->especieDoAcesso($i);
            foreach ($especie === null ? [] : Tipos::classes($this->donoEm($i)) as $classe) {
                $membro = $this->membro($classe, $especie, ltrim($t->text, '$'));
                if ($membro !== null) {
                    return ['tipo' => 'membro', 'membro' => $membro];
                }
            }

            return null;
        }

        $naClasse = $this->escopo->escopos[$this->escopo->escopoEm($t->pos)]['tipo'] === 'classe'
            ? $this->declaracoes->classeEm($t->pos) : null;
        if ($t->is(T_VARIABLE)) {
            $membro = $naClasse === null ? null : $this->membro($naClasse, 'propriedade', substr($t->text, 1));

            return $membro === null
                ? ['tipo' => 'variavel', 'nome' => $t->text, 'valor' => $this->tipoDaVariavel($i)]
                : ['tipo' => 'membro', 'membro' => $membro];
        }
        if ($antes?->is(T_FUNCTION) || ($antes?->text === '&' && ($this->tokens[$i - 2] ?? null)?->is(T_FUNCTION))) {
            if ($naClasse !== null) {
                $membro = $this->membro($naClasse, 'metodo', $t->text);

                return $membro === null ? null : ['tipo' => 'membro', 'membro' => $membro];
            }
        } elseif ($naClasse !== null && ($antes?->is(T_CASE) || $this->escopo->eh($i + 1, '='))) {
            $membro = $this->membro($naClasse, 'constante', $t->text);

            return $membro === null ? null : ['tipo' => 'membro', 'membro' => $membro];
        }
        if ($t->is(self::NOMES) && $this->escopo->eh($i + 1, '(') && !$antes?->is(T_NEW)) {
            $nome = $this->nomeDaFuncao($t);
            $funcao = $this->projeto->funcao($nome) ?? self::nativa($nome);

            return $funcao === null ? null : ['tipo' => 'funcao', 'nome' => $nome, 'funcao' => $funcao];
        }

        return null;
    }

    /** O que vem depois da seta ou do "::", no token $i; null se o nome só existe em execução. */
    private function especieDoAcesso(int $i): ?string
    {
        $t = $this->tokens[$i];
        $porClasse = $this->tokens[$i - 1]->is(T_DOUBLE_COLON);
        $chama = $this->escopo->eh($i + 1, '(');
        if ($t->is(T_VARIABLE)) {
            return $porClasse && !$chama ? 'propriedade' : null; // $x->$nome, X::$metodo()
        }
        if (!preg_match('/^[A-Za-z_\x80-\xff][\w\x80-\xff]*$/', $t->text) || ($porClasse && $t->is(T_CLASS))) {
            return null;
        }

        return $chama ? 'metodo' : ($porClasse ? 'constante' : 'propriedade');
    }

    private function tipoDaVariavel(int $i): string
    {
        $t = $this->tokens[$i];
        if ($t->text === '$this') {
            return $this->inferencia->ate($i);
        }
        $fim = $i;
        if ($this->escopo->eh($i + 1, '=')) {
            // Em "$x = valor", o tipo é o que ela passa a ter.
            while (isset($this->tokens[$fim]) && !$this->tokens[$fim]->is([';', ')', '}'])) {
                $fim = ($this->escopo->par[$fim] ?? $fim) + 1;
            }
        }
        $posicao = $fim === $i ? $t->pos + strlen($t->text) : ($this->tokens[$fim]->pos ?? strlen($this->texto));

        return $this->escopo->variaveisEm($t->pos + strlen($t->text) + 1)[$t->text] ?? '' ?: $this->inferencia->variavelEm($t->text, $posicao);
    }

    /** O tipo do que vem antes da seta, ou a classe antes do "::". $i é o token do nome. */
    private function donoEm(int $i): string
    {
        return $this->tokens[$i - 1]->is(T_DOUBLE_COLON) ? $this->inferencia->classeAntesDe($i - 1) : $this->inferencia->ate($i - 2);
    }

    private function membro(string $classe, string $especie, string $nome): ?array
    {
        $m = $this->inferencia->membros($classe)[$especie . ' ' . ($especie === 'metodo' ? strtolower($nome) : $nome)] ?? null;

        return $m === null ? null : ['tipo' => Tipos::comStatic($m['tipo'], $classe)] + $m;
    }

    private function ehNovo(int $ate): bool
    {
        foreach ($this->tokens as $i => $t) {
            if ($t->pos + strlen($t->text) === $ate) {
                return ($this->tokens[$i - 1] ?? null)?->is(T_NEW) ?? false;
            }
        }

        return false;
    }

    /** O nome completo: sem uma do namespace, vale a global. */
    private function nomeDaFuncao(PhpToken $t): string
    {
        $this->importadas ??= $this->lerImportadas();
        if (isset($this->importadas[strtolower($t->text)])) {
            return $this->importadas[strtolower($t->text)];
        }
        $nome = $this->declaracoes->nomeCompleto($t->text, $t->pos);

        return $this->projeto->funcao($nome) === null ? '\\' . Referencias::curto("\\$t->text") : $nome;
    }

    /** @return array<string, string> as de "use function A\b, C\d as e", pelo nome curto em minúsculas */
    private function lerImportadas(): array
    {
        $achadas = [];
        foreach ($this->tokens as $i => $t) {
            if (!$t->is(T_USE) || !($this->tokens[$i + 1] ?? null)?->is(T_FUNCTION)) {
                continue;
            }
            $prefixo = $nome = '';
            for ($i += 2; isset($this->tokens[$i]) && !$this->tokens[$i]->is(';'); $i++) {
                $t = $this->tokens[$i];
                if ($t->is('{')) {
                    $prefixo = "$nome\\";
                } elseif ($t->is(T_AS)) {
                    unset($achadas[strtolower(Referencias::curto("\\$nome"))]);
                    $achadas[strtolower($this->tokens[++$i]->text ?? '')] = '\\' . ltrim($prefixo . $nome, '\\');
                } elseif ($t->is(self::NOMES)) {
                    $nome = $t->text;
                    $achadas[strtolower(Referencias::curto("\\$nome"))] = '\\' . ltrim($prefixo . $nome, '\\');
                }
            }
        }

        return $achadas;
    }

    private static function nativa(string $nome): ?array
    {
        if (!function_exists($nome) || !(new ReflectionFunction($nome))->isInternal()) {
            return null;
        }
        $f = new ReflectionFunction($nome);
        $tipo = fn (?ReflectionType $t): string => Tipos::resolver((string) $t, fn (string $c) => '\\' . ltrim($c, '\\'));

        return [
            'tipo' => $tipo($f->getReturnType()),
            'parametros' => array_map(fn (ReflectionParameter $p) => [
                'nome' => '$' . $p->getName(), 'tipo' => $tipo($p->getType()), 'ref' => $p->isPassedByReference(), 'variadico' => $p->isVariadic(),
            ] + Nativas::padrao($p), $f->getParameters()),
        ];
    }

    // ------------------------------------------------------------ assinatura

    /** @return list<string> os trechos de código que explicam o símbolo */
    public static function explicar(array $s): array
    {
        return match ($s['tipo']) {
            'classe' => array_values(array_filter([
                self::daClasse($s['classe']),
                $s['construtor'] === null ? '' : self::doMembro($s['construtor']),
            ])),
            'membro' => [self::doMembro($s['membro'])],
            'funcao' => ['function ' . substr($s['nome'], 1) . self::parametros($s['funcao'])],
            'variavel' => [ltrim(Tipos::curto($s['valor']) . ' ' . $s['nome'])],
        };
    }

    private static function daClasse(array $c): string
    {
        $especie = $c['interface'] ?? false ? 'interface' : ($c['trait'] ? 'trait' : ($c['enum'] ? 'enum' : 'class'));

        return ltrim(($c['modificadores'] ?? '') . " $especie ") . (str_contains($c['nome'], '@') ? '' : substr($c['nome'], 1));
    }

    private static function doMembro(array $m): string
    {
        $dona = Tipos::curto($m['dona']);
        $tipo = Tipos::curto($m['tipo']);
        $acesso = $m['visibilidade'] . ($m['estatico'] ? ' static' : '');

        return match ($m['especie']) {
            'metodo' => "$acesso function $dona::$m[nome]" . self::parametros($m),
            'propriedade' => $acesso . ($tipo === '' ? '' : " $tipo") . " $dona::$$m[nome]",
            'caso' => "case $dona::$m[nome]",
            'constante' => "$m[visibilidade] const $dona::$m[nome]",
        };
    }

    /** @param array{tipo: string, parametros: list<array>} $f */
    private static function parametros(array $f): string
    {
        $lista = array_map(
            fn (array $p) => ltrim(preg_replace('/^(\?.+)\|null$/', '$1', Tipos::curto($p['tipo'])) . ' ') . ($p['ref'] ? '&' : '') . ($p['variadico'] ? '...' : '') . $p['nome']
                . (isset($p['padrao']) ? " = $p[padrao]" : ''),
            $f['parametros'],
        );
        $dentro = count($lista) > self::PARAMETROS_NA_LINHA ? "\n    " . implode(",\n    ", $lista) . "\n" : implode('', $lista);

        return "($dentro)" . ($f['tipo'] === '' ? '' : ': ' . Tipos::curto($f['tipo']));
    }

    // ----------------------------------------------------- declarados e usados

    /** @return list<array{alvo: array, de: int, ate: int}> o que é declarado aqui, na ordem do arquivo */
    public function declarados(bool $comMagicos = false): array
    {
        $achados = [];
        foreach ($this->escopo->escopos as $s) {
            $i = $s['inicio'] + 1;
            if (!in_array($s['tipo'], ['classe', 'funcao'], true) || !isset($this->tokens[$i])) {
                continue;
            }
            $i += $this->tokens[$i]->text === '&' ? 1 : 0;
            $t = $this->tokens[$i];
            if (!preg_match('/^[\w\x80-\xff]+$/', $t->text) || ($s['tipo'] === 'classe' && !$t->is(T_STRING))) {
                continue; // classe anônima ou closure
            }
            $classe = $s['tipo'] === 'funcao' && $this->escopo->escopos[$s['pai']]['tipo'] === 'classe' ? $this->declaracoes->classeEm($t->pos) : null;
            if ($classe !== null && (str_contains($classe, '@') || (!$comMagicos && preg_match(self::MAGICOS, $t->text)))) {
                continue;
            }
            $alvo = match (true) {
                $classe !== null => ['tipo' => 'metodo', 'nome' => strtolower($t->text), 'classe' => $classe],
                $s['tipo'] === 'classe' => ['tipo' => 'classe', 'nome' => strtolower($this->declaracoes->namespaceEm($t->pos) . "\\$t->text")],
                default => ['tipo' => 'funcao', 'nome' => strtolower($this->declaracoes->namespaceEm($t->pos) . "\\$t->text")],
            };
            $achados[] = ['alvo' => $alvo, 'de' => $t->pos, 'ate' => $t->pos + strlen($t->text)];
        }
        array_push($achados, ...$this->membrosDeclarados());
        usort($achados, fn (array $a, array $b) => $a['de'] <=> $b['de']);

        return $achados;
    }

    /** As propriedades, as constantes e os casos de enum. */
    private function membrosDeclarados(): array
    {
        $achados = [];
        foreach ($this->tokens as $i => $t) {
            $classe = $this->declaracoes->classeEm($t->pos);
            if ($classe === null || str_contains($classe, '@')) {
                continue;
            }
            $direto = $this->escopo->bloco[$i] === $this->declaracoes->classes[$classe]['corpo'];
            $especie = match (true) {
                $t->is(T_VARIABLE) => $this->ehPromovida($i) || ($direto && !$this->escopo->ehParametro($i)) ? 'propriedade' : null,
                $direto && preg_match('/^[A-Za-z_\x80-\xff][\w\x80-\xff]*$/', $t->text) === 1
                    && ($this->tokens[$i - 1]->is(T_CASE) || $this->escopo->eh($i + 1, '=')) => 'constante',
                default => null,
            };
            $nome = ltrim($t->text, '$');
            if ($especie !== null && $this->membro($classe, $especie, $nome) !== null) {
                $achados[] = ['alvo' => ['tipo' => $especie, 'nome' => $nome, 'classe' => $classe], 'de' => $t->pos, 'ate' => $t->pos + strlen($t->text)];
            }
        }

        return $achados;
    }

    /** O parâmetro do construtor que também é propriedade, como em "public int $id"? */
    private function ehPromovida(int $i): bool
    {
        if (!$this->escopo->ehParametro($i)) {
            return false;
        }
        for ($k = $i - 1; !$this->tokens[$k]->is(',') && !$this->escopo->eh($k, '('); $k--) {
            if (preg_match('/^(public|protected|private|readonly)\b/i', $this->tokens[$k]->text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Onde este arquivo usa classes, membros e funções.
     * @return list<array{tipo: string, nome: string, donas: ?list<string>, de: int, ate: int}>
     *         donas: as classes que declaram o membro, em minúsculas; null se não dá para saber
     */
    public function usados(): array
    {
        $usos = [];
        foreach ((new Referencias($this->texto))->lista as $r) {
            if (!$r['declara'] && !$r['importa'] && !in_array(strtolower($r['texto']), ['self', 'parent', 'static'], true)) {
                $usos[] = ['tipo' => 'classe', 'nome' => strtolower($r['classe']), 'donas' => null, 'de' => $r['de'], 'ate' => $r['ate']];
            }
        }
        foreach ($this->tokens as $i => $t) {
            $antes = $this->tokens[$i - 1] ?? null;
            $lugar = ['de' => $t->pos, 'ate' => $t->pos + strlen($t->text)];
            if ($antes?->is(T_NEW)) {
                $donas = $this->donasDe($this->inferencia->ate($i), 'metodo', '__construct');
                if ($donas !== null) {
                    $usos[] = ['tipo' => 'metodo', 'nome' => '__construct', 'donas' => $donas] + $lugar;
                }
            } elseif ($t->is(T_CONSTANT_ENCAPSED_STRING) && $antes?->is(',') && $this->escopo->eh($i + 1, ']')) {
                // [$objeto, 'metodo'] pode ser uma chamada
                $usos[] = ['tipo' => 'metodo', 'nome' => strtolower(substr($t->text, 1, -1)), 'donas' => null] + $lugar;
            } elseif ($antes?->is([...self::SETAS, T_DOUBLE_COLON])) {
                $especie = $this->especieDoAcesso($i);
                if ($especie !== null) {
                    $nome = $especie === 'metodo' ? strtolower($t->text) : ltrim($t->text, '$');
                    $usos[] = ['tipo' => $especie, 'nome' => $nome, 'donas' => $this->donasDe($this->donoEm($i), $especie, $nome)] + $lugar;
                }
            } elseif ($this->escopo->eh($i + 1, '(') && $t->is(self::NOMES) && !$antes?->is(T_FUNCTION) && $antes?->text !== '&') {
                $usos[] = ['tipo' => 'funcao', 'nome' => strtolower($this->nomeDaFuncao($t)), 'donas' => null] + $lugar;
            }
        }

        return $usos;
    }

    /** @return ?list<string> */
    private function donasDe(string $tipo, string $especie, string $nome): ?array
    {
        $donas = [];
        $conhecido = false;
        foreach (Tipos::classes($tipo) as $classe) {
            $conhecido = $conhecido || $this->projeto->classe($classe, $this->declaracoes) !== null;
            $m = $this->membro($classe, $especie, $nome);
            if ($m !== null) {
                $donas[] = strtolower($m['origem']);
            }
        }

        return $conhecido ? $donas : null;
    }
}
