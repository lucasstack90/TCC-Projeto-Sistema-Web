<?php

namespace Models;

use Core\Model;

/** Despesas (recursos usados). O saldo é calculado, nunca guardado. */
final class Despesa extends Model
{
    protected string $tabela = 'despesas';
    protected array $preenchivel = [
        'data', 'categoria', 'descricao', 'valor', 'pago_a', 'contribuinte_id', 'animal_id',
        'observacoes', 'criado_por', 'atualizado_por',
    ];

    public const CATEGORIAS = ['Veterinário', 'Medicamentos', 'Ração e alimentação', 'Higiene e limpeza', 'Transporte', 'Manutenção', 'Outros'];

    public function paraApi(array $l): array
    {
        return [
            'id'            => (int) $l['id'],
            'date'          => $l['data'],
            'category'      => $l['categoria'],
            'description'   => $l['descricao'],
            'amount'        => (float) $l['valor'],
            'paidTo'        => (string) ($l['pago_a'] ?? ''),
            'contributorId' => $l['contribuinte_id'] === null ? null : (int) $l['contribuinte_id'],
            'animalId'      => $l['animal_id'] === null ? null : (int) $l['animal_id'],
            'notes'         => (string) ($l['observacoes'] ?? ''),
        ];
    }

    public function doApi(array $d): array
    {
        $texto = fn (string $k): ?string => trim((string) ($d[$k] ?? '')) === '' ? null : trim((string) $d[$k]);
        return [
            'data'            => $d['date'],
            'categoria'       => $d['category'],
            'descricao'       => trim((string) $d['description']),
            'valor'           => round((float) $d['amount'], 2),
            'pago_a'          => $texto('paidTo'),
            'contribuinte_id' => empty($d['contributorId']) ? null : (int) $d['contributorId'],
            'animal_id'       => empty($d['animalId']) ? null : (int) $d['animalId'],
            'observacoes'     => $texto('notes'),
        ];
    }

    public function listarParaApi(): array
    {
        return array_map([$this, 'paraApi'], $this->todos('data DESC, id DESC'));
    }
}
