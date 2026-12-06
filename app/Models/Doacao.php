<?php

namespace Models;

use Core\Model;

/**
 * Doações recebidas (tabela doacoes): financeiras (valor e forma de pagamento)
 * ou materiais (item, quantidade e unidade).
 */
final class Doacao extends Model
{
    protected string $tabela = 'doacoes';
    protected array $preenchivel = [
        'data', 'origem', 'doador', 'contribuinte_id', 'tipo', 'valor', 'forma_pagamento',
        'item', 'quantidade', 'unidade', 'observacoes', 'criado_por', 'atualizado_por',
    ];

    public const ORIGENS = ['Pessoa física', 'Pessoa jurídica'];
    public const TIPOS = ['Financeira', 'Material'];
    public const FORMAS = ['PIX', 'Dinheiro', 'Transferência', 'Cartão', 'Boleto'];
    public const UNIDADES = ['kg', 'un', 'L', 'mL'];

    public function paraApi(array $l): array
    {
        $financeira = $l['tipo'] === 'Financeira';
        return [
            'id'            => (int) $l['id'],
            'date'          => $l['data'],
            'origin'        => $l['origem'],
            'donor'         => (string) ($l['doador'] ?? ''),
            'contributorId' => $l['contribuinte_id'] === null ? null : (int) $l['contribuinte_id'],
            'type'          => $l['tipo'],
            'amount'        => $financeira ? (float) $l['valor'] : null,
            'method'        => (string) ($l['forma_pagamento'] ?? ''),
            'item'          => (string) ($l['item'] ?? ''),
            'quantity'      => $l['quantidade'] === null ? null : (float) $l['quantidade'],
            'unit'          => (string) ($l['unidade'] ?? ''),
            'notes'         => (string) ($l['observacoes'] ?? ''),
        ];
    }

    /** Campos da API para colunas. Os campos do outro tipo ficam vazios. */
    public function doApi(array $d): array
    {
        $financeira = ($d['type'] ?? '') === 'Financeira';
        $texto = fn (string $k): ?string => trim((string) ($d[$k] ?? '')) === '' ? null : trim((string) $d[$k]);
        return [
            'data'            => $d['date'],
            'origem'          => $d['origin'],
            'doador'          => $texto('donor'),
            'contribuinte_id' => empty($d['contributorId']) ? null : (int) $d['contributorId'],
            'tipo'            => $d['type'],
            'valor'           => $financeira ? round((float) $d['amount'], 2) : null,
            'forma_pagamento' => $financeira ? $d['method'] : null,
            'item'            => $financeira ? null : $texto('item'),
            'quantidade'      => $financeira ? null : round((float) $d['quantity'], 3),
            'unidade'         => $financeira ? null : $d['unit'],
            'observacoes'     => $texto('notes'),
        ];
    }

    /** Lista; sem $comFinanceiras, só as doações materiais. */
    public function listarParaApi(bool $comFinanceiras): array
    {
        $sql = 'SELECT * FROM doacoes' . ($comFinanceiras ? '' : " WHERE tipo = 'Material'") . ' ORDER BY data DESC, id DESC';
        return array_map([$this, 'paraApi'], $this->db()->query($sql)->fetchAll());
    }
}
