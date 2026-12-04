<?php

namespace Controllers;

use Core\Controller;
use Core\Database;
use Models\Adocao;
use Models\Adotante;
use Models\LgpdSolicitacao;
use Models\Voluntario;

/**
 * Direitos do titular dos dados (LGPD, art. 18), atendidos pela coordenação
 * (permissão titulares.gerenciar, só administrador):
 *
 *   GET  /api/adotantes/{id}/dados-pessoais     exportarAdotante     (JSON com tudo o que há da pessoa)
 *   POST /api/adotantes/{id}/anonimizar         anonimizarAdotante   { note }
 *   GET  /api/voluntarios/{id}/dados-pessoais   exportarVoluntario
 *   POST /api/voluntarios/{id}/anonimizar       anonimizarVoluntario { note }
 *   GET  /api/lgpd/solicitacoes                 solicitacoes         (registro dos atendimentos)
 *
 * Confirmação e correção: são feitas pelas próprias telas de cadastro.
 * Anonimizar apaga os dados pessoais e mantém o histórico (adoções, resgates)
 * sem identificar a pessoa. Todo atendimento fica registrado em lgpd_solicitacoes.
 */
final class TitularController extends Controller
{
    private LgpdSolicitacao $registro;

    public function __construct()
    {
        parent::__construct();
        $this->registro = new LgpdSolicitacao();
    }

    private function usuarioId(): ?int
    {
        return isset($this->usuario()['id']) ? (int) $this->usuario()['id'] : null;
    }

    private function observacao(): string
    {
        $nota = trim((string) $this->req->input('note', ''));
        if (mb_strlen($nota) > 300) {
            $this->erro('A observação pode ter até 300 caracteres.', 422, ['note' => 'Texto longo demais.']);
        }
        return $nota;
    }

    private function pacote(string $tipo, int $id, array $dados): array
    {
        return [
            'titular'    => $tipo,
            'numero'     => $id,
            'geradoEm'   => date('Y-m-d H:i:s'),
            'controlador' => (new \Models\Relatorio())->contatoPrivacidade(),
            'dados'      => $dados,
        ];
    }

    // ------------------------------------------------------------------
    // Adotantes
    // ------------------------------------------------------------------

    public function exportarAdotante(string $id): void
    {
        $dados = (new Adotante())->dadosPessoais((int) $id);
        if ($dados === null) {
            $this->erro('Adotante não encontrado (ou já anonimizado).', 404);
        }
        $this->registro->registrar('exportacao', 'adotante', (int) $id, null, $this->usuarioId());
        $this->ok($this->pacote('adotante', (int) $id, $dados));
    }

    public function anonimizarAdotante(string $id): void
    {
        $id = (int) $id;
        $adotantes = new Adotante();
        if (!$adotantes->naoAnonimizado($id)) {
            $this->erro('Adotante não encontrado (ou já anonimizado).', 404);
        }
        if ((new Adocao())->emAndamentoDoAdotante($id) > 0) {
            $this->erro('Há processo de adoção em andamento com este adotante. Conclua ou cancele o processo antes de anonimizar.', 422);
        }
        $nota = $this->observacao();
        $uid = $this->usuarioId();
        $arquivos = Database::transacao(function () use ($adotantes, $id, $nota, $uid): array {
            $arquivos = $adotantes->anonimizar($id, $uid);
            $this->registro->registrar('anonimizacao', 'adotante', $id, $nota, $uid);
            return $arquivos;
        });
        Adotante::apagarArquivos($arquivos);
        $this->ok(['anonimizado' => $id]);
    }

    // ------------------------------------------------------------------
    // Voluntários
    // ------------------------------------------------------------------

    public function exportarVoluntario(string $id): void
    {
        $dados = (new Voluntario())->dadosPessoais((int) $id);
        if ($dados === null) {
            $this->erro('Voluntário não encontrado (ou já anonimizado).', 404);
        }
        $this->registro->registrar('exportacao', 'voluntario', (int) $id, null, $this->usuarioId());
        $this->ok($this->pacote('voluntario', (int) $id, $dados));
    }

    public function anonimizarVoluntario(string $id): void
    {
        $id = (int) $id;
        $voluntarios = new Voluntario();
        $atual = $voluntarios->encontrar($id);
        if (!$atual || !empty($atual['anonimizado_em'])) {
            $this->erro('Voluntário não encontrado (ou já anonimizado).', 404);
        }
        $nota = $this->observacao();
        $uid = $this->usuarioId();
        Database::transacao(function () use ($voluntarios, $id, $nota, $uid): void {
            $voluntarios->anonimizar($id, $uid);
            $this->registro->registrar('anonimizacao', 'voluntario', $id, $nota, $uid);
        });
        $this->ok($voluntarios->umParaApi($id));
    }

    public function solicitacoes(): void
    {
        $this->ok($this->registro->listarParaApi());
    }
}
