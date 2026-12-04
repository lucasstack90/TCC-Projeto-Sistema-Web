<?php

namespace Controllers;

use Core\Config;
use Core\Controller;
use Core\Database;
use Core\Email;
use Core\Session;
use Models\RedefinicaoSenha;
use Models\TentativaLogin;
use Models\Usuario;

/**
 * Senha: "Esqueci minha senha" (pelo e-mail) e troca da própria senha.
 *
 *   POST /api/auth/esqueci            esqueci     { email }            pública
 *   POST /api/auth/redefinir/validar  validar     { token }            pública
 *   POST /api/auth/redefinir          redefinir   { token, senha }     pública
 *   PUT  /api/auth/senha              trocar      { atual, nova }      logado
 *
 * Cuidados:
 *   - a resposta do "esqueci" é sempre a mesma, exista o e-mail ou não (não dá
 *     para descobrir quem tem conta);
 *   - o link vai só para o e-mail cadastrado, vale uma vez e por pouco tempo, e
 *     o banco guarda só o hash do código (Models\RedefinicaoSenha);
 *   - limite de pedidos por IP e por conta;
 *   - trocar ou redefinir a senha encerra as sessões abertas em outros
 *     computadores (senha_versao) e manda um aviso para o e-mail da conta.
 */
final class SenhaController extends Controller
{
    private const PEDIDOS_POR_IP = 5;      // "esqueci" por IP a cada 15 minutos
    private const MIN = 8;
    private const MAX = 72;                // limite do bcrypt (bytes)

    private const RESPOSTA_ESQUECI = 'Se houver uma conta ativa com este e-mail, enviamos um link para criar uma senha nova. Confira a caixa de entrada e o spam.';

    private function ip(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    // ------------------------------------------------------------------
    // Esqueci minha senha
    // ------------------------------------------------------------------

    public function esqueci(): void
    {
        $email = mb_strtolower(trim((string) $this->req->input('email', '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->erro('Informe um e-mail válido.', 422, ['email' => 'E-mail inválido.']);
        }

        $limite = new TentativaLogin();
        if ($limite->segundosBloqueado($this->ip(), 'esqueci-senha', self::PEDIDOS_POR_IP) > 0) {
            $this->erro('Muitos pedidos seguidos deste computador. Aguarde alguns minutos e tente de novo.', 429);
        }
        $limite->registrarErro($this->ip(), 'esqueci-senha');

        $usuario = (new Usuario())->porEmail($email);
        $links = new RedefinicaoSenha();
        $porHora = max(1, (int) Config::get('senha.pedidos_por_hora', 3));
        if ($usuario && (int) $usuario['ativo'] === 1 && $links->pedidosNaUltimaHora((int) $usuario['id']) < $porHora) {
            $this->enviarLink($usuario, $links);
        }
        // Sempre a mesma resposta (não revela se o e-mail tem conta).
        $this->ok(['mensagem' => self::RESPOSTA_ESQUECI]);
    }

    private function enviarLink(array $usuario, RedefinicaoSenha $links): void
    {
        $base = $this->urlDoSistema();
        if ($base === null) {
            error_log('[PAWSAFE] Link de senha não enviado: preencha "app.url" no config (obrigatório em produção).');
            return;
        }
        $token = $links->gerar((int) $usuario['id']);
        $minutos = max(5, (int) Config::get('senha.link_minutos', 60));
        $link = $base . '/Pages/redefinir-senha.html#token=' . $token;
        $primeiroNome = explode(' ', trim((string) $usuario['nome']))[0];

        $texto = "Olá, {$primeiroNome}!\n\n"
            . "Recebemos um pedido para criar uma senha nova no PAWSAFE para a conta {$usuario['email']}.\n\n"
            . "Para continuar, abra o link abaixo (vale por {$minutos} minutos e só pode ser usado uma vez):\n\n"
            . "{$link}\n\n"
            . "Se não foi você que pediu, ignore este e-mail: a sua senha continua a mesma.\n\n"
            . "— PAWSAFE";
        try {
            Email::enviar((string) $usuario['email'], 'PAWSAFE — criar uma senha nova', $texto);
        } catch (\RuntimeException $e) {
            // A resposta continua genérica; o motivo fica no log para quem administra.
            error_log('[PAWSAFE] Falha ao enviar o e-mail de senha: ' . $e->getMessage());
        }
    }

    /**
     * Endereço do sistema para o link (terminando na pasta public).
     * Usa "app.url" do config; em 'dev', sem ele, monta pelo endereço aberto.
     * Em produção não confia no cabeçalho Host (poderia ser forjado para o
     * link apontar para outro site), então "app.url" é obrigatório.
     */
    private function urlDoSistema(): ?string
    {
        $url = rtrim(trim((string) Config::get('app.url', '')), '/');
        if ($url !== '') {
            // A raiz do projeto e a pasta public funcionam (o .htaccess da raiz encaminha).
            return str_ends_with($url, '/public') ? $url : $url . '/public';
        }
        if (Config::get('app.ambiente') === 'prod') {
            return null;
        }
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off');
        $host = preg_replace('/[^a-z0-9.:\-\[\]]/i', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        $pasta = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php')), '/');
        return ($https ? 'https' : 'http') . '://' . $host . $pasta;
    }

    // ------------------------------------------------------------------
    // Redefinir pelo link
    // ------------------------------------------------------------------

    public function validar(): void
    {
        $pedido = (new RedefinicaoSenha())->valido((string) $this->req->input('token', ''));
        if (!$pedido) {
            $this->erro('Este link não vale mais: ele já foi usado, venceu ou foi substituído por um mais novo. Peça outro em "Esqueci minha senha".', 410);
        }
        $this->ok(['nome' => explode(' ', trim((string) $pedido['nome']))[0]]);
    }

    public function redefinir(): void
    {
        $links = new RedefinicaoSenha();
        $pedido = $links->valido((string) $this->req->input('token', ''));
        if (!$pedido) {
            $this->erro('Este link não vale mais: ele já foi usado, venceu ou foi substituído por um mais novo. Peça outro em "Esqueci minha senha".', 410);
        }
        $senha = (string) $this->req->input('senha', '');
        $this->conferirSenhaNova($senha, (string) $pedido['email']);

        $usuarioId = (int) $pedido['usuario_id'];
        $usou = Database::transacao(function () use ($links, $pedido, $usuarioId, $senha): bool {
            if (!$links->usar((int) $pedido['id'])) {
                return false; // usado ao mesmo tempo em outra aba
            }
            (new Usuario())->trocarSenha($usuarioId, $senha);
            $links->invalidar($usuarioId);
            return true;
        });
        if (!$usou) {
            $this->erro('Este link já foi usado. Peça outro em "Esqueci minha senha".', 410);
        }
        // Quem tinha errado a senha neste computador volta a poder entrar.
        (new TentativaLogin())->limpar($this->ip(), (string) $pedido['email']);
        $this->avisarTroca((string) $pedido['email'], (string) $pedido['nome']);
        $this->ok(['mensagem' => 'Senha alterada. Entre com a senha nova.']);
    }

    // ------------------------------------------------------------------
    // Trocar a própria senha (logado)
    // ------------------------------------------------------------------

    public function trocar(): void
    {
        $sessao = $this->usuario();
        $usuarios = new Usuario();
        $conta = $usuarios->encontrar((int) $sessao['id']);

        $limite = new TentativaLogin();
        $chave = 'trocar-senha-' . (int) $sessao['id'];
        $espera = $limite->segundosBloqueado($this->ip(), $chave);
        if ($espera > 0) {
            $this->erro('Muitas tentativas com a senha atual errada. Aguarde ' . (int) ceil($espera / 60) . ' minuto(s).', 429);
        }
        $atual = (string) $this->req->input('atual', '');
        if (!$conta || !$usuarios->senhaConfere($conta, $atual)) {
            $limite->registrarErro($this->ip(), $chave);
            $this->erro('A senha atual não confere.', 422, ['atual' => 'Senha atual incorreta.']);
        }
        $limite->limpar($this->ip(), $chave);

        $nova = (string) $this->req->input('nova', '');
        $this->conferirSenhaNova($nova, (string) $conta['email'], 'nova');
        if (hash_equals($atual, $nova)) {
            $this->erro('A senha nova precisa ser diferente da atual.', 422, ['nova' => 'Igual à atual.']);
        }

        $versao = $usuarios->trocarSenha((int) $conta['id'], $nova);
        (new RedefinicaoSenha())->invalidar((int) $conta['id']);
        Session::renovar($versao); // esta sessão continua; as outras caem
        $this->avisarTroca((string) $conta['email'], (string) $conta['nome']);
        $this->ok(['mensagem' => 'Senha alterada. Os outros computadores conectados com esta conta foram desconectados.']);
    }

    // ------------------------------------------------------------------
    // Regras comuns
    // ------------------------------------------------------------------

    private function conferirSenhaNova(string $senha, string $email, string $campo = 'senha'): void
    {
        $msg = null;
        if (mb_strlen($senha) < self::MIN) {
            $msg = 'A senha precisa ter pelo menos ' . self::MIN . ' caracteres.';
        } elseif (strlen($senha) > self::MAX) {
            $msg = 'A senha pode ter até ' . self::MAX . ' caracteres.';
        } elseif (trim($senha) === '' || mb_strtolower($senha) === mb_strtolower($email)) {
            $msg = 'Escolha uma senha diferente do seu e-mail.';
        }
        if ($msg !== null) {
            $this->erro($msg, 422, [$campo => $msg]);
        }
    }

    /** Aviso de segurança para o dono da conta (falha no envio não impede a troca). */
    private function avisarTroca(string $email, string $nome): void
    {
        $primeiroNome = explode(' ', trim($nome))[0];
        $quando = date('d/m/Y \à\s H:i');
        $texto = "Olá, {$primeiroNome}!\n\n"
            . "A senha da sua conta no PAWSAFE ({$email}) foi alterada em {$quando}.\n\n"
            . "Se foi você, está tudo certo. Se NÃO foi, fale com a coordenação da organização imediatamente.\n\n"
            . "— PAWSAFE";
        try {
            Email::enviar($email, 'PAWSAFE — sua senha foi alterada', $texto);
        } catch (\RuntimeException $e) {
            error_log('[PAWSAFE] Falha ao enviar o aviso de senha alterada: ' . $e->getMessage());
        }
    }
}
