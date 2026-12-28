<?php

declare(strict_types=1);

/**
 * Classes e funções de todos os arquivos do projeto.
 *
 * Ao ler a pasta, só anota os nomes que cada arquivo declara. A análise completa de um
 * arquivo acontece quando alguém procura um desses nomes.
 */
final class Projeto
{
    private const IGNORAR = ['vendor', 'node_modules'];
    private const TAMANHO_MAXIMO = 1_000_000;

    /** @var string[] */
    private array $pastas = [];
    /** @var array<string, Vendor> chave da pasta => vendor */
    private array $vendors = [];
    /** @var array<string, true> classes já procuradas no vendor */
    private array $procuradas = [];
    /**
     * Só os nomes: guardar as Declaracoes prenderia na memória todos os tokens do projeto.
     * @var array<string, array{classes: string[], funcoes: string[], versao: string}> chave do arquivo => o que ele declara
     */
    private array $arquivos = [];
    /** @var array<string, string> chave => caminho dos arquivos ainda não analisados */
    private array $pendentes = [];
    /** @var array<string, array<string, true>> "classe nome" ou "function nome" => chaves dos arquivos */
    private array $ondeEsta = [];
    /** @var array<string, list<array>> chave do arquivo ainda não analisado => nomes que ele declara */
    private array $declarados = [];
    /** @var array<string, array<string, array>> nome em minúsculas => [chave => classe] */
    private array $classes = [];
    /** @var array<string, array{tipo: string, parametros: list<array>}> nome em minúsculas => função */
    private array $funcoes = [];

    public function lerPasta(string $pasta, bool $comSubpastas = true): void
    {
        if (!is_dir($pasta)) {
            return;
        }
        $this->pastas[] = self::chave(rtrim($pasta, '/\\')) . '/';
        foreach ($this->percorrer($pasta, $comSubpastas) as $caminho) {
            $this->lerArquivo($caminho);
        }
    }

    /**
     * Os .php e .tphp da pasta, sem vendor, node_modules e pastas ocultas.
     * @return Generator<string>
     */
    public function percorrer(string $pasta, bool $comSubpastas = true): Generator
    {
        $filtro = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($pasta, FilesystemIterator::SKIP_DOTS),
            function (SplFileInfo $f): bool {
                if (!$f->isDir()) {
                    return true;
                }
                if ($f->getFilename() === 'vendor') {
                    $this->lerVendor(str_replace('\\', '/', $f->getPathname()));
                }

                return $f->getFilename()[0] !== '.' && !in_array($f->getFilename(), self::IGNORAR, true)
                    && !self::daIde($f->getPathname() . '/');
            },
        );
        $arquivos = new RecursiveIteratorIterator(
            $filtro,
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
        $arquivos->setMaxDepth($comSubpastas ? -1 : 0);
        foreach ($arquivos as $arquivo) {
            if (preg_match('/\.(tphp|php)$/i', $arquivo->getFilename())) {
                yield $arquivo->getPathname();
            }
        }
    }

    private function lerVendor(string $pasta): void
    {
        $this->procuradas = [];
        unset($this->vendors[self::chave($pasta)]);
        if (Vendor::existeEm($pasta)) {
            $vendor = new Vendor($pasta);
            $this->vendors[self::chave($pasta)] = $vendor;
            foreach ($vendor->arquivos as $arquivo) {
                if (is_file($arquivo)) {
                    $this->anotar($arquivo, (string) file_get_contents($arquivo));
                }
            }
        }
    }

    /** O texto do arquivo, ou null se for grande demais ou não der para ler. */
    public static function fonte(string $caminho): ?string
    {
        $fonte = is_file($caminho) && filesize($caminho) <= self::TAMANHO_MAXIMO ? file_get_contents($caminho) : false;

        return $fonte === false ? null : $fonte;
    }

    private function externo(string $chave): bool
    {
        foreach ($this->vendors as $pasta => $_) {
            if (str_starts_with($chave, "$pasta/")) {
                return true;
            }
        }

        return false;
    }

    /** Lê do disco; se o arquivo sumiu, esquece o que ele declarava. */
    public function lerArquivo(string $caminho): void
    {
        $caminho = str_replace('\\', '/', $caminho);
        if (preg_match('~^(.+/vendor)/composer/autoload_\w+\.php$~', $caminho, $m)) {
            $this->lerVendor($m[1]); // composer install ou update
        }
        if (!preg_match('/\.(tphp|php)$/i', $caminho) || $this->ignorado($caminho) || self::daIde($caminho)) {
            return;
        }

        $this->remover($caminho);
        if (str_ends_with(strtolower($caminho), '.tphp')) {
            $this->remover(substr($caminho, 0, -4) . 'php');
        }
        // O .php ao lado de um .tphp é o resultado da compilação: vale o original.
        $gerado = str_ends_with(strtolower($caminho), '.php') && is_file(substr($caminho, 0, -3) . 'tphp');
        if (!$gerado && is_file($caminho) && filesize($caminho) <= self::TAMANHO_MAXIMO) {
            $fonte = file_get_contents($caminho);
            if ($fonte !== false) {
                $this->anotar($caminho, $fonte);
            }
        }
    }

    private function anotar(string $caminho, string $fonte): void
    {
        $chave = self::chave($caminho);
        $this->pendentes[$chave] = $caminho;
        preg_match_all('/\b(class|interface|trait|enum|function)\s+&?\s*([\w\x80-\xff]+)/i', $fonte, $achados, PREG_SET_ORDER);
        foreach ($achados as [, $palavra, $nome]) {
            $especie = strtolower($palavra) === 'function' ? 'function' : 'classe';
            $this->ondeEsta[$especie . ' ' . strtolower($nome)][$chave] = true;
        }
    }

    /** Analisa os arquivos que podem declarar esse nome. */
    private function carregar(string $especie, string $nome): void
    {
        $curto = strtolower(substr($nome, (int) strrpos("\\$nome", '\\')));
        foreach ($this->ondeEsta["$especie $curto"] ?? [] as $chave => $_) {
            $caminho = $this->pendentes[$chave] ?? null;
            if ($caminho !== null) {
                $fonte = is_file($caminho) ? file_get_contents($caminho) : false;
                $this->atualizar($caminho, new Declaracoes(new Escopo($fonte === false ? '' : $fonte)));
            }
        }
    }

    /** Devolve se alguma declaração mudou desde a última leitura. */
    public function atualizar(string $caminho, Declaracoes $declaracoes): bool
    {
        $chave = self::chave($caminho);
        $semPosicao = array_map(
            fn (array $c) => array_diff_key($c, ['de' => 0, 'ate' => 0, 'corpo' => 0]),
            array_filter($declaracoes->classes, fn (string $nome) => !str_contains($nome, '@'), ARRAY_FILTER_USE_KEY),
        );
        $versao = md5(serialize([$semPosicao, $declaracoes->funcoes]));
        $mudou = $versao !== ($this->arquivos[$chave]['versao'] ?? null);

        $this->remover($caminho);
        $this->arquivos[$chave] = [
            'classes' => array_keys($declaracoes->classes),
            'funcoes' => array_keys($declaracoes->funcoes),
            'versao' => $versao,
            'nomes' => array_merge(
                array_map(fn (string $nome, array $c) => [
                    'tipo' => 'classe', 'nome' => $nome, 'abstrata' => $c['abstrata'],
                    'especie' => $c['interface'] ? 'interface' : ($c['trait'] ? 'trait' : ($c['enum'] ? 'enum' : 'classe')),
                ], array_keys($declaracoes->classes), $declaracoes->classes),
                array_map(
                    fn (string $nome) => ['tipo' => 'funcao', 'nome' => $nome, 'abstrata' => false, 'especie' => ''],
                    array_keys($declaracoes->funcoes),
                ),
            ),
        ];
        $externa = $this->externo($chave);
        foreach ($declaracoes->classes as $nome => $classe) {
            $classe['externa'] = $externa;
            $classe['arquivo'] = $caminho;
            if (!str_contains($nome, '@')) {
                $this->classes[strtolower($nome)][$chave] = $classe;
            }
        }
        foreach ($declaracoes->funcoes as $nome => $funcao) {
            $this->funcoes[strtolower($nome)] = $funcao + ['externa' => $externa, 'arquivo' => $caminho];
        }

        return $mudou;
    }

    public function remover(string $caminho): void
    {
        $chave = self::chave($caminho);
        unset($this->pendentes[$chave], $this->declarados[$chave]);
        $antigas = $this->arquivos[$chave] ?? ['classes' => [], 'funcoes' => []];
        unset($this->arquivos[$chave]);
        foreach ($antigas['classes'] as $nome) {
            unset($this->classes[strtolower($nome)][$chave]);
        }
        foreach ($antigas['funcoes'] as $nome) {
            unset($this->funcoes[strtolower($nome)]);
        }
    }

    /**
     * Nomes completos do que o projeto declara, filtrados pelo nome curto.
     * @param 'classe'|'funcao' $tipo
     * @return array<string, array{nome: string, especie: string, abstrata: bool, externa: bool}>
     */
    public function nomes(string $tipo, string $filtro): array
    {
        $achados = [];
        foreach (array_keys($this->arquivos + $this->pendentes) as $chave) {
            $chave = (string) $chave;
            if (isset($this->pendentes[$chave])) {
                $this->declarados[$chave] ??= self::declaradosEm(self::fonte($this->pendentes[$chave]) ?? '');
            }
            foreach ($this->arquivos[$chave]['nomes'] ?? $this->declarados[$chave] as $d) {
                if ($d['tipo'] === $tipo && !str_contains($d['nome'], '@')
                    && preg_match($filtro, substr($d['nome'], strrpos($d['nome'], '\\') + 1)) === 1
                ) {
                    $achados[strtolower($d['nome'])] ??= $d + ['externa' => $this->externo($chave)];
                }
            }
        }

        return $achados;
    }

    /** @return string[] nomes completos das classes dos pacotes instalados */
    public function nomesDoVendor(): array
    {
        return array_merge(...array_map(fn (Vendor $v) => $v->nomes(), array_values($this->vendors)));
    }

    /** Só os nomes de classes e funções, bem mais rápido que analisar o arquivo. */
    private static function declaradosEm(string $fonte): array
    {
        $declarados = [];
        $ns = '';
        $nivel = 0;
        $classeEm = null; // nível das chaves da classe em volta
        $entrou = false;
        $tokens = array_values(array_filter(PhpToken::tokenize($fonte), fn (PhpToken $t) => !$t->isIgnorable()));
        foreach ($tokens as $i => $t) {
            $antes = $tokens[$i - 1] ?? null;
            $depois = $tokens[$i + 1] ?? null;
            if ($t->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $nivel++;
                $entrou = $entrou || $classeEm === $nivel - 1;
            } elseif ($t->is('}')) {
                $nivel--;
                if ($entrou && $nivel === $classeEm) {
                    $classeEm = null;
                    $entrou = false;
                }
            } elseif ($t->is(T_NAMESPACE) && $depois?->is([T_STRING, T_NAME_QUALIFIED, '{'])) {
                $ns = $depois->is('{') ? '' : "\\$depois->text";
            } elseif ($classeEm === null && $t->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && !$antes?->is(T_DOUBLE_COLON)) {
                $classeEm = $nivel;
                if ($depois?->is(T_STRING)) {
                    $declarados[] = [
                        'tipo' => 'classe', 'nome' => "$ns\\$depois->text",
                        'abstrata' => $antes?->is(T_ABSTRACT) || ($tokens[$i - 2] ?? null)?->is(T_ABSTRACT),
                        'especie' => $t->is(T_CLASS) ? 'classe' : strtolower($t->text),
                    ];
                }
            } elseif ($classeEm === null && $t->is(T_FUNCTION) && !$antes?->is(T_USE)) {
                $nome = $depois?->text === '&' ? ($tokens[$i + 2] ?? null) : $depois;
                if ($nome?->is(T_STRING)) {
                    $declarados[] = ['tipo' => 'funcao', 'nome' => "$ns\\$nome->text", 'abstrata' => false, 'especie' => ''];
                }
            }
        }

        return $declarados;
    }

    public function funcao(string $nome): ?array
    {
        $this->carregar('function', $nome);

        return $this->funcoes[strtolower($nome)] ?? null;
    }

    /** O arquivo aberto tem preferência sobre outro que declare a mesma classe. */
    public function classe(string $nome, Declaracoes $aqui): ?array
    {
        if (isset($aqui->classes[$nome])) {
            return $aqui->classes[$nome];
        }

        $this->carregar('classe', $nome);

        $chave = strtolower($nome);
        if (($this->classes[$chave] ?? []) === [] && !isset($this->procuradas[$chave])) {
            $this->procuradas[$chave] = true;
            foreach ($this->vendors as $vendor) {
                $arquivo = $vendor->arquivoDa($nome);
                if ($arquivo !== null && filesize($arquivo) <= self::TAMANHO_MAXIMO) {
                    $this->atualizar($arquivo, new Declaracoes(new Escopo((string) file_get_contents($arquivo))));
                    break;
                }
            }
        }

        return array_values($this->classes[$chave] ?? [])[0] ?? Nativas::classe($nome);
    }

    /**
     * Membros da classe, com os herdados. O primeiro encontrado vale.
     * @return array<string, array> "especie nome" => membro, com "dona" (de quem o membro é) e "origem" (onde está escrito: em um trait, é ele)
     */
    public function membros(string $nome, Declaracoes $aqui): array
    {
        $achados = [];
        $vistas = [];
        $mixins = [];
        $visitar = function (string $nome, ?string $dona) use (&$visitar, &$achados, &$vistas, &$mixins, $aqui): void {
            $classe = $this->classe($nome, $aqui);
            if ($classe === null || isset($vistas[$classe['nome']])) {
                return;
            }
            $vistas[$classe['nome']] = true;
            $dona ??= $classe['nome'];
            foreach ($classe['membros'] as $m) {
                $grupo = $m['especie'] === 'caso' ? 'constante' : $m['especie'];
                $chave = $grupo . ' ' . ($grupo === 'metodo' ? strtolower($m['nome']) : $m['nome']);
                $achados[$chave] ??= $m + ['dona' => $dona, 'origem' => $classe['nome']];
            }
            foreach ($classe['traits'] as $trait) {
                $visitar($trait, $dona); // os membros do trait passam a ser de quem usa
            }
            foreach (array_merge($classe['pais'], $classe['interfaces']) as $acima) {
                $visitar($acima, null);
            }
            array_push($mixins, ...$classe['mixins']);
        };
        $visitar($nome, null);

        // @mixin: os métodos públicos da outra classe, repassados por __call.
        while ($mixins !== []) {
            $mixin = array_shift($mixins);
            $antes = $achados;
            $visitar($mixin, null);
            foreach (array_diff_key($achados, $antes) as $chave => $m) {
                if ($m['visibilidade'] !== 'public') {
                    unset($achados[$chave]);
                    continue;
                }
                $m['tipo'] = Tipos::comStatic($m['tipo'], $mixin);
                $achados[$chave] = $m + ['mixin' => true];
            }
        }

        return $achados;
    }

    /**
     * A classe e tudo de que ela herda, em minúsculas.
     * @return array{nomes: array<string, true>, completo: bool} "completo" é falso se faltou conhecer alguma
     */
    public function ancestrais(string $nome, Declaracoes $aqui): array
    {
        $nomes = [];
        $completo = true;
        $fila = [$nome];
        while ($fila !== []) {
            $atual = array_pop($fila);
            if (isset($nomes[strtolower($atual)])) {
                continue;
            }
            $nomes[strtolower($atual)] = true;
            $classe = $this->classe($atual, $aqui);
            if ($classe !== null) {
                array_push($fila, ...$classe['pais'], ...$classe['interfaces']);
                $completo = $completo && !$classe['trait']; // o $this de um trait é de quem o usa
                foreach ($classe['membros'] as $m) {
                    if ($m['especie'] === 'metodo' && strtolower($m['nome']) === '__tostring') {
                        $nomes['\stringable'] = true; // o PHP acrescenta sozinho
                    }
                }
                if ($classe['enum']) {
                    array_push($fila, '\UnitEnum', '\BackedEnum');
                }
                continue;
            }
            $completo = false;
        }

        return ['nomes' => $nomes, 'completo' => $completo];
    }

    public function herda(string $filha, string $mae, Declaracoes $aqui): bool
    {
        $vistas = [];
        for ($c = $filha; $c !== null && !isset($vistas[$c]); $c = $this->classe($c, $aqui)['pais'][0] ?? null) {
            if (strcasecmp($c, $mae) === 0) {
                return true;
            }
            $vistas[$c] = true;
        }

        return false;
    }

    /** Está em uma pasta que a IDE gera, .phptypes ou dist? As classes de lá repetem as do projeto. */
    public static function daIde(string $caminho): bool
    {
        preg_match_all('~/(?:\.phptypes|dist)(?=/)~i', str_replace('\\', '/', $caminho), $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as [$nome, $em]) {
            if (is_file(substr($caminho, 0, $em + strlen($nome)) . '/.registro.json')) {
                return true;
            }
        }

        return false;
    }

    private function ignorado(string $caminho): bool
    {
        $chave = self::chave($caminho);
        foreach ($this->pastas as $pasta) {
            if (str_starts_with($chave, $pasta)) {
                $dentro = '/' . substr($chave, strlen($pasta));

                return (bool) preg_match('~/(' . implode('|', self::IGNORAR) . '|\.[^/]+)/~', $dentro);
            }
        }

        return false;
    }

    public static function chave(string $caminho): string
    {
        $caminho = str_replace('\\', '/', $caminho);

        return PHP_OS_FAMILY === 'Windows' ? strtolower($caminho) : $caminho;
    }
}
