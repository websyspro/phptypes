<?php

declare(strict_types=1);

/**
 * O que é código com tipos: em um projeto com "tipos": true no phptypes.json, os .php e o PHP dentro dos .html.
 * Os .tphp são sempre, com ou sem o phptypes.json.
 */
final class Fonte
{
    public const CONFIGURACAO = 'phptypes.json';

    /** A pasta é de um projeto PHP Types? */
    public static function comTipos(string $pasta): bool
    {
        $texto = @file_get_contents($pasta . '/' . self::CONFIGURACAO);
        $dados = $texto === false ? null : json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $texto), true);

        return is_array($dados) && ($dados['tipos'] ?? null) === true;
    }

    /** O arquivo está em um projeto PHP Types? Vale o phptypes.json mais próximo; o vendor já vem pronto. */
    public static function doProjetoComTipos(string $caminho): bool
    {
        if (preg_match('~[/\\\\](vendor|node_modules)[/\\\\]~', $caminho)) {
            return false;
        }
        for ($pasta = dirname($caminho); ; $pasta = dirname($pasta)) {
            if (is_file("$pasta/" . self::CONFIGURACAO)) {
                return self::comTipos($pasta);
            }
            if ($pasta === dirname($pasta)) {
                return false;
            }
        }
    }

    /** Este arquivo é compilado? Um .php ao lado do seu .tphp foi gerado por ele; os que começam com ponto são de ferramentas. */
    public static function compila(string $caminho, bool $comTipos): bool
    {
        if (basename($caminho)[0] === '.') {
            return false;
        }

        return preg_match('/\.tphp$/i', $caminho) === 1
            || ($comTipos && preg_match('/\.(php|html?)$/i', $caminho) === 1 && !self::ehGerado($caminho));
    }

    public static function ehGerado(string $caminho): bool
    {
        return preg_match('/\.php$/i', $caminho) === 1 && is_file(substr($caminho, 0, -3) . 'tphp');
    }

    /** Só o .tphp muda de extensão: o endereço de uma página continua o mesmo. */
    public static function saida(string $caminho): string
    {
        return preg_match('/\.(php|html?)$/i', $caminho) ? $caminho : preg_replace('/\.[^.\/\\\\]+$/', '', $caminho) . '.php';
    }

    /** Um .html pode não ter PHP nenhum. */
    public static function temPhp(string $caminho, string $texto): bool
    {
        return !preg_match('/\.html?$/i', $caminho) || preg_match('/<\?(php\b|=)/i', $texto) === 1;
    }
}
