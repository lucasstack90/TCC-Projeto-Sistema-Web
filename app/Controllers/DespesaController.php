<?php

namespace Controllers;

use Core\Controller;
use Core\Validator;
use Models\Despesa;

/**
 * API de Despesas (só quem cuida do caixa: "financeiro.gerenciar").
 *   GET    /api/despesas        index
 *   POST   /api/despesas        store
 *   PUT    /api/despesas/{id}   update
 *   DELETE /api/despesas/{id}   destroy
 */
final class DespesaController extends Controller
{
    private Despesa $despesas;

    public function __construct()
    {
        parent::__construct();
        $this->despesas = new Despesa();
    }

    public function index(): void
    {
        $this->ok($this->despesas->listarParaApi());
    }

    public function store(): void
    {
        $dados = $this->req->todos();
        $this->validar($dados);
        $id = $this->despesas->criar($this->despesas->doApi($dados) + ['criado_por' => $this->usuario()['id']]);
        $this->ok($this->despesas->paraApi($this->despesas->encontrar($id)), 201);
    }

    public function update(string $id): void
    {
        $this->despesaOu404($id);
        $dados = $this->req->todos();
        $this->validar($dados);
        $this->despesas->atualizar((int) $id, $this->despesas->doApi($dados) + ['atualizado_por' => $this->usuario()['id']]);
        $this->ok($this->despesas->paraApi($this->despesas->encontrar((int) $id)));
    }

    public function destroy(string $id): void
    {
        $this->despesaOu404($id);
        $this->despesas->remover((int) $id);
        $this->ok(['removido' => (int) $id]);
    }

    private function despesaOu404(string $id): array
    {
        $despesa = $this->despesas->encontrar((int) $id);
        if (!$despesa) {
            $this->erro('Despesa não encontrada.', 404);
        }
        return $despesa;
    }

    private function validar(array $d): void
    {
        $v = new Validator($d);
        $v->obrigatorio('date', 'Data')->data('date', true);
        $v->obrigatorio('category', 'Categoria')->umDe('category', Despesa::CATEGORIAS);
        $v->obrigatorio('description', 'Descrição')->texto('description', 2, 200);
        $v->obrigatorio('amount', 'Valor')->numero('amount', 0.01, 99999999);
        $v->texto('paidTo', 0, 150)->texto('notes', 0, 500);
        if ($v->falhou()) {
            $this->erro('Há campos para corrigir.', 422, $v->erros());
        }
    }
}
