<?php

declare(strict_types=1);

/**
 * Funções curtas sem "fn": "$c => ..." e "(Cliente $c) => ...".
 *
 * Insere os tokens que faltam, e o resto do tphp enxerga uma arrow function comum.
 * Onde o PHP já usa "=>" (chave de array, foreach, match e yield), nada muda.
 */
final class Setas
{
    /** O que pode vir logo antes de uma função. */
    private const ANTES = [
        '(', ',', '[', '{', '=', '?', ':', T_DOUBLE_ARROW, T_COALESCE, T_COALESCE_EQUAL, T_RETURN, T_STATIC,
    ];
    private const TIPO = [
        T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_ARRAY, T_CALLABLE, T_STATIC,
        T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG, '|', '?', '[', ']',
    ];

    /** @var array<int, int> ")" => "(" */
    private array $abertura = [];

    /** @param PhpToken[] $tokens todos, inclusive espaços */
    private function __construct(private readonly array $tokens)
    {
    }

    /**
     * @param PhpToken[] $tokens
     * @return PhpToken[]
     */
    public static function inserir(array $tokens): array
    {
        $inicios = (new self($tokens))->procurar();
        if ($inicios === []) {
            return $tokens;
        }

        $novos = [];
        foreach ($tokens as $i => $t) {
            if (!isset($inicios[$i])) {
                $novos[] = $t;
                continue;
            }
            $novos[] = new PhpToken(T_FN, 'fn ', $t->line, $t->pos);
            if ($t->is(T_VARIABLE)) {
                // Um byte antes, para a variável ficar dentro dos parênteses.
                $novos[] = new PhpToken(ord('('), '(', $t->line, $t->pos - 1);
                $novos[] = $t;
                $novos[] = new PhpToken(ord(')'), ')', $t->line, $t->pos + strlen($t->text));
            } else {
                $novos[] = $t;
            }
        }

        return $novos;
    }

    /** @return array<int, true> token em que cada função começa: a variável ou o "(" */
    private function procurar(): array
    {
        $inicios = [];
        // Cada bloco aberto: onde abriu, se o primeiro "=>" de cada item é do PHP, e se já houve um.
        $pilha = [];
        $base = ['abre' => -1, 'fecha' => '', 'chaves' => false, 'seta' => false];
        $atual = $base;

        foreach ($this->tokens as $i => $t) {
            if ($t->is(T_ENCAPSED_AND_WHITESPACE)) {
                continue;
            }
            if ($t->is(['(', '[', '{', T_ATTRIBUTE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $pilha[] = $atual;
                $atual = [
                    'abre' => $i,
                    'fecha' => $t->is('(') ? ')' : ($t->is(['[', T_ATTRIBUTE]) ? ']' : '}'),
                    'chaves' => $this->usaChaves($i),
                    'seta' => false,
                ];
            } elseif ($t->is([')', ']', '}'])) {
                // Código incompleto: volta até o bloco que combina.
                for ($k = count($pilha); $k > 0 && $atual['fecha'] !== $t->text; $k--) {
                    $atual = $pilha[$k - 1];
                    array_splice($pilha, $k - 1);
                }
                $this->abertura[$i] = $atual['abre'];
                $atual = array_pop($pilha) ?? $base;
            } elseif ($t->is([',', ';'])) {
                $atual['seta'] = false;
            } elseif ($t->is(T_AS)) {
                $atual['chaves'] = true; // foreach (... as $k => $v)
                $atual['seta'] = false;
            } elseif ($t->is(T_YIELD)) {
                $atual['chaves'] = true;
                $atual['seta'] = false;
            } elseif ($t->is(T_DOUBLE_ARROW)) {
                $inicio = $this->inicioDaFuncao($i, $atual['chaves'] && !$atual['seta']);
                if ($inicio !== null) {
                    $inicios[$inicio] = true;
                }
                $atual['seta'] = true;
            }
        }

        return $inicios;
    }

    /** Colchetes, array(...), list(...) e o corpo do match já usam "=>". */
    private function usaChaves(int $i): bool
    {
        $t = $this->tokens[$i];
        $anterior = $this->anterior($i);
        if ($t->is('[')) {
            return true;
        }
        if ($t->is('(')) {
            return $anterior !== null && $this->tokens[$anterior]->is([T_ARRAY, T_LIST]);
        }
        if (!$t->is('{') || $anterior === null || !isset($this->abertura[$anterior])) {
            return false;
        }
        $palavra = $this->anterior($this->abertura[$anterior]);

        return $palavra !== null && $this->tokens[$palavra]->is(T_MATCH);
    }

    /** Onde começa a função cuja seta é $seta, ou null se a seta é outra coisa. */
    private function inicioDaFuncao(int $seta, bool $podeSerChave): ?int
    {
        $i = $this->anterior($seta);
        if ($i === null) {
            return null;
        }

        if ($this->tokens[$i]->is(T_VARIABLE)) {
            return !$podeSerChave && $this->comecaExpressao($i) ? $i : null;
        }

        // "(...): Tipo =>"
        $comRetorno = false;
        if (!$this->ehFecha($i)) {
            while ($i !== null && $this->tokens[$i]->is(self::TIPO)) {
                $i = $this->anterior($i);
            }
            $i = $i !== null && $this->tokens[$i]->is(':') ? $this->anterior($i) : null;
            $comRetorno = true;
        }
        if ($i === null || !$this->ehFecha($i)) {
            return null;
        }

        $abre = $this->abertura[$i];
        if (!$this->comecaExpressao($abre)) {
            return null; // "f($x) =>" e "fn ($x) =>"
        }

        // Entre parênteses pode haver uma chave comum, como em [($a) => 1].
        return $podeSerChave || $comRetorno
            ? ($this->saoParametros($abre, $i) ? $abre : null)
            : $abre;
    }

    /** Lista vazia, com vírgula ou com tipo: não pode ser uma expressão entre parênteses. */
    private function saoParametros(int $abre, int $fecha): bool
    {
        $primeiro = $this->proximo($abre);
        if ($primeiro === $fecha) {
            return true;
        }
        $nivel = 0;
        for ($i = $primeiro; $i !== null && $i < $fecha; $i = $this->proximo($i)) {
            $t = $this->tokens[$i];
            $nivel += $t->is(['(', '[', '{']) ? 1 : ($t->is([')', ']', '}']) ? -1 : 0);
            if ($nivel === 0 && $t->is(',')) {
                return true;
            }
            if ($t->is(T_VARIABLE)) {
                $antes = $this->tokens[$this->anterior($i)];
                $depois = $this->tokens[$this->proximo($i)];

                return $antes->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_ARRAY, T_CALLABLE, ']'])
                    || $depois->is([':', ',']);
            }
        }

        return false;
    }

    private function comecaExpressao(int $i): bool
    {
        $anterior = $this->anterior($i);

        return $anterior !== null && $this->tokens[$anterior]->is(self::ANTES);
    }

    private function ehFecha(int $i): bool
    {
        return $this->tokens[$i]->is(')') && ($this->abertura[$i] ?? -1) >= 0;
    }

    private function anterior(int $i): ?int
    {
        while (--$i >= 0) {
            if (!$this->tokens[$i]->isIgnorable()) {
                return $i;
            }
        }

        return null;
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
}
