<?php

namespace Core\Middleware;

use Core\Database;
use Core\Request;
use Core\Response;
use Core\Session;

/**
 * Exige que exista um usuário logado. Use nas rotas da API que mexem em dados.
 *
 * A cada requisição confere no banco se a conta continua ativa e se a senha é a
 * mesma do login (senha_versao): trocar ou redefinir a senha, ou desativar a
 * conta, encerra na hora as sessões abertas em outros computadores.
 */
final class Autenticar implements Middleware
{
    public function tratar(Request $req): void
    {
        if (!Session::logado()) {
            Response::erro('Sessão expirada ou acesso não autorizado. Faça login novamente.', 401);
        }
        $stmt = Database::conexao()->prepare('SELECT ativo, senha_versao FROM usuarios WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => (int) Session::usuario()['id']]);
        $conta = $stmt->fetch();
        if (!$conta || (int) $conta['ativo'] !== 1) {
            Session::destruir();
            Response::erro('Sessão encerrada. Faça login novamente.', 401);
        }
        if ((int) $conta['senha_versao'] !== Session::senhaVersao()) {
            Session::destruir();
            Response::erro('A senha desta conta foi alterada. Entre de novo com a senha nova.', 401);
        }
    }
}
