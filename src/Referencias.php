<?php

declare(strict_types=1);

/** Um nome que não dá para trocar; a mensagem vai para a pessoa. */
final class NomeRecusado extends Exception
{
}

/**
 * Acha todos os lugares de um arquivo que citam uma classe pelo nome.
 *
 * Referência: de/ate (bytes do último pedaço do nome), texto (esse pedaço), classe (nome completo)
 * declara (é a declaração dela), importa (está em um use) e local (o nome curto que ela ocupa no arquivo, ou null em nomes com barra e no PHPDoc).
 */
final class Referencias
{
    private const NOMES = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];
    /** Depois destes, sem "::" em seguida, o nome é de constante, função ou membro. */
    private const ANTES_DE_OUTRA_COISA = [
        T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NAMESPACE, T_AS, T_GOTO,
        T_RETURN, T_ECHO, T_PRINT, T_CASE, T_DOUBLE_ARROW, T_BOOLEAN_AND, T_BOOLEAN_OR, T_COALESCE, T_IS_EQUAL,
        T_IS_IDENTICAL, T_IS_NOT_EQUAL, T_IS_NOT_IDENTICAL, T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL, T_SPACESHIP,
        T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_STRING, '=', '[', '.', '+', '-', '*', '/', '%', '<', '>', '!', '@',
    ];
    private const TAGS = 'param|var|return|throws|property(?:-read|-write)?|mixin|see|uses|extends|implements|use|template(?:-covariant)?\s+\w+\s+of';
    private const RESERVADOS = [
        'abstract', 'and', 'array', 'as', 'bool', 'break', 'callable', 'case', 'catch', 'class', 'clone', 'const', 'continue',
        'declare', 'default', 'die', 'do', 'echo', 'else', 'elseif', 'empty', 'enddeclare', 'endfor', 'endforeach', 'endif',
        'endswitch', 'endwhile', 'enum', 'eval', 'exit', 'extends', 'false', 'final', 'finally', 'float', 'fn', 'for', 'foreach',
        'function', 'global', 'goto', 'if', 'implements', 'include', 'include_once', 'instanceof', 'insteadof', 'int', 'interface',
        'isset', 'iterable', 'list', 'match', 'mixed', 'namespace', 'never', 'new', 'null', 'object', 'or', 'parent', 'print',
        'private', 'protected', 'public', 'readonly', 'require', 'require_once', 'return', 'self', 'static', 'string', 'switch',
        'throw', 'trait', 'true', 'try', 'unset', 'use', 'var', 'void', 'while', 'xor', 'yield',
    ];

    /** @var list<array{de: int, ate: int, texto: string, classe: string, declara: bool, importa: bool, local: ?string}> */
    public array $lista = [];
    public readonly Declaracoes $declaracoes;
    private readonly Escopo $escopo;
    /** @var PhpToken[] */
    private array $tokens;

    public function __construct(private readonly string $fonte)
    {
        $this->escopo = new Escopo($fonte);
        $this->declaracoes = new Declaracoes($this->escopo);
        $this->tokens = $this->escopo->tokens;

        for ($i = 0, $n = count($this->tokens); $i < $n; $i++) {
            $t = $this->tokens[$i];
            if ($t->is(T_USE) && $this->escopo->escopoEm($t->pos) === 0) {
                $i = $this->lerUse($i + 1);
            } elseif ($t->is(self::NOMES) && ($this->ehDeclaracao($i) || $this->ehClasse($i))) {
                $this->anotar($t->pos, $t->text, $this->declaracoes->nomeCompleto($t->text, $t->pos), declara: $this->ehDeclaracao($i));
            }
        }
        $this->lerDocs();
    }

    public static function nomeValido(string $nome): bool
    {
        return preg_match('/^[A-Za-z_\x80-\xff][\w\x80-\xff]*$/', $nome) === 1
            && !in_array(strtolower($nome), self::RESERVADOS, true);
    }

    public static function curto(string $classe): string
    {
        return substr($classe, strrpos($classe, '\\') + 1);
    }

    /** A referência que está sob o cursor, ou null. */
    public function em(int $posicao): ?array
    {
        foreach ($this->lista as $r) {
            if ($posicao >= $r['de'] && $posicao <= $r['ate']) {
                return $r;
            }
        }

        return null;
    }

    /**
     * Onde trocar o nome da classe neste arquivo.
     * @return list<array{de: int, ate: int}>
     */
    public function trocas(string $classe, string $novo, string $arquivo): array
    {
        $antigo = self::curto($classe);
        $trocas = [];
        $ocupa = false; // o nome novo passa a valer sozinho neste arquivo?
        foreach ($this->lista as $r) {
            // Quem usa um apelido ("use A\B as C") continua com ele.
            if (strcasecmp($r['classe'], $classe) === 0 && strcasecmp($r['texto'], $antigo) === 0) {
                $trocas[] = ['de' => $r['de'], 'ate' => $r['ate']];
                $ocupa = $ocupa || ($r['local'] !== null && strcasecmp($r['local'], $antigo) === 0);
            }
        }
        if ($ocupa) {
            foreach ($this->lista as $r) {
                if ($r['local'] !== null && strcasecmp($r['local'], $novo) === 0 && strcasecmp($r['classe'], $classe) !== 0) {
                    throw new NomeRecusado("$arquivo já usa outra classe chamada $novo.");
                }
            }
        }

        return $trocas;
    }

    private function anotar(int $pos, string $nome, string $classe, string|false|null $local = false, bool $declara = false, bool $importa = false): void
    {
        $texto = self::curto("\\$nome");
        $ate = $pos + strlen($nome);
        $this->lista[] = [
            'de' => $ate - strlen($texto), 'ate' => $ate, 'texto' => $texto, 'classe' => $classe,
            'declara' => $declara, 'importa' => $importa,
            'local' => $local === false ? (str_contains($nome, '\\') ? null : $nome) : $local,
        ];
    }

    private function ehDeclaracao(int $i): bool
    {
        return $i > 0 && $this->tokens[$i - 1]->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])
            && !($i > 1 && $this->tokens[$i - 2]->is(T_DOUBLE_COLON));
    }

    private function ehClasse(int $i): bool
    {
        $antes = $this->tokens[$i - 1] ?? null;
        $depois = $this->tokens[$i + 1] ?? null;
        if ($antes?->is([T_NEW, T_INSTANCEOF, T_EXTENDS, T_IMPLEMENTS, T_INSTEADOF, T_ATTRIBUTE])) {
            return true;
        }
        if ($antes?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])) {
            return false;
        }
        if ($depois?->is(T_DOUBLE_COLON)) {
            return true;
        }
        if ($depois?->is('(')) {
            return $antes?->is(',') && $this->emAtributo($i); // senão, é uma chamada de função
        }
        if ($depois?->is([':', T_AS]) // argumento com nome, rótulo, "metodo as outro"
            || ($antes?->is('(') && $depois?->is([')', ','])) // f(CONSTANTE, 1)
            || ($depois?->is('=') && $antes?->is([T_CONST, ',', '('])) // const A = 1, B = 2; declare(x=1)
        ) {
            return false;
        }

        return $antes !== null && !$antes->is(self::ANTES_DE_OUTRA_COISA) && !$antes->is(self::NOMES);
    }

    /** Está direto em "#[A, B(1)]"? */
    private function emAtributo(int $i): bool
    {
        for ($i--; $i >= 0; $i--) {
            if (isset($this->escopo->abertura[$i])) {
                $i = $this->escopo->abertura[$i];
            } elseif (isset($this->escopo->par[$i])) {
                return $this->tokens[$i]->is(T_ATTRIBUTE);
            }
        }

        return false;
    }

    /** use A\B, C as D; use E\{F, G as H}; Devolve onde termina. */
    private function lerUse(int $i): int
    {
        $prefixo = '';
        $nome = null; // token do nome que está sendo lido
        $apelido = null;
        $outraCoisa = $grupoDeOutraCoisa = false; // "use function" e "use const"
        $guardar = function () use (&$prefixo, &$nome, &$apelido, &$outraCoisa, &$grupoDeOutraCoisa): void {
            if ($nome !== null && !$outraCoisa && !$grupoDeOutraCoisa) {
                $classe = '\\' . ltrim($prefixo . $nome->text, '\\');
                $this->anotar($nome->pos, $nome->text, $classe, $apelido === null ? self::curto($classe) : null, importa: true);
                if ($apelido !== null) {
                    $this->anotar($apelido->pos, $apelido->text, $classe, importa: true);
                }
            }
            $nome = $apelido = null;
            $outraCoisa = false;
        };

        for (; isset($this->tokens[$i]) && !$this->tokens[$i]->is(';'); $i++) {
            $t = $this->tokens[$i];
            if ($t->is([T_FUNCTION, T_CONST])) {
                $outraCoisa = true;
            } elseif ($t->is(T_AS)) {
                $apelido = $this->tokens[++$i] ?? null;
            } elseif ($t->is('{')) {
                $prefixo = ($nome?->text ?? '') . '\\';
                $grupoDeOutraCoisa = $outraCoisa;
                $nome = null;
                $outraCoisa = false;
            } elseif ($t->is([',', '}'])) {
                $guardar();
            } elseif ($t->is(self::NOMES)) {
                $nome = $t;
            } elseif (!$t->is(T_NS_SEPARATOR)) {
                break; // código incompleto
            }
        }
        $guardar();

        return $i;
    }

    /** Só os tipos das tags: uma palavra igual no meio da explicação não é a classe. */
    private function lerDocs(): void
    {
        $tipo = '(?:\S|(?<=[,|:&<({])[ \t]+|[ \t]+(?=[|&>)}]))+';
        foreach (PhpToken::tokenize($this->fonte) as $t) {
            if (!$t->is(T_DOC_COMMENT)) {
                continue;
            }
            preg_match_all('/@(?:phpstan-|psalm-)?(?:(?:' . self::TAGS . ")\s+\K$tipo|method\s+\K[^\n]*?\)(?=[^)\n]*$))/m", $t->text, $trechos, PREG_OFFSET_CAPTURE);
            foreach ($trechos[0] as [$trecho, $inicio]) {
                preg_match_all('/(?<![\w\x80-\xff\\\\$:-])\\\\?[A-Za-z_\x80-\xff][\w\x80-\xff]*(?:\\\\[\w\x80-\xff]+)*(?!\()/', $trecho, $nomes, PREG_OFFSET_CAPTURE);
                foreach ($nomes[0] as [$nome, $onde]) {
                    $this->anotar($t->pos + $inicio + $onde, $nome, $this->declaracoes->nomeCompleto($nome, $t->pos), null);
                }
            }
        }
    }
}
