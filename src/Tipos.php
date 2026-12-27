<?php

declare(strict_types=1);

/**
 * Operações sobre tipos escritos como texto.
 *
 * Depois de resolvido, um tipo tem classes com nome completo ("\App\Cliente[]|null").
 * '' significa "não sei".
 */
final class Tipos
{
    private const PRIMITIVOS = [
        'int', 'float', 'string', 'bool', 'array', 'mixed', 'object', 'iterable', 'callable',
        'null', 'void', 'never', 'true', 'false', 'static',
    ];

    /** Lê o tipo de uma tag ("@var", "@return") ou de "@param Tipo $nome". */
    public static function doDoc(?string $doc, string $tag, string $variavel = ''): string
    {
        if ($doc === null) {
            return '';
        }
        $tipo = '((?:[^\s<>(){}]|(?<b><(?:[^<>]|(?&b))*>)|(?<p>\((?:[^()]|(?&p))*\))|(?<c>\{(?:[^{}]|(?&c))*\}))+)';
        $depois = $variavel === '' ? '' : '\s+(?:&|\.\.\.)*' . preg_quote($variavel, '/') . '\b';
        if (!preg_match("/@$tag\\s+$tipo$depois/", $doc, $m)) {
            return '';
        }

        // array<int, Cliente> e list<Cliente> viram Cliente[]; outros generics perdem o <...>.
        $t = preg_replace('/\{.*\}/s', '', $m[1]);
        do {
            $t = preg_replace_callback(
                '/([\w\\\\-]+)<([^<>]*)>/',
                function (array $g): string {
                    if (!preg_match('/(^|-)(array|list|iterable)$/i', $g[1])) {
                        return $g[1];
                    }
                    $partes = explode(',', $g[2]);

                    return self::lista(trim(end($partes)));
                },
                $t,
                -1,
                $trocas,
            );
        } while ($trocas > 0);

        return str_starts_with($t, '$') && $t !== '$this' ? '' : $t;
    }

    /** O PHPDoc detalha o tipo nativo, mas às vezes esquece o null que ele permite. */
    public static function docOuNativo(string $doc, string $nativo): string
    {
        if ($doc === '') {
            return $nativo;
        }
        $null = in_array('null', array_map(strtolower(...), self::partes($nativo)), true);

        return $null ? self::unir($doc, 'null') : $doc;
    }

    /** Troca cada nome pelo resultado de $classe, menos os tipos primitivos. */
    public static function resolver(string $tipo, callable $classe): string
    {
        return preg_replace_callback(
            '/\$this|\\\\?[A-Za-z_\x80-\xff][\w\x80-\xff\\\\]*/',
            function (array $m) use ($classe): string {
                $nome = strtolower($m[0]);
                if ($nome === '$this') {
                    return 'static';
                }

                return in_array($nome, self::PRIMITIVOS, true) ? $nome : $classe($m[0]);
            },
            $tipo,
        );
    }

    /** @return string[] as alternativas de "A|B", sem "?" nem parênteses em volta */
    public static function partes(string $tipo): array
    {
        $partes = [];
        $nivel = 0;
        $atual = '';
        foreach (str_split($tipo . '|') as $c) {
            if ($nivel === 0 && ($c === '|' || $c === '&')) {
                $partes[] = $atual;
                $atual = '';
                continue;
            }
            $nivel += $c === '(' ? 1 : ($c === ')' ? -1 : 0);
            $atual .= $c;
        }

        $todas = [];
        foreach ($partes as $p) {
            if (str_starts_with($p, '?')) {
                array_push($todas, 'null', ...self::partes(substr($p, 1)));
            } elseif (str_starts_with($p, '(') && str_ends_with($p, ')')) {
                array_push($todas, ...self::partes(substr($p, 1, -1)));
            } elseif ($p !== '') {
                $todas[] = $p;
            }
        }

        return array_values(array_unique($todas));
    }

    public static function unir(string ...$tipos): string
    {
        $partes = array_unique(array_merge(...array_map(self::partes(...), array_values($tipos))));

        return implode('|', array_diff($partes, ['never']) ?: $partes);
    }

    /** Cliente[] => Cliente */
    public static function elemento(string $tipo): string
    {
        $itens = [];
        foreach (self::partes($tipo) as $p) {
            if (str_ends_with($p, '[]')) {
                $itens[] = substr($p, 0, -2);
            } elseif ($p === 'mixed') {
                $itens[] = $p;
            }
        }

        return $itens === [] ? '' : self::unir(...$itens);
    }

    /** Cliente|Pedido => (Cliente|Pedido)[] */
    public static function lista(string $tipo): string
    {
        return $tipo === '' ? 'array' : (count(self::partes($tipo)) > 1 ? "($tipo)[]" : $tipo . '[]');
    }

    public static function semNull(string $tipo): string
    {
        return implode('|', array_diff(self::partes($tipo), ['null']));
    }

    /** @return string[] nomes completos das classes do tipo */
    public static function classes(string $tipo): array
    {
        return array_values(array_filter(
            self::partes($tipo),
            fn (string $p) => $p[0] === '\\' && !str_ends_with($p, '[]'),
        ));
    }

    /** Troca "static" pela classe em que o membro foi usado. */
    public static function comStatic(string $tipo, string $classe): string
    {
        return preg_replace_callback('/(?<![\\\\\w])static(?![\\\\\w])/', fn () => $classe, $tipo);
    }

    /** Para mostrar: "\App\Cliente[]" => "Cliente[]" */
    public static function curto(string $tipo): string
    {
        $tipo = preg_replace('/\\\\class@\d+/', 'class', $tipo);

        return preg_replace('/\\\\?(?:[\w\x80-\xff]+\\\\)*([\w\x80-\xff]+)/', '$1', $tipo);
    }
}
