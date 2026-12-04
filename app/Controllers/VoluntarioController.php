<?php

namespace Controllers;

use Core\Controller;
use Core\Permissoes;
use Core\Validator;
use Models\TentativaLogin;
use Models\Voluntario;

/**
 * API de Voluntários e Equipe.
 *   GET    /api/voluntarios               index      (lista completa, com contato)
 *   GET    /api/voluntarios/equipe        equipe     (só id e nome: responsável do resgate)
 *   GET    /api/voluntarios/resumo        resumo     (contagens para o painel)
 *   POST   /api/voluntarios               store      (cadastro interno, já entra Ativo)
 *   PUT    /api/voluntarios/{id}          update
 *   PATCH  /api/voluntarios/{id}/status   status     (aprovar, arquivar, inativar, reativar)
 *   DELETE /api/voluntarios/{id}          destroy    (só quem não tem resgate)
 *   POST   /api/voluntarios/inscricao     inscricao  (formulário PÚBLICO, sem login)
 */
final class VoluntarioController extends Controller
{
    /** Inscrições do formulário público por IP a cada 15 minutos (contra robôs). */
    private const INSCRICOES_POR_IP = 5;

    private Voluntario $voluntarios;

    public function __construct()
    {
        parent::__construct();
        $this->voluntarios = new Voluntario();
    }

    public function index(): void
    {
        $this->ok($this->voluntarios->listarParaApi());
    }

    public function equipe(): void
    {
        $this->ok($this->voluntarios->equipe());
    }

    /** Só os números do painel: quantos ativos e quantas inscrições aguardando. */
    public function resumo(): void
    {
        $this->ok($this->voluntarios->resumo());
    }

    public function store(): void
    {
        $dados = $this->req->todos();
        $this->validar($dados);
        if (empty($dados['consent'])) {
            $this->erro('Confirme o consentimento do voluntário (LGPD).', 422, ['consent' => 'Consentimento obrigatório.']);
        }
        $colunas = $this->voluntarios->doApi($dados) + [
            'status'           => 'Ativo',
            'origem'           => 'Cadastro interno',
            'consentimento'    => 1,
            'consentimento_em' => date('Y-m-d H:i:s'),
            'data_cadastro'    => date('Y-m-d'),
            'criado_por'       => $this->usuario()['id'],
        ];
        $id = $this->voluntarios->criar($colunas);
        $this->ok($this->voluntarios->umParaApi($id), 201);
    }

    public function update(string $id): void
    {
        $id = (int) $id;
        $atual = $this->voluntarios->encontrar($id);
        if (!$atual) {
            $this->erro('Voluntário não encontrado.', 404);
        }
        if (!empty($atual['anonimizado_em'])) {
            $this->erro('Cadastro anonimizado (LGPD): não pode ser editado.', 422);
        }
        $dados = $this->req->todos();
        $this->validar($dados, $id);
        // Situação, origem e consentimento não mudam por aqui.
        $colunas = $this->voluntarios->doApi($dados) + ['atualizado_por' => $this->usuario()['id']];
        $this->voluntarios->atualizar($id, $colunas);
        $this->ok($this->voluntarios->umParaApi($id));
    }

    public function status(string $id): void
    {
        $id = (int) $id;
        $atual = $this->voluntarios->encontrar($id);
        if (!$atual) {
            $this->erro('Voluntário não encontrado.', 404);
        }
        if (!empty($atual['anonimizado_em'])) {
            $this->erro('Cadastro anonimizado (LGPD): não pode ser reativado.', 422);
        }
        $novo = (string) $this->req->input('status');
        $permissao = Voluntario::TRANSICOES[$atual['status']][$novo] ?? null;
        if ($permissao === null) {
            $this->erro("Não é possível passar de \"{$atual['status']}\" para \"{$novo}\".", 422);
        }
        if (!Permissoes::pode($this->usuario()['perfil'], $permissao)) {
            $this->erro('Seu perfil não tem permissão para esta ação.', 403);
        }
        $this->voluntarios->mudarStatus($id, $novo, $this->usuario()['id']);
        $this->ok($this->voluntarios->umParaApi($id));
    }

    public function destroy(string $id): void
    {
        $id = (int) $id;
        $v = $this->voluntarios->encontrar($id);
        if (!$v) {
            $this->erro('Voluntário não encontrado.', 404);
        }
        $resgates = $this->voluntarios->resgatesDe($id);
        if ($resgates > 0) {
            $this->erro("{$v['nome']} é responsável por {$resgates} resgate(s). Use “Inativar” para manter o histórico.", 422);
        }
        $this->voluntarios->remover($id);
        $this->ok(['removido' => $id]);
    }

    /**
     * Formulário público de inscrição (Pages/voluntario-cadastro.html).
     * Sem login: a pessoa entra como "Interessado" e a equipe aprova depois.
     * Proteções: token CSRF (rota), campo-isca para robôs e limite por IP.
     */
    public function inscricao(): void
    {
        $dados = $this->req->todos();

        // Campo-isca: invisível para pessoas; robô que preenche tudo é ignorado em silêncio.
        if (trim((string) ($dados['website'] ?? '')) !== '') {
            $this->ok(['jaCadastrado' => false]);
        }

        $limite = new TentativaLogin();
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($limite->segundosBloqueado($ip, 'inscricao-voluntario', self::INSCRICOES_POR_IP) > 0) {
            $this->erro('Muitas inscrições seguidas deste computador. Tente de novo mais tarde.', 429);
        }

        $this->validar($dados, null, false);
        if (empty($dados['consent'])) {
            $this->erro('Confirme que autoriza o uso dos seus dados (LGPD).', 422, ['consent' => 'Consentimento obrigatório.']);
        }
        $limite->registrarErro($ip, 'inscricao-voluntario');

        // E-mail já inscrito: não revela nada da ficha, só avisa.
        if ($this->voluntarios->emailEmUso((string) $dados['email'])) {
            $this->ok(['jaCadastrado' => true]);
        }

        $colunas = $this->voluntarios->doApi(array_intersect_key($dados, array_flip(
            ['name', 'email', 'phone', 'skills', 'experience', 'days', 'shifts']
        ))) + [
            'funcao'           => 'Voluntário',
            'status'           => 'Interessado',
            'origem'           => 'Formulário',
            'consentimento'    => 1,
            'consentimento_em' => date('Y-m-d H:i:s'),
            'data_cadastro'    => date('Y-m-d'),
        ];
        $this->voluntarios->criar($colunas);
        $this->ok(['jaCadastrado' => false], 201);
    }

    private function validar(array $dados, ?int $id = null, bool $conferirEmail = true): void
    {
        $v = new Validator($dados);
        $v->obrigatorio('name', 'Nome')->texto('name', 3, 120);
        $v->obrigatorio('email', 'E-mail')->email('email')->texto('email', 0, 160);
        $v->obrigatorio('phone', 'Telefone')->texto('phone', 0, 20);
        $v->texto('experience', 0, 1000)->texto('notes', 0, 1000);
        if (array_key_exists('role', $dados)) {
            $v->umDe('role', Voluntario::FUNCOES);
        }
        if (strlen(preg_replace('/\D/', '', (string) ($dados['phone'] ?? ''))) < 10) {
            $v->marcar('phone', 'Informe o telefone com DDD.');
        }
        $listas = [
            'skills' => [Voluntario::HABILIDADES, 'Marque ao menos uma habilidade.'],
            'days'   => [Voluntario::DIAS, 'Marque ao menos um dia disponível.'],
            'shifts' => [Voluntario::TURNOS, 'Marque ao menos um turno disponível.'],
        ];
        foreach ($listas as $campo => [$permitidos, $mensagem]) {
            $valores = $dados[$campo] ?? [];
            if (!is_array($valores) || $valores === []) {
                $v->marcar($campo, $mensagem);
            } elseif (array_diff($valores, $permitidos) !== []) {
                $v->marcar($campo, 'Valor fora da lista permitida.');
            }
        }
        if ($v->falhou()) {
            $erros = $v->erros();
            $this->erro(reset($erros), 422, $erros);
        }
        if ($conferirEmail && $this->voluntarios->emailEmUso((string) $dados['email'], $id)) {
            $this->erro('Já existe alguém cadastrado com este e-mail.', 422, ['email' => 'E-mail já cadastrado.']);
        }
    }
}
