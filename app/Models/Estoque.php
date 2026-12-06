<?php

namespace Models;

use Core\Model;

/**
 * Estoque: itens (estoque_itens) com embalagens (estoque_embalagens) e as
 * movimentações (estoque_movimentacoes) com os lotes de cada uma (estoque_mov_lotes).
 *
 * Regra principal: o saldo NUNCA é digitado. Ele é a soma das movimentações
 * (entradas menos saídas), calculada aqui com SUM() no MySQL. Lançamento errado
 * não é apagado: recebe um estorno.
 */
final class Estoque extends Model
{
    protected string $tabela = 'estoque_itens';
    protected array $preenchivel = ['nome', 'categoria', 'unidade', 'minimo', 'controla_validade', 'observacoes', 'ativo'];

    public const CATEGORIAS = ['Ração', 'Medicamento', 'Vacina', 'Higiene e limpeza', 'Utensílio'];
    public const UNIDADES = ['kg', 'g', 'L', 'mL', 'un'];
    public const MOTIVOS = [
        'entrada' => ['doacao', 'compra', 'ajuste', 'estorno'],
        'saida'   => ['consumo', 'uso_animal', 'perda', 'repasse', 'ajuste', 'estorno'],
    ];

    // ------------------------------------------------------------------
    // Itens
    // ------------------------------------------------------------------

    public function itensParaApi(?int $id = null): array
    {
        $stmt = $this->db()->prepare('SELECT * FROM estoque_itens' . ($id ? ' WHERE id = :id' : '') . ' ORDER BY nome');
        $stmt->execute($id ? [':id' => $id] : []);
        $itens = $stmt->fetchAll();

        $embalagens = [];
        foreach ($this->db()->query('SELECT item_id, nome, tamanho FROM estoque_embalagens ORDER BY item_id, ordem, id') as $e) {
            $embalagens[(int) $e['item_id']][] = ['name' => $e['nome'], 'size' => (float) $e['tamanho']];
        }
        return array_map(fn (array $i): array => [
            'id'           => (int) $i['id'],
            'name'         => $i['nome'],
            'category'     => $i['categoria'],
            'unit'         => $i['unidade'],
            'min'          => (float) $i['minimo'],
            'tracksExpiry' => (bool) $i['controla_validade'],
            'packages'     => $embalagens[(int) $i['id']] ?? [],
            'notes'        => (string) ($i['observacoes'] ?? ''),
            'active'       => (bool) $i['ativo'],
        ], $itens);
    }

    public function itemParaApi(int $id): ?array
    {
        return $this->itensParaApi($id)[0] ?? null;
    }

    public function itemDoApi(array $d): array
    {
        return [
            'nome'              => preg_replace('/\s+/', ' ', trim((string) $d['name'])),
            'categoria'         => $d['category'],
            'unidade'           => $d['unit'],
            'minimo'            => round((float) $d['min'], 3),
            'controla_validade' => empty($d['tracksExpiry']) ? 0 : 1,
            'observacoes'       => trim((string) ($d['notes'] ?? '')) ?: null,
        ];
    }

    /** Troca as embalagens do item pelas novas (o item tem poucas; é mais simples assim). */
    public function salvarEmbalagens(int $itemId, array $embalagens): void
    {
        $this->db()->prepare('DELETE FROM estoque_embalagens WHERE item_id = :i')->execute([':i' => $itemId]);
        $stmt = $this->db()->prepare('INSERT INTO estoque_embalagens (item_id, nome, tamanho, ordem) VALUES (:i, :n, :t, :o)');
        foreach (array_values($embalagens) as $ordem => $e) {
            $stmt->execute([':i' => $itemId, ':n' => trim((string) $e['name']), ':t' => round((float) $e['size'], 3), ':o' => $ordem]);
        }
    }

    public function nomeEmUso(string $nome, ?int $ignorarId = null): bool
    {
        $stmt = $this->db()->prepare('SELECT 1 FROM estoque_itens WHERE nome = :n AND id <> :id');
        $stmt->execute([':n' => preg_replace('/\s+/', ' ', trim($nome)), ':id' => $ignorarId ?? 0]);
        return (bool) $stmt->fetchColumn();
    }

    public function temMovimentacoes(int $itemId): bool
    {
        $stmt = $this->db()->prepare('SELECT 1 FROM estoque_movimentacoes WHERE item_id = :i LIMIT 1');
        $stmt->execute([':i' => $itemId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Item travado até o fim da transação: duas saídas ao mesmo tempo não
     * conseguem gastar o mesmo saldo.
     */
    public function travarItem(int $id): ?array
    {
        $stmt = $this->db()->prepare('SELECT * FROM estoque_itens WHERE id = :id FOR UPDATE');
        $stmt->execute([':id' => $id]);
        return $stmt->fetch() ?: null;
    }

    // ------------------------------------------------------------------
    // Saldos (sempre calculados)
    // ------------------------------------------------------------------

    /** Saldo total do item (entradas − saídas). */
    public function saldo(int $itemId): float
    {
        $stmt = $this->db()->prepare(
            "SELECT COALESCE(SUM(CASE tipo WHEN 'entrada' THEN quantidade ELSE -quantidade END), 0)
               FROM estoque_movimentacoes WHERE item_id = :i"
        );
        $stmt->execute([':i' => $itemId]);
        return round((float) $stmt->fetchColumn(), 3);
    }

    /** Saldo de cada lote do item: [lote => ['validade' => ..., 'saldo' => ...]]. */
    public function saldosPorLote(int $itemId): array
    {
        $stmt = $this->db()->prepare(
            "SELECT l.lote, l.validade,
                    SUM(CASE m.tipo WHEN 'entrada' THEN l.quantidade ELSE -l.quantidade END) AS saldo
               FROM estoque_mov_lotes l JOIN estoque_movimentacoes m ON m.id = l.movimentacao_id
              WHERE m.item_id = :i
              GROUP BY l.lote, l.validade"
        );
        $stmt->execute([':i' => $itemId]);
        $lotes = [];
        foreach ($stmt as $l) {
            $lotes[$l['lote']] = ['validade' => $l['validade'], 'saldo' => round((float) $l['saldo'], 3)];
        }
        return $lotes;
    }

    // ------------------------------------------------------------------
    // Movimentações
    // ------------------------------------------------------------------

    public function movimentacoesParaApi(array $ids = []): array
    {
        // Sem $ids: todas. Com $ids: só essas (resposta de uma gravação).
        $lista = '';
        $params = [];
        if ($ids !== []) {
            $marcas = [];
            foreach (array_values($ids) as $n => $id) {
                $marcas[] = ":m{$n}";
                $params[":m{$n}"] = (int) $id;
            }
            $lista = '(' . implode(', ', $marcas) . ')';
        }
        $stmt = $this->db()->prepare('SELECT * FROM estoque_movimentacoes' . ($lista ? " WHERE id IN {$lista}" : '') . ' ORDER BY id');
        $stmt->execute($params);
        $movs = $stmt->fetchAll();
        if ($movs === []) {
            return [];
        }

        $lotes = [];
        $stmt = $this->db()->prepare(
            'SELECT movimentacao_id, lote, validade, quantidade FROM estoque_mov_lotes'
            . ($lista ? " WHERE movimentacao_id IN {$lista}" : '') . ' ORDER BY id'
        );
        $stmt->execute($params);
        foreach ($stmt as $l) {
            $lotes[(int) $l['movimentacao_id']][] = ['lot' => $l['lote'], 'expiry' => $l['validade'], 'qty' => (float) $l['quantidade']];
        }

        return array_map(fn (array $m): array => [
            'id'           => (int) $m['id'],
            'itemId'       => (int) $m['item_id'],
            'type'         => $m['tipo'],
            'reason'       => $m['motivo'],
            'qty'          => (float) $m['quantidade'],
            'date'         => $m['data'],
            'packageLabel' => (string) ($m['embalagem_rotulo'] ?? ''),
            'lots'         => $lotes[(int) $m['id']] ?? [],
            'user'         => $m['usuario_nome'],
            'animalId'     => $m['animal_id'] === null ? null : (int) $m['animal_id'],
            'party'        => (string) ($m['parte'] ?? ''),
            'note'         => (string) ($m['observacao'] ?? ''),
            'reversalOf'   => $m['estorno_de'] === null ? null : (int) $m['estorno_de'],
            'reversedBy'   => $m['estornado_por'] === null ? null : (int) $m['estornado_por'],
        ], $movs);
    }

    public function movimentacao(int $id): ?array
    {
        $stmt = $this->db()->prepare('SELECT * FROM estoque_movimentacoes WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public function lotesDaMovimentacao(int $id): array
    {
        $stmt = $this->db()->prepare('SELECT lote, validade, quantidade FROM estoque_mov_lotes WHERE movimentacao_id = :id ORDER BY id');
        $stmt->execute([':id' => $id]);
        return $stmt->fetchAll();
    }

    /**
     * Grava uma movimentação e os lotes dela. $m usa os nomes das colunas;
     * $lotes = [['lot' => ..., 'expiry' => ..., 'qty' => ...], ...]. Devolve o id.
     */
    public function registrarMovimentacao(array $m, array $lotes): int
    {
        $stmt = $this->db()->prepare(
            'INSERT INTO estoque_movimentacoes
                (item_id, tipo, motivo, quantidade, data, embalagem_rotulo, usuario_id, usuario_nome,
                 animal_id, parte, observacao, estorno_de)
             VALUES (:item, :tipo, :motivo, :qtd, :data, :emb, :uid, :unome, :animal, :parte, :obs, :estorno)'
        );
        $stmt->execute([
            ':item' => $m['item_id'], ':tipo' => $m['tipo'], ':motivo' => $m['motivo'],
            ':qtd' => round((float) $m['quantidade'], 3), ':data' => $m['data'],
            ':emb' => $m['embalagem_rotulo'] ?? null, ':uid' => $m['usuario_id'] ?? null,
            ':unome' => $m['usuario_nome'], ':animal' => $m['animal_id'] ?? null,
            ':parte' => $m['parte'] ?? null, ':obs' => $m['observacao'] ?? null, ':estorno' => $m['estorno_de'] ?? null,
        ]);
        $id = (int) $this->db()->lastInsertId();

        $lote = $this->db()->prepare(
            'INSERT INTO estoque_mov_lotes (movimentacao_id, lote, validade, quantidade) VALUES (:m, :l, :v, :q)'
        );
        foreach ($lotes as $l) {
            $lote->execute([':m' => $id, ':l' => $l['lot'], ':v' => $l['expiry'], ':q' => round((float) $l['qty'], 3)]);
        }
        return $id;
    }

    public function marcarEstornada(int $id, int $estornoId): void
    {
        $this->db()->prepare('UPDATE estoque_movimentacoes SET estornado_por = :e WHERE id = :id')
            ->execute([':e' => $estornoId, ':id' => $id]);
    }
}
