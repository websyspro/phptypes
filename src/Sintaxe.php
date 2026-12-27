<?php

declare(strict_types=1);

/** Confere só a sintaxe de um .php comum, com as regras do PHP que está rodando. */
final class Sintaxe
{
    public static function conferir(string $fonte): void
    {
        $fonte .= "\n"; // na última linha, o erro também passa para a de baixo
        $erro = self::erro($fonte);
        if ($erro !== null) {
            throw self::faltaPontoEVirgula($fonte, $erro->getLine())
                ?? new ErroDeCompilacao($erro->getMessage(), $erro->getLine());
        }
    }

    private static function erro(string $fonte): ?CompileError
    {
        try {
            PhpToken::tokenize($fonte, TOKEN_PARSE);

            return null;
        } catch (CompileError $e) {
            return $e;
        }
    }

    /** Sem o ";", o PHP acusa a linha de baixo. Se um ";" na de cima resolve, o erro é lá. */
    private static function faltaPontoEVirgula(string $fonte, int $linha): ?ErroDeCompilacao
    {
        $ultimo = self::ultimoAntesDaLinha($fonte, $linha);
        if ($ultimo === null) {
            return null;
        }
        $novo = self::erro(substr_replace($fonte, ';', $ultimo->pos + strlen($ultimo->text), 0));

        return $novo === null || $novo->getLine() > $linha
            ? ErroDeCompilacao::em("falta ';' no fim da linha", $ultimo)
            : null;
    }

    private static function ultimoAntesDaLinha(string $fonte, int $linha): ?PhpToken
    {
        $ultimo = null;
        foreach (PhpToken::tokenize($fonte) as $t) {
            if ($t->line >= $linha) {
                break;
            }
            $ultimo = $t->isIgnorable() ? $ultimo : $t;
        }

        return $ultimo;
    }
}
