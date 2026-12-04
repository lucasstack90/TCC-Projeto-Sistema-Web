<?php

namespace Core;

use RuntimeException;

/**
 * Acesso à configuração (config/config.php).
 *
 * Config::get('banco')        -> todo o bloco "banco"
 * Config::get('banco.host')   -> um valor dentro do bloco (notação por ponto)
 *
 * Valores de config/config.local.php (se existir) substituem os do config.php.
 */
final class Config
{
    /** @var array<string,mixed> */
    private static array $dados = [];

    public static function carregar(string $arquivo): void
    {
        if (!is_file($arquivo)) {
            throw new RuntimeException('Arquivo de configuração não encontrado: ' . $arquivo);
        }
        self::$dados = require $arquivo;
        // config.local.php (opcional, fora do Git): senhas reais deste computador,
        // como a do e-mail. O que estiver nele substitui o valor do config.php.
        $local = dirname($arquivo) . '/config.local.php';
        if (is_file($local)) {
            self::$dados = array_replace_recursive(self::$dados, (array) require $local);
        }
    }

    public static function get(string $chave, mixed $padrao = null): mixed
    {
        $atual = self::$dados;
        foreach (explode('.', $chave) as $parte) {
            if (!is_array($atual) || !array_key_exists($parte, $atual)) {
                return $padrao;
            }
            $atual = $atual[$parte];
        }
        return $atual;
    }
}
