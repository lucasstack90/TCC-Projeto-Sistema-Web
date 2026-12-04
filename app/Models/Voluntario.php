<?php

namespace Models;

use Core\Model;

/**
 * Voluntários e equipe (tabela voluntarios).
 *
 * Habilidades, dias e turnos são colunas SET do MySQL: no banco ficam como
 * "Resgate,Transporte"; na API viram listas (["Resgate", "Transporte"]).
 */
final class Voluntario extends Model
{
    protected string $tabela = 'voluntarios';
    protected array $preenchivel = [
        'nome', 'email', 'telefone', 'funcao', 'status', 'habilidades', 'experiencia',
        'dias', 'turnos', 'observacoes', 'origem', 'consentimento', 'consentimento_em',
        'data_cadastro', 'criado_por', 'atualizado_por',
    ];

    public const STATUS = ['Interessado', 'Ativo', 'Inativo'];
    public const FUNCOES = ['Voluntário', 'Coordenação', 'Veterinário(a)', 'Administração'];
    public const HABILIDADES = ['Resgate', 'Cuidados e limpeza', 'Cuidados veterinários', 'Transporte', 'Lar temporário', 'Eventos e feiras', 'Redes sociais', 'Arrecadação'];
    public const DIAS = ['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'];
    public const TURNOS = ['Manhã', 'Tarde', 'Noite'];

    /**
     * Mudanças de situação permitidas e a permissão exigida em cada uma
     * (app/Core/Permissoes.php): a equipe aprova ou arquiva inscrições; inativar e
     * reativar quem já é da equipe é de quem gerencia voluntários.
     */
    public const TRANSICOES = [
        'Interessado' => ['Ativo' => 'voluntarios.aprovar', 'Inativo' => 'voluntarios.aprovar'],
        'Ativo'       => ['Inativo' => 'voluntarios.gerenciar'],
        'Inativo'     => ['Ativo' => 'voluntarios.gerenciar'],
    ];

    private const MAPA = [
        'name'       => 'nome',
        'email'      => 'email',
        'phone'      => 'telefone',
        'role'       => 'funcao',
        'experience' => 'experiencia',
        'notes'      => 'observacoes',
    ];

    public function paraApi(array $linha): array
    {
        $out = ['id' => (int) $linha['id']];
        foreach (self::MAPA as $api => $col) {
            $out[$api] = (string) ($linha[$col] ?? '');
        }
        $out['status']    = $linha['status'];
        $out['skills']    = self::lista($linha['habilidades'] ?? '');
        $out['days']      = self::lista($linha['dias'] ?? '');
        $out['shifts']    = self::lista($linha['turnos'] ?? '');
        $out['source']    = $linha['origem'];
        $out['consent']   = (bool) $linha['consentimento'];
        $out['createdAt'] = $linha['data_cadastro'];
        // Quantos resgates a pessoa atendeu (quem tem resgate não pode ser excluído).
        $out['rescues']   = (int) ($linha['resgates'] ?? 0);
        // Anonimizado (LGPD): fica só para o histórico dos resgates, sem edição.
        $out['anonymized'] = !empty($linha['anonimizado_em']);
        return $out;
    }

    /** Converte os campos da API para colunas (só os que vieram). */
    public function doApi(array $dados): array
    {
        $out = [];
        foreach (self::MAPA as $api => $col) {
            if (array_key_exists($api, $dados)) {
                $valor = trim((string) $dados[$api]);
                $out[$col] = $valor === '' && in_array($col, ['experiencia', 'observacoes'], true) ? null : $valor;
            }
        }
        if (isset($out['email'])) {
            $out['email'] = mb_strtolower($out['email']);
        }
        foreach (['skills' => 'habilidades', 'days' => 'dias', 'shifts' => 'turnos'] as $api => $col) {
            if (array_key_exists($api, $dados)) {
                $out[$col] = implode(',', array_values(array_unique((array) $dados[$api])));
            }
        }
        return $out;
    }

    /** Lista com o número de resgates de cada pessoa. */
    public function listarParaApi(): array
    {
        $sql = 'SELECT v.*, (SELECT COUNT(*) FROM resgates r WHERE r.responsavel_id = v.id) AS resgates
                  FROM voluntarios v ORDER BY v.nome';
        return array_map([$this, 'paraApi'], $this->db()->query($sql)->fetchAll());
    }

    public function umParaApi(int $id): ?array
    {
        $stmt = $this->db()->prepare(
            'SELECT v.*, (SELECT COUNT(*) FROM resgates r WHERE r.responsavel_id = v.id) AS resgates
               FROM voluntarios v WHERE v.id = :id'
        );
        $stmt->execute([':id' => $id]);
        $linha = $stmt->fetch();
        return $linha ? $this->paraApi($linha) : null;
    }

    /**
     * Só id, nome e situação de quem já é da equipe (sem contato): usado para
     * escolher o responsável de um resgate, por perfis que não veem os voluntários.
     */
    public function equipe(): array
    {
        $sql = "SELECT id, nome, status FROM voluntarios WHERE status <> 'Interessado' ORDER BY nome";
        return array_map(fn (array $l): array => [
            'id' => (int) $l['id'], 'name' => $l['nome'], 'status' => $l['status'],
        ], $this->db()->query($sql)->fetchAll());
    }

    /** { active, pending }: contagens para o painel, sem dado pessoal. */
    public function resumo(): array
    {
        $l = $this->db()->query(
            "SELECT SUM(status = 'Ativo') AS ativos, SUM(status = 'Interessado') AS interessados FROM voluntarios"
        )->fetch();
        return ['active' => (int) ($l['ativos'] ?? 0), 'pending' => (int) ($l['interessados'] ?? 0)];
    }

    public function emailEmUso(string $email, ?int $ignorarId = null): bool
    {
        $sql = 'SELECT id FROM voluntarios WHERE email = :email';
        $params = [':email' => mb_strtolower(trim($email))];
        if ($ignorarId) {
            $sql .= ' AND id <> :id';
            $params[':id'] = $ignorarId;
        }
        $stmt = $this->db()->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);
        return (bool) $stmt->fetch();
    }

    public function resgatesDe(int $id): int
    {
        $stmt = $this->db()->prepare('SELECT COUNT(*) FROM resgates WHERE responsavel_id = :id');
        $stmt->execute([':id' => $id]);
        return (int) $stmt->fetchColumn();
    }

    public function mudarStatus(int $id, string $status, ?int $usuarioId): void
    {
        $stmt = $this->db()->prepare('UPDATE voluntarios SET status = :s, atualizado_por = :u WHERE id = :id');
        $stmt->execute([':s' => $status, ':u' => $usuarioId, ':id' => $id]);
    }

    // ------------------------------------------------------------------
    // Direitos do titular (LGPD)
    // ------------------------------------------------------------------

    /** Tudo o que o sistema guarda da pessoa, para entregar a ela (exportação). */
    public function dadosPessoais(int $id): ?array
    {
        $linha = $this->encontrar($id);
        if (!$linha || !empty($linha['anonimizado_em'])) {
            return null;
        }
        $cadastro = $this->paraApi($linha);
        unset($cadastro['rescues'], $cadastro['anonymized']);
        $cadastro['consentAt'] = (string) ($linha['consentimento_em'] ?? '');

        $stmt = $this->db()->prepare(
            'SELECT id, data, bairro, cidade, etapa FROM resgates WHERE responsavel_id = :id ORDER BY data, id'
        );
        $stmt->execute([':id' => $id]);
        return [
            'cadastro' => $cadastro,
            'resgatesSobSuaResponsabilidade' => array_map(fn (array $r): array => [
                'codigo' => sprintf('RES-%04d', $r['id']), 'data' => $r['data'],
                'local' => trim($r['bairro'] . ' — ' . $r['cidade'], ' —'), 'etapa' => $r['etapa'],
            ], $stmt->fetchAll()),
        ];
    }

    /**
     * Apaga os dados pessoais (nome, contato, disponibilidade, anotações) e
     * inativa. Fica só o número do cadastro, ligado aos resgates que a pessoa
     * atendeu, com o nome "Voluntário anonimizado".
     */
    public function anonimizar(int $id, ?int $usuarioId): void
    {
        $this->db()->prepare(
            "UPDATE voluntarios SET
                nome = 'Voluntário anonimizado', email = :email, telefone = '', experiencia = NULL,
                observacoes = NULL, habilidades = '', dias = '', turnos = '', status = 'Inativo',
                consentimento = 0, anonimizado_em = NOW(), anonimizado_por = :u, atualizado_por = :u2
              WHERE id = :id AND anonimizado_em IS NULL"
        )->execute([':email' => "anonimizado-{$id}@invalido.local", ':u' => $usuarioId, ':u2' => $usuarioId, ':id' => $id]);
    }

    /** "Resgate,Transporte" -> ["Resgate", "Transporte"] */
    private static function lista(string $valor): array
    {
        return $valor === '' ? [] : explode(',', $valor);
    }
}
