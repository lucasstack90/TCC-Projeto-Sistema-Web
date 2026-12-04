<?php

namespace Controllers;

use Core\Controller;
use Core\Permissoes;
use Core\Validator;
use Models\Doacao;

/**
 * API de Doações.
 *   GET    /api/doacoes        index
 *   POST   /api/doacoes        store
 *   PUT    /api/doacoes/{id}   update
 *   DELETE /api/doacoes/{id}   destroy
 *
 * Doação financeira (caixa) exige "financeiro.gerenciar"; doação material,
 * "doacoes.material". Quem não cuida do caixa nem recebe as financeiras.
 */
final class DoacaoController extends Controller
{
    private Doacao $doacoes;

    public function __construct()
    {
        parent::__construct();
        $this->doacoes = new Doacao();
    }

    public function index(): void
    {
        $this->ok($this->doacoes->listarParaApi($this->pode('financeiro.gerenciar')));
    }

    public function store(): void
    {
        $dados = $this->req->todos();
        $this->validar($dados);
        $id = $this->doacoes->criar($this->doacoes->doApi($dados) + ['criado_por' => $this->usuario()['id']]);
        $this->ok($this->doacoes->paraApi($this->doacoes->encontrar($id)), 201);
    }

    public function update(string $id): void
    {
        $atual = $this->doacaoOu404($id);
        $dados = $this->req->todos();
        $this->validar($dados);
        $this->doacoes->atualizar((int) $id, $this->doacoes->doApi($dados) + ['atualizado_por' => $this->usuario()['id']]);
        $this->ok($this->doacoes->paraApi($this->doacoes->encontrar((int) $atual['id'])));
    }

    public function destroy(string $id): void
    {
        $this->doacaoOu404($id);
        $this->doacoes->remover((int) $id);
        $this->ok(['removido' => (int) $id]);
    }

    private function pode(string $permissao): bool
    {
        return Permissoes::pode($this->usuario()['perfil'] ?? null, $permissao);
    }

    private function podeTipo(string $tipo): bool
    {
        return $this->pode($tipo === 'Financeira' ? 'financeiro.gerenciar' : 'doacoes.material');
    }

    /** A doação existe e o perfil pode mexer no tipo dela. */
    private function doacaoOu404(string $id): array
    {
        $doacao = $this->doacoes->encontrar((int) $id);
        if (!$doacao || !$this->podeTipo($doacao['tipo'])) {
            // Sem acesso ao tipo: responde como se não existisse.
            $this->erro('Doação não encontrada.', 404);
        }
        return $doacao;
    }

    private function validar(array $d): void
    {
        $v = new Validator($d);
        $v->obrigatorio('date', 'Data')->data('date', true);
        $v->obrigatorio('origin', 'Origem')->umDe('origin', Doacao::ORIGENS);
        $v->obrigatorio('type', 'Categoria')->umDe('type', Doacao::TIPOS);
        $v->texto('donor', 0, 150)->texto('notes', 0, 500);
        if (($d['type'] ?? '') === 'Financeira') {
            $v->obrigatorio('amount', 'Valor')->numero('amount', 0.01, 99999999);
            $v->obrigatorio('method', 'Forma de pagamento')->umDe('method', Doacao::FORMAS);
        } else {
            $v->obrigatorio('item', 'Item')->texto('item', 2, 150);
            $v->obrigatorio('quantity', 'Quantidade')->numero('quantity', 0.001, 999999);
            $v->obrigatorio('unit', 'Unidade')->umDe('unit', Doacao::UNIDADES);
        }
        if ($v->falhou()) {
            $this->erro('Há campos para corrigir.', 422, $v->erros());
        }
        if (!$this->podeTipo((string) $d['type'])) {
            $this->erro('Seu perfil não pode registrar este tipo de doação.', 403);
        }
    }
}
