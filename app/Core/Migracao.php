<?php

namespace Core;

use PDO;
use PDOException;
use Throwable;

/**
 * Atualização automática do banco de dados.
 *
 * Sempre que o arquivo database/schema.sql muda (um git pull com novas tabelas
 * ou colunas), o sistema aplica o arquivo sozinho na próxima requisição, sem
 * precisar importar nada no phpMyAdmin. Os dados existentes são mantidos: o
 * schema.sql só cria o que falta (CREATE TABLE IF NOT EXISTS, ADD COLUMN IF NOT
 * EXISTS, INSERT IGNORE...).
 *
 * Como funciona:
 *  1. Cria o banco, se ele ainda não existir.
 *  2. Compara o hash do schema.sql com o último aplicado (tabela schema_versao).
 *  3. Se mudou, executa os comandos do arquivo um a um. Um comando que falhar é
 *     anotado em storage/logs/migracao.log e os demais continuam.
 *  4. Confere coluna por coluna as tabelas do schema.sql e adiciona as que
 *     faltarem. Isso cobre o MySQL (que não aceita "ADD COLUMN IF NOT EXISTS",
 *     só o MariaDB aceita) e qualquer comando que tenha falhado no passo 3.
 *
 * Pode ser desligado em config/config.php ('banco' => ['atualizar_automaticamente' => false]).
 */
final class Migracao
{
    private const TRAVA = 'pawsafe_migracao';

    /** Chamado no início de cada requisição. Nunca interrompe o sistema. */
    public static function garantir(): void
    {
        if (!Config::get('banco.atualizar_automaticamente', true)) {
            return;
        }
        try {
            self::criarBancoSeFaltar();
            $db = Database::conexao();
            $hash = self::hashDoArquivo();
            if ($hash === null || self::hashAplicado($db) === $hash) {
                return;
            }
            self::executar();
        } catch (Throwable $e) {
            self::log('Atualização automática não concluída: ' . $e->getMessage());
        }
    }

    /**
     * Aplica o schema.sql e sincroniza as colunas. Devolve o resumo:
     * ['comandos' => n, 'falhas' => [...], 'colunas' => ['tabela.coluna', ...]].
     */
    public static function executar(bool $forcar = false): array
    {
        $resumo = ['comandos' => 0, 'falhas' => [], 'colunas' => []];
        $arquivo = self::arquivo();
        if (!is_file($arquivo)) {
            return $resumo;
        }
        $db = Database::conexao();

        // Só uma requisição por vez aplica as mudanças; as outras esperam.
        $trava = (int) $db->query("SELECT GET_LOCK('" . self::TRAVA . "', 30)")->fetchColumn();
        try {
            $hash = sha1_file($arquivo);
            if (!$forcar && $trava === 1 && self::hashAplicado($db) === $hash) {
                return $resumo; // outra requisição acabou de aplicar
            }

            $sql = (string) file_get_contents($arquivo);
            foreach (self::dividirComandos($sql) as $comando) {
                if (preg_match('/^(CREATE\s+DATABASE|USE)\b/i', $comando)) {
                    continue; // o banco já é o da configuração
                }
                $resumo['comandos']++;
                try {
                    $db->exec($comando);
                } catch (PDOException $e) {
                    $resumo['falhas'][] = $e->getMessage();
                    self::log("Comando ignorado: {$e->getMessage()}\n    " . self::resumir($comando));
                }
            }

            $resumo['colunas'] = self::sincronizarColunas($db, $sql);
            self::gravarHash($db, $hash);

            self::log(sprintf(
                'schema.sql aplicado: %d comandos, %d com erro, %d colunas adicionadas%s.',
                $resumo['comandos'],
                count($resumo['falhas']),
                count($resumo['colunas']),
                $resumo['colunas'] ? ' (' . implode(', ', $resumo['colunas']) . ')' : ''
            ));
        } finally {
            if ($trava === 1) {
                $db->query("SELECT RELEASE_LOCK('" . self::TRAVA . "')");
            }
        }
        return $resumo;
    }

    // ------------------------------------------------------------------ banco

    private static function arquivo(): string
    {
        return App::raiz() . '/database/schema.sql';
    }

    private static function hashDoArquivo(): ?string
    {
        $arquivo = self::arquivo();
        return is_file($arquivo) ? sha1_file($arquivo) : null;
    }

    /** Se o banco configurado não existe (erro 1049), cria-o vazio. */
    private static function criarBancoSeFaltar(): void
    {
        try {
            Database::conexao();
            return;
        } catch (Throwable $e) {
            $origem = $e->getPrevious();
            if (!$origem instanceof PDOException || !str_contains($origem->getMessage(), '1049')) {
                return; // outro problema (MySQL desligado, senha errada): erro normal
            }
        }
        $cfg = Config::get('banco');
        $dsn = sprintf('mysql:host=%s;port=%s;charset=%s', $cfg['host'], $cfg['porta'], $cfg['charset']);
        $pdo = new PDO($dsn, $cfg['usuario'], $cfg['senha'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $nome = str_replace('`', '', $cfg['nome']);
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$nome}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        self::log("Banco \"{$nome}\" criado.");
    }

    private static function hashAplicado(PDO $db): ?string
    {
        try {
            $valor = $db->query('SELECT hash FROM schema_versao WHERE id = 1')->fetchColumn();
            return $valor === false ? null : (string) $valor;
        } catch (PDOException) {
            return null; // tabela ainda não existe
        }
    }

    private static function gravarHash(PDO $db, string $hash): void
    {
        $db->exec('CREATE TABLE IF NOT EXISTS schema_versao (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            hash CHAR(40) NOT NULL,
            aplicado_em DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $st = $db->prepare('INSERT INTO schema_versao (id, hash, aplicado_em) VALUES (1, ?, NOW())
            ON DUPLICATE KEY UPDATE hash = VALUES(hash), aplicado_em = VALUES(aplicado_em)');
        $st->execute([$hash]);
    }

    // ------------------------------------------------------------- colunas

    /**
     * Para cada CREATE TABLE do arquivo, adiciona as colunas que a tabela
     * existente não tem. Devolve a lista "tabela.coluna" do que foi adicionado.
     */
    private static function sincronizarColunas(PDO $db, string $sql): array
    {
        $adicionadas = [];
        $existentes = [];
        $st = $db->query('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()');
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$tabela, $coluna]) {
            $existentes[strtolower($tabela)][strtolower($coluna)] = true;
        }

        foreach (self::dividirComandos($sql) as $comando) {
            if (!preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?\s*\(/i', $comando, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            $tabela = $m[1][0];
            if (!isset($existentes[strtolower($tabela)])) {
                continue; // a tabela não existe (o CREATE falhou): nada a sincronizar
            }
            $inicio = $m[0][1] + strlen($m[0][0]);
            $corpo = self::conteudoDosParenteses($comando, $inicio);

            foreach (self::dividirNoNivelZero($corpo) as $definicao) {
                $definicao = trim($definicao);
                if ($definicao === '' || preg_match('/^(PRIMARY|UNIQUE|KEY|INDEX|CONSTRAINT|FOREIGN|CHECK|FULLTEXT|SPATIAL)\b/i', $definicao)) {
                    continue;
                }
                if (!preg_match('/^`?(\w+)`?\s+/', $definicao, $c)) {
                    continue;
                }
                $coluna = $c[1];
                if (isset($existentes[strtolower($tabela)][strtolower($coluna)])) {
                    continue;
                }
                try {
                    $db->exec("ALTER TABLE `{$tabela}` ADD COLUMN {$definicao}");
                    $existentes[strtolower($tabela)][strtolower($coluna)] = true;
                    $adicionadas[] = "{$tabela}.{$coluna}";
                } catch (PDOException $e) {
                    self::log("Não foi possível adicionar {$tabela}.{$coluna}: {$e->getMessage()}");
                }
            }
        }
        return $adicionadas;
    }

    /** Texto entre o parêntese aberto em $inicio-1 e o fechamento correspondente. */
    private static function conteudoDosParenteses(string $texto, int $inicio): string
    {
        $nivel = 1;
        $aspas = null;
        $n = strlen($texto);
        for ($i = $inicio; $i < $n; $i++) {
            $ch = $texto[$i];
            if ($aspas !== null) {
                if ($ch === '\\') { $i++; continue; }
                if ($ch === $aspas) { $aspas = null; }
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') { $aspas = $ch; continue; }
            if ($ch === '(') { $nivel++; }
            if ($ch === ')' && --$nivel === 0) {
                return substr($texto, $inicio, $i - $inicio);
            }
        }
        return substr($texto, $inicio);
    }

    /** Divide por vírgulas que não estão dentro de parênteses nem de aspas. */
    private static function dividirNoNivelZero(string $texto): array
    {
        $partes = [];
        $atual = '';
        $nivel = 0;
        $aspas = null;
        $n = strlen($texto);
        for ($i = 0; $i < $n; $i++) {
            $ch = $texto[$i];
            if ($aspas !== null) {
                $atual .= $ch;
                if ($ch === '\\' && $i + 1 < $n) { $atual .= $texto[++$i]; continue; }
                if ($ch === $aspas) { $aspas = null; }
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') { $aspas = $ch; }
            elseif ($ch === '(') { $nivel++; }
            elseif ($ch === ')') { $nivel--; }
            elseif ($ch === ',' && $nivel === 0) { $partes[] = $atual; $atual = ''; continue; }
            $atual .= $ch;
        }
        $partes[] = $atual;
        return $partes;
    }

    // ------------------------------------------------------------- arquivo

    /**
     * Separa o arquivo SQL em comandos: divide no ";" fora de aspas e remove os
     * comentários (-- ..., # ... e /* ... *\/).
     */
    public static function dividirComandos(string $sql): array
    {
        $comandos = [];
        $atual = '';
        $aspas = null;
        $n = strlen($sql);
        for ($i = 0; $i < $n; $i++) {
            $ch = $sql[$i];
            $prox = $i + 1 < $n ? $sql[$i + 1] : '';

            if ($aspas !== null) {
                $atual .= $ch;
                if ($ch === '\\' && $aspas !== '`') { $atual .= $prox; $i++; continue; }
                if ($ch === $aspas) {
                    if ($prox === $aspas) { $atual .= $prox; $i++; continue; } // '' dentro da string
                    $aspas = null;
                }
                continue;
            }
            if ($ch === '-' && $prox === '-' && ($i + 2 >= $n || ctype_space($sql[$i + 2]))) {
                $fim = strpos($sql, "\n", $i);
                $i = $fim === false ? $n : $fim;
                $atual .= "\n";
                continue;
            }
            if ($ch === '#') {
                $fim = strpos($sql, "\n", $i);
                $i = $fim === false ? $n : $fim;
                $atual .= "\n";
                continue;
            }
            if ($ch === '/' && $prox === '*') {
                $fim = strpos($sql, '*/', $i + 2);
                $i = $fim === false ? $n : $fim + 1;
                $atual .= ' ';
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') { $aspas = $ch; }
            if ($ch === ';') {
                if (trim($atual) !== '') { $comandos[] = trim($atual); }
                $atual = '';
                continue;
            }
            $atual .= $ch;
        }
        if (trim($atual) !== '') { $comandos[] = trim($atual); }
        return $comandos;
    }

    // ----------------------------------------------------------------- log

    private static function resumir(string $comando): string
    {
        $uma = preg_replace('/\s+/', ' ', $comando);
        return mb_strlen($uma) > 200 ? mb_substr($uma, 0, 200) . '...' : $uma;
    }

    private static function log(string $msg): void
    {
        $pasta = App::raiz() . '/storage/logs';
        if (!is_dir($pasta)) {
            @mkdir($pasta, 0775, true);
        }
        @file_put_contents($pasta . '/migracao.log', '[' . date('Y-m-d H:i:s') . "] {$msg}\n", FILE_APPEND);
    }
}
