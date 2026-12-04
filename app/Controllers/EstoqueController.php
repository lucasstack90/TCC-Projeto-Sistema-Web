<?php

namespace Controllers;

use Core\Controller;
use Core\Database;
use Core\Permissoes;
use Core\Validator;
use Models\Animal;
use Models\Estoque;

/**
 * API do Estoque.
 *   GET   /api/estoque/itens                        itens
 *   POST  /api/estoque/itens                        criarItem
 *   PUT   /api/estoque/itens/{id}                   atualizarItem
 *   PATCH /api/estoque/itens/{id}/ativo             ativo          (inativar / reativar)
 *   DELETE /api/estoque/itens/{id}                  excluirItem    (só item sem movimentação)
 *   GET   /api/estoque/movimentacoes                movimentacoes
 *   POST  /api/estoque/movimentacoes                movimentar     (entrada ou saída)
 *   POST  /api/estoque/inventario                   inventario     (ajuste por contagem)
 *   POST  /api/estoque/movimentacoes/{id}/estorno   estornar
 *
 * As regras do saldo ficam aqui: não sai mais do que existe, lote vencido só
 * sai como perda, mesmo lote não tem duas validades, e quem só tem
 * "estoque.consumo" (voluntário) só dá baixa por consumo ou uso em animal.
 * Cada gravação trava o item (SELECT ... FOR UPDATE) dentro de uma transação.
 */
final class EstoqueController extends Controller
{
    /** Motivos lançados pelo formulário de entrada/saída (ajuste e estorno têm rota própria). */
    private const MOTIVOS_DO_FORMULARIO = [
        'entrada' => ['doacao', 'compra'],
        'saida'   => ['consumo', 'uso_animal', 'perda', 'repasse'],
    ];
    private const SO_CONSUMO = ['consumo', 'uso_animal'];
    private const COM_PARTE = ['doacao', 'compra', 'repasse'];

    private Estoque $estoque;

    public function __construct()
    {
        parent::__construct();
        $this->estoque = new Estoque();
    }

    // ------------------------------------------------------------------
    // Itens
    // ------------------------------------------------------------------

    public function itens(): void
    {
        $this->ok($this->estoque->itensParaApi());
    }

    public function criarItem(): void
    {
        $dados = $this->req->todos();
        $embalagens = $this->validarItem($dados);
        $id = Database::transacao(function () use ($dados, $embalagens): int {
            $id = $this->estoque->criar($this->estoque->itemDoApi($dados) + ['ativo' => 1]);
            $this->estoque->salvarEmbalagens($id, $embalagens);
            return $id;
        });
        $this->ok($this->estoque->itemParaApi($id), 201);
    }

    public function atualizarItem(string $id): void
    {
        $atual = $this->itemOu404($id);
        $dados = $this->req->todos();
        $embalagens = $this->validarItem($dados, (int) $id);
        // Com movimentações, unidade e controle de validade ficam fixos
        // (senão 30 "kg" do histórico virariam 30 "un").
        $novo = $this->estoque->itemDoApi($dados);
        if ($this->estoque->temMovimentacoes((int) $id)
            && ($novo['unidade'] !== $atual['unidade'] || $novo['controla_validade'] !== (int) $atual['controla_validade'])) {
            $this->erro('Unidade e controle de validade não mudam depois que o item tem movimentações.', 422);
        }
        Database::transacao(function () use ($id, $dados, $embalagens): void {
            $this->estoque->atualizar((int) $id, $this->estoque->itemDoApi($dados));
            $this->estoque->salvarEmbalagens((int) $id, $embalagens);
        });
        $this->ok($this->estoque->itemParaApi((int) $id));
    }

    public function ativo(string $id): void
    {
        $item = $this->itemOu404($id);
        $ativar = (bool) $this->req->input('active');
        if (!$ativar && $item['ativo'] && $this->estoque->saldo((int) $id) > 0) {
            $this->erro('Ainda há saldo deste item. Zere o saldo (saída ou inventário) antes de inativar.', 422);
        }
        $this->estoque->atualizar((int) $id, ['ativo' => $ativar ? 1 : 0]);
        $this->ok($this->estoque->itemParaApi((int) $id));
    }

    public function excluirItem(string $id): void
    {
        $this->itemOu404($id);
        if ($this->estoque->temMovimentacoes((int) $id)) {
            $this->erro('Este item tem movimentações e fica no histórico. Use “Inativar”.', 422);
        }
        Database::transacao(function () use ($id): void {
            $this->estoque->salvarEmbalagens((int) $id, []);
            $this->estoque->remover((int) $id);
        });
        $this->ok(['removido' => (int) $id]);
    }

    // ------------------------------------------------------------------
    // Movimentações
    // ------------------------------------------------------------------

    public function movimentacoes(): void
    {
        $this->ok($this->estoque->movimentacoesParaApi());
    }

    public function movimentar(): void
    {
        $d = $this->req->todos();
        $v = new Validator($d);
        $v->obrigatorio('itemId', 'Item')->obrigatorio('type', 'Tipo')->umDe('type', ['entrada', 'saida']);
        $v->obrigatorio('reason', 'Motivo')->obrigatorio('qty', 'Quantidade')->numero('qty', 0.001, 9999999);
        $v->obrigatorio('date', 'Data')->data('date', true);
        $v->texto('party', 0, 150)->texto('note', 0, 500)->texto('packageLabel', 0, 80);
        if ($v->falhou()) {
            $this->erro('Há campos para corrigir.', 422, $v->erros());
        }

        $tipo = $d['type'];
        $motivo = (string) $d['reason'];
        if (!in_array($motivo, self::MOTIVOS_DO_FORMULARIO[$tipo], true)) {
            $this->erro('Motivo inválido para este tipo de movimentação.', 422, ['reason' => 'Motivo inválido.']);
        }
        // Voluntário: só baixa por consumo ou uso em animal.
        if (!$this->pode('estoque.movimentar') && !($tipo === 'saida' && in_array($motivo, self::SO_CONSUMO, true))) {
            $this->erro('Seu perfil só registra saída por consumo ou uso em animal.', 403);
        }

        $qtd = round((float) $d['qty'], 3);
        $parte = trim((string) ($d['party'] ?? ''));
        $nota = trim((string) ($d['note'] ?? ''));
        $animalId = $motivo === 'uso_animal' ? (int) ($d['animalId'] ?? 0) : null;
        if ($motivo === 'uso_animal' && (!$animalId || !(new Animal())->ativo($animalId))) {
            $this->erro('Selecione o animal que recebeu o item.', 422, ['animalId' => 'Animal inválido.']);
        }
        if ($motivo === 'repasse' && $parte === '') {
            $this->erro('Informe a ONG de destino.', 422, ['party' => 'Obrigatório no repasse.']);
        }
        if ($motivo === 'perda' && $nota === '') {
            $this->erro('Descreva o motivo da perda ou descarte.', 422, ['note' => 'Obrigatório na perda.']);
        }

        $id = Database::transacao(function () use ($d, $tipo, $motivo, $qtd, $parte, $nota, $animalId): int {
            $item = $this->itemAtivoTravado((int) $d['itemId']);
            $lotes = $tipo === 'entrada'
                ? $this->lotesDeEntrada($item, $d, $qtd)
                : $this->lotesDeSaida($item, (array) ($d['lots'] ?? []), $qtd, $motivo, $d['date']);

            return $this->estoque->registrarMovimentacao([
                'item_id' => (int) $item['id'], 'tipo' => $tipo, 'motivo' => $motivo, 'quantidade' => $qtd,
                'data' => $d['date'], 'embalagem_rotulo' => trim((string) ($d['packageLabel'] ?? '')) ?: null,
                'animal_id' => $animalId, 'parte' => in_array($motivo, self::COM_PARTE, true) && $parte !== '' ? $parte : null,
                'observacao' => $nota ?: null,
            ] + $this->autor(), $lotes);
        });
        $this->ok($this->estoque->movimentacoesParaApi([$id]), 201);
    }

    /**
     * Inventário: a contagem física corrige o saldo com uma entrada e/ou uma
     * saída de "ajuste" (com justificativa). { itemId, note, plus: [...], minus: [...] }
     */
    public function inventario(): void
    {
        $d = $this->req->todos();
        $nota = trim((string) ($d['note'] ?? ''));
        if ($nota === '' || mb_strlen($nota) > 500) {
            $this->erro('Escreva a justificativa do ajuste (até 500 caracteres).', 422, ['note' => 'Obrigatória.']);
        }
        $mais = array_values((array) ($d['plus'] ?? []));
        $menos = array_values((array) ($d['minus'] ?? []));
        if ($mais === [] && $menos === []) {
            $this->erro('A contagem bate com o sistema. Nenhum ajuste necessário.', 422);
        }

        $ids = Database::transacao(function () use ($d, $nota, $mais, $menos): array {
            $item = $this->itemAtivoTravado((int) ($d['itemId'] ?? 0));
            $controla = (bool) $item['controla_validade'];
            $lotesAtuais = $controla ? $this->estoque->saldosPorLote((int) $item['id']) : [];
            $ids = [];

            foreach (['entrada' => $mais, 'saida' => $menos] as $tipo => $partes) {
                if ($partes === []) {
                    continue;
                }
                $lotes = [];
                $total = 0.0;
                foreach ($partes as $p) {
                    $qtd = round((float) ($p['qty'] ?? 0), 3);
                    if ($qtd <= 0) {
                        $this->erro('Quantidade de ajuste inválida.', 422);
                    }
                    if ($controla) {
                        $lote = (string) ($p['lot'] ?? '');
                        if (!isset($lotesAtuais[$lote])) {
                            $this->erro("Lote {$lote} não existe neste item. Para lote novo, registre uma entrada.", 422);
                        }
                        if ($tipo === 'saida' && $qtd > $lotesAtuais[$lote]['saldo'] + 0.0005) {
                            $this->erro("O ajuste tira mais do que há no lote {$lote}.", 422);
                        }
                        $lotes[] = ['lot' => $lote, 'expiry' => $lotesAtuais[$lote]['validade'], 'qty' => $qtd];
                    }
                    $total += $qtd;
                }
                $total = round($total, 3);
                if (!$controla && $tipo === 'saida' && $total > $this->estoque->saldo((int) $item['id']) + 0.0005) {
                    $this->erro('O ajuste tira mais do que o saldo atual.', 422);
                }
                $ids[] = $this->estoque->registrarMovimentacao([
                    'item_id' => (int) $item['id'], 'tipo' => $tipo, 'motivo' => 'ajuste', 'quantidade' => $total,
                    'data' => date('Y-m-d'), 'observacao' => $nota,
                ] + $this->autor(), $lotes);
            }
            return $ids;
        });
        $this->ok($this->estoque->movimentacoesParaApi($ids), 201);
    }

    /** Estorno: lança o contrário da movimentação; a original continua no histórico. */
    public function estornar(string $id): void
    {
        $nota = trim((string) $this->req->input('note', ''));
        if ($nota === '' || mb_strlen($nota) > 500) {
            $this->erro('O estorno precisa de um motivo (até 500 caracteres).', 422, ['note' => 'Obrigatório.']);
        }

        $ids = Database::transacao(function () use ($id, $nota): array {
            $original = $this->estoque->movimentacao((int) $id);
            if (!$original) {
                $this->erro('Movimentação não encontrada.', 404);
            }
            if ($original['estornado_por'] !== null || $original['motivo'] === 'estorno' || $original['estorno_de'] !== null) {
                $this->erro('Esta movimentação já foi estornada ou é um estorno.', 422);
            }
            $item = $this->itemAtivoTravado((int) $original['item_id']);
            $lotes = array_map(fn (array $l): array => [
                'lot' => $l['lote'], 'expiry' => $l['validade'], 'qty' => (float) $l['quantidade'],
            ], $this->estoque->lotesDaMovimentacao((int) $original['id']));

            // Estornar uma entrada só é possível se o que entrou ainda está no estoque.
            if ($original['tipo'] === 'entrada') {
                $falta = false;
                if ($item['controla_validade']) {
                    $saldos = $this->estoque->saldosPorLote((int) $item['id']);
                    foreach ($lotes as $l) {
                        $falta = $falta || ($saldos[$l['lot']]['saldo'] ?? 0) + 0.0005 < $l['qty'];
                    }
                } else {
                    $falta = $this->estoque->saldo((int) $item['id']) + 0.0005 < (float) $original['quantidade'];
                }
                if ($falta) {
                    $this->erro('Parte desta entrada já saiu do estoque. Estorne as saídas antes ou faça um inventário.', 422);
                }
            }

            $estorno = $this->estoque->registrarMovimentacao([
                'item_id' => (int) $item['id'],
                'tipo' => $original['tipo'] === 'entrada' ? 'saida' : 'entrada',
                'motivo' => 'estorno', 'quantidade' => (float) $original['quantidade'],
                'data' => date('Y-m-d'), 'observacao' => $nota, 'estorno_de' => (int) $original['id'],
            ] + $this->autor(), $lotes);
            $this->estoque->marcarEstornada((int) $original['id'], $estorno);
            return [(int) $original['id'], $estorno];
        });
        $this->ok($this->estoque->movimentacoesParaApi($ids));
    }

    // ------------------------------------------------------------------
    // Regras
    // ------------------------------------------------------------------

    private function pode(string $permissao): bool
    {
        return Permissoes::pode($this->usuario()['perfil'] ?? null, $permissao);
    }

    /** Quem registrou: id e o nome como está hoje (fica no histórico). */
    private function autor(): array
    {
        $u = $this->usuario();
        return ['usuario_id' => (int) $u['id'], 'usuario_nome' => $u['nome']];
    }

    private function itemOu404(string $id): array
    {
        $item = $this->estoque->encontrar((int) $id);
        if (!$item) {
            $this->erro('Item não encontrado.', 404);
        }
        return $item;
    }

    private function itemAtivoTravado(int $id): array
    {
        $item = $this->estoque->travarItem($id);
        if (!$item) {
            $this->erro('Item não encontrado.', 404);
        }
        if (!$item['ativo']) {
            $this->erro('Item inativo: reative antes de movimentar.', 422);
        }
        return $item;
    }

    /** Entrada: item com validade exige um lote (código e validade), coerente com o que já existe. */
    private function lotesDeEntrada(array $item, array $d, float $qtd): array
    {
        if (!$item['controla_validade']) {
            return [];
        }
        $lote = $d['lots'][0] ?? [];
        $codigo = mb_strtoupper(trim((string) ($lote['lot'] ?? '')));
        $validade = (string) ($lote['expiry'] ?? '');
        if ($codigo === '' || mb_strlen($codigo) > 40) {
            $this->erro('Informe o lote impresso na embalagem.', 422, ['lot' => 'Obrigatório.']);
        }
        $v = new Validator(['expiry' => $validade]);
        $v->obrigatorio('expiry', 'Validade')->data('expiry');
        if ($v->falhou()) {
            $this->erro('Informe a validade do lote.', 422, ['expiry' => 'Data inválida.']);
        }
        if ($validade < $d['date']) {
            $this->erro('Este lote já está vencido. Não registre a entrada; descarte o produto.', 422, ['expiry' => 'Lote vencido.']);
        }
        $existente = $this->estoque->saldosPorLote((int) $item['id'])[$codigo] ?? null;
        if ($existente && $existente['validade'] !== $validade) {
            $this->erro("O lote {$codigo} já foi registrado com validade {$existente['validade']}. Confira a data.", 422, ['expiry' => 'Validade diferente.']);
        }
        return [['lot' => $codigo, 'expiry' => $validade, 'qty' => $qtd]];
    }

    /**
     * Saída: confere se há saldo. Com lotes, a soma das partes tem de bater com a
     * quantidade, cada lote precisa ter saldo e lote vencido só sai como perda.
     */
    private function lotesDeSaida(array $item, array $partes, float $qtd, string $motivo, string $data): array
    {
        if (!$item['controla_validade']) {
            if ($qtd > $this->estoque->saldo((int) $item['id']) + 0.0005) {
                $this->erro('Saldo insuficiente para esta saída.', 422, ['qty' => 'Maior que o saldo.']);
            }
            return [];
        }
        $saldos = $this->estoque->saldosPorLote((int) $item['id']);
        $lotes = [];
        $soma = 0.0;
        foreach ($partes as $p) {
            $codigo = (string) ($p['lot'] ?? '');
            $parte = round((float) ($p['qty'] ?? 0), 3);
            $atual = $saldos[$codigo] ?? null;
            if (!$atual || $parte <= 0 || $parte > $atual['saldo'] + 0.0005) {
                $this->erro('Quantidade maior que o disponível nos lotes.', 422, ['qty' => 'Sem saldo no lote.']);
            }
            if ($atual['validade'] < $data && $motivo !== 'perda') {
                $this->erro("O lote {$codigo} está vencido: só pode sair como “Perda / descarte”.", 422);
            }
            $lotes[] = ['lot' => $codigo, 'expiry' => $atual['validade'], 'qty' => $parte];
            $soma += $parte;
        }
        if ($lotes === [] || abs(round($soma, 3) - $qtd) > 0.0005) {
            $this->erro('Os lotes da saída não batem com a quantidade.', 422, ['qty' => 'Confira os lotes.']);
        }
        return $lotes;
    }

    /** Valida o item e devolve as embalagens limpas. */
    private function validarItem(array $d, ?int $id = null): array
    {
        $v = new Validator($d);
        $v->obrigatorio('name', 'Nome')->texto('name', 2, 120);
        $v->obrigatorio('category', 'Categoria')->umDe('category', Estoque::CATEGORIAS);
        $v->obrigatorio('unit', 'Unidade')->umDe('unit', Estoque::UNIDADES);
        $v->obrigatorio('min', 'Estoque mínimo')->numero('min', 0, 9999999);
        $v->texto('notes', 0, 500);
        if ($v->falhou()) {
            $this->erro('Há campos para corrigir.', 422, $v->erros());
        }
        if ($this->estoque->nomeEmUso((string) $d['name'], $id)) {
            $this->erro('Já existe um item com esse nome.', 422, ['name' => 'Nome repetido.']);
        }
        $embalagens = [];
        $nomes = [];
        foreach ((array) ($d['packages'] ?? []) as $e) {
            $nome = trim((string) ($e['name'] ?? ''));
            $tamanho = (float) ($e['size'] ?? 0);
            $chave = mb_strtolower($nome);
            if ($nome === '' || mb_strlen($nome) > 60 || $tamanho <= 0 || isset($nomes[$chave])) {
                $this->erro('Confira as embalagens: nome único e tamanho maior que zero.', 422, ['packages' => 'Embalagem inválida.']);
            }
            $nomes[$chave] = true;
            $embalagens[] = ['name' => $nome, 'size' => $tamanho];
        }
        return $embalagens;
    }
}
