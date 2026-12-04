<?php

namespace Models;

use Core\Config;
use Core\Model;

/**
 * Links de "Esqueci minha senha" (tabela senha_redefinicoes).
 *
 * O código do link tem 256 bits aleatórios e vai só no e-mail; o banco guarda
 * o sha256 dele. O link vale uma vez, por "senha.link_minutos" (config), e pedir
 * outro invalida os anteriores. As contas de tempo usam o relógio do MySQL.
 */
final class RedefinicaoSenha extends Model
{
    protected string $tabela = 'senha_redefinicoes';

    private static function hashDe(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Quantos links a conta recebeu na última hora (limite contra spam). */
    public function pedidosNaUltimaHora(int $usuarioId): int
    {
        $stmt = $this->db()->prepare(
            'SELECT COUNT(*) FROM senha_redefinicoes WHERE usuario_id = :u AND criado_em > NOW() - INTERVAL 1 HOUR'
        );
        $stmt->execute([':u' => $usuarioId]);
        return (int) $stmt->fetchColumn();
    }

    /** Cria um link novo (invalida os anteriores) e devolve o código para o e-mail. */
    public function gerar(int $usuarioId): string
    {
        $this->invalidar($usuarioId);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $minutos = max(5, (int) Config::get('senha.link_minutos', 60));
        $this->db()->prepare(
            'INSERT INTO senha_redefinicoes (usuario_id, token_hash, expira_em)
             VALUES (:u, :h, NOW() + INTERVAL :m MINUTE)'
        )->execute([':u' => $usuarioId, ':h' => self::hashDe($token), ':m' => $minutos]);
        // Faxina: links vencidos há mais de um dia não servem para nada.
        $this->db()->exec('DELETE FROM senha_redefinicoes WHERE expira_em < NOW() - INTERVAL 1 DAY');
        return $token;
    }

    /** Link válido (não usado, não vencido, conta ativa)? Devolve o pedido com o usuário. */
    public function valido(string $token): ?array
    {
        if ($token === '' || strlen($token) > 100) {
            return null;
        }
        $stmt = $this->db()->prepare(
            'SELECT r.id, r.usuario_id, u.nome, u.email
               FROM senha_redefinicoes r JOIN usuarios u ON u.id = r.usuario_id
              WHERE r.token_hash = :h AND r.usado_em IS NULL AND r.expira_em > NOW() AND u.ativo = 1
              LIMIT 1'
        );
        $stmt->execute([':h' => self::hashDe($token)]);
        return $stmt->fetch() ?: null;
    }

    /** Marca o link como usado (só funciona uma vez: devolve false se já foi). */
    public function usar(int $id): bool
    {
        $stmt = $this->db()->prepare('UPDATE senha_redefinicoes SET usado_em = NOW() WHERE id = :id AND usado_em IS NULL');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() === 1;
    }

    /** Invalida todos os links ainda abertos da conta. */
    public function invalidar(int $usuarioId): void
    {
        $this->db()->prepare(
            'UPDATE senha_redefinicoes SET usado_em = NOW() WHERE usuario_id = :u AND usado_em IS NULL'
        )->execute([':u' => $usuarioId]);
    }
}
