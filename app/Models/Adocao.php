<?php

namespace Models;

use Core\Model;

/**
 * Processos de adoção (tabela adocoes) e a linha do tempo (adocao_historico).
 *
 * Novo → Em análise → Aprovada → Concluída (ou Recusada / Cancelada).
 * A verificação da equipe fica em quatro colunas: entrevista, visita,
 * documentos e termo (na API: checklist.interview, .visit, .documents, .term).
 */
final class Adocao extends Model
{
    protected string $tabela = 'adocoes';
    protected array $preenchivel = ['animal_id', 'adotante_id', 'etapa', 'aberto_em', 'encerrado_em', 'criado_por'];

    public const ETAPAS = ['Novo', 'Em análise', 'Aprovada', 'Concluída', 'Recusada', 'Cancelada'];
    public const EM_ANDAMENTO = ['Novo', 'Em análise', 'Aprovada'];

    /** Item da verificação na API => coluna. */
    public const VERIFICACAO = [
        'interview' => 'entrevista',
        'visit'     => 'visita',
        'documents' => 'documentos',
        'term'      => 'termo',
    ];

    public function listarParaApi(?int $id = null): array
    {
        // Nome do adotante abreviado e bairro: o relatório mostra só isso (LGPD),
        // inclusive para perfis que não acessam o cadastro de adotantes.
        $sql = 'SELECT o.*, a.nome AS adotante_nome, a.bairro AS adotante_bairro, a.anonimizado_em AS adotante_anonimizado
                  FROM adocoes o JOIN adotantes a ON a.id = o.adotante_id'
            . ($id ? ' WHERE o.id = :id' : '') . ' ORDER BY o.aberto_em DESC, o.id DESC';
        $stmt = $this->db()->prepare($sql);
        $stmt->execute($id ? [':id' => $id] : []);
        $linhas = $stmt->fetchAll();

        $historico = [];
        $sqlHist = 'SELECT adocao_id, data, etapa, texto FROM adocao_historico'
            . ($id ? ' WHERE adocao_id = :id' : '') . ' ORDER BY data DESC, id DESC';
        $stmt = $this->db()->prepare($sqlHist);
        $stmt->execute($id ? [':id' => $id] : []);
        foreach ($stmt as $l) {
            $historico[(int) $l['adocao_id']][] = ['date' => $l['data'], 'stage' => $l['etapa'], 'text' => $l['texto']];
        }

        return array_map(function (array $l) use ($historico): array {
            $checklist = [];
            foreach (self::VERIFICACAO as $api => $col) {
                $checklist[$api] = (bool) $l[$col];
            }
            return [
                'id'              => (int) $l['id'],
                'animalId'        => (int) $l['animal_id'],
                'adopterId'       => (int) $l['adotante_id'],
                'adopterShort'    => $l['adotante_anonimizado'] ? 'Titular anonimizado' : self::abreviar($l['adotante_nome']),
                'adopterDistrict' => (string) ($l['adotante_bairro'] ?? ''),
                'stage'           => $l['etapa'],
                'openedAt'        => $l['aberto_em'],
                'closedAt'        => (string) ($l['encerrado_em'] ?? ''),
                'checklist'       => $checklist,
                'log'             => $historico[(int) $l['id']] ?? [],
            ];
        }, $linhas);
    }

    public function umParaApi(int $id): ?array
    {
        return $this->listarParaApi($id)[0] ?? null;
    }

    public function registrarNoHistorico(int $id, string $etapa, string $texto, ?int $usuarioId): void
    {
        $stmt = $this->db()->prepare(
            'INSERT INTO adocao_historico (adocao_id, data, etapa, texto, usuario_id) VALUES (:o, :d, :e, :t, :u)'
        );
        $stmt->execute([':o' => $id, ':d' => date('Y-m-d'), ':e' => $etapa, ':t' => mb_substr($texto, 0, 500), ':u' => $usuarioId]);
    }

    public function mudarEtapa(int $id, string $etapa): void
    {
        $encerrado = in_array($etapa, self::EM_ANDAMENTO, true) ? null : date('Y-m-d');
        $stmt = $this->db()->prepare('UPDATE adocoes SET etapa = :e, encerrado_em = :f WHERE id = :id');
        $stmt->execute([':e' => $etapa, ':f' => $encerrado, ':id' => $id]);
    }

    public function marcarVerificacao(int $id, string $item, bool $feito): void
    {
        $coluna = self::VERIFICACAO[$item]; // só colunas da lista fixa
        $stmt = $this->db()->prepare("UPDATE adocoes SET {$coluna} = :v WHERE id = :id");
        $stmt->execute([':v' => $feito ? 1 : 0, ':id' => $id]);
    }

    /** Processos em andamento de um animal (opcionalmente, sem contar um deles). */
    public function emAndamentoDoAnimal(int $animalId, ?int $exceto = null): array
    {
        $stmt = $this->db()->prepare(
            "SELECT * FROM adocoes WHERE animal_id = :a AND etapa IN ('Novo', 'Em análise', 'Aprovada') AND id <> :x"
        );
        $stmt->execute([':a' => $animalId, ':x' => $exceto ?? 0]);
        return $stmt->fetchAll();
    }

    public function existeEmAndamento(int $animalId, int $adotanteId): bool
    {
        $stmt = $this->db()->prepare(
            "SELECT 1 FROM adocoes WHERE animal_id = :a AND adotante_id = :p AND etapa IN ('Novo', 'Em análise', 'Aprovada')"
        );
        $stmt->execute([':a' => $animalId, ':p' => $adotanteId]);
        return (bool) $stmt->fetchColumn();
    }

    /** Processos ainda abertos (Novo, Em análise, Aprovada) do adotante. */
    public function emAndamentoDoAdotante(int $adotanteId): int
    {
        $stmt = $this->db()->prepare(
            "SELECT COUNT(*) FROM adocoes WHERE adotante_id = :a AND etapa IN ('Novo', 'Em análise', 'Aprovada')"
        );
        $stmt->execute([':a' => $adotanteId]);
        return (int) $stmt->fetchColumn();
    }

    public function processosDoAdotante(int $adotanteId): int
    {
        $stmt = $this->db()->prepare('SELECT COUNT(*) FROM adocoes WHERE adotante_id = :p');
        $stmt->execute([':p' => $adotanteId]);
        return (int) $stmt->fetchColumn();
    }

    /** "Carlos Mendes" -> "Carlos M." (LGPD: o relatório sai da organização). */
    public static function abreviar(string $nome): string
    {
        $partes = preg_split('/\s+/', trim($nome)) ?: [];
        if (count($partes) < 2) {
            return $partes[0] ?? '—';
        }
        return $partes[0] . ' ' . mb_substr(end($partes), 0, 1) . '.';
    }
}
