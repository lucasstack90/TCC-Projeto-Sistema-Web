<?php

namespace Models;

use Core\Model;

/**
 * Ajustes do caixa: orçamento mensal por categoria (tabela orcamentos) e
 * saldo inicial (tabela saldo_inicial, linha única).
 */
final class Caixa extends Model
{
    protected string $tabela = 'orcamentos';
    protected string $chave = 'categoria';

    /** { "Veterinário": 600, ... } com todas as categorias (as sem valor ficam 0). */
    public function orcamento(): array
    {
        $valores = array_fill_keys(Despesa::CATEGORIAS, 0.0);
        foreach ($this->db()->query('SELECT categoria, valor FROM orcamentos') as $l) {
            $valores[$l['categoria']] = (float) $l['valor'];
        }
        return $valores;
    }

    public function salvarOrcamento(array $valores, ?int $usuarioId): void
    {
        $stmt = $this->db()->prepare(
            'INSERT INTO orcamentos (categoria, valor, atualizado_por) VALUES (:c, :v, :u)
             ON DUPLICATE KEY UPDATE valor = VALUES(valor), atualizado_por = VALUES(atualizado_por)'
        );
        foreach ($valores as $categoria => $valor) {
            $stmt->execute([':c' => $categoria, ':v' => round((float) $valor, 2), ':u' => $usuarioId]);
        }
    }

    /** { amount, date } */
    public function saldoInicial(): array
    {
        $l = $this->db()->query('SELECT valor, data FROM saldo_inicial WHERE id = 1')->fetch();
        return ['amount' => $l ? (float) $l['valor'] : 0.0, 'date' => (string) ($l['data'] ?? '')];
    }

    public function salvarSaldoInicial(float $valor, ?string $data, ?int $usuarioId): void
    {
        $stmt = $this->db()->prepare(
            'INSERT INTO saldo_inicial (id, valor, data, atualizado_por) VALUES (1, :v, :d, :u)
             ON DUPLICATE KEY UPDATE valor = VALUES(valor), data = VALUES(data), atualizado_por = VALUES(atualizado_por)'
        );
        $stmt->execute([':v' => round($valor, 2), ':d' => $data ?: null, ':u' => $usuarioId]);
    }
}
