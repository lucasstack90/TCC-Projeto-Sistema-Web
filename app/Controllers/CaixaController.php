<?php

namespace Controllers;

use Core\Controller;
use Core\Database;
use Core\Validator;
use Models\Caixa;
use Models\Despesa;

/**
 * Orçamento mensal por categoria e saldo inicial (só "financeiro.gerenciar").
 *   GET /api/financeiro/orcamento       orcamento
 *   GET /api/financeiro/saldo-inicial   saldoInicial
 *   PUT /api/financeiro/ajustes         salvar   { opening: {amount, date}, budgets: {categoria: valor} }
 */
final class CaixaController extends Controller
{
    private Caixa $caixa;

    public function __construct()
    {
        parent::__construct();
        $this->caixa = new Caixa();
    }

    public function orcamento(): void
    {
        $this->ok($this->caixa->orcamento());
    }

    public function saldoInicial(): void
    {
        $this->ok($this->caixa->saldoInicial());
    }

    public function salvar(): void
    {
        $abertura = (array) $this->req->input('opening', []);
        $orcamento = (array) $this->req->input('budgets', []);

        $v = new Validator($abertura);
        $v->obrigatorio('amount', 'Saldo inicial')->numero('amount', -99999999, 99999999);
        $v->data('date', true);
        if ($v->falhou()) {
            $this->erro('Confira o saldo inicial.', 422, $v->erros());
        }
        foreach ($orcamento as $categoria => $valor) {
            if (!in_array($categoria, Despesa::CATEGORIAS, true) || !is_numeric($valor) || $valor < 0) {
                $this->erro('Confira os valores do orçamento (números a partir de 0).', 422);
            }
        }

        $uid = $this->usuario()['id'];
        Database::transacao(function () use ($abertura, $orcamento, $uid): void {
            $this->caixa->salvarSaldoInicial((float) $abertura['amount'], $abertura['date'] ?? null, $uid);
            $this->caixa->salvarOrcamento($orcamento, $uid);
        });
        $this->ok(['opening' => $this->caixa->saldoInicial(), 'budgets' => $this->caixa->orcamento()]);
    }
}
