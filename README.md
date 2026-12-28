# tphp

PHP com tipos no estilo do TypeScript, compilado para PHP vanilla.

```php
$teste: Cliente[] = [new Cliente('Ana')];

function buscar($letra: string): Cliente[] { /* ... */ }

// Funções curtas sem "fn". Aqui $c já é Cliente, porque $teste é Cliente[].
array_filter($teste, $c => $c->nome === 'Ana');
array_filter($teste, (Cliente $c) => $c->nome === 'Ana');
```

## Instalar

```
composer require --dev websyspro/phptypes
```

| Comando | O que faz |
|---|---|
| `php vendor/bin/php-type src/Cliente.php saida.php` | Compila um arquivo |
| `php vendor/bin/php-type --build` | Monta a pasta `dist` do projeto, pronta para enviar |

Para ter tipos nos `.php` e no PHP dos `.html`, ponha na pasta do projeto um `phptypes.json`:

```json
{ "tipos": true }
```

Os originais nunca são trocados: o PHP comum sai na `dist` ou na pasta de `--saida`. O `vendor` não é compilado. Sem o `phptypes.json`, só os arquivos `.tphp` têm tipos.

A `dist` leva os `.php`, os `composer.*`, o CSS, as imagens e o resto que o projeto usa. Ficam de fora os `.tphp`, o `phptypes.json`, o `vendor`,
os arquivos com senhas, como `.env`, e os de ferramentas, como `.github`. Com erro, ela fica como estava. Em um site, monte o `vendor` nela:

```
composer install --no-dev --working-dir=dist
```

Precisa do PHP 8.1 ou mais novo no PATH. Se ele estiver em outro lugar, informe o caminho em `tphp.php`, nas configurações do VS Code.

## No editor

Em arquivos `.tphp`, e nos `.php` pela IDE PHPTypes: cores, erros de sintaxe e de tipo enquanto você digita, e sugestões de tudo que é do PHP: palavras (`require`, `foreach`), funções com os parâmetros, constantes, tipos e classes. Escolher uma classe de outro namespace escreve o `use`. Em um `require`, aparecem os arquivos. Depois de `->` e `::` vêm os membros, com as classes do projeto, do PHP instalado e do `vendor` (pelos mapas do Composer).

F2 em cima de uma classe troca o nome dela no projeto todo, e o do arquivo, se for igual. Renomear o arquivo no Explorer troca o da classe. Nomes dentro de textos, como `'App\\Cliente'`, não mudam.

## Todas as opções

```
php php-type --build [pasta] [--ignorar-tipos]
php php-type arquivo [saida.php] [--ignorar-tipos] [--projeto=pasta] [--saida=pasta]
```

As outras classes vêm da pasta mais próxima com `phptypes.json`, `composer.json`, `package.json` ou `.git`, ou da indicada em `--projeto`.

Com uma pasta no lugar do arquivo, compila os `.tphp` dela, com o `.php` ao lado, substituindo o que existir. Com `"tipos": true`, compila também os `.php` e `.html`, e precisa do `--saida` ou do `--build`. Se houver erro de sintaxe ou de tipo, mostra os erros, não gera nada e sai com código 1. Com `--ignorar-tipos`, gera mesmo com erros de tipo. Com `--saida`, os `.php` vão para outra pasta, com as mesmas subpastas do projeto; com um arquivo só, é preciso dizer também o `--projeto`.

## Desenvolvimento

```
npm test            testes do servidor e da checagem de tipos
php empacotar.php   gera o .vsix
```
