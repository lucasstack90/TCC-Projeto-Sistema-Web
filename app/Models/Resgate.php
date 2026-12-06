<?php

namespace Models;

use Core\Model;

/**
 * Resgates (ocorrências), com os animais acolhidos (resgate_animais) e a linha
 * do tempo (resgate_historico).
 */
final class Resgate extends Model
{
    protected string $tabela = 'resgates';
    protected array $preenchivel = [
        'data', 'rua', 'numero', 'bairro', 'cidade', 'referencia', 'especie', 'quantidade',
        'prioridade', 'descricao', 'responsavel_id', 'informante', 'etapa', 'encerrado_em', 'criado_por',
    ];

    public const ETAPAS = ['Pendente', 'Em atendimento', 'Concluído', 'Sem sucesso'];
    public const EM_ABERTO = ['Pendente', 'Em atendimento'];
    public const PRIORIDADES = ['Baixa', 'Média', 'Alta', 'Crítica'];
    public const ESPECIES = ['Cão', 'Gato', 'Outros'];

    private const MAPA = [
        'date'        => 'data',
        'street'      => 'rua',
        'number'      => 'numero',
        'district'    => 'bairro',
        'city'        => 'cidade',
        'reference'   => 'referencia',
        'species'     => 'especie',
        'priority'    => 'prioridade',
        'description' => 'descricao',
        'reporter'    => 'informante',
    ];

    public function doApi(array $dados): array
    {
        $out = [];
        foreach (self::MAPA as $api => $col) {
            if (array_key_exists($api, $dados)) {
                $valor = trim((string) $dados[$api]);
                $out[$col] = $valor === '' ? null : $valor;
            }
        }
        if (array_key_exists('quantity', $dados)) {
            $out['quantidade'] = (int) $dados['quantity'];
        }
        if (array_key_exists('responsibleId', $dados)) {
            $out['responsavel_id'] = (int) $dados['responsibleId'];
        }
        return $out;
    }

    /** Todos os resgates, já com animais e linha do tempo (mais recente primeiro). */
    public function listarParaApi(?int $id = null): array
    {
        $sql = 'SELECT r.*, v.nome AS responsavel_nome
                  FROM resgates r JOIN voluntarios v ON v.id = r.responsavel_id'
            . ($id ? ' WHERE r.id = :id' : '') . ' ORDER BY r.data DESC, r.id DESC';
        $stmt = $this->db()->prepare($sql);
        $stmt->execute($id ? [':id' => $id] : []);
        $linhas = $stmt->fetchAll();
        if ($linhas === []) {
            return [];
        }

        $animais = [];
        foreach ($this->db()->query('SELECT resgate_id, animal_id FROM resgate_animais ORDER BY animal_id') as $l) {
            $animais[(int) $l['resgate_id']][] = (int) $l['animal_id'];
        }
        $historico = [];
        foreach ($this->db()->query('SELECT resgate_id, data, etapa, texto FROM resgate_historico ORDER BY data DESC, id DESC') as $l) {
            $historico[(int) $l['resgate_id']][] = ['date' => $l['data'], 'stage' => $l['etapa'], 'text' => $l['texto']];
        }

        return array_map(function (array $l) use ($animais, $historico): array {
            $out = ['id' => (int) $l['id']];
            foreach (self::MAPA as $api => $col) {
                $out[$api] = (string) ($l[$col] ?? '');
            }
            $out['quantity']      = (int) $l['quantidade'];
            $out['responsibleId'] = (int) $l['responsavel_id'];
            $out['responsible']   = $l['responsavel_nome'];
            $out['stage']         = $l['etapa'];
            $out['closedAt']      = (string) ($l['encerrado_em'] ?? '');
            $out['animalIds']     = $animais[(int) $l['id']] ?? [];
            $out['log']           = $historico[(int) $l['id']] ?? [];
            return $out;
        }, $linhas);
    }

    /** Linha do resgate com o nome do responsável (usada no cadastro de animal). */
    public function umComResponsavel(int $id): ?array
    {
        $stmt = $this->db()->prepare(
            'SELECT r.*, v.nome AS responsavel_nome FROM resgates r
               JOIN voluntarios v ON v.id = r.responsavel_id WHERE r.id = :id'
        );
        $stmt->execute([':id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public function umParaApi(int $id): ?array
    {
        return $this->listarParaApi($id)[0] ?? null;
    }

    public function registrarNoHistorico(int $id, string $etapa, string $texto, ?int $usuarioId): void
    {
        $stmt = $this->db()->prepare(
            'INSERT INTO resgate_historico (resgate_id, data, etapa, texto, usuario_id)
             VALUES (:r, :d, :e, :t, :u)'
        );
        $stmt->execute([':r' => $id, ':d' => date('Y-m-d'), ':e' => $etapa, ':t' => mb_substr($texto, 0, 500), ':u' => $usuarioId]);
    }

    public function mudarEtapa(int $id, string $etapa): void
    {
        $encerrado = in_array($etapa, self::EM_ABERTO, true) ? null : date('Y-m-d');
        $stmt = $this->db()->prepare('UPDATE resgates SET etapa = :e, encerrado_em = :f WHERE id = :id');
        $stmt->execute([':e' => $etapa, ':f' => $encerrado, ':id' => $id]);
    }

    public function quantosAnimais(int $id): int
    {
        $stmt = $this->db()->prepare('SELECT COUNT(*) FROM resgate_animais WHERE resgate_id = :id');
        $stmt->execute([':id' => $id]);
        return (int) $stmt->fetchColumn();
    }

    /** Liga um animal recém-cadastrado ao resgate de onde ele veio. */
    public function ligarAnimal(int $id, int $animalId): void
    {
        $stmt = $this->db()->prepare('INSERT INTO resgate_animais (resgate_id, animal_id) VALUES (:r, :a)');
        $stmt->execute([':r' => $id, ':a' => $animalId]);
    }

    /** Responsável precisa existir na equipe (ativo, ou o mesmo que já estava no resgate). */
    public function responsavelValido(int $voluntarioId, ?int $atualId = null): bool
    {
        if ($atualId !== null && $voluntarioId === $atualId) {
            return true;
        }
        $stmt = $this->db()->prepare("SELECT 1 FROM voluntarios WHERE id = :id AND status = 'Ativo'");
        $stmt->execute([':id' => $voluntarioId]);
        return (bool) $stmt->fetchColumn();
    }
}
