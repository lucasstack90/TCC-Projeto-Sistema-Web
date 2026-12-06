<?php

namespace Models;

use Core\Model;

/**
 * Registro dos pedidos dos titulares atendidos (LGPD, art. 18): exportação e
 * anonimização. Guarda só o tipo do cadastro, o número, quem atendeu e quando.
 */
final class LgpdSolicitacao extends Model
{
    protected string $tabela = 'lgpd_solicitacoes';
    protected array $preenchivel = ['acao', 'titular_tipo', 'titular_id', 'observacao', 'usuario_id'];

    public function registrar(string $acao, string $titularTipo, int $titularId, ?string $observacao, ?int $usuarioId): void
    {
        $this->criar([
            'acao' => $acao, 'titular_tipo' => $titularTipo, 'titular_id' => $titularId,
            'observacao' => $observacao !== null && trim($observacao) !== '' ? mb_substr(trim($observacao), 0, 300) : null,
            'usuario_id' => $usuarioId,
        ]);
    }

    /** Os mais recentes primeiro. */
    public function listarParaApi(int $limite = 200): array
    {
        $stmt = $this->db()->prepare(
            'SELECT s.*, u.nome AS usuario_nome FROM lgpd_solicitacoes s
               LEFT JOIN usuarios u ON u.id = s.usuario_id
              ORDER BY s.criado_em DESC, s.id DESC LIMIT ' . max(1, $limite)
        );
        $stmt->execute();
        return array_map(fn (array $l): array => [
            'id'         => (int) $l['id'],
            'action'     => $l['acao'],
            'holderType' => $l['titular_tipo'],
            'holderId'   => (int) $l['titular_id'],
            'note'       => (string) ($l['observacao'] ?? ''),
            'user'       => (string) ($l['usuario_nome'] ?? ''),
            'at'         => $l['criado_em'],
        ], $stmt->fetchAll());
    }
}
