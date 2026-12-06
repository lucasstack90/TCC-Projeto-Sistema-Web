<?php

namespace Controllers;

use Core\Controller;
use Core\Database;
use Core\Permissoes;
use Core\Validator;
use Models\Adocao;
use Models\Adotante;
use Models\Animal;
use Models\RegistroClinico;

/**
 * API dos processos de adoção.
 *   GET   /api/adocoes                    index
 *   POST  /api/adocoes                    store        (abre um processo "Novo")
 *   PATCH /api/adocoes/{id}/verificacao   verificacao  (marca/desmarca um item)
 *   POST  /api/adocoes/{id}/etapa         etapa        (muda a etapa)
 *
 * As regras ficam aqui, no servidor: que etapa vai para qual, o que precisa
 * estar verificado e o que acontece ao concluir (o animal passa a "Adotado",
 * ganha o registro no histórico e os outros processos dele são cancelados —
 * tudo numa transação só).
 */
final class AdocaoController extends Controller
{
    /** Status do animal que permitem abrir um processo. */
    private const ANIMAL_ADOTAVEL = ['Disponível', 'Em Lar Temporário'];

    /** Etapa atual => [destino => [itens obrigatórios, observação obrigatória?]] */
    private const ACOES = [
        'Novo' => [
            'Em análise' => [[], false],
            'Recusada'   => [[], true],
            'Cancelada'  => [[], true],
        ],
        'Em análise' => [
            'Aprovada'  => [['interview', 'visit', 'documents'], false],
            'Recusada'  => [[], true],
            'Cancelada' => [[], true],
        ],
        'Aprovada' => [
            'Concluída' => [['term'], false],
            'Cancelada' => [[], true],
        ],
    ];

    private const TEXTO_PADRAO = [
        'Em análise' => 'Análise iniciada.',
        'Aprovada'   => 'Adoção aprovada pela equipe.',
        'Concluída'  => 'Animal entregue ao adotante.',
    ];

    private const ROTULO_ITEM = [
        'interview' => 'Entrevista com o adotante',
        'visit'     => 'Visita à residência',
        'documents' => 'Documentos conferidos',
        'term'      => 'Termo de adoção assinado',
    ];

    private Adocao $adocoes;

    public function __construct()
    {
        parent::__construct();
        $this->adocoes = new Adocao();
    }

    public function index(): void
    {
        $lista = $this->adocoes->listarParaApi();
        // Quem só vê o painel (voluntário, veterinário) recebe o animal e a etapa,
        // sem nada do adotante nem a linha do tempo (LGPD).
        $perfil = $this->usuario()['perfil'] ?? null;
        if (!Permissoes::pode($perfil, 'adotantes.gerenciar') && !Permissoes::pode($perfil, 'pagina.relatorios')) {
            $lista = array_map(fn (array $p): array => ['adopterId' => null, 'adopterShort' => '', 'adopterDistrict' => '', 'log' => []] + $p, $lista);
        }
        $this->ok($lista);
    }

    public function store(): void
    {
        $dados = $this->req->todos();
        $v = new Validator($dados);
        $v->obrigatorio('animalId', 'Animal')->obrigatorio('adopterId', 'Adotante');
        $v->obrigatorio('openedAt', 'Data')->data('openedAt', true);
        $v->texto('note', 0, 500);
        if ($v->falhou()) {
            $this->erro('Há campos para corrigir.', 422, $v->erros());
        }
        $animalId = (int) $dados['animalId'];
        $adotanteId = (int) $dados['adopterId'];

        $animal = (new Animal())->ativo($animalId);
        if (!$animal || !in_array($animal['status'], self::ANIMAL_ADOTAVEL, true)) {
            $this->erro('Escolha um animal Disponível ou Em Lar Temporário.', 422, ['animalId' => 'Animal indisponível.']);
        }
        if (!(new Adotante())->ativo($adotanteId)) {
            $this->erro('Adotante não encontrado.', 422, ['adopterId' => 'Adotante inválido.']);
        }
        if ($this->adocoes->existeEmAndamento($animalId, $adotanteId)) {
            $this->erro('Já existe um processo em andamento para este adotante e este animal.', 422);
        }

        $uid = $this->usuario()['id'];
        $nota = trim((string) ($dados['note'] ?? ''));
        $id = Database::transacao(function () use ($animalId, $adotanteId, $dados, $nota, $uid): int {
            $id = $this->adocoes->criar([
                'animal_id' => $animalId, 'adotante_id' => $adotanteId, 'etapa' => 'Novo',
                'aberto_em' => $dados['openedAt'], 'criado_por' => $uid,
            ]);
            $this->adocoes->registrarNoHistorico($id, 'Novo', $nota !== '' ? $nota : 'Processo aberto.', $uid);
            return $id;
        });
        $this->ok($this->adocoes->umParaApi($id), 201);
    }

    public function verificacao(string $id): void
    {
        $processo = $this->processoOu404($id);
        $item = (string) $this->req->input('key');
        if (!isset(Adocao::VERIFICACAO[$item])) {
            $this->erro('Item de verificação inválido.', 422);
        }
        if (!in_array($processo['etapa'], Adocao::EM_ANDAMENTO, true)) {
            $this->erro('Processo encerrado: a verificação não pode mudar.', 422);
        }
        $feito = (bool) $this->req->input('done');
        $uid = $this->usuario()['id'];
        Database::transacao(function () use ($processo, $item, $feito, $uid): void {
            $this->adocoes->marcarVerificacao((int) $processo['id'], $item, $feito);
            $this->adocoes->registrarNoHistorico((int) $processo['id'], $processo['etapa'],
                ($feito ? 'Concluído' : 'Desmarcado') . ': ' . self::ROTULO_ITEM[$item] . '.', $uid);
        });
        $this->ok($this->adocoes->umParaApi((int) $processo['id']));
    }

    public function etapa(string $id): void
    {
        $processo = $this->processoOu404($id);
        $destino = (string) $this->req->input('to');
        $nota = trim((string) $this->req->input('note', ''));

        $regra = self::ACOES[$processo['etapa']][$destino] ?? null;
        if ($regra === null) {
            $this->erro("Não é possível passar de \"{$processo['etapa']}\" para \"{$destino}\".", 422);
        }
        [$exigidos, $precisaNota] = $regra;
        if ($precisaNota && $nota === '') {
            $this->erro('Escreva o motivo antes de continuar.', 422, ['note' => 'Motivo obrigatório.']);
        }
        if (mb_strlen($nota) > 500) {
            $this->erro('O texto pode ter até 500 caracteres.', 422, ['note' => 'Texto longo demais.']);
        }
        $faltam = array_filter($exigidos, fn (string $i): bool => !$processo[Adocao::VERIFICACAO[$i]]);
        if ($faltam !== []) {
            $nomes = implode(', ', array_map(fn (string $i): string => self::ROTULO_ITEM[$i], $faltam));
            $this->erro("Antes, marque na verificação: {$nomes}.", 422);
        }

        $animais = new Animal();
        $animal = $animais->ativo((int) $processo['animal_id']);
        if ($destino === 'Concluída' && (!$animal || $animal['status'] === 'Adotado')) {
            $this->erro('Este animal já consta como Adotado (ou foi removido).', 422);
        }

        $uid = $this->usuario()['id'];
        Database::transacao(function () use ($processo, $destino, $nota, $uid, $animais, $animal): void {
            $pid = (int) $processo['id'];
            $this->adocoes->mudarEtapa($pid, $destino);
            $this->adocoes->registrarNoHistorico($pid, $destino, $nota !== '' ? $nota : (self::TEXTO_PADRAO[$destino] ?? ''), $uid);

            if ($destino !== 'Concluída') {
                return;
            }
            // O animal sai da lista de adoção e ganha o registro no histórico dele.
            $codigo = sprintf('ADO-%04d', $pid);
            $adotante = (new Adotante())->encontrar((int) $processo['adotante_id']);
            $animais->atualizar((int) $animal['id'], ['status' => 'Adotado']);
            (new RegistroClinico())->inserir('historico', (int) $animal['id'], [
                'tipo' => 'Adoção', 'data' => date('Y-m-d'),
                'descricao' => mb_substr('Adotado por ' . ($adotante['nome'] ?? ''), 0, 255),
                'veterinario' => 'Equipe PAWSAFE', 'observacoes' => "Processo {$codigo}",
            ], $uid);
            // Outros interessados no mesmo animal são encerrados automaticamente.
            foreach ($this->adocoes->emAndamentoDoAnimal((int) $animal['id'], $pid) as $outro) {
                $this->adocoes->mudarEtapa((int) $outro['id'], 'Cancelada');
                $this->adocoes->registrarNoHistorico((int) $outro['id'], 'Cancelada', "Animal adotado no processo {$codigo}.", $uid);
            }
        });
        // Devolve todos: concluir pode ter cancelado outros processos.
        $this->ok($this->adocoes->listarParaApi());
    }

    private function processoOu404(string $id): array
    {
        $processo = $this->adocoes->encontrar((int) $id);
        if (!$processo) {
            $this->erro('Processo de adoção não encontrado.', 404);
        }
        return $processo;
    }
}
