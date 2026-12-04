<?php

/**
 * Rotas da aplicação.
 *
 * Tudo que começa com /api é a API consumida pela interface (fetch + JSON).
 * As páginas HTML continuam sendo servidas como arquivos estáticos de public/.
 *
 * Proteção em camadas:
 *   - Autenticar: exige login (grupo abaixo);
 *   - [ExigirPermissao::class, 'x']: exige que o perfil tenha a permissão "x"
 *     (o mapa fica em app/Core/Permissoes.php);
 *   - VerificarCsrf: exige o token nas gravações.
 *
 * Para criar um módulo novo, copie o bloco de "animais": rotas apontando para
 * as ações do controller (index, show, store, update, destroy).
 */

use Controllers\AdocaoController;
use Controllers\AdotanteController;
use Controllers\AnimalController;
use Controllers\AuthController;
use Controllers\CaixaController;
use Controllers\ContribuinteController;
use Controllers\DespesaController;
use Controllers\DoacaoController;
use Controllers\EstoqueController;
use Controllers\MetaController;
use Controllers\RelatorioController;
use Controllers\ResgateController;
use Controllers\SenhaController;
use Controllers\TitularController;
use Controllers\UsuarioController;
use Controllers\VeterinarioController;
use Controllers\VoluntarioController;
use Core\Middleware\Autenticar;
use Core\Middleware\ExigirPermissao;
use Core\Middleware\VerificarCsrf;
use Core\Router;

return function (Router $r): void {

    // Atalho: [middleware de permissão] e [permissão + CSRF] para gravações.
    // Com várias permissões, basta o perfil ter qualquer uma delas.
    $pode = fn (string ...$permissoes): array => [[ExigirPermissao::class, ...$permissoes]];
    $grava = fn (string ...$permissoes): array => [[ExigirPermissao::class, ...$permissoes], VerificarCsrf::class];

    // --- Públicas (sem login) -------------------------------------------
    $r->get('/api/ping', [MetaController::class, 'ping']);
    $r->get('/api/csrf', [MetaController::class, 'csrf']);
    $r->post('/api/auth/login', [AuthController::class, 'login'], [VerificarCsrf::class]);
    // Esqueci minha senha: link de uso único enviado ao e-mail da conta.
    $r->post('/api/auth/esqueci', [SenhaController::class, 'esqueci'], [VerificarCsrf::class]);
    $r->post('/api/auth/redefinir/validar', [SenhaController::class, 'validar'], [VerificarCsrf::class]);
    $r->post('/api/auth/redefinir', [SenhaController::class, 'redefinir'], [VerificarCsrf::class]);
    // Formulário público de inscrição de voluntários (Pages/voluntario-cadastro.html).
    $r->post('/api/voluntarios/inscricao', [VoluntarioController::class, 'inscricao'], [VerificarCsrf::class]);
    // Política de privacidade (Pages/privacidade.html): contato da ONG e do encarregado de dados.
    $r->get('/api/privacidade', [RelatorioController::class, 'privacidade']);

    // --- Exigem login ---------------------------------------------------
    $r->grupo([Autenticar::class], function (Router $r) use ($pode, $grava): void {
        $r->get('/api/auth/eu', [AuthController::class, 'eu']);
        $r->post('/api/auth/logout', [AuthController::class, 'logout'], [VerificarCsrf::class]);
        $r->put('/api/auth/tema', [AuthController::class, 'tema'], [VerificarCsrf::class]);
        $r->put('/api/auth/senha', [SenhaController::class, 'trocar'], [VerificarCsrf::class]);

        // Animais: a lista também alimenta o painel, as doações (despesa ligada ao animal)
        // e o relatório; administrador e equipe cadastram/editam/excluem.
        $verAnimais = $pode('pagina.animais', 'pagina.dashboard', 'pagina.doacoes', 'pagina.relatorios');
        $r->get('/api/animais', [AnimalController::class, 'index'], $verAnimais);
        $r->get('/api/animais/{id}', [AnimalController::class, 'show'], $pode('pagina.animais'));
        $r->get('/api/animais/{id}/foto', [AnimalController::class, 'foto'], $verAnimais);
        $r->post('/api/animais', [AnimalController::class, 'store'], $grava('animais.cadastrar'));
        $r->put('/api/animais/{id}', [AnimalController::class, 'update'], $grava('animais.cadastrar'));
        $r->delete('/api/animais/{id}', [AnimalController::class, 'destroy'], $grava('animais.cadastrar'));
        $r->patch('/api/animais/{id}/status', [AnimalController::class, 'status'], $grava('animais.cadastrar'));

        // Adotantes e documentos (dados pessoais — LGPD): só administrador e equipe.
        // Os documentos ficam fora da pasta pública e só abrem por estas rotas, com login.
        $r->get('/api/adotantes', [AdotanteController::class, 'index'], $pode('adotantes.gerenciar'));
        $r->get('/api/adotantes/{id}', [AdotanteController::class, 'show'], $pode('adotantes.gerenciar'));
        $r->post('/api/adotantes', [AdotanteController::class, 'store'], $grava('adotantes.gerenciar'));
        $r->put('/api/adotantes/{id}', [AdotanteController::class, 'update'], $grava('adotantes.gerenciar'));
        $r->delete('/api/adotantes/{id}', [AdotanteController::class, 'destroy'], $grava('adotantes.gerenciar'));
        $r->post('/api/adotantes/{id}/documentos', [AdotanteController::class, 'enviarDocumento'], $grava('adotantes.gerenciar'));
        $r->get('/api/adotantes/{id}/documentos/{doc}', [AdotanteController::class, 'documento'], $pode('adotantes.gerenciar'));
        $r->delete('/api/adotantes/{id}/documentos/{doc}', [AdotanteController::class, 'removerDocumento'], $grava('adotantes.gerenciar'));

        // Processos de adoção: o painel e o relatório só leem (sem dados do adotante para quem não pode).
        $r->get('/api/adocoes', [AdocaoController::class, 'index'], $pode('pagina.adocoes', 'pagina.dashboard', 'pagina.relatorios'));
        $r->post('/api/adocoes', [AdocaoController::class, 'store'], $grava('adotantes.gerenciar'));
        $r->patch('/api/adocoes/{id}/verificacao', [AdocaoController::class, 'verificacao'], $grava('adotantes.gerenciar'));
        $r->post('/api/adocoes/{id}/etapa', [AdocaoController::class, 'etapa'], $grava('adotantes.gerenciar'));

        // Resgates: quem acessa a página registra e atualiza as ocorrências.
        $r->get('/api/resgates', [ResgateController::class, 'index'], $pode('pagina.resgates', 'pagina.dashboard', 'pagina.relatorios'));
        $r->post('/api/resgates', [ResgateController::class, 'store'], $grava('pagina.resgates'));
        $r->put('/api/resgates/{id}', [ResgateController::class, 'update'], $grava('pagina.resgates'));
        $r->post('/api/resgates/{id}/acoes', [ResgateController::class, 'acao'], $grava('pagina.resgates'));
        $r->delete('/api/resgates/{id}', [ResgateController::class, 'destroy'], $grava('pagina.resgates'));

        // Voluntários: contato só para quem gerencia; a tela de resgates recebe só id e nome.
        $r->get('/api/voluntarios', [VoluntarioController::class, 'index'], $pode('pagina.voluntarios'));
        $r->get('/api/voluntarios/equipe', [VoluntarioController::class, 'equipe'], $pode('pagina.resgates'));
        $r->get('/api/voluntarios/resumo', [VoluntarioController::class, 'resumo'], $pode('pagina.dashboard'));
        $r->post('/api/voluntarios', [VoluntarioController::class, 'store'], $grava('voluntarios.gerenciar'));
        $r->put('/api/voluntarios/{id}', [VoluntarioController::class, 'update'], $grava('voluntarios.gerenciar'));
        $r->patch('/api/voluntarios/{id}/status', [VoluntarioController::class, 'status'], $grava('voluntarios.aprovar', 'voluntarios.gerenciar'));
        $r->delete('/api/voluntarios/{id}', [VoluntarioController::class, 'destroy'], $grava('voluntarios.gerenciar'));

        // Direitos do titular (LGPD): exportar e anonimizar dados pessoais (coordenação).
        $r->get('/api/adotantes/{id}/dados-pessoais', [TitularController::class, 'exportarAdotante'], $pode('titulares.gerenciar'));
        $r->post('/api/adotantes/{id}/anonimizar', [TitularController::class, 'anonimizarAdotante'], $grava('titulares.gerenciar'));
        $r->get('/api/voluntarios/{id}/dados-pessoais', [TitularController::class, 'exportarVoluntario'], $pode('titulares.gerenciar'));
        $r->post('/api/voluntarios/{id}/anonimizar', [TitularController::class, 'anonimizarVoluntario'], $grava('titulares.gerenciar'));
        $r->get('/api/lgpd/solicitacoes', [TitularController::class, 'solicitacoes'], $pode('titulares.gerenciar'));

        // Doações: o controller confere o tipo (financeira = caixa; material = doacoes.material).
        $verDoacoes = $pode('financeiro.gerenciar', 'doacoes.material');
        $gravaDoacoes = $grava('financeiro.gerenciar', 'doacoes.material');
        $r->get('/api/doacoes', [DoacaoController::class, 'index'], $verDoacoes);
        $r->post('/api/doacoes', [DoacaoController::class, 'store'], $gravaDoacoes);
        $r->put('/api/doacoes/{id}', [DoacaoController::class, 'update'], $gravaDoacoes);
        $r->delete('/api/doacoes/{id}', [DoacaoController::class, 'destroy'], $gravaDoacoes);

        // Caixa: despesas, orçamento mensal e saldo inicial (administrador e financeiro).
        $r->get('/api/despesas', [DespesaController::class, 'index'], $pode('financeiro.gerenciar'));
        $r->post('/api/despesas', [DespesaController::class, 'store'], $grava('financeiro.gerenciar'));
        $r->put('/api/despesas/{id}', [DespesaController::class, 'update'], $grava('financeiro.gerenciar'));
        $r->delete('/api/despesas/{id}', [DespesaController::class, 'destroy'], $grava('financeiro.gerenciar'));
        $r->get('/api/financeiro/orcamento', [CaixaController::class, 'orcamento'], $pode('financeiro.gerenciar'));
        $r->get('/api/financeiro/saldo-inicial', [CaixaController::class, 'saldoInicial'], $pode('financeiro.gerenciar'));
        $r->put('/api/financeiro/ajustes', [CaixaController::class, 'salvar'], $grava('financeiro.gerenciar'));

        // Estoque: o saldo é sempre calculado das movimentações; voluntário só dá baixa por consumo.
        $verEstoque = $pode('pagina.estoque', 'pagina.relatorios');
        $r->get('/api/estoque/itens', [EstoqueController::class, 'itens'], $verEstoque);
        $r->get('/api/estoque/movimentacoes', [EstoqueController::class, 'movimentacoes'], $verEstoque);
        $r->post('/api/estoque/itens', [EstoqueController::class, 'criarItem'], $grava('estoque.movimentar'));
        $r->put('/api/estoque/itens/{id}', [EstoqueController::class, 'atualizarItem'], $grava('estoque.movimentar'));
        $r->patch('/api/estoque/itens/{id}/ativo', [EstoqueController::class, 'ativo'], $grava('estoque.movimentar'));
        $r->delete('/api/estoque/itens/{id}', [EstoqueController::class, 'excluirItem'], $grava('estoque.movimentar'));
        $r->post('/api/estoque/movimentacoes', [EstoqueController::class, 'movimentar'], $grava('estoque.movimentar', 'estoque.consumo'));
        $r->post('/api/estoque/movimentacoes/{id}/estorno', [EstoqueController::class, 'estornar'], $grava('estoque.movimentar'));
        $r->post('/api/estoque/inventario', [EstoqueController::class, 'inventario'], $grava('estoque.movimentar'));

        // Relatório técnico: configuração (dados da ONG, parceria, metas) e análise por período.
        $r->get('/api/relatorio/configuracao', [RelatorioController::class, 'mostrar'], $pode('pagina.relatorios'));
        $r->put('/api/relatorio/configuracao', [RelatorioController::class, 'salvar'], $grava('relatorio.configurar'));
        $r->put('/api/relatorio/analises/{periodo}', [RelatorioController::class, 'analise'], $grava('relatorio.preencher'));

        // Ficha clínica: vacinas, histórico e pesagens ({tipo} = vacinas | historico | pesagens).
        // Veterinário, equipe e administrador registram, corrigem e removem (removido fica guardado).
        $r->post('/api/animais/{id}/{tipo}', [AnimalController::class, 'registrar'], $grava('animais.registros'));
        $r->put('/api/animais/{id}/{tipo}/{registro}', [AnimalController::class, 'corrigir'], $grava('animais.registros'));
        $r->delete('/api/animais/{id}/{tipo}/{registro}', [AnimalController::class, 'removerRegistro'], $grava('animais.registros'));

        // Veterinários: lista para quem registra vacinas; gestão só do administrador (módulo Cadastros).
        $r->get('/api/veterinarios', [VeterinarioController::class, 'index'], $pode('veterinarios.ver'));
        $r->post('/api/veterinarios', [VeterinarioController::class, 'store'], $grava('veterinarios.gerenciar'));
        $r->put('/api/veterinarios/{id}', [VeterinarioController::class, 'update'], $grava('veterinarios.gerenciar'));
        $r->delete('/api/veterinarios/{id}', [VeterinarioController::class, 'destroy'], $grava('veterinarios.gerenciar'));

        // Contribuintes: têm CPF/CNPJ (LGPD) — equipe e financeiro consultam para registrar doações; gestão só do administrador.
        $r->get('/api/contribuintes', [ContribuinteController::class, 'index'], $pode('contribuintes.ver'));
        $r->post('/api/contribuintes', [ContribuinteController::class, 'store'], $grava('contribuintes.gerenciar'));
        $r->put('/api/contribuintes/{id}', [ContribuinteController::class, 'update'], $grava('contribuintes.gerenciar'));
        $r->delete('/api/contribuintes/{id}', [ContribuinteController::class, 'destroy'], $grava('contribuintes.gerenciar'));

        // Usuários do sistema: só administrador.
        $r->get('/api/usuarios', [UsuarioController::class, 'index'], $pode('usuarios.gerenciar'));
        $r->post('/api/usuarios', [UsuarioController::class, 'store'], $grava('usuarios.gerenciar'));
        $r->put('/api/usuarios/{id}', [UsuarioController::class, 'update'], $grava('usuarios.gerenciar'));
        $r->delete('/api/usuarios/{id}', [UsuarioController::class, 'destroy'], $grava('usuarios.gerenciar'));
    });
};
