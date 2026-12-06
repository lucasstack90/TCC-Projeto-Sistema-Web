<?php

namespace Controllers;

use Core\Controller;
use Models\Relatorio;

/**
 * Configuração do relatório técnico.
 *   GET /api/relatorio/configuracao            mostrar   { org, partnership, goals, narratives }
 *   PUT /api/relatorio/configuracao            salvar    { org, partnership, goals }
 *   PUT /api/relatorio/analises/{periodo}      analise   { activities, difficulties, nextSteps }
 */
final class RelatorioController extends Controller
{
    private const TAMANHO_ANALISE = 2000;

    private Relatorio $relatorio;

    public function __construct()
    {
        parent::__construct();
        $this->relatorio = new Relatorio();
    }

    public function mostrar(): void
    {
        $this->ok($this->relatorio->paraApi());
    }

    public function salvar(): void
    {
        $colunas = $this->relatorio->doApi($this->req->todos());
        $erros = [];
        foreach (Relatorio::TAMANHOS as $col => $max) {
            if ($colunas[$col] !== null && mb_strlen($colunas[$col]) > $max) {
                $erros[$col] = "Até {$max} caracteres.";
            }
        }
        if ($colunas['ong_email'] !== null && !filter_var($colunas['ong_email'], FILTER_VALIDATE_EMAIL)) {
            $erros['email'] = 'E-mail inválido.';
        }
        if ($colunas['encarregado_email'] !== null && !filter_var($colunas['encarregado_email'], FILTER_VALIDATE_EMAIL)) {
            $erros['dpoEmail'] = 'E-mail inválido.';
        }
        foreach (['vigencia_inicio', 'vigencia_fim'] as $col) {
            if ($colunas[$col] !== null && !self::dataValida($colunas[$col])) {
                $erros[$col] = 'Data inválida.';
            }
        }
        if (!$erros && $colunas['vigencia_inicio'] && $colunas['vigencia_fim'] && $colunas['vigencia_fim'] < $colunas['vigencia_inicio']) {
            $erros['end'] = 'O fim da vigência é antes do início.';
        }
        foreach (['meta_resgates', 'meta_adocoes', 'meta_vacinas', 'meta_atendimentos'] as $col) {
            if ($colunas[$col] > 9999) {
                $erros[$col] = 'Meta muito alta.';
            }
        }
        if ($erros) {
            $this->erro(reset($erros), 422, $erros);
        }
        $this->relatorio->salvar($colunas, (int) $this->usuario()['id']);
        $this->ok($this->relatorio->paraApi());
    }

    public function analise(string $periodo): void
    {
        // Período no formato "AAAA-MM-DD_AAAA-MM-DD".
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})_(\d{4}-\d{2}-\d{2})$/', $periodo, $m)
            || !self::dataValida($m[1]) || !self::dataValida($m[2])) {
            $this->erro('Período inválido.', 422);
        }
        $texto = [];
        foreach (['activities', 'difficulties', 'nextSteps'] as $campo) {
            $texto[$campo] = trim((string) $this->req->input($campo, ''));
            if (mb_strlen($texto[$campo]) > self::TAMANHO_ANALISE) {
                $this->erro('Cada parte da análise aceita até 2000 caracteres.', 422, [$campo => 'Texto longo demais.']);
            }
        }
        $this->relatorio->salvarAnalise($periodo, $texto, (int) $this->usuario()['id']);
        $this->ok($texto);
    }

    private static function dataValida(string $data): bool
    {
        $d = \DateTime::createFromFormat('Y-m-d', $data);
        return $d && $d->format('Y-m-d') === $data;
    }

    /** GET /api/privacidade (pública): contato da ONG e do encarregado de dados. */
    public function privacidade(): void
    {
        $this->ok($this->relatorio->contatoPrivacidade());
    }
}
