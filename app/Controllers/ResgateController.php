<?php

namespace Controllers;

use Core\Controller;
use Core\Database;
use Core\Validator;
use Models\Resgate;

/**
 * API de Resgates.
 *   GET    /api/resgates              index
 *   POST   /api/resgates              store    (entra como "Pendente")
 *   PUT    /api/resgates/{id}         update   (dados da ocorrência)
 *   POST   /api/resgates/{id}/acoes   acao     (muda a etapa ou só anota uma observação)
 *   DELETE /api/resgates/{id}         destroy  (só ocorrência sem animal cadastrado)
 *
 * Etapas: Pendente → Em atendimento → Concluído / Sem sucesso (e "Reabrir").
 * As regras de cada etapa ficam em ACOES, aqui no servidor.
 */
final class ResgateController extends Controller
{
    /**
     * Ações permitidas em cada etapa: destino => observação obrigatória?
     * O destino null é "só observação" (não muda a etapa).
     */
    private const ACOES = [
        'Pendente'       => ['Em atendimento' => false, 'Concluído' => false, 'Sem sucesso' => true, '' => true],
        'Em atendimento' => ['Concluído' => false, 'Sem sucesso' => true, '' => true],
        'Concluído'      => ['Em atendimento' => true],
        'Sem sucesso'    => ['Em atendimento' => true],
    ];

    /** Texto do histórico quando a pessoa não escreve observação. */
    private const TEXTO_PADRAO = [
        'Em atendimento' => 'Equipe iniciou o atendimento.',
        'Concluído'      => 'Resgate concluído.',
    ];

    private Resgate $resgates;

    public function __construct()
    {
        parent::__construct();
        $this->resgates = new Resgate();
    }

    public function index(): void
    {
        $this->ok($this->resgates->listarParaApi());
    }

    public function store(): void
    {
        $dados = $this->req->todos();
        $this->validar($dados);
        $uid = $this->usuario()['id'];

        $id = Database::transacao(function () use ($dados, $uid): int {
            $id = $this->resgates->criar($this->resgates->doApi($dados) + [
                'etapa' => 'Pendente', 'criado_por' => $uid,
            ]);
            $this->resgates->registrarNoHistorico($id, 'Pendente', 'Ocorrência registrada.', $uid);
            return $id;
        });
        $this->ok($this->resgates->umParaApi($id), 201);
    }

    public function update(string $id): void
    {
        $atual = $this->resgateOu404($id);
        $dados = $this->req->todos();
        $this->validar($dados, (int) $atual['responsavel_id']);
        $uid = $this->usuario()['id'];

        Database::transacao(function () use ($atual, $dados, $uid): void {
            $this->resgates->atualizar((int) $atual['id'], $this->resgates->doApi($dados));
            $this->resgates->registrarNoHistorico((int) $atual['id'], $atual['etapa'], 'Dados da ocorrência atualizados.', $uid);
        });
        $this->ok($this->resgates->umParaApi((int) $atual['id']));
    }

    public function acao(string $id): void
    {
        $atual = $this->resgateOu404($id);
        $destino = (string) ($this->req->input('to') ?? '');
        $nota = trim((string) $this->req->input('note', ''));

        $permitidas = self::ACOES[$atual['etapa']] ?? [];
        if (!array_key_exists($destino, $permitidas)) {
            $this->erro("Ação não permitida para um resgate \"{$atual['etapa']}\".", 422);
        }
        if ($permitidas[$destino] && $nota === '') {
            $this->erro('Escreva a observação antes de continuar.', 422, ['note' => 'Observação obrigatória.']);
        }
        if (mb_strlen($nota) > 500) {
            $this->erro('A observação pode ter até 500 caracteres.', 422, ['note' => 'Texto longo demais.']);
        }

        $uid = $this->usuario()['id'];
        Database::transacao(function () use ($atual, $destino, $nota, $uid): void {
            $etapa = $atual['etapa'];
            if ($destino !== '') {
                $this->resgates->mudarEtapa((int) $atual['id'], $destino);
                $etapa = $destino;
            }
            $texto = $nota !== '' ? $nota : (self::TEXTO_PADRAO[$destino] ?? 'Observação registrada.');
            $this->resgates->registrarNoHistorico((int) $atual['id'], $etapa, $texto, $uid);
        });
        $this->ok($this->resgates->umParaApi((int) $atual['id']));
    }

    public function destroy(string $id): void
    {
        $atual = $this->resgateOu404($id);
        // O vínculo com o animal faz parte do histórico dele: não se apaga.
        if ($this->resgates->quantosAnimais((int) $atual['id']) > 0) {
            $this->erro('Esta ocorrência tem animal cadastrado e fica no histórico. Não é possível excluir.', 422);
        }
        $this->resgates->remover((int) $atual['id']);
        $this->ok(['removido' => (int) $atual['id']]);
    }

    private function resgateOu404(string $id): array
    {
        $resgate = $this->resgates->encontrar((int) $id);
        if (!$resgate) {
            $this->erro('Resgate não encontrado.', 404);
        }
        return $resgate;
    }

    private function validar(array $dados, ?int $responsavelAtual = null): void
    {
        $v = new Validator($dados);
        $v->obrigatorio('date', 'Data')->data('date', true);
        $v->obrigatorio('priority', 'Prioridade')->umDe('priority', Resgate::PRIORIDADES);
        $v->obrigatorio('species', 'Espécie')->umDe('species', Resgate::ESPECIES);
        $v->obrigatorio('quantity', 'Quantidade')->numero('quantity', 1, 999);
        $v->obrigatorio('description', 'Descrição')->texto('description', 5, 1000);
        $v->obrigatorio('street', 'Rua')->texto('street', 2, 120);
        $v->obrigatorio('district', 'Bairro')->texto('district', 2, 80);
        $v->obrigatorio('city', 'Cidade')->texto('city', 2, 80);
        $v->texto('number', 0, 10)->texto('reference', 0, 200)->texto('reporter', 0, 120);
        $v->obrigatorio('responsibleId', 'Responsável');
        if ($v->falhou()) {
            $this->erro('Há campos para corrigir.', 422, $v->erros());
        }
        if (!$this->resgates->responsavelValido((int) $dados['responsibleId'], $responsavelAtual)) {
            $this->erro('Escolha um responsável ativo da equipe.', 422, ['responsibleId' => 'Responsável inválido.']);
        }
    }
}
