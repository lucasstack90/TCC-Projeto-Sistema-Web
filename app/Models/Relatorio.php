<?php

namespace Models;

use Core\Model;

/**
 * Dados do relatório técnico que não vêm de outro módulo:
 * configuração (relatorio_configuracao, linha única) e a análise escrita
 * pela equipe em cada período (relatorio_analises).
 */
final class Relatorio extends Model
{
    protected string $tabela = 'relatorio_configuracao';

    /** campo da API => coluna, por grupo. */
    private const MAPA = [
        'org' => [
            'name' => 'ong_nome', 'cnpj' => 'ong_cnpj', 'address' => 'ong_endereco', 'city' => 'ong_cidade',
            'phone' => 'ong_telefone', 'email' => 'ong_email', 'legalRep' => 'representante',
            'legalRole' => 'representante_cargo', 'vetName' => 'veterinario_nome', 'vetRegistry' => 'veterinario_registro',
            'dpoName' => 'encarregado_nome', 'dpoEmail' => 'encarregado_email',
        ],
        'partnership' => [
            'instrument' => 'instrumento', 'grantor' => 'concedente', 'object' => 'objeto',
            'start' => 'vigencia_inicio', 'end' => 'vigencia_fim',
        ],
        'goals' => [
            'rescues' => 'meta_resgates', 'adoptions' => 'meta_adocoes',
            'vaccines' => 'meta_vacinas', 'healthCare' => 'meta_atendimentos',
        ],
    ];

    /** Tamanho máximo de cada campo de texto (igual às colunas). */
    public const TAMANHOS = [
        'ong_nome' => 150, 'ong_cnpj' => 20, 'ong_endereco' => 200, 'ong_cidade' => 80, 'ong_telefone' => 20,
        'ong_email' => 160, 'representante' => 120, 'representante_cargo' => 80, 'veterinario_nome' => 120,
        'veterinario_registro' => 40, 'encarregado_nome' => 120, 'encarregado_email' => 160, 'instrumento' => 200, 'concedente' => 200, 'objeto' => 1000,
    ];

    public function paraApi(): array
    {
        $l = $this->db()->query('SELECT * FROM relatorio_configuracao WHERE id = 1')->fetch() ?: [];
        $out = ['org' => [], 'partnership' => ['publicFunding' => !empty($l['recurso_publico'])], 'goals' => []];
        foreach (self::MAPA as $grupo => $campos) {
            foreach ($campos as $api => $col) {
                $out[$grupo][$api] = $grupo === 'goals' ? (int) ($l[$col] ?? 0) : (string) ($l[$col] ?? '');
            }
        }
        $out['narratives'] = [];
        foreach ($this->db()->query('SELECT * FROM relatorio_analises') as $a) {
            $out['narratives'][$a['periodo']] = [
                'activities'   => (string) ($a['atividades'] ?? ''),
                'difficulties' => (string) ($a['dificuldades'] ?? ''),
                'nextSteps'    => (string) ($a['proximos_passos'] ?? ''),
            ];
        }
        return $out;
    }

    /** Converte { org, partnership, goals } nas colunas. */
    public function doApi(array $d): array
    {
        $col = [];
        foreach (self::MAPA as $grupo => $campos) {
            foreach ($campos as $api => $c) {
                $valor = $d[$grupo][$api] ?? null;
                $col[$c] = $grupo === 'goals' ? max(0, (int) $valor) : (trim((string) $valor) === '' ? null : trim((string) $valor));
            }
        }
        $col['recurso_publico'] = empty($d['partnership']['publicFunding']) ? 0 : 1;
        return $col;
    }

    public function salvar(array $colunas, ?int $usuarioId): void
    {
        $colunas['atualizado_por'] = $usuarioId;
        $nomes = array_keys($colunas);
        $sql = 'INSERT INTO relatorio_configuracao (id, ' . implode(', ', $nomes) . ') VALUES (1, :'
            . implode(', :', $nomes) . ') ON DUPLICATE KEY UPDATE '
            . implode(', ', array_map(fn ($c) => "{$c} = VALUES({$c})", $nomes));
        $params = [];
        foreach ($colunas as $c => $v) {
            $params[":{$c}"] = $v;
        }
        $this->db()->prepare($sql)->execute($params);
    }

    public function salvarAnalise(string $periodo, array $texto, ?int $usuarioId): void
    {
        $stmt = $this->db()->prepare(
            'INSERT INTO relatorio_analises (periodo, atividades, dificuldades, proximos_passos, atualizado_por)
             VALUES (:p, :a, :d, :n, :u)
             ON DUPLICATE KEY UPDATE atividades = VALUES(atividades), dificuldades = VALUES(dificuldades),
                proximos_passos = VALUES(proximos_passos), atualizado_por = VALUES(atualizado_por)'
        );
        $stmt->execute([
            ':p' => $periodo, ':a' => $texto['activities'] ?: null, ':d' => $texto['difficulties'] ?: null,
            ':n' => $texto['nextSteps'] ?: null, ':u' => $usuarioId,
        ]);
    }

    /**
     * O que a página pública de privacidade mostra: só o contato institucional
     * da ONG e do encarregado de dados (nada de dado pessoal de titulares).
     */
    public function contatoPrivacidade(): array
    {
        $l = $this->db()->query(
            'SELECT ong_nome, ong_cnpj, ong_cidade, ong_telefone, ong_email, encarregado_nome, encarregado_email
               FROM relatorio_configuracao WHERE id = 1'
        )->fetch() ?: [];
        return [
            'org'      => (string) ($l['ong_nome'] ?? ''),
            'cnpj'     => (string) ($l['ong_cnpj'] ?? ''),
            'city'     => (string) ($l['ong_cidade'] ?? ''),
            'phone'    => (string) ($l['ong_telefone'] ?? ''),
            'email'    => (string) ($l['ong_email'] ?? ''),
            'dpoName'  => (string) ($l['encarregado_nome'] ?? ''),
            'dpoEmail' => (string) ($l['encarregado_email'] ?? ''),
        ];
    }
}
