<?php

namespace Core\Middleware;

use Core\Permissoes;
use Core\Request;
use Core\Response;
use Core\Session;

/**
 * Barra a requisição se o perfil do usuário logado não tiver a permissão.
 *
 * Uso nas rotas (os itens seguintes são as permissões aceitas):
 *   $r->post('/api/animais', [...], [[ExigirPermissao::class, 'animais.cadastrar']]);
 * Com mais de uma permissão, basta o perfil ter QUALQUER uma delas:
 *   [[ExigirPermissao::class, 'pagina.resgates', 'pagina.relatorios']]
 */
final class ExigirPermissao implements Middleware
{
    /** @var string[] */
    private array $permissoes;

    public function __construct(string ...$permissoes)
    {
        $this->permissoes = $permissoes;
    }

    public function tratar(Request $req): void
    {
        $usuario = Session::usuario();
        if (!$usuario) {
            Response::erro('Sessão expirada ou acesso não autorizado. Faça login novamente.', 401);
        }
        $perfil = $usuario['perfil'] ?? null;
        $temAlguma = array_filter($this->permissoes, fn (string $p): bool => Permissoes::pode($perfil, $p));
        if ($temAlguma === []) {
            Response::erro('Seu perfil não tem permissão para esta ação.', 403);
        }
    }
}
