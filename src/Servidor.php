<?php

declare(strict_types=1);

/** Fala o Language Server Protocol: recebe o texto do editor, devolve erros e sugestões. */
final class Servidor
{
    private const METODO_DESCONHECIDO = -32601;
    private const ERRO_INTERNO = -32603;
    private const PEDIDO_RECUSADO = -32803;
    private const SEVERIDADE_ERRO = 1;
    private const ITEM_VARIAVEL = 6;
    private const ITEM_PALAVRA = 14;
    /** especie do membro => tipo de item no editor */
    private const ITENS = ['metodo' => 2, 'propriedade' => 10, 'caso' => 20, 'constante' => 21];
    private const TEXTO_COM_CURSOR = 2;
    /** Segundos por pedido de usos: o editor pede o resto depois, e as sugestões não esperam. */
    private const TEMPO_DOS_USOS = 0.15;

    /** @var array<string, string> uri => texto atual, mesmo sem salvar */
    private array $documentos = [];
    private bool $encerrando = false;
    private Projeto $projeto;
    /** @var string[] pastas a ler depois de iniciar */
    private array $pastas = [];
    /** Só existe depois do primeiro pedido. */
    private ?Usos $usos = null;

    /**
     * @param resource $entrada
     * @param resource $saida
     */
    public function __construct(private $entrada, private $saida)
    {
        $this->projeto = new Projeto();
    }

    public function rodar(): int
    {
        while (($mensagem = $this->ler()) !== null) {
            $metodo = $mensagem['method'] ?? '';
            if ($metodo === 'exit') {
                return $this->encerrando ? 0 : 1;
            }

            $resposta = [];
            try {
                $resposta['result'] = $this->atender($metodo, $mensagem['params'] ?? []);
            } catch (BadMethodCallException $e) {
                $resposta['error'] = ['code' => self::METODO_DESCONHECIDO, 'message' => $e->getMessage()];
            } catch (NomeRecusado $e) {
                $resposta['error'] = ['code' => self::PEDIDO_RECUSADO, 'message' => $e->getMessage()];
            } catch (Throwable $e) {
                fwrite(STDERR, "$e\n"); // um arquivo problemático não derruba o servidor
                $resposta['error'] = ['code' => self::ERRO_INTERNO, 'message' => $e->getMessage()];
            }

            if (isset($mensagem['id'], $mensagem['method'])) {
                $this->enviar(['id' => $mensagem['id']] + $resposta);
            }
        }

        return $this->encerrando ? 0 : 1;
    }

    private function atender(string $metodo, array $p): mixed
    {
        switch ($metodo) {
            case 'initialize':
                foreach ($p['workspaceFolders'] ?? [] as $pasta) {
                    $this->pastas[] = self::caminho($pasta['uri']);
                }

                return [
                    'capabilities' => [
                        'textDocumentSync' => 1, // o editor manda o texto inteiro a cada mudança
                        'completionProvider' => ['triggerCharacters' => ['$', '>', ':', '\\', '/', "'", '"']],
                        'hoverProvider' => true,
                        'referencesProvider' => true,
                        'definitionProvider' => true,
                        'renameProvider' => ['prepareProvider' => true],
                        'workspace' => ['fileOperations' => ['willRename' => [
                            'filters' => [['pattern' => ['glob' => '**/*.{tphp,php}', 'matches' => 'file']]],
                        ]]],
                    ],
                    'serverInfo' => ['name' => 'php-type-server'],
                ];
            case 'initialized':
                foreach (array_filter($this->pastas) as $pasta) {
                    $this->projeto->lerPasta($pasta);
                }

                return null;
            case 'workspace/didChangeWatchedFiles':
                foreach ($p['changes'] as $mudanca) {
                    // O texto aberto no editor vale mais que o do disco.
                    $caminho = self::caminho($mudanca['uri']);
                    if ($caminho !== null && !isset($this->documentos[$mudanca['uri']])) {
                        $this->projeto->lerArquivo($caminho);
                        $this->anotarUsosDoDisco($caminho);
                    }
                }
                $this->usos?->mudaramAsDeclaracoes();
                $this->diagnosticarAbertos();

                return null;
            case 'shutdown':
                $this->encerrando = true;

                return null;
            case 'textDocument/didOpen':
                $this->atualizar($p['textDocument']['uri'], $p['textDocument']['text']);

                return null;
            case 'textDocument/didChange':
                $this->atualizar($p['textDocument']['uri'], end($p['contentChanges'])['text']);

                return null;
            case 'textDocument/didClose':
                $uri = $p['textDocument']['uri'];
                unset($this->documentos[$uri]);
                $caminho = self::caminho($uri);
                if ($caminho === null) {
                    $this->projeto->remover($uri);
                    $this->usos?->remover($uri);
                } else {
                    $this->projeto->lerArquivo($caminho);
                    $this->anotarUsosDoDisco($caminho);
                }
                $this->publicar($uri, []);

                return null;
            case 'textDocument/completion':
                return $this->completar(
                    $p['textDocument']['uri'],
                    $p['position'],
                    $p['context']['triggerCharacter'] ?? '',
                );
            case 'textDocument/hover':
                return $this->explicar($p['textDocument']['uri'], $p['position']);
            case 'textDocument/definition':
                return $this->declaracao($p['textDocument']['uri'], $p['position']);
            case 'textDocument/references':
                return $this->referencias($p['textDocument']['uri'], $p['position']);
            case 'tphp/usos': // não é do LSP: o codeLens de lá não deixa responder em partes
                return $this->contarUsos($p['textDocument']['uri']);
            case 'textDocument/prepareRename':
                [$r, $texto] = $this->classeEm($p['textDocument']['uri'], $p['position']);

                return ['range' => $this->intervalo($texto, $r['de'], $r['ate']), 'placeholder' => $r['texto']];
            case 'textDocument/rename':
                [$r] = $this->classeEm($p['textDocument']['uri'], $p['position']);

                return ['documentChanges' => $this->renomearClasse($r['classe'], $p['newName'], true)];
            case 'workspace/willRenameFiles':
                $mudancas = [];
                foreach ($p['files'] as $arquivo) {
                    array_push($mudancas, ...$this->aoRenomearArquivo($arquivo['oldUri'], $arquivo['newUri']));
                }

                return $mudancas === [] ? null : ['documentChanges' => $mudancas];
        }

        throw new BadMethodCallException("Método não suportado: $metodo");
    }

    private function atualizar(string $uri, string $texto): void
    {
        $this->documentos[$uri] = $texto;
        if (self::ehGerado($uri)) {
            return; // as classes dele valem pelo .tphp ao lado
        }
        $escopo = new Escopo($texto);
        $mudou = $this->projeto->atualizar(self::caminho($uri) ?? $uri, new Declaracoes($escopo));
        $this->usos?->mudou($this->chaveDe($uri), $uri, $texto);
        $this->diagnosticar($uri, $escopo);
        if ($mudou) {
            $this->usos?->mudaramAsDeclaracoes();
            $this->diagnosticarAbertos($uri); // os outros arquivos podem usar o que mudou aqui
        }
    }

    private static function ehPhp(string $uri): bool
    {
        return str_ends_with(strtolower($uri), '.php');
    }

    /** É o .php que sai da compilação de um .tphp? A IDE os guarda em outras pastas. */
    private static function ehGerado(string $uri): bool
    {
        return self::ehPhp($uri)
            && (str_contains($uri, '/.phptypes/') || Projeto::daIde((string) self::caminho($uri)) || is_file(substr((string) self::caminho($uri), 0, -3) . 'tphp'));
    }

    private function diagnosticarAbertos(?string $menos = null): void
    {
        foreach ($this->documentos as $uri => $texto) {
            if ($uri !== $menos) {
                $this->diagnosticar($uri, new Escopo($texto));
            }
        }
    }

    private function diagnosticar(string $uri, Escopo $escopo): void
    {
        if (self::ehGerado($uri)) {
            return; // os erros dele aparecem no .tphp ao lado
        }
        $texto = $this->documentos[$uri];
        $erros = [];
        try {
            // Só confere tipos quando a sintaxe está certa: no meio da digitação seria ruído.
            foreach ($this->conferir($uri, $texto, $escopo) as $e) {
                $erros[] = [
                    'range' => $this->intervalo($texto, $e['de'], $e['ate']),
                    'severity' => self::SEVERIDADE_ERRO,
                    'source' => 'tphp',
                    'message' => $e['mensagem'],
                ];
            }
        } catch (ErroDeCompilacao $e) {
            $erros[] = [
                'range' => $this->intervaloDoErro($texto, $e),
                'severity' => self::SEVERIDADE_ERRO,
                'source' => 'tphp',
                'message' => $e->getMessage(),
            ];
        }
        $this->publicar($uri, $erros);
    }

    /** @return array[] erros de tipo; o de sintaxe sai como ErroDeCompilacao */
    private function conferir(string $uri, string $texto, Escopo $escopo): array
    {
        if (self::ehPhp($uri)) {
            Sintaxe::conferir($texto); // PHP comum não segue as regras de tipo do tphp

            return [];
        }
        (new Compilador($texto))->compilar();

        return (new Checagem($escopo, new Declaracoes($escopo), $this->projeto))->erros();
    }

    private function publicar(string $uri, array $erros): void
    {
        $this->enviar([
            'method' => 'textDocument/publishDiagnostics',
            'params' => ['uri' => $uri, 'diagnostics' => $erros],
        ]);
    }

    private function intervaloDoErro(string $texto, ErroDeCompilacao $e): array
    {
        if ($e->posicao !== null) {
            return $this->intervalo($texto, $e->posicao, $e->posicao + $e->tamanho);
        }

        // Só a linha é conhecida: marca a linha toda, sem o recuo.
        $linhas = explode("\n", $texto);
        $n = min($e->linha, count($linhas)) - 1;
        $inicio = strlen(implode("\n", array_slice($linhas, 0, $n))) + ($n > 0 ? 1 : 0);
        $recuo = strspn($linhas[$n], " \t");

        return $this->intervalo($texto, $inicio + $recuo, $inicio + max($recuo, strlen(rtrim($linhas[$n]))));
    }

    private function completar(string $uri, array $posicao, string $gatilho): array
    {
        $texto = $this->documentos[$uri] ?? '';
        $cursor = $this->paraByte($texto, $posicao);
        preg_match('/\$?[\w\x80-\xff]*$/D', substr($texto, 0, $cursor), $m);
        $intervalo = $this->intervalo($texto, $cursor - strlen($m[0]), $cursor);
        $comCifrao = str_starts_with($m[0], '$');

        $escopo = new Escopo($texto);
        $declaracoes = new Declaracoes($escopo);
        $sugestoes = new Sugestoes($texto, $cursor, self::caminho($uri), $escopo, $declaracoes, $this->projeto);
        $arquivos = $sugestoes->arquivos();
        if ($arquivos !== null) {
            return $this->paraLsp($arquivos, $texto);
        }
        if ($escopo->emTexto($cursor)) {
            return [];
        }
        $inferencia = new Inferencia($escopo, $declaracoes, $this->projeto);

        if (preg_match('/(->|::)\s*$/', substr($texto, 0, $cursor - strlen($m[0])), $acesso)) {
            $inicio = $cursor - strlen($m[0]) - strlen($acesso[0]) + 2;
            $membros = $inferencia->membrosEm($inicio) ?? [];

            $itens = $this->itensDeMembros($membros, $intervalo, $comCifrao, substr($texto, $cursor, 1) === '(');
            if (trim($acesso[0]) === '::' && !$comCifrao) {
                $itens[] = [
                    'label' => 'class', 'kind' => self::ITEM_PALAVRA, 'filterText' => 'class', 'sortText' => '~class',
                    'textEdit' => ['range' => $intervalo, 'newText' => 'class'],
                ];
            }

            return $itens;
        }
        if (in_array($gatilho, ['>', ':', '/', "'", '"'], true)) {
            return []; // era só um "=>", uma comparação, um "$x:" ou um texto
        }

        $itens = [];
        if (!$comCifrao) {
            ['itens' => $outros, 'variaveis' => $cabeVariavel] = $sugestoes->listar();
            $itens = $this->paraLsp($outros, $texto);
            if (!$cabeVariavel) {
                return $itens;
            }
        }
        foreach ($escopo->variaveisEm($cursor) as $nome => $declarado) {
            $tipo = $declarado ?: Tipos::curto($inferencia->variavelEm($nome, $cursor));
            $item = [
                'label' => $nome,
                'kind' => self::ITEM_VARIAVEL,
                'filterText' => $comCifrao ? $nome : substr($nome, 1),
                'sortText' => (preg_match('/^\$(_[A-Z]|GLOBALS$)/', $nome) ? '1' : '0') . $nome,
                'textEdit' => ['range' => $intervalo, 'newText' => $nome],
            ];
            if ($tipo !== '') {
                $item['detail'] = $tipo;
            }
            $itens[] = $item;
        }

        return $itens;
    }

    /** Troca as posições em bytes dos itens pelas do editor. */
    private function paraLsp(array $itens, string $texto): array
    {
        $intervalos = [];
        $edicao = function (array $e) use (&$intervalos, $texto): array {
            return ['range' => $intervalos["$e[de] $e[ate]"] ??= $this->intervalo($texto, $e['de'], $e['ate']), 'newText' => $e['newText']];
        };

        return array_map(function (array $i) use ($edicao): array {
            $i['textEdit'] = $edicao($i);
            if (isset($i['edicoes'])) {
                $i['additionalTextEdits'] = array_map($edicao, $i['edicoes']);
            }

            return array_diff_key($i, ['de' => 0, 'ate' => 0, 'newText' => 0, 'edicoes' => 0]);
        }, $itens);
    }

    // ---------------------------------------------------- assinatura e referências

    private function explicar(string $uri, array $posicao): ?array
    {
        $texto = $this->documentos[$uri] ?? '';
        $s = (new Simbolos($texto, $this->projeto))->em($this->paraByte($texto, $posicao));

        return $s === null ? null : [
            'contents' => [
                'kind' => 'markdown',
                'value' => implode("\n\n", array_map(fn (string $c) => "```php\n$c\n```", Simbolos::explicar($s))),
            ],
            'range' => $this->intervalo($texto, $s['de'], $s['ate']),
        ];
    }

    /** @return ?array{uri: string, range: array} null também quando o cursor já está na declaração */
    private function declaracao(string $uri, array $posicao): ?array
    {
        $texto = $this->documentos[$uri] ?? '';
        $aqui = new Simbolos($texto, $this->projeto);
        $s = $aqui->em($this->paraByte($texto, $posicao));
        $onde = $s === null ? null : $aqui->declaracaoDe($s);
        if ($onde === null) {
            return null;
        }
        // Um arquivo aberto que ainda não foi salvo é conhecido pelo endereço.
        $destino = $onde['arquivo'] === null ? $uri : (str_contains($onde['arquivo'], '://') ? $onde['arquivo'] : self::uri($onde['arquivo']));
        $doDestino = $this->textoDe($destino);
        $la = $doDestino === null ? null : new Simbolos($doDestino, $this->projeto);
        $lugar = $la?->lugarDe($onde['alvo']) ?? ($onde['classe'] === null ? null : $la?->lugarDe($onde['classe']));
        if ($lugar === null || ($this->chaveDe($destino) === $this->chaveDe($uri) && $lugar['de'] === $s['de'])) {
            return null;
        }

        return ['uri' => $destino, 'range' => $this->intervalo($doDestino, $lugar['de'], $lugar['ate'])];
    }

    /** @return array{itens: list<array{range: array, total: int, possiveis: int}>, completo: bool} */
    private function contarUsos(string $uri): array
    {
        $ate = microtime(true) + self::TEMPO_DOS_USOS;
        // Em um pacote, falta contar o que ele mesmo usa.
        if (!isset($this->documentos[$uri]) || self::ehGerado($uri) || str_contains($uri, '/vendor/')) {
            return ['itens' => [], 'completo' => true];
        }
        $texto = $this->documentos[$uri];
        $declarados = (new Simbolos($texto, $this->projeto))->declarados();
        if (!$this->usos()->preparar(array_column($declarados, 'alvo'), $ate)) {
            return ['itens' => [], 'completo' => false];
        }

        return ['completo' => true, 'itens' => array_map(function (array $d) use ($texto): array {
            $usos = $this->usos()->de($d['alvo']);
            $possiveis = count(array_filter(array_column($usos, 'possivel')));

            return ['range' => $this->intervalo($texto, $d['de'], $d['ate']), 'total' => count($usos) - $possiveis, 'possiveis' => $possiveis];
        }, $declarados)];
    }

    /** @return list<array{uri: string, range: array, trecho: string, possivel: bool}> */
    private function referencias(string $uri, array $posicao): array
    {
        $texto = $this->documentos[$uri] ?? '';
        $byte = $this->paraByte($texto, $posicao);
        $alvo = null;
        foreach ((new Simbolos($texto, $this->projeto))->declarados() as $d) {
            $alvo = $byte >= $d['de'] && $byte <= $d['ate'] ? $d['alvo'] : $alvo;
        }
        if ($alvo === null) {
            return [];
        }
        $this->usos()->preparar([$alvo], INF);
        $usos = $this->usos()->de($alvo);
        usort($usos, fn (array $a, array $b) => [$a['uri'], $a['de']] <=> [$b['uri'], $b['de']]);
        $textos = [];

        return array_map(function (array $u) use (&$textos): array {
            $textos[$u['uri']] ??= $this->textoDe($u['uri']) ?? '';

            $texto = $textos[$u['uri']];
            $inicio = (int) strrpos("\n" . substr($texto, 0, $u['de']), "\n");

            return [
                'uri' => $u['uri'], 'range' => $this->intervalo($texto, $u['de'], $u['ate']),
                'trecho' => trim(substr($texto, $inicio, strcspn($texto, "\n", $inicio))), 'possivel' => $u['possivel'],
            ];
        }, $usos);
    }

    private function usos(): Usos
    {
        if ($this->usos === null) {
            $this->usos = new Usos($this->projeto, $this->textoDe(...));
            foreach ($this->textos() as $chave => ['uri' => $uri, 'texto' => $texto]) {
                $this->usos->mudou((string) $chave, $uri, $texto);
            }
        }

        return $this->usos;
    }

    private function anotarUsosDoDisco(string $caminho): void
    {
        $uri = self::uri($caminho);
        $texto = $this->usos === null ? null : $this->textoDe($uri);
        if ($texto === null || !preg_match('/\.(tphp|php)$/i', $caminho) || self::ehGerado($uri)) {
            $this->usos?->remover(Projeto::chave($caminho));
        } else {
            $this->usos->mudou(Projeto::chave($caminho), $uri, $texto);
        }
    }

    private function chaveDe(string $uri): string
    {
        $caminho = self::caminho($uri);

        return $caminho === null ? $uri : Projeto::chave($caminho);
    }

    /** O do editor, ou o do disco sem a marca de UTF-8 do começo, que o editor não conta. */
    private function textoDe(string $uri): ?string
    {
        $caminho = self::caminho($uri);
        $texto = $this->documentos[$uri] ?? ($caminho === null ? null : Projeto::fonte($caminho));

        return $texto === null ? null : preg_replace('/^\xEF\xBB\xBF/', '', $texto);
    }

    // ----------------------------------------------------------- renomear classe

    /** @return array{array, string} a referência sob o cursor e o texto do arquivo */
    private function classeEm(string $uri, array $posicao): array
    {
        $texto = $this->documentos[$uri] ?? '';
        $referencias = new Referencias($texto);
        $r = $referencias->em($this->paraByte($texto, $posicao));
        if ($r === null) {
            throw new NomeRecusado('Por enquanto, só dá para renomear classes.');
        }
        $this->conferirClasse($r['classe'], $referencias->declaracoes);
        if (strcasecmp($r['texto'], Referencias::curto($r['classe'])) !== 0) {
            throw new NomeRecusado("$r[texto] é outro nome para " . Referencias::curto($r['classe']) . '. Renomeie onde a classe aparece com o nome dela.');
        }

        return [$r, $texto];
    }

    private function conferirClasse(string $classe, Declaracoes $aqui): void
    {
        $achada = $this->projeto->classe($classe, $aqui);
        if ($achada === null) {
            throw new NomeRecusado('Não encontrei onde ' . Referencias::curto($classe) . ' é declarada.');
        }
        if ($achada['nativa'] || $achada['externa']) {
            throw new NomeRecusado(Referencias::curto($classe) . ($achada['nativa'] ? ' é do próprio PHP.' : ' é de um pacote do Composer.'));
        }
    }

    /** Se o arquivo tem o nome da classe que declara, a classe acompanha o nome novo. */
    private function aoRenomearArquivo(string $de, string $para): array
    {
        [$antigo, $novo] = [self::caminho($de), self::caminho($para)];
        if ($antigo === null || $novo === null || !preg_match('/\.(tphp|php)$/i', $antigo) || !preg_match('/\.(tphp|php)$/i', $novo)) {
            return [];
        }
        $nome = preg_replace('/\.\w+$/', '', basename($antigo));
        $nomeNovo = preg_replace('/\.\w+$/', '', basename($novo));
        $texto = $this->textos()[Projeto::chave($antigo)]['texto'] ?? null;
        if ($texto === null || $nome === $nomeNovo || !Referencias::nomeValido($nomeNovo)) {
            return [];
        }
        foreach ((new Declaracoes(new Escopo($texto)))->classes as $classe => $_) {
            if (strcasecmp(Referencias::curto($classe), $nome) === 0) {
                return $this->renomearClasse($classe, $nomeNovo, false);
            }
        }

        return [];
    }

    /**
     * @param bool $comArquivo troca também o nome do arquivo, se ele tem o nome da classe
     * @return list<array> no formato documentChanges do LSP
     */
    private function renomearClasse(string $classe, string $novo, bool $comArquivo): array
    {
        if (!Referencias::nomeValido($novo)) {
            throw new NomeRecusado("$novo não serve como nome de classe.");
        }
        $antigo = Referencias::curto($classe);
        $nova = substr($classe, 0, -strlen($antigo)) . $novo;
        if (strcasecmp($antigo, $novo) !== 0 && $this->projeto->classe($nova, new Declaracoes(new Escopo(''))) !== null) {
            throw new NomeRecusado("Já existe a classe $novo.");
        }

        $edicoes = [];
        $arquivos = [];
        foreach ($this->textos() as ['uri' => $uri, 'texto' => $texto]) {
            if (stripos($texto, $antigo) === false) {
                continue;
            }
            $referencias = new Referencias($texto);
            $nomeDoArquivo = basename(rawurldecode($uri));
            $trocas = $referencias->trocas($classe, $novo, $nomeDoArquivo);
            if ($trocas !== []) {
                $edicoes[] = [
                    'textDocument' => ['uri' => $uri, 'version' => null],
                    'edits' => array_map(
                        fn (array $t) => ['range' => $this->intervalo($texto, $t['de'], $t['ate']), 'newText' => $novo],
                        $trocas,
                    ),
                ];
            }
            $declara = array_filter(array_keys($referencias->declaracoes->classes), fn (string $c) => strcasecmp($c, $classe) === 0);
            if ($comArquivo && $declara !== [] && preg_match('/^(.+)(\.\w+)$/', $nomeDoArquivo, $m) && $m[1] === $antigo) {
                $arquivos[] = ['kind' => 'rename', 'oldUri' => $uri, 'newUri' => substr($uri, 0, strrpos($uri, '/') + 1) . rawurlencode($novo . $m[2])];
            }
        }

        return array_merge($edicoes, $arquivos);
    }

    /**
     * O texto atual de cada arquivo do projeto: o do editor, se estiver aberto. Sem os .php gerados.
     * @return array<string, array{uri: string, texto: string}> por chave do caminho
     */
    private function textos(): array
    {
        $textos = [];
        foreach ($this->documentos as $uri => $texto) {
            if (self::ehGerado($uri)) {
                continue;
            }
            $caminho = self::caminho($uri);
            $textos[$caminho === null ? $uri : Projeto::chave($caminho)] = ['uri' => $uri, 'texto' => $texto];
        }
        foreach (array_filter($this->pastas) as $pasta) {
            foreach ((new Projeto())->percorrer($pasta) as $caminho) {
                $gerado = str_ends_with(strtolower($caminho), '.php') && is_file(substr($caminho, 0, -3) . 'tphp');
                $chave = Projeto::chave($caminho);
                if (!$gerado && !isset($textos[$chave])) {
                    $texto = Projeto::fonte($caminho);
                    if ($texto !== null) {
                        // O editor não conta a marca de UTF-8 do começo.
                        $textos[$chave] = ['uri' => self::uri($caminho), 'texto' => preg_replace('/^\xEF\xBB\xBF/', '', $texto)];
                    }
                }
            }
        }

        return $textos;
    }

    private static function uri(string $caminho): string
    {
        return 'file:///' . implode('/', array_map(rawurlencode(...), explode('/', ltrim(str_replace('\\', '/', $caminho), '/'))));
    }

    private function itensDeMembros(array $membros, array $intervalo, bool $comCifrao, bool $temParenteses): array
    {
        $itens = [];
        foreach ($membros as $m) {
            $estatica = $m['especie'] === 'propriedade' && $m['estatico'];
            if ($comCifrao && !$estatica) {
                continue;
            }
            $nome = ($estatica ? '$' : '') . $m['nome'];
            $item = [
                'label' => $nome,
                'kind' => self::ITENS[$m['especie']],
                'filterText' => $estatica && !$comCifrao ? $m['nome'] : $nome,
                'sortText' => $nome,
                'detail' => Tipos::curto($m['tipo']),
                'textEdit' => ['range' => $intervalo, 'newText' => $nome],
            ];
            if ($m['especie'] === 'metodo') {
                $item['labelDetails'] = ['detail' => '(' . implode(', ', array_column($m['parametros'], 'nome')) . ')'];
                if (!$temParenteses) {
                    $item['insertTextFormat'] = self::TEXTO_COM_CURSOR;
                    $item['textEdit']['newText'] = $m['parametros'] === [] ? "$nome()" : "$nome($0)";
                }
            }
            $itens[] = $item;
        }

        return $itens;
    }

    /** file:///d%3A/pasta/a.tphp => d:/pasta/a.tphp; null para arquivo ainda sem nome. */
    private static function caminho(string $uri): ?string
    {
        if (!str_starts_with($uri, 'file://')) {
            return null;
        }
        $caminho = rawurldecode(substr($uri, 7));

        return preg_match('~^/[A-Za-z]:~', $caminho) ? substr($caminho, 1) : $caminho;
    }

    // ------------------------------------------- posições (LSP conta em UTF-16)

    private function intervalo(string $texto, int $de, int $ate): array
    {
        return ['start' => $this->paraPosicao($texto, $de), 'end' => $this->paraPosicao($texto, $ate)];
    }

    private function paraPosicao(string $texto, int $byte): array
    {
        $antes = substr($texto, 0, $byte);
        $quebra = strrpos($antes, "\n");
        $coluna = 0;
        foreach ($this->caracteres(substr($antes, $quebra === false ? 0 : $quebra + 1)) as $c) {
            $coluna += strlen($c) === 4 ? 2 : 1;
        }

        return ['line' => substr_count($antes, "\n"), 'character' => $coluna];
    }

    private function paraByte(string $texto, array $posicao): int
    {
        $byte = 0;
        for ($n = $posicao['line']; $n > 0; $n--) {
            $quebra = strpos($texto, "\n", $byte);
            if ($quebra === false) {
                return strlen($texto);
            }
            $byte = $quebra + 1;
        }

        $fim = strpos($texto, "\n", $byte);
        $linha = substr($texto, $byte, ($fim === false ? strlen($texto) : $fim) - $byte);
        $coluna = 0;
        foreach ($this->caracteres($linha) as $c) {
            if ($coluna >= $posicao['character']) {
                break;
            }
            $coluna += strlen($c) === 4 ? 2 : 1;
            $byte += strlen($c);
        }

        return $byte;
    }

    /** @return string[] */
    private function caracteres(string $texto): array
    {
        return preg_split('//u', $texto, -1, PREG_SPLIT_NO_EMPTY) ?: str_split($texto);
    }

    // ------------------------------------------------------------- transporte

    private function ler(): ?array
    {
        $tamanho = 0;
        while (($linha = fgets($this->entrada)) !== false && trim($linha) !== '') {
            if (stripos($linha, 'Content-Length:') === 0) {
                $tamanho = (int) trim(substr($linha, 15));
            }
        }
        if ($linha === false || $tamanho === 0) {
            return null;
        }

        $corpo = '';
        while (strlen($corpo) < $tamanho) {
            $parte = fread($this->entrada, $tamanho - strlen($corpo));
            if ($parte === false || $parte === '') {
                return null;
            }
            $corpo .= $parte;
        }

        return json_decode($corpo, true, 512, JSON_THROW_ON_ERROR);
    }

    private function enviar(array $mensagem): void
    {
        $json = json_encode(
            ['jsonrpc' => '2.0'] + $mensagem,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );
        fwrite($this->saida, 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json);
        fflush($this->saida);
    }
}
